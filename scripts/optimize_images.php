#!/usr/bin/env php
<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * Background product photo optimization script for Cataflip
 * Usage: php optimize_images.php <entity_id>
 */

// CLI only
if (php_sapi_name() !== 'cli') {
	die('This script must be run from CLI');
}

// Get entity from argument
$entity_id = isset($argv[1]) ? (int) $argv[1] : 1;

// Load Dolibarr environment
$path = dirname(__FILE__).'/../../..';
require_once $path.'/master.inc.php';

if (!defined('DOL_DOCUMENT_ROOT')) {
	$res = 0;
	for ($i = 0; $i < 5; $i++) {
		$try = str_repeat('../', $i);
		if (file_exists($try.'main.inc.php')) {
			$res = @include $try.'main.inc.php';
			break;
		}
		if (file_exists($try.'master.inc.php')) {
			$res = @include $try.'master.inc.php';
			break;
		}
	}
	if (!$res) {
		die("Cannot load Dolibarr environment\n");
	}
}

global $conf, $db;

if ($entity_id > 0) {
	$conf->entity = $entity_id;
}

dol_include_once('/cataflip/class/CataflipImageOptimizer.class.php');

$status_dir = $conf->cataflip->multidir_output[$conf->entity].'/temp';
if (!is_dir($status_dir)) {
	dol_mkdir($status_dir);
}
$status_file = $status_dir.'/optimize_status.json';

// Persistent log, unlike the status file (which the admin UI deletes ~6s after
// showing "completed") — this is what lets a run be diagnosed after the fact instead
// of only while the progress bar happens to be on screen. Appended to, not
// overwritten, so a history builds up across runs; trimmed to the last 500 lines at
// the start of each run so it doesn't grow unbounded.
$log_file = $status_dir.'/optimize_log.txt';
if (is_file($log_file)) {
	$existing_lines = file($log_file, FILE_IGNORE_NEW_LINES);
	if ($existing_lines !== false && count($existing_lines) > 500) {
		file_put_contents($log_file, implode("\n", array_slice($existing_lines, -500))."\n");
	}
}

/**
 * @param string $level   'info'|'warn'|'error'
 * @param string $message Log line
 * @return void
 */
function optimizeLog($level, $message)
{
	global $log_file;
	$line = '['.date('Y-m-d H:i:s').'] '.strtoupper($level).': '.$message."\n";
	file_put_contents($log_file, $line, FILE_APPEND);
}

/**
 * Update status file
 *
 * @param string $file      Status file path
 * @param string $status    'running'|'completed'|'error'
 * @param int    $progress  0-100
 * @param string $message   Human-readable status line
 * @param array  $summary   Extra summary fields (processed/total/converted/renamed/errors/before/after)
 * @return void
 */
function updateOptimizeStatus($file, $status, $progress, $message, $summary = array())
{
	$data = array_merge(array(
		'status' => $status,
		'progress' => $progress,
		'message' => $message,
		'timestamp' => time(),
	), $summary);
	file_put_contents($file, json_encode($data));
}

// Tracks how far the loop got, so the shutdown handler below can report exactly
// where a fatal error (e.g. memory exhaustion) killed the process — those aren't
// catchable with try/catch, this is the only way to still leave a useful trail.
$current_file = '';
$processed_so_far = 0;
$total_so_far = 0;

register_shutdown_function(function () use ($status_file, &$current_file, &$processed_so_far, &$total_so_far) {
	$error = error_get_last();
	if ($error === null || !in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
		return; // Normal exit, nothing to report
	}
	$message = 'El proceso se interrumpió inesperadamente en el archivo '.($processed_so_far + 1).' de '.$total_so_far
		.($current_file !== '' ? ' ('.$current_file.')' : '')
		.'. Error PHP: '.$error['message'].' en '.$error['file'].':'.$error['line'];
	optimizeLog('error', $message);
	updateOptimizeStatus($status_file, 'error', 0, $message);
});

optimizeLog('info', '=== Inicio de optimización (entity='.$entity_id.') ===');
updateOptimizeStatus($status_file, 'running', 0, 'Buscando fotos pendientes...');

$product_dir = empty($conf->product->multidir_output[$conf->entity]) ? '' : $conf->product->multidir_output[$conf->entity];
if (empty($product_dir)) {
	$msg = 'No se encontró la carpeta de documentos de productos';
	optimizeLog('error', $msg);
	updateOptimizeStatus($status_file, 'error', 0, $msg);
	exit(1);
}

