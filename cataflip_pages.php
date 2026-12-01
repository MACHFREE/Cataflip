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
 * \file    cataflip/cataflip_card.php
 * \ingroup cataflip
 * \brief   Cataflip static pages configuration (cover, about, back cover, custom).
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
require_once dirname(__FILE__).'/class/CataflipCache.class.php';

// Translations
$langs->loadLangs(array("admin", "products", "categories", "cataflip@cataflip"));

// Access control: this whole screen is "Páginas: configurar"
if (!$user->hasRight('cataflip', 'pages', 'write')) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$cancel = GETPOST('cancel', 'aZ09');
$id = GETPOST('id', 'int');

$error = 0;

// Upload directory for page images
$upload_dir = $conf->cataflip->multidir_output[$conf->entity].'/cataflip/pages';
if (!is_dir($upload_dir)) {
	dol_mkdir($upload_dir);
}

// Page types
$page_types = array(
	'cover' => $langs->trans("CataflipPageCover"),
	'about' => $langs->trans("CataflipPageAbout"),
	'back_cover' => $langs->trans("CataflipPageBackCover"),
	'custom' => $langs->trans("CataflipPageCustom"),
);

// Position options
$position_options = array(
	'before' => $langs->trans("CataflipPagePositionBefore"),
	'after' => $langs->trans("CataflipPagePositionAfter"),
);

// Load root categories for the category selector
$categories = array();
$sql_cats = "SELECT c.rowid, c.label FROM ".MAIN_DB_PREFIX."categorie as c";
$sql_cats .= " WHERE c.type = 0 AND c.entity IN (".getEntity('categorie').") AND c.fk_parent = 0";
$sql_cats .= " ORDER BY c.label ASC";
$resql_cats = $db->query($sql_cats);
if ($resql_cats) {
	while ($obj_cat = $db->fetch_object($resql_cats)) {
		$categories[$obj_cat->rowid] = $obj_cat->label;
	}
}


/*
 * Actions
 */

// Add new page
if ($action == 'add' && !$cancel) {
	$page_type = GETPOST('page_type', 'alpha');
	$label = GETPOST('label', 'alpha');
	$order_num = GETPOST('order_num', 'int');
	$position = GETPOST('position', 'alpha');
	$fk_category = GETPOST('fk_category', 'int');
	$active = GETPOST('active', 'int');

	if (empty($label)) {
		setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentitiesaliases("CataflipPageLabel")), null, 'errors');
		$error++;
		$action = 'create';
	}

	if (!$error) {
		// Handle image upload
		$filename = '';
		if (!empty($_FILES['page_image']['name'])) {
			$filename = 'page_'.dol_now().'_'.dol_sanitizeFileName($_FILES['page_image']['name']);
			$result = dol_move_uploaded_file($_FILES['page_image']['tmp_name'], $upload_dir.'/'.$filename, 1, 0, $_FILES['page_image']['error']);
			if (!($result > 0)) {
				setEventMessages($langs->trans("ErrorFileNotUploaded"), null, 'errors');
				$error++;
			}
		}

		if (!$error) {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."cataflip_pages";
			$sql .= " (entity, page_type, label, order_num, image, position, fk_category, active, date_creation, fk_user_creat)";
			$sql .= " VALUES (";
			$sql .= ((int) $conf->entity);
			$sql .= ", '".$db->escape($page_type)."'";
			$sql .= ", '".$db->escape($label)."'";
			$sql .= ", ".((int) $order_num);
			$sql .= ", ".(!empty($filename) ? "'".$db->escape($filename)."'" : "NULL");
			$sql .= ", '".$db->escape($position)."'";
			$sql .= ", ".($fk_category > 0 ? ((int) $fk_category) : "NULL");
			$sql .= ", ".((int) $active);
			$sql .= ", '".$db->idate(dol_now())."'";
			$sql .= ", ".((int) $user->id);
			$sql .= ")";

			$result = $db->query($sql);
			if ($result) {
				(new CataflipCache($conf->cataflip->multidir_output[$conf->entity], $conf->entity))->purge();
				setEventMessages($langs->trans("RecordSaved"), null, 'mesgs');
				$action = '';
			} else {
				setEventMessages($db->lasterror(), null, 'errors');
				$error++;
			}
		}
	}
}

