<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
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
 * \file    cataflip/cataflip_list.php
 * \ingroup cataflip
 * \brief   Cataflip catalog configuration - General settings and category management.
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
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';

// Translations
$langs->loadLangs(array("admin", "products", "categories", "cataflip@cataflip"));

// Access control
if (!$user->rights->cataflip->cataflip->write) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$cancel = GETPOST('cancel', 'aZ09');

$error = 0;

// Upload directory for separator images
$upload_dir = $conf->cataflip->multidir_output[$conf->entity].'/separators';
if (!is_dir($upload_dir)) {
	dol_mkdir($upload_dir);
}

// Upload directory for catalog logo
$logo_dir = $conf->cataflip->multidir_output[$conf->entity].'/logo';
if (!is_dir($logo_dir)) {
	dol_mkdir($logo_dir);
}


/*
 * Actions
 */

// Save general configuration
if ($action == 'update_general' && !$cancel) {
	$catalog_title = GETPOST('CATAFLIP_CATALOG_TITLE', 'alpha');
	$catalog_ppp = GETPOST('CATAFLIP_PRODUCTS_PER_PAGE', 'int');
	$catalog_contact = GETPOST('CATAFLIP_CONTACT_INFO', 'restricthtml');

	dolibarr_set_const($db, 'CATAFLIP_CATALOG_TITLE', $catalog_title, 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'CATAFLIP_PRODUCTS_PER_PAGE', $catalog_ppp, 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'CATAFLIP_CONTACT_INFO', $catalog_contact, 'chaine', 0, '', $conf->entity);

	// Handle logo upload
	if (!empty($_FILES['catalog_logo']['name'])) {
		$maxwidth = 400;
		$quality = 80;
		$old_logo = getDolGlobalString('CATAFLIP_CATALOG_LOGO', '');

		// Delete old logo if exists
		if (!empty($old_logo) && file_exists($logo_dir.'/'.$old_logo)) {
			unlink($logo_dir.'/'.$old_logo);
		}

		$filename = dol_sanitizeFileName($_FILES['catalog_logo']['name']);
		$result = dol_move_uploaded_file($_FILES['catalog_logo']['tmp_name'], $logo_dir.'/'.$filename, 1, 0, $_FILES['catalog_logo']['error']);
		if ($result > 0) {
			dolibarr_set_const($db, 'CATAFLIP_CATALOG_LOGO', $filename, 'chaine', 0, '', $conf->entity);
		} else {
			setEventMessages($langs->trans("ErrorFileNotUploaded"), null, 'errors');
			$error++;
		}
	}

	if (!$error) {
		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	}
}

// Save category configuration (inline)
if ($action == 'update_category' && !$cancel) {
	$fk_category = GETPOST('fk_category', 'int');
	$order_num = GETPOST('order_num', 'int');
	$layout = GETPOST('layout', 'alpha');
	$active = GETPOST('active', 'int');

	if ($fk_category > 0) {
		// Check if category config already exists
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."cataflip_category";
		$sql .= " WHERE fk_category = ".((int) $fk_category);
		$sql .= " AND entity = ".((int) $conf->entity);
		$resql = $db->query($sql);

		if ($resql && $db->num_rows($resql) > 0) {
			// Update
			$obj = $db->fetch_object($resql);
			$sql_update = "UPDATE ".MAIN_DB_PREFIX."cataflip_category SET";
			$sql_update .= " order_num = ".((int) $order_num);
			$sql_update .= ", layout = '".$db->escape($layout)."'";
			$sql_update .= ", active = ".((int) $active);
			$sql_update .= ", fk_user_modif = ".((int) $user->id);
			$sql_update .= " WHERE rowid = ".((int) $obj->rowid);
			$db->query($sql_update);
		} else {
			// Insert
			$sql_insert = "INSERT INTO ".MAIN_DB_PREFIX."cataflip_category";
			$sql_insert .= " (entity, fk_category, order_num, layout, active, date_creation, fk_user_creat)";
			$sql_insert .= " VALUES (";
			$sql_insert .= ((int) $conf->entity);
			$sql_insert .= ", ".((int) $fk_category);
			$sql_insert .= ", ".((int) $order_num);
			$sql_insert .= ", '".$db->escape($layout)."'";
			$sql_insert .= ", ".((int) $active);
			$sql_insert .= ", '".$db->idate(dol_now())."'";
			$sql_insert .= ", ".((int) $user->id);
			$sql_insert .= ")";
			$db->query($sql_insert);
		}

		// Handle separator image upload
		if (!empty($_FILES['separator_image']['name'])) {
			$filename = 'separator_'.$fk_category.'_'.dol_sanitizeFileName($_FILES['separator_image']['name']);

			// Delete old separator if exists
			$old_separator = '';
			$sql_old = "SELECT separator_image FROM ".MAIN_DB_PREFIX."cataflip_category";
			$sql_old .= " WHERE fk_category = ".((int) $fk_category)." AND entity = ".((int) $conf->entity);
			$resql_old = $db->query($sql_old);
			if ($resql_old && $db->num_rows($resql_old) > 0) {
				$obj_old = $db->fetch_object($resql_old);
				$old_separator = $obj_old->separator_image;
			}
			if (!empty($old_separator) && file_exists($upload_dir.'/'.$old_separator)) {
				unlink($upload_dir.'/'.$old_separator);
			}

			$result = dol_move_uploaded_file($_FILES['separator_image']['tmp_name'], $upload_dir.'/'.$filename, 1, 0, $_FILES['separator_image']['error']);
			if ($result > 0) {
				$sql_img = "UPDATE ".MAIN_DB_PREFIX."cataflip_category SET";
				$sql_img .= " separator_image = '".$db->escape($filename)."'";
				$sql_img .= " WHERE fk_category = ".((int) $fk_category)." AND entity = ".((int) $conf->entity);
				$db->query($sql_img);
			}
		}

		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	}
}

