<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/cataflipindex.php
 * \ingroup cataflip
 * \brief   Cataflip catalog view - Preview flipbook.
 */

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
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $langs, $user, $conf, $db;

// Libraries
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once dirname(__FILE__).'/class/CataflipPriceLink.class.php';

dol_include_once('/cataflip/class/Cataflipgenerator.class.php');
dol_include_once('/cataflip/class/CataflipCache.class.php');

// Translations
$langs->loadLangs(array("products", "cataflip@cataflip"));

// Parameters
$action = GETPOST('action', 'aZ09');

// Access control: one permission per feature
if (!$user->hasRight('cataflip', 'catalog', 'read')) {
	accessforbidden();
}
$canMaintain = $user->hasRight('cataflip', 'maintenance', 'run');
$canPdf = $user->hasRight('cataflip', 'pdf', 'generate');
$canPrices = $user->hasRight('cataflip', 'prices', 'read');
$canLinksRead = $user->hasRight('cataflip', 'pricelinks', 'read');
$canLinksWrite = $user->hasRight('cataflip', 'pricelinks', 'write');
$canLinksDelete = $user->hasRight('cataflip', 'pricelinks', 'delete');
if (in_array($action, array('purgecache', 'optimizeimages'), true) && !$canMaintain) {
	accessforbidden();
}
if ($action == 'buildpdf' && (!$canPdf || (GETPOST('price', 'int') == 1 && !$canPrices))) {
	accessforbidden();
}
if (in_array($action, array('createpricelink', 'renewpricelink'), true) && !$canLinksWrite) {
	accessforbidden();
}
if (in_array($action, array('revokepricelink', 'deletepricelink'), true) && !$canLinksDelete) {
	accessforbidden();
}

// Initialize generator (the preview shows prices only to users who may see them)
$generator = new CataflipGenerator($db, false, $canPrices);
$stats = $generator->getStats();
$cache = new CataflipCache($generator->upload_dir, $conf->entity);


/**
 * Locate a PHP CLI binary to launch a background script with exec(). The webserver's
 * SAPI (php-fpm/apache module) isn't itself invokable this way, so this hunts common
 * install paths before falling back to relying on PATH.
 *
 * @return string Path (or bare "php") to use as the CLI binary
 */
function cataflipFindPhpBinary()
{
	$possible_paths = array(
		'/usr/bin/php',
		'/usr/local/bin/php',
		'/opt/remi/php74/root/usr/bin/php',
		'/opt/remi/php80/root/usr/bin/php',
		'/opt/remi/php81/root/usr/bin/php',
		'/opt/remi/php82/root/usr/bin/php',
		'/opt/remi/php83/root/usr/bin/php',
		'/opt/remi/php84/root/usr/bin/php',
	);
	foreach ($possible_paths as $path) {
		if (file_exists($path) && is_executable($path)) {
			return $path;
		}
	}
	// exec(), not shell_exec(): some hosts disable one but not the other (confirmed
	// in production — shell_exec() disabled, exec() still works).
	if (function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
		exec('which php 2>/dev/null', $which_output);
		$which = trim((string) ($which_output[0] ?? ''));
		if (!empty($which)) {
			return $which;
		}
	}
	return 'php'; // Last fallback
}

/**
 * Summarize the last image optimization run from the persistent log (the status file is
 * deleted by the admin UI shortly after a run, the log is not). The run starts at the
 * last "=== Inicio" line; its outcome is the "=== Fin" line, the "no pending photos"
 * line, or an error line, whichever follows.
 *
 * @param string $log_file Path to optimize_log.txt
 * @return array|null array('time' => unix ts, 'text' => outcome, 'ok' => bool), or null if never run
 */
function cataflipLastOptimization($log_file)
{
	if (!is_file($log_file) || !is_readable($log_file)) {
		return null;
	}
	$size = filesize($log_file);
	$fh = fopen($log_file, 'r');
	if (!$fh) {
		return null;
	}
	$chunk = 4194304; // a run logs one line per thumb, so its start can be thousands of lines back
	if ($size > $chunk) {
		fseek($fh, $size - $chunk);
	}
	$lines = explode("\n", (string) stream_get_contents($fh));
	fclose($fh);

	$start = -1;
	foreach ($lines as $idx => $line) {
		if (strpos($line, '=== Inicio de optimización') !== false) {
			$start = $idx;
		}
	}
	if ($start < 0) {
		return null;
	}
	$run = array('time' => 0, 'text' => 'Sin finalizar (en curso o interrumpida)', 'ok' => false);
	if (preg_match('/^\[([^\]]+)\]/', $lines[$start], $m)) {
		$run['time'] = (int) strtotime($m[1]);
	}
	for ($i = $start + 1; $i < count($lines); $i++) {
		if (preg_match('/=== Fin: (.*) ===\s*$/', $lines[$i], $m)) {
			$run['text'] = $m[1];
			$run['ok'] = true;
			if (preg_match('/^\[([^\]]+)\]/', $lines[$i], $t)) {
				$run['time'] = (int) strtotime($t[1]); // finish time
			}
			break;
		}
		if (strpos($lines[$i], 'No hay fotos pendientes de optimizar') !== false) {
			$run['text'] = 'No había fotos pendientes de optimizar';
			$run['ok'] = true;
			break;
		}
		if (preg_match('/\] ERROR: (.*)$/', $lines[$i], $m)) {
			$run['text'] = 'Error: '.$m[1];
			$run['ok'] = false;
			break;
		}
	}
	return $run;
}

