<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/class/CataflipPriceLink.class.php
 * \ingroup cataflip
 * \brief   Named, individually expiring/revocable links (?pl=<token>) that show the
 *          public catalog with prices. View only: they grant nothing else.
 */

class CataflipPriceLink
{
	/** @var DoliDB */
	protected $db;

	/** @var int */
	protected $entity;

	/**
	 * @param DoliDB $db     Database handler
	 * @param int    $entity Entity id
	 */
	public function __construct($db, $entity)
	{
		$this->db = $db;
		$this->entity = (int) $entity;
	}

	/**
	 * Create the table if the module was installed before it existed (admin side only;
	 * enabling the module on a fresh install creates it from sql/).
	 *
	 * @return bool
	 */
	public function ensureTable()
	{
		$sql = "CREATE TABLE IF NOT EXISTS ".MAIN_DB_PREFIX."cataflip_pricelink("
			." rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,"
			." entity integer DEFAULT 1 NOT NULL,"
			." token varchar(64) NOT NULL,"
			." label varchar(255) NOT NULL,"
			." date_expire datetime NOT NULL,"
			." status integer DEFAULT 1 NOT NULL,"
			." hits integer DEFAULT 0 NOT NULL,"
			." last_access datetime DEFAULT NULL,"
			." date_creation datetime NOT NULL,"
			." fk_user_creat integer NOT NULL,"
			." UNIQUE INDEX uk_cataflip_pricelink_token (token),"
			." INDEX idx_cataflip_pricelink_entity (entity)"
			.") ENGINE=innodb";
		return (bool) $this->db->query($sql);
	}

	/**
	 * @param string $label    Who/what the link is for
	 * @param int    $expire   Expiry as unix timestamp (must be in the future)
	 * @param int    $fk_user  Creating user id
	 * @return string|false Raw token, or false on failure
	 */
	public function create($label, $expire, $fk_user)
	{
		$label = trim($label);
		if ($label === '' || $expire <= dol_now()) {
			return false;
		}
		$token = bin2hex(random_bytes(16));
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."cataflip_pricelink (entity, token, label, date_expire, status, date_creation, fk_user_creat)"
			." VALUES (".$this->entity.", '".$this->db->escape($token)."', '".$this->db->escape(dol_substr($label, 0, 255))."',"
			." '".$this->db->idate($expire)."', 1, '".$this->db->idate(dol_now())."', ".((int) $fk_user).")";
		return $this->db->query($sql) ? $token : false;
	}

	/**
	 * Check a token from the public URL and, if valid, count the visit.
	 *
	 * @param string $token Raw token
	 * @return bool True when it exists, is active and not expired
	 */
	public function validate($token)
	{
		if (!preg_match('/^[a-f0-9]{32}$/', (string) $token)) {
			return false;
		}
		$now = $this->db->idate(dol_now());
		$resql = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."cataflip_pricelink"
			." WHERE entity = ".$this->entity." AND token = '".$this->db->escape($token)."'"
			." AND status = 1 AND date_expire > '".$now."'");
		if (!$resql || !($obj = $this->db->fetch_object($resql))) {
			return false;
		}
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."cataflip_pricelink SET hits = hits + 1, last_access = '".$now."'"
			." WHERE rowid = ".((int) $obj->rowid));
		return true;
	}

	/**
	 * @return array List of link rows (objects), newest first
	 */
	public function fetchAll()
	{
		$rows = array();
		$resql = $this->db->query("SELECT rowid, token, label, date_expire, status, hits, last_access, date_creation"
			." FROM ".MAIN_DB_PREFIX."cataflip_pricelink WHERE entity = ".$this->entity." ORDER BY rowid DESC");
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$obj->date_expire = $this->db->jdate($obj->date_expire);
				$obj->last_access = $obj->last_access ? $this->db->jdate($obj->last_access) : null;
				$obj->date_creation = $this->db->jdate($obj->date_creation);
				$rows[] = $obj;
			}
		}
		return $rows;
	}

	/**
	 * @param int $id Link rowid
	 * @return bool
	 */
	public function revoke($id)
	{
		return $this->setStatus($id, 0);
	}

	/**
	 * Set a new expiry; also re-activates a revoked link.
	 *
	 * @param int $id     Link rowid
	 * @param int $expire New expiry (unix timestamp, in the future)
	 * @return bool
	 */
	public function renew($id, $expire)
	{
		if ($expire <= dol_now()) {
			return false;
		}
		return (bool) $this->db->query("UPDATE ".MAIN_DB_PREFIX."cataflip_pricelink SET status = 1, date_expire = '".$this->db->idate($expire)."'"
			." WHERE rowid = ".((int) $id)." AND entity = ".$this->entity);
	}

	/**
	 * @param int $id Link rowid
	 * @return bool
	 */
	public function delete($id)
	{
		return (bool) $this->db->query("DELETE FROM ".MAIN_DB_PREFIX."cataflip_pricelink WHERE rowid = ".((int) $id)." AND entity = ".$this->entity);
	}

	protected function setStatus($id, $status)
	{
		return (bool) $this->db->query("UPDATE ".MAIN_DB_PREFIX."cataflip_pricelink SET status = ".((int) $status)
			." WHERE rowid = ".((int) $id)." AND entity = ".$this->entity);
	}
}
