#!/usr/bin/env php
<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * Background server-side catalog PDF build for Cataflip
 * Usage: php build_pdf.php <entity_id> <price 0|1> [base64(url of print_catalog_1.php)]
 */

if (php_sapi_name() !== 'cli') {
	die('This script must be run from CLI');
}

$entity_id = isset($argv[1]) ? (int) $argv[1] : 1;
$show_prices = isset($argv[2]) && (int) $argv[2] === 1;
// The web request that launched us knows the real public URL; CLI cannot detect it
$url_from_web = isset($argv[3]) ? (string) base64_decode($argv[3], true) : '';

$path = dirname(__FILE__).'/../../..';
require_once $path.'/master.inc.php';

global $conf, $db;

if ($entity_id > 0) {
	$conf->entity = $entity_id;
}

dol_include_once('/cataflip/class/Cataflipgenerator.class.php');
dol_include_once('/cataflip/class/CataflipPdfBuilder.class.php');

$upload_dir = $conf->cataflip->multidir_output[$conf->entity];
$status_dir = $upload_dir.'/temp';
if (!is_dir($status_dir)) {
	dol_mkdir($status_dir);
}
$variant = $show_prices ? 'price' : 'plain';
$status_file = $status_dir.'/pdf_status_'.$variant.'.json';
$log_file = $status_dir.'/pdf_log.txt';

if (is_file($log_file)) {
	$lines = file($log_file, FILE_IGNORE_NEW_LINES);
	if ($lines !== false && count($lines) > 500) {
		file_put_contents($log_file, implode("\n", array_slice($lines, -500))."\n");
	}
}

function pdfLog($level, $message)
{
	global $log_file, $variant;
	file_put_contents($log_file, '['.date('Y-m-d H:i:s').'] '.strtoupper($level).' ['.$variant.']: '.$message."\n", FILE_APPEND);
}

function pdfStatus($status, $progress, $message, $extra = array())
{
	global $status_file;
	file_put_contents($status_file, json_encode(array_merge(array(
		'status' => $status, 'progress' => $progress, 'message' => $message, 'timestamp' => time(),
	), $extra)));
}

register_shutdown_function(function () {
	$error = error_get_last();
	if ($error !== null && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
		$msg = 'El proceso se interrumpió: '.$error['message'].' en '.$error['file'].':'.$error['line'];
		pdfLog('error', $msg);
		pdfStatus('error', 0, $msg);
	}
});

pdfLog('info', '=== Inicio PDF servidor (entity='.$entity_id.', precios='.($show_prices ? 'si' : 'no').') ===');

// getDolGlobalString() ignores its default argument in this instance, so default manually
$max_mb = (int) getDolGlobalString('CATAFLIP_PDF_MAX_MB');
if ($max_mb <= 0) {
	$max_mb = 100;
}
$base_url = trim((string) getDolGlobalString('CATAFLIP_PDF_BASE_URL'));
if ($base_url === '' && preg_match('#^https?://[^\s]+/print_catalog_1\.php$#', $url_from_web)) {
	$base_url = $url_from_web;
}
if ($base_url === '') {
	$base_url = rtrim(DOL_MAIN_URL_ROOT, '/').'/custom/cataflip/public/print_catalog_1.php'; // last resort
}
pdfLog('info', 'URL base: '.$base_url.' | límite alta calidad: '.$max_mb.' MB');

$builder = new CataflipPdfBuilder($upload_dir, $conf->entity, $base_url, $show_prices, $max_mb);
$errors = $builder->checkRequirements(trim((string) getDolGlobalString('CATAFLIP_CHROME_BIN')));
if ($errors) {
	$msg = implode('. ', $errors);
	pdfLog('error', $msg);
	pdfStatus('error', 0, $msg);
	exit(1);
}

pdfStatus('running', 1, 'Contando páginas del catálogo...');
$generator = new CataflipGenerator($db, true, $show_prices);
$total_pages = $generator->generate();
if ($total_pages <= 0) {
	pdfLog('error', 'No hay páginas para generar');
	pdfStatus('error', 0, 'No hay páginas para generar');
	exit(1);
}
$total_pages = count($generator->pages);
unset($generator);

$builder->setLogger('pdfLog');
$builder->setProgressCallback(function ($pct, $msg) {
	pdfStatus('running', $pct, $msg);
});

$started = time();
$result = $builder->build($total_pages);
if (!$result) {
	pdfStatus('error', 0, 'No se pudo generar el PDF. Revise documents/cataflip/temp/pdf_log.txt');
	exit(1);
}

$msg = 'PDF generado en '.round((time() - $started) / 60, 1).' min';
if (empty($result['within_limit'])) {
	$msg .= ' (la versión alta supera el límite de '.$max_mb.' MB incluso a '.$result['ppi'].' ppi)';
}
pdfLog('info', $msg);
pdfStatus('completed', 100, $msg, array('pages' => $total_pages, 'files' => $result, 'generated_at' => time()));