/*
 * Actions
 */

if ($action == 'purgecache') {
	$cache->purge();
	// The public catalog also caches a separate "with prices" rendering (?price=1);
	// purge that variant too so a stale priced cache doesn't linger.
	$cache_price = new CataflipCache($generator->upload_dir, $conf->entity, null, 'price');
	$cache_price->purge();
	setEventMessages($langs->trans("CataflipCachePurged"), null, 'mesgs');
}

// Temporary price links (view-only catalog with prices)
$pricelinks = new CataflipPriceLink($db, $conf->entity);
$pricelinks->ensureTable();
if (in_array($action, array('createpricelink', 'revokepricelink', 'renewpricelink', 'deletepricelink'), true)) {
	// CSRF is validated by main.inc.php (these are POST forms carrying newToken())
	$pl_id = GETPOSTINT('plid');
	$pl_expire = 0;
	if ($action == 'createpricelink' || $action == 'renewpricelink') {
		$pl_duration = GETPOST('pl_duration', 'alpha');
		if ($pl_duration === 'custom') {
			// Custom date: valid until the end of that day
			$pl_date = GETPOST('pl_date', 'alpha');
			$pl_expire = preg_match('/^\d{4}-\d{2}-\d{2}$/', $pl_date) ? (int) dol_stringtotime($pl_date.' 23:59:59') : 0;
		} elseif (in_array($pl_duration, array('h1', 'h3', 'h6', 'h12'), true)) {
			$pl_expire = dol_now() + ((int) substr($pl_duration, 1)) * 3600;
		} elseif (in_array($pl_duration, array('1', '7', '30'), true)) {
			$pl_expire = dol_now() + ((int) $pl_duration) * 86400;
		}
	}
	if ($action == 'createpricelink') {
		if ($pricelinks->create(GETPOST('pl_label', 'restricthtml'), $pl_expire, $user->id)) {
			setEventMessages($langs->trans("CataflipPriceLinkCreated"), null, 'mesgs');
		} else {
			setEventMessages($langs->trans("CataflipPriceLinkInvalid"), null, 'errors');
		}
	} elseif ($action == 'renewpricelink') {
		if ($pricelinks->renew($pl_id, $pl_expire)) {
			setEventMessages($langs->trans("CataflipPriceLinkRenewed"), null, 'mesgs');
		} else {
			setEventMessages($langs->trans("CataflipPriceLinkInvalid"), null, 'errors');
		}
	} elseif ($action == 'revokepricelink') {
		$pricelinks->revoke($pl_id);
		setEventMessages($langs->trans("CataflipPriceLinkRevoked"), null, 'mesgs');
	} elseif ($action == 'deletepricelink') {
		$pricelinks->delete($pl_id);
		setEventMessages($langs->trans("CataflipPriceLinkDeleted"), null, 'mesgs');
	}
}

if ($action == 'buildpdf') {
	$pdf_price = GETPOST('price', 'int') == 1 ? 1 : 0;
	$status_file = $conf->cataflip->multidir_output[$conf->entity].'/temp/pdf_status_'.($pdf_price ? 'price' : 'plain').'.json';
	$current = is_file($status_file) ? json_decode(file_get_contents($status_file), true) : array();
	if (!empty($current['status']) && $current['status'] === 'running' && !empty($current['timestamp']) && (time() - $current['timestamp']) < 1200) {
		setEventMessages('Ya hay una generación de PDF en curso', null, 'warnings');
	} else {
		@unlink($status_file);
		$php_bin = cataflipFindPhpBinary();
		$script = dirname(__FILE__).'/scripts/build_pdf.php';
		// The CLI cannot detect the public URL, so pass the one this request was reached through
		$print_url = dol_buildpath('/cataflip/public/print_catalog_1.php', 2);

		// Same detach trick as the image optimizer: survive PHP-FPM tearing down this request
		$setsid_bin = '';
		foreach (array('/usr/bin/setsid', '/bin/setsid') as $path) {
			if (file_exists($path) && is_executable($path)) {
				$setsid_bin = $path;
				break;
			}
		}
		$cmd = ($setsid_bin ? $setsid_bin.' ' : '').$php_bin.' '.escapeshellarg($script).' '.((int) $conf->entity).' '.$pdf_price.' '.escapeshellarg(base64_encode($print_url)).' > /dev/null 2>&1 < /dev/null &';
		exec($cmd);
		usleep(500000);
		setEventMessages('Generando el PDF en el servidor. Puede tardar varios minutos; puede seguir trabajando.', null, 'mesgs');
	}
}