// Delete separator image
if ($action == 'delete_separator') {
	$fk_category = GETPOST('fk_category', 'int');
	if ($fk_category > 0) {
		$sql = "SELECT separator_image FROM ".MAIN_DB_PREFIX."cataflip_category";
		$sql .= " WHERE fk_category = ".((int) $fk_category)." AND entity = ".((int) $conf->entity);
		$resql = $db->query($sql);
		if ($resql && $db->num_rows($resql) > 0) {
			$obj = $db->fetch_object($resql);
			if (!empty($obj->separator_image) && file_exists($upload_dir.'/'.$obj->separator_image)) {
				unlink($upload_dir.'/'.$obj->separator_image);
			}
			$sql_del = "UPDATE ".MAIN_DB_PREFIX."cataflip_category SET separator_image = NULL";
			$sql_del .= " WHERE fk_category = ".((int) $fk_category)." AND entity = ".((int) $conf->entity);
			$db->query($sql_del);
			setEventMessages($langs->trans("FileDeleted"), null, 'mesgs');
		}
	}
}


/*
 * View
 */

$form = new Form($db);

$page_name = "CataflipConfCatalog";
$help_url = '';

llxHeader('', $langs->trans($page_name), $help_url, '', 0, 0, '', '', '', 'mod-cataflip page-conf-catalog');

print load_fiche_titre($langs->trans($page_name), '', 'object_cataflip@cataflip');


// ============================================================
// SECTION 1: GENERAL CONFIGURATION
// ============================================================
print load_fiche_titre($langs->trans("CataflipGeneralConfig"), '', '');

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" enctype="multipart/form-data">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update_general">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td class="titlefield">'.$langs->trans("Parameter").'</td>';
print '<td>'.$langs->trans("Value").'</td>';
print '</tr>';

// Catalog title
$catalog_title = getDolGlobalString('CATAFLIP_CATALOG_TITLE', '');
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipCatalogTitle").'</td>';
print '<td><input type="text" class="flat minwidth400" name="CATAFLIP_CATALOG_TITLE" value="'.dol_escape_htmltag($catalog_title).'" placeholder="'.$langs->trans("CataflipCatalogTitlePlaceholder").'"></td>';
print '</tr>';

// Catalog logo
$catalog_logo = getDolGlobalString('CATAFLIP_CATALOG_LOGO', '');
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipCatalogLogo").'</td>';
print '<td>';
if (!empty($catalog_logo) && file_exists($logo_dir.'/'.$catalog_logo)) {
	$logo_url = DOL_URL_ROOT.'/document.php?modulepart=cataflip&file=logo/'.$catalog_logo;
	print '<img src="'.$logo_url.'" style="max-height: 60px; margin-right: 10px;" alt="Logo">';
}
print '<input type="file" name="catalog_logo" accept="image/*">';
print '</td>';
print '</tr>';

