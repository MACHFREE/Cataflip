<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * Server-side catalog PDF: prints public/print_catalog_1.php with headless Chrome in
 * chunks of pages (one giant print job crashes Chrome), then merges + compresses the
 * chunks with Ghostscript. Chrome is the same engine as the manual "Save as PDF" flow,
 * so the layout is identical; the raw output is huge (photos embedded lossless at
 * 500+ ppi) which is why Ghostscript downsamples them.
 *
 * Run from CLI only (see scripts/build_pdf.php): it can take several minutes.
 */

require_once dirname(__FILE__).'/CataflipPdfToken.class.php';

class CataflipPdfBuilder
{
	const CHUNK_PAGES = 25;
	const MAX_ATTEMPTS = 3;     // compression passes to reach the size limit
	const START_PPI = 450;      // photos are ~500-700 ppi in the raw print; 450 is well beyond print need
	const QFACTOR = '0.05';     // JPEG quality (lower = better); 450 ppi/0.05 measured ~62 MB for 270 pages

	/** @var string */
	protected $base_dir;
	/** @var string */
	protected $work_dir;
	/** @var string */
	protected $out_dir;
	/** @var string */
	protected $base_url;
	/** @var bool */
	protected $show_prices;
	/** @var int */
	protected $entity;
	/** @var int Size limit in bytes for the high quality version */
	protected $max_bytes;
	/** @var callable|null fn($progress, $message) */
	protected $progress_cb;
	/** @var callable|null fn($level, $message) */
	protected $logger;
	/** @var string */
	protected $chrome;
	/** @var string */
	protected $gs;

	public function __construct($upload_dir, $entity, $base_url, $show_prices, $max_mb)
	{
		$this->base_dir = rtrim($upload_dir, '/');
		$this->entity = (int) $entity;
		$this->base_url = $base_url;
		$this->show_prices = (bool) $show_prices;
		$this->max_bytes = max(5, (int) $max_mb) * 1024 * 1024;
		$this->out_dir = $this->base_dir.'/pdf';
		$this->work_dir = $this->base_dir.'/temp/pdfwork_'.($this->show_prices ? 'price' : 'plain');
	}

	public function setProgressCallback($cb) { $this->progress_cb = $cb; }
	public function setLogger($cb) { $this->logger = $cb; }

	protected function log($level, $msg)
	{
		if ($this->logger) {
			call_user_func($this->logger, $level, $msg);
		}
	}

	protected function progress($pct, $msg)
	{
		if ($this->progress_cb) {
			call_user_func($this->progress_cb, (int) $pct, $msg);
		}
	}

	/**
	 * @param string[] $candidates Binary names or absolute paths
	 * @return string Absolute path, or ''
	 */
	public static function findBinary($candidates)
	{
		foreach ($candidates as $c) {
			if ($c !== '' && $c[0] === '/' && is_executable($c)) {
				return $c;
			}
			if ($c !== '' && $c[0] !== '/') {
				$out = array();
				exec('command -v '.escapeshellarg($c).' 2>/dev/null', $out);
				if (!empty($out[0]) && is_executable(trim($out[0]))) {
					return trim($out[0]);
				}
			}
		}
		return '';
	}

	/**
	 * Name of the final file.
	 * @param bool $price Priced catalog
	 */
	public static function outputName($price)
	{
		return 'catalogo'.($price ? '_precios' : '').'.pdf';
	}