if ($action == 'optimizeimages') {
	$php_bin = cataflipFindPhpBinary();
	$script = dirname(__FILE__).'/scripts/optimize_images.php';
	$entity = $conf->entity;

	$status_file = $conf->cataflip->multidir_output[$conf->entity].'/temp/optimize_status.json';
	if (file_exists($status_file)) {
		unlink($status_file);
	}

	// A full catalog can be thousands of photos, so this can run for several minutes —
	// long enough that PHP-FPM (this server runs php-fpm) may tear down the whole
	// process group once THIS request finishes, killing the background job partway
	// through. setsid detaches it into its own session so it survives that.
	$setsid_bin = '';
	foreach (array('/usr/bin/setsid', '/bin/setsid') as $path) {
		if (file_exists($path) && is_executable($path)) {
			$setsid_bin = $path;
			break;
		}
	}

	$cmd = ($setsid_bin ? $setsid_bin.' ' : '').$php_bin.' '.escapeshellarg($script).' '.((int) $entity).' > /dev/null 2>&1 < /dev/null &';
	exec($cmd);

	usleep(500000);

	setEventMessages($langs->trans("CataflipOptimizingImages"), null, 'mesgs');
}


/*
 * View
 */

$form = new Form($db);

$page_name = "CataflipView";
$help_url = '';

// Include StPageFlip JS
$morejs = array('/custom/cataflip/js/stpageflip/page-flip.browser.js');

llxHeader('', $langs->trans($page_name), $help_url, '', 0, 0, $morejs, '', '', 'mod-cataflip page-view');

print load_fiche_titre($langs->trans($page_name), '', 'object_cataflip@cataflip');


// ============================================================
// SECTION 1: STATS & ACTIONS
// ============================================================
print '<div class="fichecenter">';

// Stats boxes
print '<div class="fichethirdleft">';

	print '<div class="underbanner clearboth"></div>';
	
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("CataflipCatalogStats").'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipActiveCategories").'</td><td class="right"><strong>'.$stats['categories'].'</strong></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipTotalProducts").'</td><td class="right"><strong>'.$stats['products'].'</strong></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipStaticPages").'</td><td class="right"><strong>'.$stats['static_pages'].'</strong></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipTotalPages").'</td><td class="right"><strong>'.$stats['total_pages'].'</strong></td></tr>';
print '</table>';
print '</div>';

// Actions box
print '<div class="fichehalfright">';
print '<div class="ficheaddleft">';
print '<div class="underbanner clearboth"></div>';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("Actions").'</td></tr>';

// Public URL
$public_url = getDolGlobalString('CATAFLIP_PUBLIC_URL', '');
$public_enabled = getDolGlobalString('CATAFLIP_PUBLIC_ENABLED', '0');
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipPublicURL").'</td>';
print '<td>';
if (!empty($public_url)) {
	print '<a href="'.$public_url.'" target="_blank">'.$public_url.'</a>';
	if ($public_enabled) {
		print ' <span class="badge badge-status4">'.$langs->trans("CataflipPublicActive").'</span>';
	} else {
		print ' <span class="badge badge-status8">'.$langs->trans("CataflipPublicMaintenance").'</span>';
	}
	print ' <a href="'.dol_escape_htmltag($public_url).'" target="_blank" class="classfortooltip" title="'.dol_escape_htmltag($langs->trans("CataflipOpenCatalog")).'" style="margin-left:6px;"><span class="fa fa-search"></span></a>';
} else {
	print '<span class="opacitymedium">'.$langs->trans("CataflipNoPublicURL").'</span>';
}
print '</td>';
print '</tr>';

// Public catalog cache status
$cache_data = $cache->read();
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipCacheStatus").'</td>';
print '<td>';
if ($cache_data !== null) {
	$age_badge = $cache->isFresh($cache_data) ? 'badge-status4' : 'badge-status8';
	print '<span class="badge '.$age_badge.'">'.dol_print_date($cache_data['generated_at'], 'dayhour').'</span>';
} else {
	print '<span class="opacitymedium">'.$langs->trans("CataflipCacheNeverGenerated").'</span>';
}
print '</td>';
print '</tr>';

print '</table>';

print '</div>'; // fichetwothirdright
print '</div>'; // fichecenter

print '<div class="clearboth"></div>';

// Browser-print PDF buttons (Chrome print dialog): hidden for now, flip to true to show them again
$show_browser_pdf_buttons = false;
if ($show_browser_pdf_buttons) {
	$print_url = DOL_URL_ROOT.'/custom/cataflip/public/print_catalog_1.php';
	print '<div class="tabsAction">';
	print '<a class="butAction" id="btn-generate-pdf" href="'.$print_url.'" target="_blank">'.$langs->trans("CataflipGeneratePDF").'</a>';
	print '<a class="butAction" id="btn-generate-pdf-price" href="'.$print_url.'?price=1" target="_blank">'.$langs->trans("CataflipGeneratePDFWithPrices").'</a>';
	print '</div>';
}

