<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/class/CataflipImageOptimizer.class.php
 * \ingroup cataflip
 * \brief   Resizes/recompresses product photos to WebP for the public catalog.
 *
 * Incremental by design: only ever touches photos still sitting in their original
 * format (jpg/jpeg/png/gif). Anything already converted to .webp by a previous run
 * is left untouched, so this is safe to run repeatedly against production — each run
 * just picks up whatever was uploaded or replaced since the last one. There is no
 * Dolibarr trigger fired on product photo upload/replace (confirmed: neither
 * product/card_photos.php nor the core photo upload path calls any PRODUCT_* trigger
 * for a photo-only change), so this can't run automatically on upload; it's meant to
 * be triggered from the "Optimizar imágenes" button in cataflipindex.php whenever.
 *
 * Trade-off worth knowing: Cataflipgenerator::getProductImage() always shows the
 * most-recently-modified photo in a product's folder, by mtime, never by filename.
 * The FIRST time this runs against a product folder, the current latest photo gets
 * the clean unsuffixed name (<ref>.webp) and older ones get _2, _3... To stay
 * incremental and never touch already-optimized files, a photo uploaded LATER (after
 * ref.webp already exists from an earlier run) gets the next free suffix instead of
 * reclaiming the unsuffixed name — it still displays correctly (mtime still decides),
 * it just means "ref.webp" isn't guaranteed to always be the one currently shown.
 */
class CataflipImageOptimizer
{
	/** @var string Absolute path to documents/produit (or equivalent multidir_output) */
	private $baseDir;

	/** @var int Longest side, in px, images are capped to */
	public $maxDim = 1200;

	/** @var int WebP quality (0-100) */
	public $quality = 82;

	/** @var string Resolved absolute path to the ImageMagick "magick" binary, or bare "magick" as last resort */
	private $magickBin;

	/** @var callable|null function(string $level, string $message): void — see setLogger() */
	private $logger;

	const EXTENSIONS = array('jpg', 'jpeg', 'png', 'gif');

	/**
	 * @param string $baseDir Absolute path to the product documents directory
	 */
	public function __construct($baseDir)
	{
		// PHP's CLI SAPI starts in the "C" locale regardless of the system's actual
		// locale (confirmed on this server: `locale` shows en_US.UTF-8, but a fresh PHP
		// process still defaults to "C" until something calls setlocale()). Under "C",
		// escapeshellarg() silently DROPS non-ASCII bytes — e.g. a ref/filename with
		// "GRAÑO8" becomes "GRAO8" once shell-escaped, so magick opens a path that
		// doesn't exist. This must run before any escapeshellarg() call in this class.
		setlocale(LC_CTYPE, 'en_US.UTF-8', 'C.UTF-8', 'es_ES.UTF-8');

		$this->baseDir = rtrim($baseDir, '/');
		$this->magickBin = $this->findMagickBinary();
	}

	/**
	 * Register a callback to receive a line for every processed file and every
	 * failure, so a run triggered from the web (no visible console) can still be
	 * diagnosed after the fact. Without a logger, failures are silent — the file is
	 * just left as-is on the next run's pending list, with no record of why.
	 *
	 * @param callable $callback function(string $level, string $message): void — $level is 'info'|'warn'|'error'
	 * @return void
	 */
	public function setLogger($callback)
	{
		$this->logger = $callback;
	}

	/**
	 * @param string $level   'info'|'warn'|'error'
	 * @param string $message Log line (no trailing newline)
	 * @return void
	 */
	private function log($level, $message)
	{
		if ($this->logger !== null) {
			call_user_func($this->logger, $level, $message);
		}
	}