// Products per page default
$ppp = getDolGlobalString('CATAFLIP_PRODUCTS_PER_PAGE', '6');
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipProductsPerPage").'</td>';
print '<td>';
print '<select name="CATAFLIP_PRODUCTS_PER_PAGE" class="flat">';
$options_ppp = array('4' => '4 '.$langs->trans("CataflipProducts"), '6' => '6 '.$langs->trans("CataflipProducts"), '8' => '8 '.$langs->trans("CataflipProducts"));
foreach ($options_ppp as $val => $label) {
	print '<option value="'.$val.'"'.($ppp == $val ? ' selected' : '').'>'.$label.'</option>';
}
print '</select>';
print '</td>';
print '</tr>';

// Contact info
$contact_info = getDolGlobalString('CATAFLIP_CONTACT_INFO', '');
print '<tr class="oddeven">';
print '<td>'.$langs->trans("CataflipContactInfo").'</td>';
print '<td>';
print '<textarea name="CATAFLIP_CONTACT_INFO" class="flat minwidth400" rows="4" placeholder="'.$langs->trans("CataflipContactInfoPlaceholder").'">'.dol_escape_htmltag($contact_info).'</textarea>';
print '</td>';
print '</tr>';

print '</table>';

print '<div class="center">';
print '<input class="button button-save" type="submit" value="'.$langs->trans("Save").'">';
print '</div>';
print '</form>';

print '<br>';


// ============================================================
// SECTION 2: CATEGORIES CONFIGURATION (INLINE EDITING)
// ============================================================
print load_fiche_titre($langs->trans("CataflipCategoryConfig"), '', '');

// Fetch root categories (product categories with no parent)
$sql_cats = "SELECT c.rowid, c.label, c.color, c.description";
$sql_cats .= " FROM ".MAIN_DB_PREFIX."categorie as c";
$sql_cats .= " WHERE c.type = 0"; // 0 = product categories
$sql_cats .= " AND c.entity IN (".getEntity('categorie').")";
$sql_cats .= " AND c.fk_parent = 0"; // Only root categories
$sql_cats .= " ORDER BY c.label ASC";

$resql_cats = $db->query($sql_cats);