// ============================================================
// SECTION 1a: MAINTENANCE
// ============================================================
if ($canMaintain) {
print '<br>';
print load_fiche_titre('Mantenimiento', '', '');
print '<div class="opacitymedium" style="margin-bottom:8px;">Tareas para mantener al día el catálogo público y las fotos de los productos.</div>';

// Product photo optimization: needs an ImageMagick CLI on the server — either the
// unified "magick" (IM7) or "convert" (IM6, what Ubuntu's official "imagemagick" apt
// package still ships — it has no "magick" binary at all).
$magick_available = false;
foreach (array('/usr/bin/magick', '/usr/local/bin/magick', '/usr/bin/convert', '/usr/local/bin/convert') as $magick_path) {
	if (file_exists($magick_path) && is_executable($magick_path)) {
		$magick_available = true;
		break;
	}
}
if (!$magick_available && function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true)) {
	// exec(), not shell_exec(): some hosts disable one but not the other (confirmed
	// in production — shell_exec() disabled, exec() still works).
	foreach (array('magick', 'convert') as $magick_bin) {
		$which_magick_output = array();
		exec('which '.$magick_bin.' 2>/dev/null', $which_magick_output);
		if (trim((string) ($which_magick_output[0] ?? '')) !== '') {
			$magick_available = true;
			break;
		}
	}
}
// Last runs: cache build time per variant, and the last image optimization from its log
$cache_plain_data = $cache->read();
$cache_price_data = (new CataflipCache($generator->upload_dir, $conf->entity, null, 'price'))->read();
$last_opt = cataflipLastOptimization($generator->upload_dir.'/temp/optimize_log.txt');

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>Tarea</td><td>Acción</td><td>Última ejecución</td><td>Descripción</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("CataflipRegenerateCache").'</td>';
print '<td><a class="butAction" href="'.$_SERVER["PHP_SELF"].'?action=purgecache&token='.newToken().'">'.$langs->trans("CataflipRegenerateCache").'</a></td>';
print '<td>';
foreach (array('Sin precios' => $cache_plain_data, 'Con precios' => $cache_price_data) as $cache_label => $cache_row) {
	$c = ($cache_row !== null) ? ($cache->isFresh($cache_row) ? 'badge-status4' : 'badge-status8') : '';
	print $cache_label.': '.($cache_row !== null
		? '<span class="badge '.$c.'">'.dol_print_date($cache_row['generated_at'], 'dayhour').'</span>'
		: '<span class="opacitymedium">aún no generada</span>').'<br>';
}
print '</td>';
print '<td class="opacitymedium">Borra la caché del catálogo público (con y sin precios); se reconstruye en la próxima visita.</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("CataflipOptimizeImages").'</td>';
print '<td>';
if ($magick_available) {
	print '<a class="butAction" id="btn-optimize-images" href="'.$_SERVER["PHP_SELF"].'?action=optimizeimages&token='.newToken().'">'.$langs->trans("CataflipOptimizeImages").'</a>';
} else {
	print '<a class="butActionRefused classfortooltip" href="#" title="ImageMagick (magick o convert) no disponible en el servidor">'.$langs->trans("CataflipOptimizeImages").'</a>';
}
print '</td>';
print '<td>';
if ($last_opt === null) {
	print '<span class="opacitymedium">Nunca ejecutada</span>';
} else {
	print '<span class="badge '.($last_opt['ok'] ? 'badge-status4' : 'badge-status8').'">'.dol_print_date($last_opt['time'], 'dayhour').'</span><br>'.dol_escape_htmltag($last_opt['text']);
}
print '</td>';
print '<td class="opacitymedium">Crea las versiones WebP y miniaturas de las fotos de productos (solo procesa lo nuevo o modificado).</td></tr>';
print '</table>';

// Image optimization progress bar (hidden by default)
print '<div id="optimize-progress-container" style="display:none; margin:15px 0; padding:20px; background:#f8f8f8; border-radius:8px; border:1px solid #ddd;">';
print '<div style="display:flex; align-items:center; gap:12px; margin-bottom:10px;">';
print '<div id="optimize-spinner" style="width:20px; height:20px; border:3px solid #ddd; border-top-color:#0066b3; border-radius:50%; animation:cataflip-spin 0.8s linear infinite;"></div>';
print '<strong id="optimize-status-text">'.$langs->trans("CataflipOptimizingImages").'</strong>';
print '</div>';
print '<div style="background:#e0e0e0; border-radius:4px; height:24px; overflow:hidden;">';
print '<div id="optimize-progress-bar" style="background:linear-gradient(90deg, #0066b3, #00a651); height:100%; width:0%; border-radius:4px; transition:width 0.5s ease; display:flex; align-items:center; justify-content:center;">';
print '<span id="optimize-progress-text" style="color:#fff; font-size:11px; font-weight:bold;">0%</span>';
print '</div>';
print '</div>';
print '<div id="optimize-message" style="margin-top:8px; font-size:12px; color:#666;"></div>';
print '</div>';

}