$optimizer = new CataflipImageOptimizer($product_dir);
$optimizer->setLogger('optimizeLog');

if (!$optimizer->isExecAvailable()) {
	$msg = 'La función exec() está deshabilitada en este binario de PHP (disable_functions). '
		.'Sin ella no se puede invocar ImageMagick, así que no se optimizó ninguna imagen.';
	optimizeLog('error', $msg);
	updateOptimizeStatus($status_file, 'error', 0, $msg);
	exit(1);
}

optimizeLog('info', 'Binario magick resuelto: '.$optimizer->getMagickBinary());

$pending = $optimizer->findPending();
$total = count($pending);
$total_so_far = $total;

optimizeLog('info', $total.' fotos pendientes encontradas');

if ($total === 0) {
	$msg = 'No hay fotos pendientes de optimizar';
	optimizeLog('info', $msg);
	updateOptimizeStatus($status_file, 'completed', 100, $msg, array(
		'processed' => 0, 'total' => 0, 'converted' => 0, 'renamed' => 0, 'errors' => 0, 'before' => 0, 'after' => 0,
	));
	exit(0);
}

$processed = 0;
$converted = 0;
$renamed = 0;
$errors = 0;
$before = 0;
$after = 0;

foreach ($pending as $src) {
	$current_file = $src;
	$processed_so_far = $processed;

	try {
		$result = $optimizer->optimizeFile($src);
	} catch (\Throwable $e) {
		optimizeLog('error', 'Excepción procesando '.$src.': '.$e->getMessage());
		$result = array('action' => 'error', 'before' => 0, 'after' => 0, 'to' => basename($src));
	}

	$processed++;
	$before += $result['before'];
	$after += $result['after'];
	if ($result['action'] === 'convertido_webp') {
		$converted++;
	} elseif ($result['action'] === 'error') {
		$errors++;
	} else {
		$renamed++;
	}

	$progress = (int) round(($processed / $total) * 100);
	updateOptimizeStatus(
		$status_file,
		'running',
		$progress,
		'Optimizando '.$processed.' de '.$total.': '.$result['to'],
		array(
			'processed' => $processed, 'total' => $total,
			'converted' => $converted, 'renamed' => $renamed, 'errors' => $errors,
			'before' => $before, 'after' => $after,
		)
	);
}

// Second pass, independent of the pending-conversion loop above: catches up thumbs
// for photos that were already converted to .webp before this thumb-sync logic
// existed (or whose thumb failed to generate for any other reason) — those never
// show up in findPending() again, so without this they'd stay stuck on the heavier
// fallback thumbnail forever, no matter how many times this button gets clicked.
$current_file = '';
updateOptimizeStatus($status_file, 'running', 100, 'Sincronizando miniaturas de todo el catálogo...', array(
	'processed' => $processed, 'total' => $total,
	'converted' => $converted, 'renamed' => $renamed, 'errors' => $errors,
	'before' => $before, 'after' => $after,
));
$thumb_sync = $optimizer->syncAllThumbs();
optimizeLog('info', 'Sincronización de thumbs: '.$thumb_sync['checked'].' fotos revisadas, '
	.$thumb_sync['generated'].' thumbs generados, '.$thumb_sync['deleted'].' huérfanos borrados');

$saved_pct = $before > 0 ? round((1 - $after / $before) * 100, 1) : 0;
$final_message = $processed.' fotos optimizadas, '.$saved_pct.'% de ahorro'.($errors > 0 ? ' ('.$errors.' con error, ver log)' : '')
	.'. Miniaturas: '.$thumb_sync['generated'].' generadas, '.$thumb_sync['deleted'].' huérfanas borradas.';
optimizeLog('info', '=== Fin: '.$final_message.' ===');
updateOptimizeStatus(
	$status_file,
	'completed',
	100,
	$final_message,
	array(
		'processed' => $processed, 'total' => $total,
		'converted' => $converted, 'renamed' => $renamed, 'errors' => $errors,
		'before' => $before, 'after' => $after,
		'thumbs_checked' => $thumb_sync['checked'],
		'thumbs_generated' => $thumb_sync['generated'],
		'thumbs_deleted' => $thumb_sync['deleted'],
	)
);

$db->close();
exit(0);
