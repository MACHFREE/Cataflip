<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/class/CataflipGroup.class.php
 * \ingroup cataflip
 * \brief   Catalog grouping (parent product + children/variants). Own table, so it
 *          never touches Dolibarr kits or stock.
 */

class CataflipGroup
{
	/** @var DoliDB */
	protected $db;

	/** @var int */
	protected $entity;

	/** @var string Last error code (see add()) */
	public $error = '';

	/**
	 * @param DoliDB $db     Database handler
	 * @param int    $entity Entity id (defaults to the current one)
	 */
	public function __construct($db, $entity = null)
	{
		global $conf;

		$this->db = $db;
		$this->entity = (int) ($entity === null ? $conf->entity : $entity);
	}

	/**
	 * Number shown in the product tab badge (called by Dolibarr's tab system).
	 *
	 * @param int $product_id Product id
	 * @return int Products grouped under it (when it is a parent) or groups it belongs to (when it is a child)
	 */
	public function nbForTab($product_id)
	{
		$id = (int) $product_id;
		return $this->count("(fk_product_parent = ".$id." OR fk_product_child = ".$id.")");
	}

	/**
	 * Create the table if the module was installed before it existed.
	 *
	 * @return bool
	 */
	public function ensureTable()
	{
		$sql = "CREATE TABLE IF NOT EXISTS ".MAIN_DB_PREFIX."cataflip_group("
			." rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,"
			." entity integer DEFAULT 1 NOT NULL,"
			." fk_product_parent integer NOT NULL,"
			." fk_product_child integer NOT NULL,"
			." rang integer DEFAULT 0 NOT NULL,"
			." date_creation datetime NOT NULL,"
			." fk_user_creat integer DEFAULT NULL,"
			." UNIQUE INDEX uk_cataflip_group_pair (entity, fk_product_parent, fk_product_child),"
			." INDEX idx_cataflip_group_parent (fk_product_parent),"
			." INDEX idx_cataflip_group_child (fk_product_child)"
			.") ENGINE=innodb";
		return (bool) $this->db->query($sql);
	}

