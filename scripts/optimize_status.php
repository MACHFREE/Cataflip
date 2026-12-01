<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * Product photo optimization status endpoint (AJAX)
 * Returns JSON with current status of the background image optimization job.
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
if (!$user->hasRight('cataflip', 'maintenance', 'run')) {
	http_response_code(403);
	die(json_encode(array('status' => 'error', 'message' => 'Forbidden')));
}

$action = GETPOST('action', 'alpha');

$status_file = $conf->cataflip->multidir_output[$conf->entity].'/temp/optimize_status.json';

header('Content-Type: application/json');

if ($action == 'status') {
	if (file_exists($status_file)) {
		$data = json_decode(file_get_contents($status_file), true);

		// Same staleness guard as pdf_status.php: a run that stops updating for more
		// than 5 minutes is treated as dead rather than left polling forever.
		if (!empty($data['timestamp']) && (time() - $data['timestamp']) > 300) {
			$data['status'] = 'error';
			$data['message'] = 'El proceso ha tardado demasiado. Intente de nuevo.';
		}

		echo json_encode($data);
	} else {
		echo json_encode(array('status' => 'idle', 'progress' => 0, 'message' => ''));
	}
} elseif ($action == 'reset') {
	if (file_exists($status_file)) {
		unlink($status_file);
	}
	echo json_encode(array('status' => 'idle', 'progress' => 0, 'message' => ''));
} else {
	echo json_encode(array('status' => 'error', 'message' => 'Acción no válida'));
}
