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
 * \file    core/triggers/interface_99_modCataflip_CataflipTriggers.class.php
 * \ingroup cataflip
 * \brief   Invalidates the public catalog cache (see CataflipCache) whenever a product
 *          or category shown in the catalog is created, modified, deleted, or its
 *          category assignment changes. This just deletes the cache file; the next
 *          public visitor lazily triggers a fresh rebuild (see public/index.php).
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/cataflip/class/CataflipCache.class.php';


/**
 *  Class of triggers for Cataflip module
 */
class InterfaceCataflipTriggers extends DolibarrTriggers
{
	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = "cataflip";
		$this->description = "Invalidates the Cataflip public catalog cache when a product or category changes.";
		// 'development', 'experimental', 'dolibarr' or version
		$this->version = 'development';
		$this->picto = 'cataflip@cataflip';
	}

	/**
	 * Actions that require the public catalog cache to be rebuilt: product data shown
	 * in the catalog, and category create/delete/rename/link-unlink (categories drive
	 * which products appear and how they're grouped).
	 *
	 * @var string[]
	 */
	protected $cacheInvalidatingActions = array(
		'PRODUCT_CREATE',
		'PRODUCT_MODIFY',
		'PRODUCT_DELETE',
		'CATEGORY_CREATE',
		'CATEGORY_MODIFY',
		'CATEGORY_DELETE',
		'CATEGORY_LINK',
		'CATEGORY_UNLINK',
	);

	/**
	 * Trigger name
	 *
	 * @return string Name of trigger file
	 */
	public function getName()
	{
		return $this->name;
	}

	/**
	 * Trigger description
	 *
	 * @return string Description of trigger file
	 */
	public function getDesc()
	{
		return $this->description;
	}


	/**
	 * Function called when a Dolibarrr business event is done.
	 * All functions "runTrigger" are triggered if file
	 * is inside directory core/triggers
	 *
	 * @param string 		$action 	Event action code
	 * @param CommonObject 	$object 	Object
	 * @param User 			$user 		Object user
	 * @param Translate 	$langs 		Object langs
	 * @param Conf 			$conf 		Object conf
	 * @return int              		Return integer <0 if KO, 0 if no triggered ran, >0 if OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('cataflip')) {
			return 0; // If module is not enabled, we do nothing
		}

		if (!in_array($action, $this->cacheInvalidatingActions)) {
			return 0;
		}

		$cache = new CataflipCache($conf->cataflip->multidir_output[$conf->entity], $conf->entity);
		$cache->purge();

		// The public catalog also caches a separate "with prices" rendering (?price=1);
		// purge that variant too so a stale priced cache doesn't linger.
		$cache_price = new CataflipCache($conf->cataflip->multidir_output[$conf->entity], $conf->entity, null, 'price');
		$cache_price->purge();

		dol_syslog("Trigger '".$this->name."' purged Cataflip public catalog cache for action '".$action."'");

		return 1;
	}
}