	/**
	 * Children of a parent product, in catalog order.
	 *
	 * @param int $parent_id Parent product id
	 * @return array Rows: child_id, ref, label, price_ttc, tosell, rang
	 */
	public function getChildren($parent_id)
	{
		$rows = array();
		$sql = "SELECT p.rowid as child_id, p.ref, p.label, p.price_ttc, p.tosell, g.rang"
			." FROM ".MAIN_DB_PREFIX."cataflip_group as g"
			." INNER JOIN ".MAIN_DB_PREFIX."product as p ON p.rowid = g.fk_product_child"
			." WHERE g.entity = ".$this->entity." AND g.fk_product_parent = ".((int) $parent_id)
			." ORDER BY g.rang ASC, p.label ASC";
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$rows[] = $obj;
			}
		}
		return $rows;
	}

	/**
	 * Groups a product belongs to as a child.
	 *
	 * @param int $child_id Child product id
	 * @return array Rows: parent_id, ref, label
	 */
	public function getParents($child_id)
	{
		$rows = array();
		$sql = "SELECT p.rowid as parent_id, p.ref, p.label"
			." FROM ".MAIN_DB_PREFIX."cataflip_group as g"
			." INNER JOIN ".MAIN_DB_PREFIX."product as p ON p.rowid = g.fk_product_parent"
			." WHERE g.entity = ".$this->entity." AND g.fk_product_child = ".((int) $child_id)
			." ORDER BY p.label ASC";
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$rows[] = $obj;
			}
		}
		return $rows;
	}

	/**
	 * @param int $product_id Product id
	 * @return bool True when the product is a child in any group
	 */
	public function isChild($product_id)
	{
		return $this->count("fk_product_child = ".((int) $product_id)) > 0;
	}

	/**
	 * @param int $product_id Product id
	 * @return bool True when the product has children
	 */
	public function isParent($product_id)
	{
		return $this->count("fk_product_parent = ".((int) $product_id)) > 0;
	}

	/**
	 * Add a child to a parent. The catalog renders one level only, so a product
	 * cannot be both parent and child.
	 *
	 * @param int $parent_id Parent product id
	 * @param int $child_id  Child product id
	 * @param int $fk_user   Creating user id
	 * @return bool False on failure; $this->error then holds a code:
	 *              Invalid | SameProduct | ChildIsParent | ParentIsChild | Exists | Sql
	 */
	public function add($parent_id, $child_id, $fk_user = 0)
	{
		$parent_id = (int) $parent_id;
		$child_id = (int) $child_id;
		$this->error = '';

		if ($parent_id <= 0 || $child_id <= 0) {
			$this->error = 'Invalid';
		} elseif ($parent_id == $child_id) {
			$this->error = 'SameProduct';
		} elseif ($this->isParent($child_id)) {
			$this->error = 'ChildIsParent';
		} elseif ($this->isChild($parent_id)) {
			$this->error = 'ParentIsChild';
		} elseif ($this->count("fk_product_parent = ".$parent_id." AND fk_product_child = ".$child_id) > 0) {
			$this->error = 'Exists';
		}
		if ($this->error !== '') {
			return false;
		}

		$sql = "INSERT INTO ".MAIN_DB_PREFIX."cataflip_group (entity, fk_product_parent, fk_product_child, rang, date_creation, fk_user_creat)"
			." SELECT ".$this->entity.", ".$parent_id.", ".$child_id.", COALESCE(MAX(rang), 0) + 1, '".$this->db->idate(dol_now())."', ".((int) $fk_user)
			." FROM ".MAIN_DB_PREFIX."cataflip_group WHERE entity = ".$this->entity." AND fk_product_parent = ".$parent_id;
		if (!$this->db->query($sql)) {
			$this->error = 'Sql';
			return false;
		}
		return true;
	}

	/**
	 * @param int $parent_id Parent product id
	 * @param int $child_id  Child product id
	 * @return bool
	 */
	public function remove($parent_id, $child_id)
	{
		return (bool) $this->db->query("DELETE FROM ".MAIN_DB_PREFIX."cataflip_group WHERE entity = ".$this->entity
			." AND fk_product_parent = ".((int) $parent_id)." AND fk_product_child = ".((int) $child_id));
	}

	/**
	 * Copy the existing Dolibarr kits (llx_product_association) into this table.
	 * Read-only on the kits: nothing in Dolibarr is modified. Safe to run again
	 * (existing pairs are skipped). Pairs that would break the one-level rule are skipped.
	 *
	 * @return array|false array(copied, skipped) or false on SQL error
	 */
	public function migrateFromKits()
	{
		$resql = $this->db->query("SELECT pa.fk_product_pere as parent_id, pa.fk_product_fils as child_id, pa.rang"
			." FROM ".MAIN_DB_PREFIX."product_association as pa"
			." INNER JOIN ".MAIN_DB_PREFIX."product as pp ON pp.rowid = pa.fk_product_pere"
			." WHERE pp.entity IN (".getEntity('product').") ORDER BY pa.fk_product_pere, pa.rang, pa.fk_product_fils");
		if (!$resql) {
			return false;
		}
		$copied = 0;
		$skipped = 0;
		while ($obj = $this->db->fetch_object($resql)) {
			$already = $this->count("fk_product_parent = ".((int) $obj->parent_id)." AND fk_product_child = ".((int) $obj->child_id)) > 0;
			if ($already || !$this->add($obj->parent_id, $obj->child_id, 0)) {
				$skipped++;
			} else {
				$copied++;
			}
		}
		return array($copied, $skipped);
	}

	/**
	 * Counts for the migration screen.
	 *
	 * @return array kits (Dolibarr kit rows), copied (rows in this table), pending (kits not copied yet),
	 *               deletable (kits already copied that can be removed from Dolibarr)
	 */
	public function kitStats()
	{
		$out = array('kits' => 0, 'copied' => 0, 'pending' => 0, 'deletable' => 0);
		$resql = $this->db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."product_association");
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			$out['kits'] = (int) $obj->nb;
		}
		$out['copied'] = $this->count("1 = 1");
		$resql = $this->db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."product_association as pa"
			." INNER JOIN ".MAIN_DB_PREFIX."cataflip_group as g ON g.fk_product_parent = pa.fk_product_pere"
			." AND g.fk_product_child = pa.fk_product_fils AND g.entity = ".$this->entity);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			$out['deletable'] = (int) $obj->nb;
		}
		$out['pending'] = max(0, $out['kits'] - $out['deletable']);
		return $out;
	}

	/**
	 * Delete from Dolibarr kits (llx_product_association) ONLY the relations already
	 * copied to this table, so the kit stops moving stock. Kits not copied are kept.
	 *
	 * @return int|false Number of kit relations deleted, false on SQL error
	 */
	public function deleteCopiedKits()
	{
		$sql = "DELETE pa FROM ".MAIN_DB_PREFIX."product_association as pa"
			." INNER JOIN ".MAIN_DB_PREFIX."cataflip_group as g ON g.fk_product_parent = pa.fk_product_pere"
			." AND g.fk_product_child = pa.fk_product_fils AND g.entity = ".$this->entity;
		$resql = $this->db->query($sql);
		if (!$resql) {
			return false;
		}
		return (int) $this->db->affected_rows($resql);
	}

	/**
	 * @param string $where SQL condition (already sanitized)
	 * @return int
	 */
	protected function count($where)
	{
		$resql = $this->db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."cataflip_group WHERE entity = ".$this->entity." AND ".$where);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			return (int) $obj->nb;
		}
		return 0;
	}
}