// Update existing page
if ($action == 'update_page' && !$cancel) {
	$page_id = GETPOST('page_id', 'int');
	$page_type = GETPOST('page_type', 'alpha');
	$label = GETPOST('label', 'alpha');
	$order_num = GETPOST('order_num', 'int');
	$position = GETPOST('position', 'alpha');
	$fk_category = GETPOST('fk_category', 'int');
	$active = GETPOST('active', 'int');

	if ($page_id > 0) {
		// Handle new image upload
		$img_update = '';
		if (!empty($_FILES['page_image']['name'])) {
			$filename = 'page_'.dol_now().'_'.dol_sanitizeFileName($_FILES['page_image']['name']);
			$result = dol_move_uploaded_file($_FILES['page_image']['tmp_name'], $upload_dir.'/'.$filename, 1, 0, $_FILES['page_image']['error']);
			if ($result > 0) {
				// Delete old image
				$sql_old = "SELECT image FROM ".MAIN_DB_PREFIX."cataflip_pages WHERE rowid = ".((int) $page_id);
				$resql_old = $db->query($sql_old);
				if ($resql_old && $db->num_rows($resql_old) > 0) {
					$obj_old = $db->fetch_object($resql_old);
					if (!empty($obj_old->image) && file_exists($upload_dir.'/'.$obj_old->image)) {
						unlink($upload_dir.'/'.$obj_old->image);
					}
				}
				$img_update = ", image = '".$db->escape($filename)."'";
			}
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."cataflip_pages SET";
		$sql .= " page_type = '".$db->escape($page_type)."'";
		$sql .= ", label = '".$db->escape($label)."'";
		$sql .= ", order_num = ".((int) $order_num);
		$sql .= ", position = '".$db->escape($position)."'";
		$sql .= ", fk_category = ".($fk_category > 0 ? ((int) $fk_category) : "NULL");
		$sql .= ", active = ".((int) $active);
		$sql .= ", fk_user_modif = ".((int) $user->id);
		$sql .= $img_update;
		$sql .= " WHERE rowid = ".((int) $page_id);
		$sql .= " AND entity = ".((int) $conf->entity);

		$db->query($sql);
		(new CataflipCache($conf->cataflip->multidir_output[$conf->entity], $conf->entity))->purge();
		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	}
}

// Delete page
if ($action == 'delete_page') {
	$page_id = GETPOST('page_id', 'int');
	if ($page_id > 0) {
		// Delete image file
		$sql = "SELECT image FROM ".MAIN_DB_PREFIX."cataflip_pages WHERE rowid = ".((int) $page_id);
		$resql = $db->query($sql);
		if ($resql && $db->num_rows($resql) > 0) {
			$obj = $db->fetch_object($resql);
			if (!empty($obj->image) && file_exists($upload_dir.'/'.$obj->image)) {
				unlink($upload_dir.'/'.$obj->image);
			}
		}

		$sql = "DELETE FROM ".MAIN_DB_PREFIX."cataflip_pages";
		$sql .= " WHERE rowid = ".((int) $page_id);
		$sql .= " AND entity = ".((int) $conf->entity);
		$db->query($sql);
		(new CataflipCache($conf->cataflip->multidir_output[$conf->entity], $conf->entity))->purge();
		setEventMessages($langs->trans("RecordDeleted"), null, 'mesgs');
	}
}

// Delete page image only
if ($action == 'delete_image') {
	$page_id = GETPOST('page_id', 'int');
	if ($page_id > 0) {
		$sql = "SELECT image FROM ".MAIN_DB_PREFIX."cataflip_pages WHERE rowid = ".((int) $page_id);
		$resql = $db->query($sql);
		if ($resql && $db->num_rows($resql) > 0) {
			$obj = $db->fetch_object($resql);
			if (!empty($obj->image) && file_exists($upload_dir.'/'.$obj->image)) {
				unlink($upload_dir.'/'.$obj->image);
			}
		}
		$sql = "UPDATE ".MAIN_DB_PREFIX."cataflip_pages SET image = NULL WHERE rowid = ".((int) $page_id)." AND entity = ".((int) $conf->entity);
		$db->query($sql);
		(new CataflipCache($conf->cataflip->multidir_output[$conf->entity], $conf->entity))->purge();
		setEventMessages($langs->trans("FileDeleted"), null, 'mesgs');
	}
}


/*
 * View
 */

$form = new Form($db);

$page_name = "CataflipConfPages";
$help_url = '';

llxHeader('', $langs->trans($page_name), $help_url, '', 0, 0, '', '', '', 'mod-cataflip page-conf-pages');

print load_fiche_titre($langs->trans($page_name), '', 'object_cataflip@cataflip');


// ============================================================
// ADD NEW PAGE BUTTON / FORM
// ============================================================
if ($action == 'create') {
	print load_fiche_titre($langs->trans("CataflipAddPage"), '', '');

	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" enctype="multipart/form-data">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="add">';

	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td class="titlefield">'.$langs->trans("Parameter").'</td>';
	print '<td>'.$langs->trans("Value").'</td>';
	print '</tr>';

	// Page type
	print '<tr class="oddeven">';
	print '<td class="fieldrequired">'.$langs->trans("CataflipPageType").'</td>';
	print '<td>';
	print '<select name="page_type" class="flat minwidth200">';
	foreach ($page_types as $val => $label) {
		print '<option value="'.$val.'">'.$label.'</option>';
	}
	print '</select>';
	print '</td>';
	print '</tr>';

	// Label
	print '<tr class="oddeven">';
	print '<td class="fieldrequired">'.$langs->trans("CataflipPageLabel").'</td>';
	print '<td><input type="text" class="flat minwidth300" name="label" value="'.GETPOST('label', 'alpha').'" placeholder="'.$langs->trans("CataflipPageLabelPlaceholder").'"></td>';
	print '</tr>';

	// Order
	print '<tr class="oddeven">';
	print '<td>'.$langs->trans("CataflipOrder").'</td>';
	print '<td><input type="number" class="flat" name="order_num" value="0" min="0" style="width:60px;"></td>';
	print '</tr>';

	// Image
	print '<tr class="oddeven">';
	print '<td>'.$langs->trans("CataflipPageImage").'</td>';
	print '<td><input type="file" name="page_image" accept="image/*,.pdf"></td>';
	print '</tr>';

	// Position
	print '<tr class="oddeven">';
	print '<td>'.$langs->trans("CataflipPagePosition").'</td>';
	print '<td>';
	print '<select name="position" class="flat">';
	foreach ($position_options as $val => $label) {
		print '<option value="'.$val.'">'.$label.'</option>';
	}
	print '</select>';
	print '</td>';
	print '</tr>';

	// Linked category (optional)
	print '<tr class="oddeven">';
	print '<td>'.$langs->trans("CataflipPageLinkedCategory").'</td>';
	print '<td>';
	print '<select name="fk_category" class="flat minwidth200">';
	print '<option value="0">- '.$langs->trans("CataflipNoLinkedCategory").' -</option>';
	foreach ($categories as $cat_id => $cat_label) {
		print '<option value="'.$cat_id.'">'.$cat_label.'</option>';
	}
	print '</select>';
	print '<br><span class="opacitymedium" style="font-size:0.85em;">'.$langs->trans("CataflipLinkedCategoryHelp").'</span>';
	print '</td>';
	print '</tr>';

	// Active
	print '<tr class="oddeven">';
	print '<td>'.$langs->trans("CataflipActive").'</td>';
	print '<td><input type="checkbox" name="active" value="1" checked></td>';
	print '</tr>';

	print '</table>';

	print '<div class="center">';
	print '<input class="button button-save" type="submit" value="'.$langs->trans("Save").'">';
	print ' &nbsp; ';
	print '<input class="button button-cancel" type="submit" name="cancel" value="'.$langs->trans("Cancel").'">';
	print '</div>';

	print '</form>';

	print '<br>';
}


// ============================================================
// PAGES LIST
// ============================================================
if ($action != 'create') {
	print '<div class="div-table-responsive-no-min">';

	// Add button
	print '<div class="tabsAction">';
	print '<a class="butAction" href="'.$_SERVER["PHP_SELF"].'?action=create&token='.newToken().'">'.$langs->trans("CataflipAddPage").'</a>';
	print '</div>';
}

// Fetch existing pages
$sql = "SELECT p.rowid, p.page_type, p.label, p.order_num, p.image, p.position, p.fk_category, p.active";
$sql .= " FROM ".MAIN_DB_PREFIX."cataflip_pages as p";
$sql .= " WHERE p.entity = ".((int) $conf->entity);
$sql .= " ORDER BY p.order_num ASC, p.rowid ASC";
$resql = $db->query($sql);

if ($resql) {
	$num = $db->num_rows($resql);

	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td class="center" width="60">'.$langs->trans("CataflipOrder").'</td>';
	print '<td width="120">'.$langs->trans("CataflipPageType").'</td>';
	print '<td>'.$langs->trans("CataflipPageLabel").'</td>';
	print '<td class="center" width="120">'.$langs->trans("CataflipPageImage").'</td>';
	print '<td class="center" width="100">'.$langs->trans("CataflipPagePosition").'</td>';
	print '<td width="130">'.$langs->trans("CataflipPageLinkedCategory").'</td>';
	print '<td class="center" width="50">'.$langs->trans("CataflipActive").'</td>';
	print '<td class="center" width="140">'.$langs->trans("Action").'</td>';
	print '</tr>';

	if ($num > 0) {
		while ($obj = $db->fetch_object($resql)) {
			print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" enctype="multipart/form-data">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="update_page">';
			print '<input type="hidden" name="page_id" value="'.$obj->rowid.'">';

			print '<tr class="oddeven">';

			// Order
			print '<td class="center">';
			print '<input type="number" name="order_num" value="'.$obj->order_num.'" class="flat center" style="width:50px;" min="0">';
			print '</td>';

			// Type
			print '<td>';
			print '<select name="page_type" class="flat" style="max-width:110px;">';
			foreach ($page_types as $val => $label) {
				print '<option value="'.$val.'"'.($obj->page_type == $val ? ' selected' : '').'>'.$label.'</option>';
			}
			print '</select>';
			print '</td>';

			// Label
			print '<td>';
			print '<input type="text" name="label" value="'.dol_escape_htmltag($obj->label).'" class="flat minwidth200">';
			print '</td>';

			// Image
			print '<td class="center">';
			if (!empty($obj->image) && file_exists($upload_dir.'/'.$obj->image)) {
				$img_url = DOL_URL_ROOT.'/document.php?modulepart=cataflip&file=cataflip/pages/'.$obj->image;
				print '<div style="margin-bottom:4px;">';
				print '<img src="'.$img_url.'" style="max-height:40px; max-width:80px; border-radius:3px; border:1px solid #ddd;" alt="Page">';
				print ' <a href="'.$_SERVER["PHP_SELF"].'?action=delete_image&page_id='.$obj->rowid.'&token='.newToken().'" title="'.$langs->trans("Delete").'">';
				print img_picto($langs->trans("Delete"), 'delete', 'style="vertical-align:middle;"');
				print '</a>';
				print '</div>';
			}
			print '<input type="file" name="page_image" accept="image/*,.pdf" style="font-size:0.8em; max-width:110px;">';
			print '</td>';

			// Position
			print '<td class="center">';
			print '<select name="position" class="flat">';
			foreach ($position_options as $val => $label) {
				print '<option value="'.$val.'"'.($obj->position == $val ? ' selected' : '').'>'.$label.'</option>';
			}
			print '</select>';
			print '</td>';

			// Linked category
			print '<td>';
			print '<select name="fk_category" class="flat" style="max-width:120px;">';
			print '<option value="0">-</option>';
			foreach ($categories as $cat_id => $cat_label) {
				print '<option value="'.$cat_id.'"'.($obj->fk_category == $cat_id ? ' selected' : '').'>'.$cat_label.'</option>';
			}
			print '</select>';
			print '</td>';

			// Active
			print '<td class="center">';
			print '<input type="hidden" name="active" value="0">';
			print '<input type="checkbox" name="active" value="1"'.($obj->active ? ' checked' : '').'>';
			print '</td>';

			// Actions
			print '<td class="center nowrap">';
			print '<input type="submit" class="button button-save smallpaddingimp" value="'.$langs->trans("Save").'">';
			print ' ';
			print '<a class="button button-delete smallpaddingimp" href="'.$_SERVER["PHP_SELF"].'?action=delete_page&page_id='.$obj->rowid.'&token='.newToken().'" onclick="return confirm(\''.$langs->trans("CataflipConfirmDelete").'\');">'.$langs->trans("Delete").'</a>';
			print '</td>';

			print '</tr>';
			print '</form>';
		}
	} else {
		print '<tr class="oddeven">';
		print '<td colspan="8" class="center opacitymedium">'.$langs->trans("CataflipNoPages").'</td>';
		print '</tr>';
	}

	print '</table>';
} else {
	dol_print_error($db);
}

if ($action != 'create') {
	print '</div>';
}


// ============================================================
// HELP SECTION
// ============================================================
print '<br>';
print '<div class="info">';
print '<strong>'.$langs->trans("CataflipPagesHelp").'</strong><br><br>';
print $langs->trans("CataflipPagesHelpDesc");
print '</div>';


// Page end
llxFooter();
$db->close();