// ============================================================
// SECTION 1c: SERVER-SIDE PDF
// ============================================================
if ($canPdf) {
print '<br>';
print load_fiche_titre('Generar PDF', '', '');
print '<div class="opacitymedium" style="margin-bottom:8px;">Genera el catálogo en PDF desde el servidor y descárgalo cuando termine. Hay una versión sin precios y otra con precios.</div>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>Catálogo</td><td>Generar</td><td>Descarga</td><td>Progreso</td></tr>';
// Download link and progress are filled by the polling script below
foreach (array(0 => array('Catálogo PDF (sin precios)', 'Generar PDF'), 1 => array('Catálogo PDF (con precios)', 'Generar PDF con precios')) as $pdf_variant => $pdf_def) {
	if ($pdf_variant == 1 && !$canPrices) {
		continue;
	}
	print '<tr class="oddeven" id="pdf-panel-'.$pdf_variant.'">';
	print '<td><strong>'.$pdf_def[0].'</strong></td>';
	print '<td><a class="butAction" id="btn-build-pdf-'.$pdf_variant.'" href="'.$_SERVER["PHP_SELF"].'?action=buildpdf&price='.$pdf_variant.'&token='.newToken().'">'.$pdf_def[1].'</a></td>';
	print '<td><div id="pdf-links-'.$pdf_variant.'" style="display:flex; flex-wrap:wrap; align-items:center; gap:10px;"></div></td>';
	print '<td style="min-width:220px;">';
	print '<div id="pdf-bar-wrap-'.$pdf_variant.'" style="display:none; background:#e0e0e0; border-radius:4px; height:20px; overflow:hidden;"><div id="pdf-bar-'.$pdf_variant.'" style="background:linear-gradient(90deg, #0066b3, #00a651); height:100%; width:0%; transition:width 0.5s ease;"></div></div>';
	print '<div id="pdf-msg-'.$pdf_variant.'" style="margin-top:4px; font-size:12px; color:#666;"></div>';
	print '</td></tr>';
}
print '</table>';

}

print '<style>@keyframes cataflip-spin { to { transform: rotate(360deg); } }</style>';


// ============================================================
// SECTION 1b: TEMPORARY PRICE LINKS
// ============================================================
require_once DOL_DOCUMENT_ROOT.'/includes/tecnickcom/tcpdf/tcpdf_barcodes_2d.php';
$pl_base = !empty($public_url) ? $public_url : dol_buildpath('/cataflip/public/index.php', 2);
$pl_base .= (strpos($pl_base, '?') === false ? '?' : '&').'pl=';

