<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * Server-side catalog PDF status + download endpoint.
 * action=status&price=0|1 returns JSON; action=download&price=0|1 streams the PDF.
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}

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
	die(json_encode(array('status' => 'error', 'message' => 'Cannot load Dolibarr')));
}

global $conf, $user;

if (empty($user->id)) {
	die(json_encode(array('status' => 'error', 'message' => 'Not authenticated')));
}

$action = GETPOST('action', 'alpha');
$price = GETPOST('price', 'int') == 1;
$variant = $price ? 'price' : 'plain';

// Needs the PDF permission, and the price permission for the priced variant
if (!$user->hasRight('cataflip', 'pdf', 'generate') || ($price && !$user->hasRight('cataflip', 'prices', 'read'))) {
	http_response_code(403);
	die(json_encode(array('status' => 'error', 'message' => 'Forbidden')));
}

dol_include_once('/cataflip/class/CataflipPdfBuilder.class.php');

$base = $conf->cataflip->multidir_output[$conf->entity];
$status_file = $base.'/temp/pdf_status_'.$variant.'.json';

if ($action == 'download') {
	$name = CataflipPdfBuilder::outputName($price);
	$file = $base.'/pdf/'.$name;
	if (!is_file($file)) {
		http_response_code(404);
		die('Archivo no encontrado');
	}
	header('Content-Type: application/pdf');
	// The file on disk keeps a fixed name; the downloaded one is named after the catalog title.
	// Note: getDolGlobalString()'s default argument is ignored in this Dolibarr, so default here.
	$title = trim(getDolGlobalString('CATAFLIP_CATALOG_TITLE'));
	if ($title === '') {
		$title = 'Catálogo';
	}
	$title = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', ' ', $title)).($price ? ' CON PRECIOS' : '');
	$ascii = trim(preg_replace('/[^A-Za-z0-9 ._-]+/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title)));
	header('Content-Disposition: attachment; filename="'.($ascii !== '' ? $ascii : 'catalogo').'.pdf"; filename*=UTF-8\'\''.rawurlencode($title.'.pdf'));
	header('Content-Length: '.filesize($file));
	readfile($file);
	exit;
}

header('Content-Type: application/json');

// Files already on disk (independent of the status file, which describes the last run only)
$files = array();
$f = $base.'/pdf/'.CataflipPdfBuilder::outputName($price);
if (is_file($f)) {
	$files['pdf'] = array('size' => filesize($f), 'mtime' => filemtime($f));
}

if ($action == 'status') {
	$data = array('status' => 'idle', 'progress' => 0, 'message' => '');
	if (file_exists($status_file)) {
		$data = json_decode(file_get_contents($status_file), true) ?: $data;
		// A run that stops updating for 20 minutes (one Chrome chunk is capped at 10) is dead
		if ($data['status'] === 'running' && !empty($data['timestamp']) && (time() - $data['timestamp']) > 1200) {
			$data['status'] = 'error';
			$data['message'] = 'El proceso dejó de responder. Revise documents/cataflip/temp/pdf_log.txt';
		}
	}
	$data['files'] = $files;
	echo json_encode($data);
} else {
	echo json_encode(array('status' => 'error', 'message' => 'Acción no válida'));
}
