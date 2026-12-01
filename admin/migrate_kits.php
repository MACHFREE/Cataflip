<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/admin/migrate_kits.php
 * \ingroup cataflip
 * \brief   Admin screen: copy Dolibarr kits to the Cataflip grouping and, optionally,
 *          delete the kit relations already copied (so they stop moving stock).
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
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $langs, $user, $conf, $db;

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once dirname(__FILE__).'/../class/CataflipGroup.class.php';
require_once dirname(__FILE__).'/../class/CataflipCache.class.php';

$langs->loadLangs(array("admin", "cataflip@cataflip"));

// Only admin: this touches Dolibarr kit data
if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');

$group = new CataflipGroup($db, $conf->entity);
if (!$group->ensureTable()) {
	accessforbidden('Could not create the Cataflip grouping table');
}
$purgeCache = function () use ($conf) {
	(new CataflipCache($conf->cataflip->multidir_output[$conf->entity], $conf->entity))->purge();
};

/*
 * Actions (POST + CSRF token checked by Dolibarr)
 */
if ($action == 'migrate') {
	$result = $group->migrateFromKits();
	if ($result === false) {
		setEventMessages($langs->trans("CataflipMigrateError"), null, 'errors');
	} else {
		$purgeCache();
		setEventMessages($langs->trans("CataflipMigrateDone", $result[0], $result[1]), null, 'mesgs');
	}
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}
if ($action == 'delete_kits' && GETPOST('confirm_delete', 'aZ09') == 'yes') {
	$deleted = $group->deleteCopiedKits();
	if ($deleted === false) {
		setEventMessages($langs->trans("CataflipMigrateError"), null, 'errors');
	} else {
		$purgeCache();
		setEventMessages($langs->trans("CataflipMigrateKitsDeleted", $deleted), null, 'mesgs');
	}
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}

/*
 * View
 */
$stats = $group->kitStats();

llxHeader('', $langs->trans("CataflipMigrateTitle"));

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans("CataflipMigrateTitle"), $linkback, 'title_setup');

print '<div class="opacitymedium">'.$langs->trans("CataflipMigrateIntro").'</div><br>';

print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("CataflipMigrateStats").'</td><td class="right">#</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipMigrateStatKits").'</td><td class="right">'.$stats['kits'].'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipMigrateStatCopied").'</td><td class="right">'.$stats['copied'].'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipMigrateStatPending").'</td><td class="right">'.$stats['pending'].'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("CataflipMigrateStatDeletable").'</td><td class="right">'.$stats['deletable'].'</td></tr>';
print '</table></div><br>';

// Step 1: copy
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="migrate">';
print '<strong>'.$langs->trans("CataflipMigrateStep1").'</strong><br>';
print '<span class="opacitymedium">'.$langs->trans("CataflipMigrateStep1Help").'</span><br><br>';
print '<input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans("CataflipMigrateCopy")).'">';
print '</form><br><br>';

// Step 2: delete copied kit relations
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" onsubmit="return confirm(\''.dol_escape_js($langs->transnoentities("CataflipMigrateDeleteConfirm", $stats['deletable'])).'\');">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="delete_kits">';
print '<input type="hidden" name="confirm_delete" value="yes">';
print '<strong>'.$langs->trans("CataflipMigrateStep2").'</strong><br>';
print '<span class="opacitymedium">'.$langs->trans("CataflipMigrateStep2Help").'</span><br><br>';
print '<input type="submit" class="button butActionDelete"'.($stats['deletable'] > 0 ? '' : ' disabled').' value="'.dol_escape_htmltag($langs->trans("CataflipMigrateDelete")).'">';
print '</form>';

llxFooter();
$db->close();