if ($canLinksRead || $canLinksWrite || $canLinksDelete) {
print '<br>';
print load_fiche_titre($langs->trans("CataflipPriceLinks"), '', '');
print '<div class="opacitymedium" style="margin-bottom:8px;">'.$langs->trans("CataflipPriceLinksHelp").'</div>';

// Create form
if ($canLinksWrite) {
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="createpricelink">';
print '<table class="noborder centpercent"><tr class="liste_titre"><td colspan="2">'.$langs->trans("CataflipPriceLinkNew").'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipPriceLinkLabel").'</td><td><input type="text" name="pl_label" class="minwidth300" maxlength="255" required placeholder="'.dol_escape_htmltag($langs->trans("CataflipPriceLinkLabelPlaceholder")).'"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipPriceLinkDuration").'</td><td>';
// Duration options shared by the create and renew forms
$pl_duration_options = '<option value="h1">1 hora</option><option value="h3">3 horas</option><option value="h6">6 horas</option><option value="h12">12 horas</option>'
	.'<option value="1">'.$langs->trans("CataflipPriceLink24h").'</option>'
	.'<option value="7" selected>'.$langs->trans("CataflipPriceLink7d").'</option>'
	.'<option value="30">'.$langs->trans("CataflipPriceLink30d").'</option>'
	.'<option value="custom">'.$langs->trans("CataflipPriceLinkCustom").'</option>';
print '<select name="pl_duration" class="flat">'.$pl_duration_options.'</select> <input type="date" name="pl_date" class="flat" min="'.dol_print_date(dol_now() + 86400, '%Y-%m-%d').'">';
print ' <input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans("CataflipPriceLinkCreate")).'">';
print '</td></tr></table></form><br>';
}

print '<script>
function cataflipCopyLink(btn) {
	var input = btn.previousElementSibling, done = function () { btn.textContent = \'OK\'; };
	// navigator.clipboard needs HTTPS; fall back to execCommand on plain HTTP
	if (navigator.clipboard && window.isSecureContext) {
		navigator.clipboard.writeText(input.value).then(done, function () { input.select(); document.execCommand(\'copy\'); done(); });
		return;
	}
	input.select(); input.setSelectionRange(0, 99999);
	try { document.execCommand(\'copy\'); done(); } catch (e) {}
}
</script>';
// List
if ($canLinksRead) {
$pl_rows = $pricelinks->fetchAll();
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("CataflipPriceLinkLabel").'</td><td>'.$langs->trans("CataflipPriceLinkState").'</td><td>'.$langs->trans("CataflipPriceLinkExpires").'</td><td class="right">'.$langs->trans("CataflipPriceLinkHits").'</td><td>'.$langs->trans("CataflipPriceLinkLastAccess").'</td><td>'.$langs->trans("Link").'</td><td class="right">Acciones</td></tr>';
if (empty($pl_rows)) {
	print '<tr class="oddeven"><td colspan="7" class="opacitymedium">'.$langs->trans("CataflipPriceLinkNone").'</td></tr>';
}
foreach ($pl_rows as $pl) {
	$pl_url = $pl_base.$pl->token;
	if (!$pl->status) {
		$pl_state = '<span class="badge badge-status8">'.$langs->trans("CataflipPriceLinkStateRevoked").'</span>';
	} elseif ($pl->date_expire <= dol_now()) {
		$pl_state = '<span class="badge badge-status1">'.$langs->trans("CataflipPriceLinkStateExpired").'</span>';
	} else {
		$pl_state = '<span class="badge badge-status4">'.$langs->trans("CataflipPriceLinkStateActive").'</span>';
	}
	$pl_live = $pl->status && $pl->date_expire > dol_now();
	print '<tr class="oddeven">';
	print '<td>'.dol_escape_htmltag($pl->label).'</td>';
	print '<td>'.$pl_state.'</td>';
	print '<td>'.dol_print_date($pl->date_expire, 'dayhour').'</td>';
	print '<td class="right">'.((int) $pl->hits).'</td>';
	print '<td>'.($pl->last_access ? dol_print_date($pl->last_access, 'dayhour') : '<span class="opacitymedium">-</span>').'</td>';
	print '<td>';
	if ($pl_live) {
		print '<input type="text" readonly class="minwidth300" value="'.dol_escape_htmltag($pl_url).'" onclick="this.select();">';
		print ' <button type="button" class="button smallpaddingimp" onclick="cataflipCopyLink(this);">'.$langs->trans("Copy").'</button>';
		$qr = new TCPDF2DBarcode($pl_url, 'QRCODE,M');
		print '<details><summary class="opacitymedium">QR</summary><div style="width:160px;height:160px;margin-top:6px;">'.$qr->getBarcodeSVGcode(4, 4, 'black').'</div></details>';
	} else {
		print '<span class="opacitymedium">-</span>';
	}
	print '</td>';
	print '<td class="right nowraponall">';
	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" style="display:inline;">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="plid" value="'.((int) $pl->rowid).'">';
	if ($canLinksWrite) {
		print '<select name="pl_duration" class="flat">'.$pl_duration_options.'</select> ';
		print '<input type="date" name="pl_date" class="flat" min="'.dol_print_date(dol_now() + 86400, '%Y-%m-%d').'"> ';
		print '<button type="submit" name="action" value="renewpricelink" class="button smallpaddingimp">'.$langs->trans("CataflipPriceLinkRenew").'</button>';
	}
	if ($canLinksDelete && $pl->status) {
		print ' <button type="submit" name="action" value="revokepricelink" class="button smallpaddingimp" onclick="return confirm(\''.dol_escape_js($langs->trans("CataflipPriceLinkRevokeConfirm")).'\');">'.$langs->trans("CataflipPriceLinkRevoke").'</button>';
	}
	if ($canLinksDelete) {
		print ' <button type="submit" name="action" value="deletepricelink" class="button smallpaddingimp" onclick="return confirm(\''.dol_escape_js($langs->trans("CataflipPriceLinkDeleteConfirm")).'\');">'.$langs->trans("Delete").'</button>';
	}
	print '</form></td>';
	print '</tr>';
}
print '</table>';
}

print '<br>';
}


// ============================================================
// SECTION 2: CATALOG PREVIEW
// ============================================================
/* if ($stats['total_pages1'] > 0) {

	print load_fiche_titre($langs->trans("CataflipPreview"), '', '');

	// Generate catalog pages
	$generator->generate();
	$total_pages = count($generator->pages);

	print '<div id="cataflip-preview-container" style="background:#e0e0e0; border-radius:8px; padding:30px 20px; text-align:center;">';

	// Flipbook container
	print '<div id="cataflip-flipbook" style="margin:0 auto;"></div>';

	// Navigation
	print '<div style="margin-top:20px; display:flex; align-items:center; justify-content:center; gap:15px;">';
	print '<button type="button" id="cataflip-prev" style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.2); color:#fff; width:40px; height:40px; border-radius:50%; cursor:pointer; font-size:16px;">◀</button>';
	print '<span id="cataflip-page-info" style="color:rgba(255,255,255,0.6); font-size:12px; min-width:80px;">1 / '.$total_pages.'</span>';
	print '<button type="button" id="cataflip-next" style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.2); color:#fff; width:40px; height:40px; border-radius:50%; cursor:pointer; font-size:16px;">▶</button>';
	print '</div>';

	print '</div>';

	// Page content (hidden, used by StPageFlip)
	print '<div id="cataflip-pages-data" style="display:none;">';
	$page_num = 1;
	foreach ($generator->pages as $page) {
		print '<div class="cataflip-page-content" data-page="'.$page_num.'" style="width:100%; height:100%; overflow:hidden;">';
		print $generator->renderPage($page, $page_num);
		print '</div>';
		$page_num++;
	}
	print '</div>';

	// StPageFlip initialization
	?>
	<script>
	document.addEventListener('DOMContentLoaded', function() {
		var container = document.getElementById('cataflip-flipbook');
		var pagesData = document.querySelectorAll('#cataflip-pages-data .cataflip-page-content');
		var totalPages = <?php echo $total_pages; ?>;

		if (typeof St === 'undefined' || typeof St.PageFlip === 'undefined') {
			container.innerHTML = '<div style="color:rgba(255,255,255,0.5); padding:40px;">StPageFlip no disponible. Mostrando vista simple.</div>';

			var currentPage = 0;
			var pageContainer = document.createElement('div');
			pageContainer.style.cssText = 'width:460px; height:640px; margin:0 auto; background:#fff; border-radius:4px; overflow:hidden; box-shadow:0 10px 40px rgba(0,0,0,0.3);';
			container.innerHTML = '';
			container.appendChild(pageContainer);

			function showPage(num) {
				if (num >= 0 && num < pagesData.length) {
					currentPage = num;
					pageContainer.innerHTML = pagesData[num].innerHTML;
					pageContainer.querySelectorAll('img[data-src]').forEach(function(img) {
						img.src = img.getAttribute('data-src');
					});
					document.getElementById('cataflip-page-info').textContent = (num + 1) + ' / ' + totalPages;
				}
			}

			showPage(0);

			document.getElementById('cataflip-prev').addEventListener('click', function() {
				showPage(currentPage - 1);
			});
			document.getElementById('cataflip-next').addEventListener('click', function() {
				showPage(currentPage + 1);
			});

			return;
		}

		var currentPage = 0;

		// StPageFlip initialization
		var pageFlip = new St.PageFlip(container, {
			width: 460,
			height: 640,
			size: 'stretch',
			maxShadowOpacity: 0.5,
			showCover: true,
			mobileScrollSupport: false,
			flippingTime: 800,
			useMouseEvents: true,
		});

		// Build pages array
		var pages = [];
		pagesData.forEach(function(el) {
			var div = document.createElement('div');
			div.className = 'cataflip-flip-page';
			div.style.cssText = 'width:100%; height:100%; overflow:hidden; background:#fff;';
			div.innerHTML = el.innerHTML;
			pages.push(div);
		});

		// Same lazy-loading approach as the public catalog (public/index.php): page
		// templates emit data-src instead of src precisely so this admin preview
		// doesn't eagerly download every product photo in the catalog either.
		function loadPageImages(idx) {
			if (idx < 0 || idx >= pages.length) {
				return;
			}
			var pageEl = pages[idx];
			if (pageEl.dataset.imgLoaded) {
				return;
			}
			pageEl.dataset.imgLoaded = '1';
			pageEl.querySelectorAll('img[data-src]').forEach(function(img) {
				img.src = img.getAttribute('data-src');
			});
		}
		function preloadAround(idx) {
			for (var d = -4; d <= 6; d++) {
				loadPageImages(idx + d);
			}
		}
		preloadAround(0);

		pageFlip.loadFromHTML(pages);

		// Navigation
		document.getElementById('cataflip-prev').addEventListener('click', function() {
			preloadAround(currentPage - 1);
			pageFlip.flipPrev();
		});
		document.getElementById('cataflip-next').addEventListener('click', function() {
			preloadAround(currentPage + 1);
			pageFlip.flipNext();
		});

		pageFlip.on('flip', function(e) {
			currentPage = e.data;
			preloadAround(currentPage);
			document.getElementById('cataflip-page-info').textContent = (e.data + 1) + ' / ' + totalPages;
		});
	});
	</script>
	<?php

} else {
	// No pages to show
	print '<div class="info">';
	print $langs->trans("CataflipNoPages").'<br><br>';
	print $langs->trans("CataflipConfigureFirst");
	print '</div>';
} */

// ============================================================
// IMAGE OPTIMIZATION PROGRESS POLLING SCRIPT
// ============================================================
if ($canMaintain) {
?>
<script>
(function() {
	var statusUrl = '<?php echo DOL_URL_ROOT; ?>/custom/cataflip/scripts/optimize_status.php';
	var checkInterval = null;

	<?php if ($action == 'optimizeimages') { ?>
		startPolling();
	<?php } else { ?>
		checkOnce();
	<?php } ?>

	function checkOnce() {
		fetch(statusUrl + '?action=status&token=<?php echo newToken(); ?>')
			.then(function(r) { return r.json(); })
			.then(function(data) {
				if (data.status === 'running') {
					startPolling();
				}
			})
			.catch(function() {});
	}

	function startPolling() {
		var container = document.getElementById('optimize-progress-container');
		var btn = document.getElementById('btn-optimize-images');

		if (container) container.style.display = 'block';
		if (btn) btn.style.display = 'none';

		checkInterval = setInterval(function() {
			fetch(statusUrl + '?action=status&token=<?php echo newToken(); ?>')
				.then(function(r) { return r.json(); })
				.then(function(data) {
					updateProgress(data);
				})
				.catch(function(err) {
					console.error('Error checking status:', err);
				});
		}, 2000);
	}

	function updateProgress(data) {
		var progressBar = document.getElementById('optimize-progress-bar');
		var progressText = document.getElementById('optimize-progress-text');
		var statusText = document.getElementById('optimize-status-text');
		var message = document.getElementById('optimize-message');
		var spinner = document.getElementById('optimize-spinner');
		var btn = document.getElementById('btn-optimize-images');

		if (progressBar) progressBar.style.width = data.progress + '%';
		if (progressText) progressText.textContent = data.progress + '%';
		if (message) message.textContent = data.message || '';

		if (data.status === 'completed') {
			clearInterval(checkInterval);
			if (statusText) statusText.textContent = data.message || 'Listo';
			if (spinner) spinner.style.display = 'none';
			if (progressBar) progressBar.style.background = 'linear-gradient(90deg, #00a651, #4CAF50)';

			setTimeout(function() {
				fetch(statusUrl + '?action=reset&token=<?php echo newToken(); ?>');
				var cont = document.getElementById('optimize-progress-container');
				if (cont) cont.style.display = 'none';
				if (btn) btn.style.display = '';
			}, 6000);
		}

		if (data.status === 'error') {
			clearInterval(checkInterval);
			if (statusText) { statusText.textContent = 'Error'; statusText.style.color = '#c0392b'; }
			if (spinner) spinner.style.display = 'none';
			if (progressBar) progressBar.style.background = '#e74c3c';
			setTimeout(function() {
				if (btn) btn.style.display = '';
				var cont = document.getElementById('optimize-progress-container');
				if (cont) cont.style.display = 'none';
			}, 5000);
		}
	}
})();
</script>
<?php
}
if ($canPdf) {
?>
<script>
(function() {
	var pdfUrl = '<?php echo DOL_URL_ROOT; ?>/custom/cataflip/scripts/pdf_status.php';
	var timers = {};
	function mb(b) { return (b / 1048576).toFixed(1) + ' MB'; }
	function render(v, d) {
		var panel = document.getElementById('pdf-panel-' + v);
		var wrap = document.getElementById('pdf-bar-wrap-' + v);
		var bar = document.getElementById('pdf-bar-' + v);
		var msg = document.getElementById('pdf-msg-' + v);
		var links = document.getElementById('pdf-links-' + v);
		var hasFiles = d.files && d.files.pdf;
		var running = d.status === 'running';
		wrap.style.display = running ? 'block' : 'none';
		bar.style.width = (d.progress || 0) + '%';
		msg.textContent = d.message || '';
		msg.style.color = d.status === 'error' ? '#c0392b' : '#666';
		var html = '';
		if (!(d.files && d.files.pdf)) {
			html += '<span class="butActionRefused classfortooltip" title="Aún no se ha generado">Descargar PDF' + (v === 1 ? ' con precios' : '') + '</span> <small style="color:#888">aún no generado</small>';
		}
		if (d.files && d.files.pdf) {
			var when = new Date(d.files.pdf.mtime * 1000).toLocaleString();
			html += '<a class="butAction" href="' + pdfUrl + '?action=download&price=' + v + '">Descargar PDF' + (v === 1 ? ' con precios' : '') + ' (' + mb(d.files.pdf.size) + ')</a> <small style="color:#888">' + when + '</small>';
		}
		links.innerHTML = html;
		[0, 1].forEach(function(x) {
			var b = document.getElementById('btn-build-pdf-' + x);
			if (b && x === v) { b.style.opacity = running ? '0.5' : ''; b.style.pointerEvents = running ? 'none' : ''; }
		});
		if (running && !timers[v]) {
			timers[v] = setInterval(function() { poll(v); }, 3000);
		} else if (!running && timers[v]) {
			clearInterval(timers[v]); timers[v] = null;
		}
	}
	function poll(v) {
		fetch(pdfUrl + '?action=status&price=' + v)
			.then(function(r) { return r.json(); })
			.then(function(d) { render(v, d); })
			.catch(function() {});
	}
	poll(0);
	<?php if ($canPrices) { ?>poll(1);<?php } ?>
})();
</script>
<?php
}

// Page end
llxFooter();
$db->close();
