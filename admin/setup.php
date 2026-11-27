<?php
/* Copyright (C) 2004-2017 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    cataflip/admin/setup.php
 * \ingroup cataflip
 * \brief   Cataflip setup page - Technical configuration.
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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $langs, $user, $conf, $db;

// Libraries
require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
require_once DOL_DOCUMENT_ROOT."/core/class/html.form.class.php";
require_once '../lib/cataflip.lib.php';

// Translations
$langs->loadLangs(array("admin", "cataflip@cataflip"));

// Initialize hooks
$hookmanager->initHooks(array('cataflipsetup', 'globalsetup'));

// Access control - Only admin
if (!$user->admin) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

$error = 0;


/*
 * Actions
 */

if ($action == 'update' && !empty($user->admin)) {
	// Save API User
	$api_user = GETPOST('CATAFLIP_API_USER', 'int');
	dolibarr_set_const($db, 'CATAFLIP_API_USER', $api_user, 'chaine', 0, '', $conf->entity);


	// Save public URL
	$public_url = GETPOST('CATAFLIP_PUBLIC_URL', 'alpha');
	// Remove trailing slash
	$public_url = rtrim($public_url, '/');
	dolibarr_set_const($db, 'CATAFLIP_PUBLIC_URL', $public_url, 'chaine', 0, '', $conf->entity);

	// Save public access enabled/disabled
	$public_enabled = GETPOST('CATAFLIP_PUBLIC_ENABLED', 'int');
	dolibarr_set_const($db, 'CATAFLIP_PUBLIC_ENABLED', $public_enabled, 'chaine', 0, '', $conf->entity);

	if (!$error) {
		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("Error"), null, 'errors');
	}
}


/*
 * View
 */

$form = new Form($db);

$page_name = "CataflipSetup";
$help_url = '';

llxHeader('', $langs->trans($page_name), $help_url, '', 0, 0, '', '', '', 'mod-cataflip page-admin');

// Subheader
$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

// Configuration header tabs
$head = cataflipAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($page_name), -1, "cataflip@cataflip");


// ============================================================
// SECTION 1: API & PUBLIC ACCESS
// ============================================================
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print load_fiche_titre($langs->trans("CataflipAPIAccess"), '', '');

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td class="titlefield">'.$langs->trans("Parameter").'</td>';
print '<td>'.$langs->trans("Value").'</td>';
print '<td class="center" width="100">'.$langs->trans("Action").'</td>';
print '</tr>';

// API User + Token
$current_api_user = getDolGlobalString('CATAFLIP_API_USER', '');
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipAPIUser").'</td>';
print '<td>';
print $form->select_dolusers($current_api_user, 'CATAFLIP_API_USER', 1, null, 0, '', '', $conf->entity, 0, 0, '', 0, '', 'flat minwidth300');
// Show token of selected user
if (!empty($current_api_user)) {
	$tmpuser = new User($db);
	$tmpuser->fetch($current_api_user);
	$api_token = $tmpuser->api_key;
	print '<br><br><strong>'.$langs->trans("CataflipAPIToken").':</strong> ';
	if (!empty($api_token)) {
		print '<code>'.$api_token.'</code>';
	} else {
		print '<span class="warning">'.$langs->trans("CataflipUserNoToken").'</span>';
	}
}
print '</td>';
print '<td class="center"></td>';
print '</tr>';

// Public URL
$default_url = (empty($_SERVER['HTTPS']) ? 'http://' : 'https://').$_SERVER['HTTP_HOST'].'/custom/cataflip/public/catalog.php';
$current_url = getDolGlobalString('CATAFLIP_PUBLIC_URL', $default_url);
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipPublicURL").'</td>';
print '<td>';
print '<input type="text" class="flat minwidth500" name="CATAFLIP_PUBLIC_URL" value="'.$current_url.'">';
print '</td>';
print '<td class="center">';
if (!empty($current_url) && getDolGlobalString('CATAFLIP_PUBLIC_ENABLED')) {
	print '<a href="'.$current_url.'" target="_blank" class="butAction butActionSmall">'.$langs->trans("CataflipOpenCatalog").'</a>';
}
print '</td>';
print '</tr>';

// Enable/Disable public access
$public_enabled = getDolGlobalString('CATAFLIP_PUBLIC_ENABLED', '0');
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipPublicEnabled").'</td>';
print '<td>';
print '<select name="CATAFLIP_PUBLIC_ENABLED" class="flat">';
print '<option value="1"'.($public_enabled ? ' selected' : '').'>'.$langs->trans("Yes").' - '.$langs->trans("CataflipPublicActive").'</option>';
print '<option value="0"'.(!$public_enabled ? ' selected' : '').'>'.$langs->trans("No").' - '.$langs->trans("CataflipPublicMaintenance").'</option>';
print '</select>';
print '</td>';
print '<td class="center"></td>';
print '</tr>';

print '</table>';

print '<div class="center">';
print '<input class="button button-save" type="submit" value="'.$langs->trans("Save").'">';
print '</div>';

print '</form>';

print '<br>';


// ============================================================
// SECTION 2: SYSTEM DIAGNOSTIC
// ============================================================
print load_fiche_titre($langs->trans("CataflipDiagnostic"), '', '');

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td class="titlefield">'.$langs->trans("Component").'</td>';
print '<td>'.$langs->trans("Status").'</td>';
print '<td>'.$langs->trans("Detail").'</td>';
print '</tr>';

// PHP Version
$php_version = phpversion();
$php_ok = version_compare($php_version, '7.4.0', '>=');
print '<tr class="oddeven">';
print '<td><strong>PHP</strong></td>';
print '<td>'.($php_ok ? '<span class="badge badge-status4">&#10003; '.$php_version.'</span>' : '<span class="badge badge-status8">&#10007; '.$php_version.'</span>').'</td>';
print '<td></td>';
print '</tr>';

// StPageFlip
$stpageflip_available = file_exists(dirname(__FILE__).'/../js/stpageflip/page-flip.browser.js');
print '<tr class="oddeven">';
print '<td><strong>StPageFlip</strong> <em>('.$langs->trans("CataflipFlipbook").')</em></td>';
print '<td>'.($stpageflip_available ? '<span class="badge badge-status4">&#10003; '.$langs->trans("CataflipInstalled").'</span>' : '<span class="badge badge-status8">&#10007; '.$langs->trans("CataflipNotInstalled").'</span>').'</td>';
print '<td>'.$langs->trans("CataflipStPageFlipDesc").'</td>';
print '</tr>';

print '</table>';

print '<br>';

// Warn if the vendored StPageFlip JS is missing (it ships inside the module itself,
// not via composer, so there's nothing to "install" — just re-deploy the module).
if (!$stpageflip_available) {
	print '<div class="warning">'.$langs->trans("CataflipStPageFlipMissing").'</div>';
}


// Page end
print dol_get_fiche_end();

llxFooter();
$db->close();