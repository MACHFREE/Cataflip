<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/public/image.php
 * \ingroup cataflip
 * \brief   Public image proxy for the catalog (product photos, separators,
 *          headers/footers, watermark). document.php always enforces
 *          $user->rights, which anonymous visitors don't have, so the public
 *          flipbook needs its own lightweight, read-only image server.
 */

// Dolibarr environment (public mode)
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOLOGIN')) {
	define('NOLOGIN', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}
if (!defined('NOIPCHECK')) {
	define('NOIPCHECK', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $conf, $db, $mysoc;

// Same gate as the public catalog page: if disabled, no image leaks either
$public_enabled = getDolGlobalString('CATAFLIP_PUBLIC_ENABLED', '0');
if (!$public_enabled) {
	http_response_code(403);
	header('Content-Type: text/plain');
	print 'Forbidden';
	exit;
}

$type   = GETPOST('type', 'aZ09');

$allowed_ext = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp');

// Company favicon/logo (e.g. <link rel="icon">): filename is resolved server-side from
// the company setup, never from a user-supplied param, so there's nothing to sanitize.
if ($type === 'company') {
	$logo_dir = $conf->mycompany->dir_output.'/logos';

	// Prefer the smallest squared variant (favicon-sized), then fall back progressively
	$candidates = array(
		'thumbs/'.$mysoc->logo_squarred_mini,
		'thumbs/'.$mysoc->logo_squarred_small,
		$mysoc->logo_squarred,
		'thumbs/'.$mysoc->logo_mini,
		$mysoc->logo,
	);

	$fullpath = '';
	foreach ($candidates as $candidate) {
		if (empty(trim($candidate, '/'))) {
			continue;
		}
		$ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
		if (empty($allowed_ext[$ext])) {
			continue;
		}
		$try = $logo_dir.'/'.$candidate;
		if (is_file($try)) {
			$fullpath = $try;
			break;
		}
	}

	if (empty($fullpath)) {
		http_response_code(404);
		exit;
	}

	$ext = strtolower(pathinfo($fullpath, PATHINFO_EXTENSION));
	header('Content-Type: '.$allowed_ext[$ext]);
	header('Content-Length: '.filesize($fullpath));
	header('Cache-Control: public, max-age=86400');
	header('X-Content-Type-Options: nosniff');
	readfile($fullpath);
	exit;
}

$file   = GETPOST('file', 'alpha'); // 'alpha' strips html tags, quotes and ../ sequences
$entity = GETPOSTINT('entity');
$entity = $entity > 0 ? $entity : $conf->entity;

// Normalize and reject any residual directory traversal attempt
$file = str_replace('\\', '/', $file);
$file = preg_replace('/\.\.+/', '.', $file);
if ($file === '' || $file[0] === '/') {
	http_response_code(400);
	exit;
}

// Only allow the image types the catalog actually renders
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (empty($allowed_ext[$ext])) {
	http_response_code(400);
	exit;
}

if ($type === 'product') {
	$basedir = empty($conf->product->multidir_output[$entity]) ? '' : $conf->product->multidir_output[$entity];
} elseif ($type === 'page') {
	$basedir = empty($conf->cataflip->multidir_output[$entity]) ? '' : $conf->cataflip->multidir_output[$entity];
} else {
	http_response_code(400);
	exit;
}

if (empty($basedir)) {
	http_response_code(404);
	exit;
}

// Resolve real paths and make sure the requested file stays inside basedir
$basedir_real = realpath($basedir);
$fullpath = realpath($basedir.'/'.$file);

if ($basedir_real === false || $fullpath === false || strncmp($fullpath, $basedir_real.DIRECTORY_SEPARATOR, strlen($basedir_real) + 1) !== 0) {
	http_response_code(404);
	exit;
}

if (!is_file($fullpath)) {
	http_response_code(404);
	exit;
}

// Low-res variant for the "Páginas" thumbnail panel: that grid renders every page of
// the catalog at once (as the user scrolls), so serving the same full-resolution photo
// used by the flipbook there was multiplying an already-lazy-loaded catalog's bandwidth
// by however many pages got scrolled past.
if (GETPOSTISSET('thumb')) {
	$dolibarr_thumb = '';
	if ($type === 'product') {
		// Dolibarr already generates thumbs/<name>_mini.<ext> (128x72, lightest) and
		// _small.<ext> (480x270) for every product photo on upload — reuse those
		// instead of resizing anything ourselves. _mini is plenty for how small these
		// render in the "Páginas" grid, so prefer it over the heavier _small.
		$thumb_basename = pathinfo($fullpath, PATHINFO_FILENAME);
		foreach (array('_mini', '_small') as $suffix) {
			$candidate = dirname($fullpath).'/thumbs/'.$thumb_basename.$suffix.'.'.$ext;
			if (is_file($candidate)) {
				$dolibarr_thumb = $candidate;
				break;
			}
		}
	}

	if ($dolibarr_thumb !== '') {
		$fullpath = $dolibarr_thumb;
	} elseif (function_exists('imagecreatetruecolor')) {
		// Fallback: module assets (separators/headers/footers/watermark) aren't product
		// photos and have no Dolibarr-generated thumb, so resize and cache our own.
		$thumb_max = 220; // longest side in px; generous for how small these render in the grid
		$thumb_dir = $conf->cataflip->multidir_output[$conf->entity].'/thumbcache';
		$thumb_file = $thumb_dir.'/'.md5($type.'|'.$entity.'|'.$file).'_'.$thumb_max.'.'.$ext;

		if (!is_file($thumb_file) || filemtime($thumb_file) < filemtime($fullpath)) {
			if (!is_dir($thumb_dir)) {
				dol_mkdir($thumb_dir);
			}
			if (!cataflipMakeThumb($fullpath, $thumb_file, $ext, $thumb_max)) {
				error_log('Cataflip image.php: no se pudo generar thumb para '.$fullpath);
			}
		}

		if (is_file($thumb_file)) {
			$fullpath = $thumb_file;
		} else {
			// Never fall through to serving the full-size original here — that's
			// exactly the bandwidth blow-up this whole thumb path exists to avoid.
			// A blank placeholder beats silently downloading a multi-MB photo again.
			header('Content-Type: image/gif');
			header('Cache-Control: no-store');
			echo base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==');
			exit;
		}
	}
}

header('Content-Type: '.$allowed_ext[$ext]);
header('Content-Length: '.filesize($fullpath));
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($fullpath);
exit;

/**
 * Resize $src down to fit within $maxDim x $maxDim (keeping aspect ratio) and write it
 * to $dest. No-op copy if the source is already small enough.
 *
 * Tries ImageMagick's CLI first: it decodes/resizes in its own process, outside PHP's
 * memory_limit — this server runs image.php under 128M, and several product photos
 * are 5000px+ per side (a truecolor buffer for one of those alone needs 100MB+), which
 * made the old pure-GD implementation fail silently on exactly the images that most
 * needed thumbnailing. Falls back to GD only if magick isn't available at all.
 *
 * @param string $src    Absolute path of the source image (already validated by caller)
 * @param string $dest   Absolute path to write the resized image to
 * @param string $ext    File extension (jpg/jpeg/png/gif/webp), lowercase
 * @param int    $maxDim Max width/height in pixels
 * @return bool True on success
 */
function cataflipMakeThumb($src, $dest, $ext, $maxDim)
{
	$magick_bin = cataflipFindMagickBinary();
	if ($magick_bin !== '') {
		// See CataflipImageOptimizer::__construct(): PHP's CLI/FPM process starts in
		// the "C" locale regardless of the OS locale, under which escapeshellarg()
		// silently strips non-ASCII bytes (e.g. "GRAÑO8" -> "GRAO8").
		setlocale(LC_CTYPE, 'en_US.UTF-8', 'C.UTF-8', 'es_ES.UTF-8');

		$target = ($ext === 'webp') ? 'webp:'.$dest : $dest;
		$cmd = escapeshellarg($magick_bin).' '.escapeshellarg($src)
			.' -strip -resize '.escapeshellarg($maxDim.'x'.$maxDim.'>')
			.' -quality 75 '
			.escapeshellarg($target).' 2>&1';
		exec($cmd, $cmd_output, $exit_code);

		if ($exit_code === 0 && is_file($dest) && filesize($dest) > 0) {
			return true;
		}
		error_log('Cataflip image.php: magick thumb falló para '.$src.' (exit='.$exit_code.'): '.implode(' | ', $cmd_output));
	}

	// GD fallback (no exec()/magick available on this server at all)
	$info = @getimagesize($src);
	if (empty($info[0]) || empty($info[1])) {
		return false;
	}
	list($w, $h) = $info;

	if ($w <= $maxDim && $h <= $maxDim) {
		return @copy($src, $dest);
	}

	switch ($ext) {
		case 'jpg':
		case 'jpeg':
			$srcImg = @imagecreatefromjpeg($src);
			break;
		case 'png':
			$srcImg = @imagecreatefrompng($src);
			break;
		case 'gif':
			$srcImg = @imagecreatefromgif($src);
			break;
		case 'webp':
			$srcImg = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false;
			break;
		default:
			$srcImg = false;
	}
	if (empty($srcImg)) {
		return false;
	}

	$ratio = min($maxDim / $w, $maxDim / $h);
	$nw = max(1, (int) round($w * $ratio));
	$nh = max(1, (int) round($h * $ratio));

	$dstImg = imagecreatetruecolor($nw, $nh);
	if ($ext === 'png' || $ext === 'gif' || $ext === 'webp') {
		imagealphablending($dstImg, false);
		imagesavealpha($dstImg, true);
		$transparent = imagecolorallocatealpha($dstImg, 0, 0, 0, 127);
		imagefilledrectangle($dstImg, 0, 0, $nw, $nh, $transparent);
	}
	imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $nw, $nh, $w, $h);

	$ok = false;
	switch ($ext) {
		case 'jpg':
		case 'jpeg':
			$ok = imagejpeg($dstImg, $dest, 78);
			break;
		case 'png':
			$ok = imagepng($dstImg, $dest, 6);
			break;
		case 'gif':
			$ok = imagegif($dstImg, $dest);
			break;
		case 'webp':
			$ok = function_exists('imagewebp') ? imagewebp($dstImg, $dest, 78) : false;
			break;
	}

	imagedestroy($srcImg);
	imagedestroy($dstImg);
	return $ok;
}

/**
 * Resolve an absolute path to an ImageMagick CLI (the unified "magick" from IM7, or
 * "convert" from IM6 — Ubuntu's official "imagemagick" apt package still ships IM6,
 * which has no "magick" binary at all), or '' if exec() is unavailable or neither was
 * found. See CataflipImageOptimizer::findMagickBinary() for the same logic — kept as
 * a small standalone copy here since image.php is a lightweight standalone entry
 * point that doesn't load the rest of the module.
 *
 * @return string
 */
function cataflipFindMagickBinary()
{
	if (!function_exists('exec') || in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
		return '';
	}
	foreach (array('/usr/bin/magick', '/usr/local/bin/magick', '/usr/bin/convert', '/usr/local/bin/convert') as $path) {
		if (file_exists($path) && is_executable($path)) {
			return $path;
		}
	}
	// exec(), not shell_exec(): some hosts disable one but not the other (confirmed
	// in production — shell_exec() disabled, exec() still works), and this function
	// already required exec() to be enabled to reach this line at all.
	foreach (array('magick', 'convert') as $bin) {
		$which_output = array();
		exec('which '.$bin.' 2>/dev/null', $which_output);
		$which = trim((string) ($which_output[0] ?? ''));
		if ($which !== '') {
			return $which;
		}
	}
	return '';
}
