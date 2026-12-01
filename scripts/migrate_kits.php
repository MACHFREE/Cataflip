<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/scripts/migrate_kits.php
 * \brief   CLI. Creates llx_cataflip_group if missing and copies the existing Dolibarr kits
 *          (llx_product_association) into it. Read-only on the kits. Safe to run again.
 *
 * Usage: php scripts/migrate_kits.php [entity]
 */

if (php_sapi_name() !== 'cli') {
	die("CLI only\n");
}

define('NOREQUIREUSER', '1');
define('NOREQUIRESOC', '1');
define('NOREQUIRETRAN', '1');
define('NOLOGIN', '1');
define('NOCSRFCHECK', '1');

$master = dirname(__FILE__).'/../../../master.inc.php';
if (!is_file($master)) {
	die("master.inc.php not found\n");
}
require_once $master;
require_once dirname(__FILE__).'/../class/CataflipGroup.class.php';
require_once dirname(__FILE__).'/../class/CataflipCache.class.php';

global $db, $conf;

$entity = isset($argv[1]) ? (int) $argv[1] : (int) $conf->entity;
$conf->entity = $entity;

$group = new CataflipGroup($db, $entity);
if (!$group->ensureTable()) {
	die("Could not create llx_cataflip_group: ".$db->lasterror()."\n");
}

$result = $group->migrateFromKits();
if ($result === false) {
	die("Migration failed: ".$db->lasterror()."\n");
}
list($copied, $skipped) = $result;
echo "Kits copied: $copied, skipped (already there or breaking the one-level rule): $skipped\n";

if (!empty($conf->cataflip->multidir_output[$entity])) {
	(new CataflipCache($conf->cataflip->multidir_output[$entity], $entity))->purge();
	echo "Public catalog cache purged\n";
}