	/**
	 * True if the `exec` shell function is actually usable in this PHP environment.
	 * Some hosts disable it (disable_functions in php.ini) on the CLI binary a
	 * background job runs under even when it's enabled for the web-facing SAPI —
	 * this whole class silently does nothing useful without it, so callers should
	 * check this up front and fail loudly instead of quietly optimizing nothing.
	 *
	 * @return bool
	 */
	public function isExecAvailable()
	{
		if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
			return false;
		}
		return true;
	}

	/**
	 * @return string
	 */
	public function getMagickBinary()
	{
		return $this->magickBin;
	}

	/**
	 * Resolve an absolute path to an ImageMagick CLI: the unified "magick" (IM7) if
	 * present, otherwise "convert" (IM6) — Ubuntu's official "imagemagick" apt package
	 * still ships IM6, which has no "magick" binary at all, only convert/identify/
	 * mogrify. The specific resize/quality/webp: arguments this class uses are
	 * identical between "magick src ... dest" and "convert src ... dest", so either
	 * binary works as a drop-in for how it's invoked here. A background job launched
	 * via exec() from a web request can run under a different (often more
	 * restrictive) environment/PATH than an interactive shell — relying on a bare
	 * command name and PATH lookup is exactly the kind of thing that works when
	 * tested by hand but silently fails (exit code 127, "command not found") in that
	 * context, so this always prefers a known absolute path when one exists.
	 *
	 * @return string
	 */
	private function findMagickBinary()
	{
		foreach (array('/usr/bin/magick', '/usr/local/bin/magick', '/usr/bin/convert', '/usr/local/bin/convert') as $path) {
			if (file_exists($path) && is_executable($path)) {
				return $path;
			}
		}
		if ($this->isExecAvailable()) {
			// exec(), not shell_exec(): hosts sometimes disable one but not the other
			// (confirmed in production: shell_exec() disabled, exec() still works),
			// and we already require exec() for everything else in this class.
			foreach (array('magick', 'convert') as $bin) {
				$which_output = array();
				exec('which '.$bin.' 2>/dev/null', $which_output);
				$which = trim((string) ($which_output[0] ?? ''));
				if ($which !== '') {
					return $which;
				}
			}
		}
		return 'magick'; // Last resort: hope PATH resolves it
	}

	/**
	 * List product photos still in their original (non-webp) format, across every
	 * product folder. Cheap: just a directory listing, no image processing.
	 *
	 * @return string[] Absolute paths
	 */
	public function findPending()
	{
		$pending = array();
		if (!is_dir($this->baseDir)) {
			return $pending;
		}

		$productDirs = @scandir($this->baseDir);
		if ($productDirs === false) {
			return $pending;
		}

		foreach ($productDirs as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$productDir = $this->baseDir.'/'.$entry;
			if (!is_dir($productDir)) {
				continue;
			}

			$files = @scandir($productDir);
			if ($files === false) {
				continue;
			}
			foreach ($files as $file) {
				$full = $productDir.'/'.$file;
				if (!is_file($full)) {
					continue;
				}
				$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
				if (in_array($ext, self::EXTENSIONS, true)) {
					$pending[] = $full;
				}
			}
		}

		return $pending;
	}

	/**
	 * Resize + convert a single photo to WebP, renaming it to <ref>.webp or the next
	 * free <ref>_N.webp in its folder. Falls back to keeping the original format
	 * (still renamed) if the WebP result isn't actually smaller, or if the
	 * `magick` conversion fails for any reason.
	 *
	 * @param string $src Absolute path of the source photo
	 * @return array{action:string, from:string, to:string, before:int, after:int}
	 */
	public function optimizeFile($src)
	{
		$dir = dirname($src);
		$ref = basename($dir);
		$origSize = filesize($src);
		$origMtime = filemtime($src);

		$this->log('info', 'Procesando: '.$src.' ('.$origSize.' bytes)');

		$tmpBase = $dir.'/.__cataflip_opt_'.uniqid();
		$webpTmp = $tmpBase.'.webp';

		$cmd = escapeshellarg($this->magickBin).' '.escapeshellarg($src)
			.' -strip -resize '.escapeshellarg($this->maxDim.'x'.$this->maxDim.'>')
			.' -quality '.((int) $this->quality)
			.' -define webp:alpha-quality=90 -define webp:method=6 '
			.escapeshellarg('webp:'.$webpTmp).' 2>&1';
		exec($cmd, $cmd_output, $exit_code);

		$newSize = ($exit_code === 0 && is_file($webpTmp) && filesize($webpTmp) > 0) ? filesize($webpTmp) : -1;

		if ($newSize < 0) {
			$this->log('warn', 'Conversión a webp falló para '.$src.' (magick exit='.$exit_code.'): '.implode(' | ', $cmd_output));
		}

		$targetBase = $this->nextAvailableName($dir, $ref);

		if ($newSize > 0 && $newSize < $origSize) {
			$finalDest = $dir.'/'.$targetBase.'.webp';
			touch($webpTmp, $origMtime);
			rename($webpTmp, $finalDest);
			if ($finalDest !== $src) {
				unlink($src);
			}
			$this->log('info', 'OK '.basename($src).' -> '.basename($finalDest).' ('.$origSize.' -> '.$newSize.' bytes)');
			return array(
				'action' => 'convertido_webp',
				'from' => basename($src),
				'to' => basename($finalDest),
				'before' => $origSize,
				'after' => $newSize,
			);
		}

		if (is_file($webpTmp)) {
			unlink($webpTmp);
		}

		$ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
		$finalDest = $dir.'/'.$targetBase.'.'.$ext;
		if ($finalDest !== $src) {
			if (!rename($src, $finalDest)) { // rename() preserves mtime, no touch() needed
				$this->log('error', 'No se pudo renombrar '.$src.' a '.$finalDest.' (permisos?)');
				return array(
					'action' => 'error',
					'from' => basename($src),
					'to' => '',
					'before' => $origSize,
					'after' => $origSize,
				);
			}
		}

		$this->log('info', 'Renombrado sin conversión '.basename($src).' -> '.basename($finalDest).' (webp no mejoró el peso)');

		return array(
			'action' => 'solo_renombrado',
			'from' => basename($src),
			'to' => basename($finalDest),
			'before' => $origSize,
			'after' => $origSize,
		);
	}

	/**
	 * Make sure every product folder's thumbs/ matches its CURRENT photo(s) exactly:
	 * generate any missing _mini/_small, and delete anything in thumbs/ that doesn't
	 * correspond to a current photo. Deliberately independent of optimizeFile()/
	 * findPending() (which only ever look at photos still in their raw jpg/png/gif
	 * format) — a photo that was already converted to .webp by an earlier run, before
	 * this thumb-sync logic existed, would otherwise never get its thumb backfilled,
	 * since it will never show up as "pending" again. Cheap to re-run on the whole
	 * catalog: mostly file-existence checks, magick only runs for what's genuinely
	 * missing. Box sizes match Dolibarr's own defaults ($maxwidthsmall/$maxheightsmall/
	 * $maxwidthmini/$maxheightmini in core/lib/images.lib.php).
	 *
	 * @return array{checked:int, generated:int, deleted:int}
	 */
	public function syncAllThumbs()
	{
		$totals = array('checked' => 0, 'generated' => 0, 'deleted' => 0);
		if (!is_dir($this->baseDir)) {
			return $totals;
		}

		$productDirs = @scandir($this->baseDir);
		if ($productDirs === false) {
			return $totals;
		}

		foreach ($productDirs as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$dir = $this->baseDir.'/'.$entry;
			if (!is_dir($dir)) {
				continue;
			}
			$result = $this->syncProductThumbs($dir);
			$totals['checked'] += $result['checked'];
			$totals['generated'] += $result['generated'];
			$totals['deleted'] += $result['deleted'];
		}

		return $totals;
	}

	/** @var array<string,array{0:int,1:int}> Suffix => [maxWidth, maxHeight] */
	const THUMB_SIZES = array(
		'_small' => array(480, 270),
		'_mini' => array(128, 72),
	);

	/**
	 * @param string $dir Product folder
	 * @return array{checked:int, generated:int, deleted:int}
	 */
	private function syncProductThumbs($dir)
	{
		$checked = 0;
		$generated = 0;
		$deleted = 0;

		$files = @scandir($dir);
		if ($files === false) {
			return array('checked' => 0, 'generated' => 0, 'deleted' => 0);
		}

		$validThumbNames = array();

		foreach ($files as $file) {
			$full = $dir.'/'.$file;
			if (!is_file($full)) {
				continue;
			}
			$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
			if (!in_array($ext, array_merge(array('webp'), self::EXTENSIONS), true)) {
				continue;
			}

			$checked++;
			$base = pathinfo($file, PATHINFO_FILENAME);

			foreach (self::THUMB_SIZES as $suffix => $dims) {
				$thumbName = $base.$suffix.'.'.$ext;
				$validThumbNames[$thumbName] = true;
				$thumbPath = $dir.'/thumbs/'.$thumbName;
				if (is_file($thumbPath)) {
					continue;
				}
				if ($this->makeThumbFile($full, $thumbPath, $ext, $dims[0], $dims[1])) {
					$generated++;
					$this->log('info', 'Thumb faltante generado: '.$thumbPath);
				} else {
					$this->log('warn', 'No se pudo generar thumb faltante: '.$thumbPath);
				}
			}
		}

		$thumbsDir = $dir.'/thumbs';
		if (is_dir($thumbsDir)) {
			$thumbFiles = @scandir($thumbsDir);
			if ($thumbFiles !== false) {
				foreach ($thumbFiles as $tf) {
					if ($tf === '.' || $tf === '..' || isset($validThumbNames[$tf])) {
						continue;
					}
					if (is_file($thumbsDir.'/'.$tf) && @unlink($thumbsDir.'/'.$tf)) {
						$deleted++;
					}
				}
			}
		}

		return array('checked' => $checked, 'generated' => $generated, 'deleted' => $deleted);
	}

	/**
	 * @param string $src  Absolute path of the source photo
	 * @param string $dest Absolute path to write the thumb to
	 * @param string $ext  File extension (jpg/jpeg/png/gif/webp), lowercase
	 * @param int    $w    Max width
	 * @param int    $h    Max height
	 * @return bool True on success
	 */
	private function makeThumbFile($src, $dest, $ext, $w, $h)
	{
		$thumbsDir = dirname($dest);
		if (!is_dir($thumbsDir) && !@mkdir($thumbsDir, 0777, true) && !is_dir($thumbsDir)) {
			return false;
		}

		$target = ($ext === 'webp') ? 'webp:'.$dest : $dest;
		$cmd = escapeshellarg($this->magickBin).' '.escapeshellarg($src)
			.' -strip -resize '.escapeshellarg($w.'x'.$h.'>')
			.' -quality 75 '
			.escapeshellarg($target).' 2>&1';
		exec($cmd, $cmd_output, $exit_code);

		return ($exit_code === 0 && is_file($dest) && filesize($dest) > 0);
	}

	/**
	 * First free "<ref>" or "<ref>_N" basename (any extension) in $dir.
	 *
	 * @param string $dir Product folder
	 * @param string $ref Product reference
	 * @return string Basename without extension
	 */
	private function nextAvailableName($dir, $ref)
	{
		if (!$this->existsAnyExt($dir, $ref)) {
			return $ref;
		}
		$n = 2;
		while ($this->existsAnyExt($dir, $ref.'_'.$n)) {
			$n++;
		}
		return $ref.'_'.$n;
	}

	/**
	 * @param string $dir  Directory to check
	 * @param string $base Basename without extension
	 * @return bool True if <base>.<ext> exists for any handled extension (incl. webp)
	 */
	private function existsAnyExt($dir, $base)
	{
		foreach (array_merge(array('webp'), self::EXTENSIONS) as $ext) {
			if (file_exists($dir.'/'.$base.'.'.$ext)) {
				return true;
			}
		}
		return false;
	}
}