	/**
	 * @return string[] Error messages for missing requirements (empty when ready)
	 */
	public function checkRequirements($chrome_override = '')
	{
		$errors = array();
		$this->chrome = self::findBinary(array_merge($chrome_override !== '' ? array($chrome_override) : array(),
			array('google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser')));
		$this->gs = self::findBinary(array('gs'));
		if ($this->chrome === '') {
			$errors[] = 'No se encontró Chrome/Chromium (instale google-chrome-stable o chromium)';
		}
		if ($this->gs === '') {
			$errors[] = 'No se encontró Ghostscript (instale el paquete ghostscript)';
		}
		if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
			$errors[] = 'exec() está deshabilitado en PHP CLI';
		}
		return $errors;
	}

	/**
	 * Build the catalog PDF.
	 *
	 * @param int $total_pages Number of catalog pages
	 * @return array|false array('file','size','ppi','within_limit'), or false on failure
	 */
	public function build($total_pages)
	{
		$total_pages = (int) $total_pages;
		if ($total_pages <= 0) {
			$this->log('error', 'Catálogo sin páginas');
			return false;
		}
		@mkdir($this->out_dir, 0775, true);
		$this->cleanWork();
		@mkdir($this->work_dir, 0775, true);

		// 1) Chrome, chunk by chunk
		$chunks = array();
		$nchunks = (int) ceil($total_pages / self::CHUNK_PAGES);
		for ($i = 0; $i < $nchunks; $i++) {
			$from = $i * self::CHUNK_PAGES + 1;
			$to = min($total_pages, ($i + 1) * self::CHUNK_PAGES);
			$this->progress(2 + 68 * $i / $nchunks, 'Renderizando páginas '.$from.'-'.$to.' de '.$total_pages.'...');
			$file = sprintf('%s/chunk_%03d.pdf', $this->work_dir, $i);
			$ok = false;
			for ($try = 1; $try <= 2 && !$ok; $try++) {
				$ok = $this->renderChunk($from, $to, $file);
				if (!$ok) {
					$this->log('warn', 'Bloque '.$from.'-'.$to.' falló (intento '.$try.')');
				}
			}
			if (!$ok) {
				$this->log('error', 'No se pudo generar el bloque '.$from.'-'.$to);
				$this->cleanWork();
				return false;
			}
			$chunks[] = $file;
		}

		// 2) Start at high quality, lowering the resolution until it fits the size limit
		$ppi = self::START_PPI;
		$final = $this->out_dir.'/'.self::outputName($this->show_prices);
		$tmp = $this->work_dir.'/final.pdf';
		$size = 0;
		for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
			$this->progress(60 + 12 * $attempt, 'Comprimiendo a '.$ppi.' ppi...');
			if (!$this->compress($chunks, $tmp, $ppi)) {
				$this->cleanWork();
				return false;
			}
			$size = filesize($tmp);
			$this->log('info', 'PDF a '.$ppi.' ppi: '.round($size / 1048576, 1).' MB (límite '.round($this->max_bytes / 1048576).' MB)');
			if ($size <= $this->max_bytes || $ppi <= 100) {
				break;
			}
			// image bytes scale with ppi^2
			$ppi = max(100, (int) (floor($ppi * sqrt($this->max_bytes / $size) * 0.9 / 10) * 10));
		}
		rename($tmp, $final);
		$result = array('file' => basename($final), 'size' => filesize($final), 'ppi' => $ppi, 'within_limit' => filesize($final) <= $this->max_bytes);

		if (!getenv('CATAFLIP_PDF_KEEP')) { // debug aid: keep raw chunks to experiment with Ghostscript settings
			$this->cleanWork();
		}
		return $result;
	}

	protected function renderChunk($from, $to, $out)
	{
		$tokens = new CataflipPdfToken($this->base_dir);
		$token = $tokens->create($this->show_prices);
		if (!$token) {
			$this->log('error', 'No se pudo crear el token');
			return false;
		}
		$url = $this->base_url.'?pdf_token='.$token.'&pages='.$from.'-'.$to;
		$profile = $this->work_dir.'/chrome_profile';
		@mkdir($profile, 0775, true);
		$cmd = 'HOME='.escapeshellarg($profile).' timeout 600 '.escapeshellarg($this->chrome)
			.' --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage --no-pdf-header-footer'
			.' --virtual-time-budget=120000 --user-data-dir='.escapeshellarg($profile)
			.' --print-to-pdf='.escapeshellarg($out).' '.escapeshellarg($url).' 2>&1';
		$output = array();
		$code = 0;
		@unlink($out);
		exec($cmd, $output, $code);
		$ok = is_file($out) && filesize($out) > 1000 && file_get_contents($out, false, null, 0, 4) === '%PDF';
		if (!$ok) {
			$this->log('warn', 'Chrome código '.$code.': '.substr(implode(' | ', array_filter($output, function ($l) {
				return stripos($l, 'crashpad') === false;
			})), -400));
		}
		return $ok;
	}

	protected function compress(array $inputs, $out, $ppi)
	{
		$args = array();
		foreach ($inputs as $f) {
			$args[] = escapeshellarg($f);
		}
		$ppi = (int) $ppi;
		$q = self::QFACTOR;
		$dict = '<< /QFactor '.$q.' /Blend 1 /HSamples [1 1 1 1] /VSamples [1 1 1 1] >>';
		$cmd = escapeshellarg($this->gs).' -q -dNOPAUSE -dBATCH -sDEVICE=pdfwrite -dCompatibilityLevel=1.6 -dPDFSETTINGS=/prepress'
			.' -dDownsampleColorImages=true -dColorImageDownsampleType=/Bicubic -dColorImageResolution='.$ppi
			.' -dDownsampleGrayImages=true -dGrayImageResolution='.$ppi
			.' -dDownsampleMonoImages=true -dMonoImageResolution='.max($ppi, 300)
			.' -dAutoFilterColorImages=false -dColorImageFilter=/DCTEncode'
			.' -dAutoFilterGrayImages=false -dGrayImageFilter=/DCTEncode'
			.' -sOutputFile='.escapeshellarg($out)
			.' -c '.escapeshellarg('<< /ColorImageDict '.$dict.' /GrayImageDict '.$dict.' >> setdistillerparams')
			.' -f '.implode(' ', $args).' 2>&1';
		$output = array();
		$code = 0;
		@unlink($out);
		exec($cmd, $output, $code);
		if ($code !== 0 || !is_file($out) || filesize($out) < 1000) {
			$this->log('error', 'Ghostscript falló (código '.$code.'): '.substr(implode(' | ', $output), -400));
			return false;
		}
		return true;
	}

	protected function cleanWork()
	{
		if (!is_dir($this->work_dir)) {
			return;
		}
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->work_dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($it as $f) {
			$f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
		}
		@rmdir($this->work_dir);
	}
}