if ($resql_cats) {
	$num_cats = $db->num_rows($resql_cats);

	// Load existing cataflip configs
	$cat_configs = array();
	$sql_conf = "SELECT * FROM ".MAIN_DB_PREFIX."cataflip_category WHERE entity = ".((int) $conf->entity);
	$resql_conf = $db->query($sql_conf);
	if ($resql_conf) {
		while ($obj_conf = $db->fetch_object($resql_conf)) {
			$cat_configs[$obj_conf->fk_category] = $obj_conf;
		}
	}

	// Layout options
	$layout_options = array(
		'grid-4' => $langs->trans("CataflipLayoutGrid4"),
		'grid-6' => $langs->trans("CataflipLayoutGrid6"),
		'grid-8' => $langs->trans("CataflipLayoutGrid8"),
		'detail' => $langs->trans("CataflipLayoutDetail"),
	);

	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td class="center" width="40">'.$langs->trans("Color").'</td>';
	print '<td>'.$langs->trans("Category").'</td>';
	print '<td>'.$langs->trans("CataflipSubcategories").'</td>';
	print '<td class="center" width="80">'.$langs->trans("Products").'</td>';
	print '<td class="center" width="60">'.$langs->trans("CataflipOrder").'</td>';
	print '<td class="center" width="120">'.$langs->trans("CataflipLayout").'</td>';
	print '<td class="center" width="150">'.$langs->trans("CataflipSeparatorImage").'</td>';
	print '<td class="center" width="60">'.$langs->trans("CataflipActive").'</td>';
	print '<td class="center" width="80">'.$langs->trans("Action").'</td>';
	print '</tr>';

	if ($num_cats > 0) {
		$i = 0;
		while ($obj_cat = $db->fetch_object($resql_cats)) {
			$cat_id = $obj_cat->rowid;
			$cat_label = $obj_cat->label;
			$cat_color = $obj_cat->color;

			// Get config for this category
			$config = isset($cat_configs[$cat_id]) ? $cat_configs[$cat_id] : null;
			$order_num = $config ? $config->order_num : 0;
			$layout = $config ? $config->layout : 'grid-6';
			$active = $config ? $config->active : 0;
			$separator_image = $config ? $config->separator_image : '';

			// Count products in this category (tosell = 1)
			$sql_count = "SELECT COUNT(DISTINCT cp.fk_product) as nb";
			$sql_count .= " FROM ".MAIN_DB_PREFIX."categorie_product as cp";
			$sql_count .= " INNER JOIN ".MAIN_DB_PREFIX."product as p ON p.rowid = cp.fk_product";
			$sql_count .= " WHERE cp.fk_categorie = ".((int) $cat_id);
			$sql_count .= " AND p.tosell = 1";
			$resql_count = $db->query($sql_count);
			$nb_products = 0;
			if ($resql_count) {
				$obj_count = $db->fetch_object($resql_count);
				$nb_products = $obj_count->nb;
			}

			// Get subcategories
			$sql_sub = "SELECT c.label FROM ".MAIN_DB_PREFIX."categorie as c";
			$sql_sub .= " WHERE c.fk_parent = ".((int) $cat_id);
			$sql_sub .= " AND c.type = 0";
			$sql_sub .= " ORDER BY c.label ASC";
			$resql_sub = $db->query($sql_sub);
			$subcats = array();
			if ($resql_sub) {
				while ($obj_sub = $db->fetch_object($resql_sub)) {
					$subcats[] = $obj_sub->label;
				}
			}

			// Row form
			print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" enctype="multipart/form-data">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="update_category">';
			print '<input type="hidden" name="fk_category" value="'.$cat_id.'">';

			print '<tr class="oddeven">';

			// Color
			print '<td class="center">';
			if (!empty($cat_color)) {
				print '<div style="width:24px; height:24px; border-radius:4px; background-color:#'.$cat_color.'; margin:0 auto; border:1px solid #ccc;" title="#'.$cat_color.'"></div>';
			} else {
				print '<div style="width:24px; height:24px; border-radius:4px; background-color:#ccc; margin:0 auto;" title="'.$langs->trans("NoColor").'"></div>';
			}
			print '</td>';

			// Category name
			print '<td><strong>'.$cat_label.'</strong></td>';

			// Subcategories
			print '<td>';
			if (!empty($subcats)) {
				print '<span class="opacitymedium" style="font-size:0.9em;">'.implode(', ', $subcats).'</span>';
			} else {
				print '<span class="opacitymedium">-</span>';
			}
			print '</td>';

			// Product count
			print '<td class="center">';
			if ($nb_products > 0) {
				print '<span class="badge badge-status4">'.$nb_products.'</span>';
			} else {
				print '<span class="badge badge-status8">0</span>';
			}
			print '</td>';

			// Order
			print '<td class="center">';
			print '<input type="number" name="order_num" value="'.$order_num.'" class="flat center" style="width:50px;" min="0">';
			print '</td>';

			// Layout
			print '<td class="center">';
			print '<select name="layout" class="flat">';
			foreach ($layout_options as $val => $label_opt) {
				print '<option value="'.$val.'"'.($layout == $val ? ' selected' : '').'>'.$label_opt.'</option>';
			}
			print '</select>';
			print '</td>';

			// Separator image
			print '<td class="center">';
			if (!empty($separator_image) && file_exists($upload_dir.'/'.$separator_image)) {
				$img_url = DOL_URL_ROOT.'/document.php?modulepart=cataflip&file=separators/'.$separator_image;
				print '<div style="margin-bottom:4px;">';
				print '<img src="'.$img_url.'" style="max-height:40px; max-width:80px; border-radius:3px; border:1px solid #ddd;" alt="Separator">';
				print ' <a href="'.$_SERVER["PHP_SELF"].'?action=delete_separator&fk_category='.$cat_id.'&token='.newToken().'" title="'.$langs->trans("Delete").'">';
				print img_picto($langs->trans("Delete"), 'delete', 'style="vertical-align:middle;"');
				print '</a>';
				print '</div>';
			}
			print '<input type="file" name="separator_image" accept="image/*,.pdf" style="font-size:0.8em; max-width:130px;">';
			print '</td>';

			// Active
			print '<td class="center">';
			print '<input type="hidden" name="active" value="0">';
			print '<input type="checkbox" name="active" value="1"'.($active ? ' checked' : '').'>';
			print '</td>';

			// Action
			print '<td class="center">';
			print '<input type="submit" class="button button-save smallpaddingimp" value="'.$langs->trans("Save").'">';
			print '</td>';

			print '</tr>';
			print '</form>';

			$i++;
		}
	} else {
		print '<tr class="oddeven">';
		print '<td colspan="9" class="center opacitymedium">'.$langs->trans("CataflipNoCategories").'</td>';
		print '</tr>';
	}

	print '</table>';
} else {
	dol_print_error($db);
}


// Page end
llxFooter();
$db->close();