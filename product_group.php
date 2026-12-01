<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/product_group.php
 * \ingroup cataflip
 * \brief   "Agrupación Cataflip" tab on the product card: relates variants/children to a
 *          parent product for the catalog. Own table: it never touches kits or stock.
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

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/product.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once dirname(__FILE__).'/class/CataflipGroup.class.php';
require_once dirname(__FILE__).'/class/CataflipCache.class.php';

$langs->loadLangs(array("products", "cataflip@cataflip"));

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');

// Access control: grouping read + product read. Editing needs grouping write.
if (!$user->hasRight('cataflip', 'grouping', 'read') || !$user->hasRight('produit', 'lire')) {
	accessforbidden();
}
$permissiontowrite = $user->hasRight('cataflip', 'grouping', 'write');

$object = new Product($db);
if ($id <= 0 || $object->fetch($id) <= 0) {
	accessforbidden('Product not found');
}

$group = new CataflipGroup($db, $conf->entity);
$group->ensureTable();

$purgeCache = function () use ($conf) {
	(new CataflipCache($conf->cataflip->multidir_output[$conf->entity], $conf->entity))->purge();
};

/*
 * Actions
 */
if ($action == 'add' && $permissiontowrite) {
	$child_id = GETPOSTINT('child_id');
	if ($group->add($object->id, $child_id, $user->id)) {
		$purgeCache();
		setEventMessages($langs->trans("CataflipGroupAdded"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("CataflipGroupErr".$group->error), null, 'errors');
	}
	header("Location: ".$_SERVER["PHP_SELF"].'?id='.$object->id);
	exit;
}
if ($action == 'remove' && $permissiontowrite) {
	if ($group->remove($object->id, GETPOSTINT('child_id'))) {
		$purgeCache();
		setEventMessages($langs->trans("CataflipGroupRemoved"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("CataflipGroupErrSql"), null, 'errors');
	}
	header("Location: ".$_SERVER["PHP_SELF"].'?id='.$object->id);
	exit;
}

/*
 * View
 */
$form = new Form($db);
$children = $group->getChildren($object->id);
$parents = $group->getParents($object->id);

llxHeader('', $object->ref.' - '.$langs->trans("CataflipGroupTab"), '', '', 0, 0, '', '', '', 'mod-cataflip page-product_group');

$head = product_prepare_head($object);
$titre = $langs->trans("CardProduct".$object->type);
print dol_get_fiche_head($head, 'cataflipgroup', $titre, -1, $object->type ? 'service' : 'product');

$linkback = '<a href="'.DOL_URL_ROOT.'/product/list.php?restore_lastsearch_values=1&type='.$object->type.'">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($object, 'ref', $linkback, ($user->socid ? 0 : 1), 'ref');

print '<div class="fichecenter">';
print '<div class="underbanner clearboth"></div>';
print '<div class="opacitymedium">'.img_picto('', 'info', 'class="pictofixedwidth"').$langs->trans("CataflipGroupNoStock").'</div>';
print '</div>';
print dol_get_fiche_end();

// Parent lists this product as a child
print load_fiche_titre($langs->trans("CataflipGroupParents"), '', '');
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("Ref").'</td><td>'.$langs->trans("Label").'</td></tr>';
if (empty($parents)) {
	print '<tr class="oddeven"><td colspan="2"><span class="opacitymedium">'.$langs->trans("CataflipGroupNoParents").'</span></td></tr>';
}
foreach ($parents as $p) {
	print '<tr class="oddeven"><td><a href="'.dol_buildpath('/cataflip/product_group.php', 1).'?id='.((int) $p->parent_id).'">'.img_picto('', 'product', 'class="pictofixedwidth"').dol_escape_htmltag($p->ref).'</a></td>';
	print '<td>'.dol_escape_htmltag($p->label).'</td></tr>';
}
print '</table></div><br>';

// Children of this product
print load_fiche_titre($langs->trans("CataflipGroupChildren"), '', '');

if ($permissiontowrite) {
	if (!empty($parents)) {
		print '<div class="warning">'.$langs->trans("CataflipGroupErrParentIsChild").'</div>';
	} else {
		print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="add">';
		print '<input type="hidden" name="id" value="'.$object->id.'">';
		print '<div class="inline-block valignmiddle">'.$langs->trans("CataflipGroupAdd").' ';
		$form->select_produits(0, 'child_id', '', 0, 0, 1, 2, '', 0, array(), 0, '1', 0, 'minwidth300');
		print ' <input type="submit" class="button button-add small" value="'.dol_escape_htmltag($langs->trans("Add")).'">';
		print '</div></form><br>';
	}
}

print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("Ref").'</td><td>'.$langs->trans("Label").'</td>';
print '<td class="right">'.$langs->trans("SellingPrice").'</td><td class="center">'.$langs->trans("Status").'</td><td></td></tr>';
if (empty($children)) {
	print '<tr class="oddeven"><td colspan="5"><span class="opacitymedium">'.$langs->trans("CataflipGroupNoChildren").'</span></td></tr>';
}
foreach ($children as $c) {
	print '<tr class="oddeven">';
	print '<td><a href="'.DOL_URL_ROOT.'/product/card.php?id='.((int) $c->child_id).'">'.img_picto('', 'product', 'class="pictofixedwidth"').dol_escape_htmltag($c->ref).'</a></td>';
	print '<td>'.dol_escape_htmltag($c->label).'</td>';
	print '<td class="right nowraponall">'.price($c->price_ttc, 0, $langs, 1, -1, -1, $conf->currency).'</td>';
	print '<td class="center">'.($c->tosell ? $langs->trans("OnSell") : '<span class="opacitymedium">'.$langs->trans("NotOnSell").'</span>').'</td>';
	print '<td class="right">';
	if ($permissiontowrite) {
		print '<a class="paddingright" href="'.$_SERVER["PHP_SELF"].'?id='.$object->id.'&action=remove&child_id='.((int) $c->child_id).'&token='.newToken().'"'
			.' onclick="return confirm(\''.dol_escape_js($langs->transnoentities("CataflipGroupRemoveConfirm")).'\');">'.img_delete().'</a>';
	}
	print '</td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
