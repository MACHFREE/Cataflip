<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/class/cataflipgenerator.class.php
 * \ingroup cataflip
 * \brief   Engine that assembles the catalog pages from Dolibarr data.
 */
// Put here all includes required by your class file
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
//require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
//require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';

/**
 * Class for Cataflip
 */
class CataflipGenerator extends CommonObject


//class CataflipGenerator
{
	/** @var DoliDB Database handler */
	public $db;

	/** @var int Entity */
	public $entity;

	/** @var string Upload base directory */
	public $upload_dir;

	/** @var string URL base for images */
	public $url_base;

	/** @var array Catalog pages in order */
	public $pages = array();

	/** @var string Catalog title */
	public $catalog_title;

	/** @var string Catalog logo filename */
	public $catalog_logo;

	/** @var string Catalog logo water filename */
	public $catalog_logo_water;

	/** @var int Products per page default */
	public $products_per_page;

	/** @var string Contact info */
	public $contact_info;

	/** @var string Error message */
	public $error;

	/** @var bool True when generating the anonymous public catalog (no Dolibarr session/rights available) */
	public $public;

	/** @var bool True to include price/unit badges when building product data. False renders badges with the unit only
	 *             (public/print_catalog_1.php and public/index.php default; opt into prices with GET price=1|yes). */
	public $show_prices;

	/** @var array Cache of fk_unit => short_label, to avoid re-querying llx_c_units per product */
	protected $unit_label_cache = array();


	/**
	 * Constructor
	 *
	 * @param DoliDB $db           Database handler
	 * @param bool   $public       True when rendering for the anonymous public catalog (public/index.php).
	 *                             Image URLs are then built against the public image proxy instead of
	 *                             document.php, since document.php always requires $user->rights.
	 * @param bool   $show_prices  False renders the badges with the unit only (no price);
	 *                             true adds the price to each badge.
	 */
	public function __construct($db, $public = false, $show_prices = true)
	{
		global $conf;

		$this->db = $db;
		$this->entity = $conf->entity;
		$this->public = (bool) $public;
		$this->show_prices = (bool) $show_prices;
		$this->upload_dir = $conf->cataflip->multidir_output[$conf->entity];
		$this->url_base = DOL_URL_ROOT.'/document.php?modulepart=cataflip&file=';

		// Load general config
		$this->catalog_title = getDolGlobalString('CATAFLIP_CATALOG_TITLE', 'Catálogo');
		$this->catalog_logo = getDolGlobalString('CATAFLIP_CATALOG_LOGO', '');
		$this->catalog_logo_water = getDolGlobalString('CATAFLIP_CATALOG_LOGO_WATER', '');
		$this->products_per_page = (int) getDolGlobalString('CATAFLIP_PRODUCTS_PER_PAGE', '6');
		$this->contact_info = getDolGlobalString('CATAFLIP_CONTACT_INFO', '');
	}


	/**
	 * Generate all catalog pages in order
	 *
	 * @return int Number of pages generated, -1 on error
	 */
	public function generate()
	{
		$this->pages = array();

		// 1. Static pages with position "before"
		$pages_before = $this->getStaticPages('before');
		foreach ($pages_before as $page) {
			$this->pages[] = array(
				'type' => 'static',
				'data' => $page,
			);
		}

		// 2. Categories with their products and separators
		$categories = $this->getActiveCategories();
		foreach ($categories as $cat) {
		    // Separator page (parent category)
		    $this->pages[] = array(
		        'type' => 'separator',
		        'data' => $cat,
		    );

		    // Get subcategories
		    $subcategories = $this->getSubcategoriesData($cat['id']);
		    $layout = $cat['layout'];
		    $ppp = $this->getProductsPerPage($layout);

		    if (!empty($subcategories)) {
		        // Group products by subcategory
		        foreach ($subcategories as $subcat) {
		            $products = $this->getProductsBySubcategory($subcat['id']);

		            if (!empty($products)) {
		                // Create category data with subcategory label for the header
		                $cat_with_subcat = $cat;
		                $cat_with_subcat['subcategory_label'] = $subcat['label'];

		            $chunks = $this->chunkProductsWithParents($products, $ppp);
					foreach ($chunks as $chunk) {
		                    $this->pages[] = array(
		                        'type' => ($layout == 'detail') ? 'products_detail' : 'products_grid',
		                        'data' => array(
		                            'category' => $cat_with_subcat,
		                            'products' => $chunk,
		                            'layout' => $layout,
		                        ),
		                    );
		                }
		            }
		        }
		    } else {
		        // No subcategories, show products directly from parent
		        $products = $this->getProductsBySubcategory($cat['id']);
		        if (!empty($products)) {
		            $chunks = $this->chunkProductsWithParents($products, $ppp);
		            foreach ($chunks as $chunk) {
		                $this->pages[] = array(
		                    'type' => ($layout == 'detail') ? 'products_detail' : 'products_grid',
		                    'data' => array(
		                        'category' => $cat,
		                        'products' => $chunk,
		                        'layout' => $layout,
		                    ),
		                );
		            }
		        }
		    }

		    // Static pages linked to this category
		    $linked_pages = $this->getLinkedPages($cat['id']);
		    foreach ($linked_pages as $page) {
		        $this->pages[] = array(
		            'type' => 'static',
		            'data' => $page,
		        );
		    }
		}

		// 3. Static pages with position "after"
		$pages_after = $this->getStaticPages('after');
		foreach ($pages_after as $page) {
			$this->pages[] = array(
				'type' => 'static',
				'data' => $page,
			);
		}

		return count($this->pages);
	}


	/**
	 * Get active categories ordered by order_num
	 *
	 * @return array Categories with config
	 */
	public function getActiveCategories()
	{
		$categories = array();

		$sql = "SELECT c.rowid, c.label, c.color, c.description,";
		$sql .= " cc.order_num, cc.layout, cc.separator_image, cc.header_image, cc.header_color_text, cc.footer_image, cc.active";
		$sql .= " FROM ".MAIN_DB_PREFIX."categorie as c";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."cataflip_category as cc ON cc.fk_category = c.rowid";
		$sql .= " WHERE c.type = 0";
		$sql .= " AND c.fk_parent = 0";
		$sql .= " AND c.entity IN (".getEntity('categorie').")";
		$sql .= " AND cc.entity = ".((int) $this->entity);
		$sql .= " AND cc.active = 1";
		$sql .= " ORDER BY cc.order_num ASC, c.label ASC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				// Get subcategories
				$subcats = $this->getSubcategories($obj->rowid);

				$categories[] = array(
					'id' => $obj->rowid,
					'label' => $obj->label,
					'color' => $obj->color ? $obj->color : 'cccccc',
					'description' => $obj->description,
					'order_num' => $obj->order_num,
					'layout' => $obj->layout ? $obj->layout : 'grid-6',
					'separator_image' => $obj->separator_image,
					'header_image' => $obj->header_image,
					'header_color_text' => $obj->header_color_text,
					'footer_image' => $obj->footer_image,
					'subcategories' => $subcats,
				);
			}
		}

		return $categories;
	}


	/**
	 * Get subcategories of a parent category
	 *
	 * @param int $parent_id Parent category ID
	 * @return array Subcategory names
	 */
	public function getSubcategories($parent_id)
	{
		$subcats = array();

		$sql = "SELECT c.label FROM ".MAIN_DB_PREFIX."categorie as c";
		$sql .= " WHERE c.fk_parent = ".((int) $parent_id);
		$sql .= " AND c.type = 0";
		$sql .= " ORDER BY c.label ASC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$subcats[] = $obj->label;
			}
		}

		return $subcats;
	}


	/**
	 * Get products for a category (including subcategories), only tosell=1
	 *
	 * @param int $category_id Category ID
	 * @return array Products data
	 */
	public function getProductsByCategory($category_id)
	{
		$products = array();

		// Get all category IDs (parent + children)
		$cat_ids = array($category_id);
		$sql_children = "SELECT rowid FROM ".MAIN_DB_PREFIX."categorie";
		$sql_children .= " WHERE fk_parent = ".((int) $category_id)." AND type = 0";
		$resql_children = $this->db->query($sql_children);
		if ($resql_children) {
			while ($obj_child = $this->db->fetch_object($resql_children)) {
				$cat_ids[] = $obj_child->rowid;
			}
		}

		$sql = "SELECT DISTINCT p.rowid, p.ref, p.label, p.description, p.price, p.price_ttc,";
		$sql .= " p.tosell, p.tobuy, p.fk_product_type, p.weight, p.length, p.surface, p.volume";
		$sql .= " FROM ".MAIN_DB_PREFIX."product as p";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."categorie_product as cp ON cp.fk_product = p.rowid";
		$sql .= " WHERE cp.fk_categorie IN (".implode(',', array_map('intval', $cat_ids)).")";
		$sql .= " AND p.tosell = 1";
		$sql .= " AND p.entity IN (".getEntity('product').")";
		$sql .= " ORDER BY p.ref ASC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				// Get product image
				$image = $this->getProductImage($obj->rowid, $obj->ref);

				$products[] = array(
					'id' => $obj->rowid,
					'ref' => $obj->ref,
					'label' => $obj->label,
					'description' => $obj->description,
					'price' => $obj->price,
					'price_ttc' => $obj->price_ttc,
					'image' => $image,
					'weight' => $obj->weight,
					'length' => $obj->length,
				);
			}
		}

		return $products;
	}


	/**
	 * Build the URL for a catalog image, using the public image proxy (no login
	 * required) when generating the public catalog, or document.php otherwise.
	 *
	 * In public mode the URL is a plain relative reference ('image.php?...', no host,
	 * no leading slash), on purpose: image.php always lives in the same public/ folder
	 * as index.php, so a relative URL resolves correctly whether the catalog is reached
	 * through the ERP domain or through a masking subdomain whose document root points
	 * straight at public/. DOL_URL_ROOT is computed from $_SERVER paths and gets it wrong
	 * in that second case (it doesn't know about the alias), which is what breaks images.
	 *
	 * @param string $type   'product' or 'page' (any cataflip module asset: pages, separators, logo_water...)
	 * @param string $file   Path of the file relative to the module dir (e.g. 'REF/photo.jpg' or 'cataflip/pages/x.jpg')
	 * @param int    $entity Entity id (product images only), defaults to current entity
	 * @return string Image URL
	 */
	public function imgUrl($type, $file, $entity = null)
	{
		if ($type == 'product') {
			$entity = ($entity !== null) ? $entity : $this->entity;
			if ($this->public) {
				return 'image.php?type=product&entity='.((int) $entity).'&file='.urlencode($file);
			}
			return DOL_URL_ROOT.'/document.php?modulepart=product&entity='.((int) $entity).'&file='.urlencode($file);
		}

		// Generic cataflip module asset (pages, separators, logo_water, ...)
		if ($this->public) {
			return 'image.php?type=page&file='.urlencode($file);
		}
		return DOL_URL_ROOT.'/document.php?modulepart=cataflip&file='.urlencode($file);
	}


	/** @var string 1x1 transparent GIF used as the placeholder src for lazily-loaded page images */
	const LAZY_IMG_PLACEHOLDER = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==';

	/**
	 * Build src/data-src/class attributes for a page image that must NOT be fetched
	 * by the browser until the flipbook JS explicitly resolves it (index.php and
	 * cataflipindex.php only ever load images for the page(s) actually being viewed,
	 * a handful at a time, instead of every product photo in the whole catalog up
	 * front — with catalogs running into the hundreds of pages that was downloading
	 * hundreds of MB on first paint). Never use this for the PDF render path
	 * (renderPageForPDF / *_pdf.tpl.php): PDF generation has no JS pass to resolve
	 * data-src, it needs the real src immediately.
	 *
	 * @param string $url Real image URL (already built via imgUrl())
	 * @return string HTML attribute fragment to place inside an <img> tag
	 */
	public function lazyImgAttr($url)
	{
		return 'src="'.self::LAZY_IMG_PLACEHOLDER.'" data-src="'.$url.'" class="cataflip-lazy-img"';
	}


	/**
	 * Get main image for a product
	 *
	 * @param int    $product_id Product ID
	 * @param string $ref        Product reference
	 * @return string Image URL or empty
	 */
	public function getProductImage($product_id, $ref)
	{
		global $conf;

		$dir = $conf->product->multidir_output[$this->entity].'/'.$ref;
		if (!is_dir($dir)) {
			return '';
		}

		$extensions = array('jpg', 'jpeg', 'png', 'gif', 'webp');
		$handle = @opendir($dir);
		$latestFile = '';
		$latestMtime = -1;
		if ($handle) {
			while (($file = readdir($handle)) !== false) {
				if ($file == '.' || $file == '..') continue;
				// Skip thumbnails
				if (strpos($file, '_small') !== false || strpos($file, '_mini') !== false) continue;
				$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
				if (in_array($ext, $extensions)) {
					$mtime = filemtime($dir.'/'.$file);
					if ($mtime > $latestMtime) {
						$latestMtime = $mtime;
						$latestFile = $file;
					}
				}
			}
			closedir($handle);
		}

		if ($latestFile !== '') {
			return $this->imgUrl('product', $ref.'/'.$latestFile);
		}

		return '';
	}


	/**
	 * Get static pages by position (before/after), excluding linked ones
	 *
	 * @param string $position Position: 'before' or 'after'
	 * @return array Pages data
	 */
	public function getStaticPages($position)
	{
		$pages = array();

		$sql = "SELECT p.rowid, p.page_type, p.label, p.order_num, p.image, p.position, p.fk_category";
		$sql .= " FROM ".MAIN_DB_PREFIX."cataflip_pages as p";
		$sql .= " WHERE p.entity = ".((int) $this->entity);
		$sql .= " AND p.active = 1";
		$sql .= " AND p.position = '".$this->db->escape($position)."'";
		$sql .= " AND (p.fk_category IS NULL OR p.fk_category = 0)";
		$sql .= " ORDER BY p.order_num ASC, p.rowid ASC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$pages[] = array(
					'id' => $obj->rowid,
					'type' => $obj->page_type,
					'label' => $obj->label,
					'order_num' => $obj->order_num,
					'image' => $obj->image,
					'image_url' => !empty($obj->image) ? $this->imgUrl('page', 'cataflip/pages/'.$obj->image) : '',
				);
			}
		}

		return $pages;
	}


	/**
	 * Get static pages linked to a specific category
	 *
	 * @param int $category_id Category ID
	 * @return array Pages data
	 */
	public function getLinkedPages($category_id)
	{
		$pages = array();

		$sql = "SELECT p.rowid, p.page_type, p.label, p.order_num, p.image, p.position, p.fk_category";
		$sql .= " FROM ".MAIN_DB_PREFIX."cataflip_pages as p";
		$sql .= " WHERE p.entity = ".((int) $this->entity);
		$sql .= " AND p.active = 1";
		$sql .= " AND p.fk_category = ".((int) $category_id);
		$sql .= " ORDER BY p.order_num ASC, p.rowid ASC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$pages[] = array(
					'id' => $obj->rowid,
					'type' => $obj->page_type,
					'label' => $obj->label,
					'order_num' => $obj->order_num,
					'image' => $obj->image,
					'image_url' => !empty($obj->image) ? $this->imgUrl('page', 'cataflip/pages/'.$obj->image) : '',
				);
			}
		}

		return $pages;
	}


	/**
	 * Get number of products per page based on layout
	 *
	 * @param string $layout Layout type
	 * @return int Products per page
	 */
	public function getProductsPerPage($layout)
	{
		switch ($layout) {
			case 'grid-4':
				return 4;
			case 'grid-8':
				return 8;
			case 'detail':
				return 2;
			case 'grid-6':
			default:
				return $this->products_per_page > 0 ? $this->products_per_page : 6;
		}
	}


	/**
	 * Render a single page to HTML using templates
	 *
	 * @param array  $page     Page data from $this->pages
	 * @param int    $page_num Page number
	 * @return string HTML content
	 */
	public function renderPage($page, $page_num = 0)
	{
		$type = $page['type'];
		$data = $page['data'];

		// Template path
		$tpl_dir = dirname(__FILE__).'/../tpl/';

		ob_start();

		switch ($type) {
			case 'static':
				$static_page = $data;
				$catalog_title = $this->catalog_title;
				include $tpl_dir.'page_static.tpl.php';
				break;

			case 'separator':
				$category = $data;
				$catalog_title = $this->catalog_title;
				include $tpl_dir.'page_separator.tpl.php';
				break;

			case 'products_grid':
				$category = $data['category'];
				$products = $data['products'];
				$layout = $data['layout'];
				$contact_info = $this->contact_info;
				include $tpl_dir.'page_products_grid.tpl.php';
				break;

			case 'products_detail':
				$category = $data['category'];
				$products = $data['products'];
				$contact_info = $this->contact_info;
				include $tpl_dir.'page_products_detail.tpl.php';
				break;
		}

		return ob_get_clean();
	}


	/**
	 * Render full catalog HTML for flipbook
	 *
	 * @return string Complete HTML with all pages
	 */
	public function renderFullCatalog()
	{
		if (empty($this->pages)) {
			$this->generate();
		}

		$html = '';
		$page_num = 1;
		foreach ($this->pages as $page) {
			$html .= '<div class="cataflip-page" data-page="'.$page_num.'">';
			$html .= $this->renderPage($page, $page_num);
			$html .= '</div>';
			$page_num++;
		}

		return $html;
	}


	/**
	 * Get catalog summary stats
	 *
	 * @return array Stats
	 */
	public function getStats()
	{
		$stats = array(
			'categories' => 0,
			'products' => 0,
			'static_pages' => 0,
			'total_pages' => 0,
		);

		// Active categories
		$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."cataflip_category";
		$sql .= " WHERE entity = ".((int) $this->entity)." AND active = 1";
		$resql = $this->db->query($sql);
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$stats['categories'] = $obj->nb;
		}

		// Total products in active categories
		$sql = "SELECT COUNT(DISTINCT cp.fk_product) as nb";
		$sql .= " FROM ".MAIN_DB_PREFIX."categorie_product as cp";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."product as p ON p.rowid = cp.fk_product";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."cataflip_category as cc ON cc.fk_category = cp.fk_categorie";
		$sql .= " WHERE cc.entity = ".((int) $this->entity);
		$sql .= " AND cc.active = 1";
		$sql .= " AND p.tosell = 1";
		$resql = $this->db->query($sql);
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$stats['products'] = $obj->nb;
		}

		// Active static pages
		$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."cataflip_pages";
		$sql .= " WHERE entity = ".((int) $this->entity)." AND active = 1";
		$resql = $this->db->query($sql);
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$stats['static_pages'] = $obj->nb;
		}

		// Generate to count total pages
		if (empty($this->pages)) {
			$this->generate();
		}
		$stats['total_pages'] = count($this->pages);

		return $stats;
	}



	/**
	 * Get subcategories with full data, ordered alphabetically
	 *
	 * @param int $parent_id Parent category ID
	 * @return array Subcategories data
	 */
	public function getSubcategoriesData($parent_id)
	{
	    $subcats = array();

	    $sql = "SELECT c.rowid, c.label, c.color, c.description";
	    $sql .= " FROM ".MAIN_DB_PREFIX."categorie as c";
	    $sql .= " WHERE c.fk_parent = ".((int) $parent_id);
	    $sql .= " AND c.type = 0";
	    $sql .= " ORDER BY c.label ASC";

	    $resql = $this->db->query($sql);
	    if ($resql) {
	        while ($obj = $this->db->fetch_object($resql)) {
	            $subcats[] = array(
	                'id' => $obj->rowid,
	                'label' => $obj->label,
	                'color' => $obj->color,
	                'description' => $obj->description,
	            );
	        }
	    }

	    return $subcats;
	}


	/**
	 * Get products for a specific category only (not children), ordered by label
	 *
	 * @param int $category_id Category ID
	 * @return array Products data
	 */
	public function getProductsBySubcategory($category_id)
	{
	    $products = array();
	    $child_ids = array(); // IDs of child products to exclude

	    // First pass: get all child product IDs in this category
	    $sql_children = "SELECT DISTINCT pa.fk_product_child as fk_product_fils";
	    $sql_children .= " FROM ".MAIN_DB_PREFIX."cataflip_group as pa";
	    $sql_children .= " INNER JOIN ".MAIN_DB_PREFIX."categorie_product as cp ON cp.fk_product = pa.fk_product_child";
	    $sql_children .= " WHERE pa.entity = ".((int) $this->entity)." AND cp.fk_categorie = ".((int) $category_id);
	    $resql_children = $this->db->query($sql_children);
	    if ($resql_children) {
	        while ($obj = $this->db->fetch_object($resql_children)) {
	            $child_ids[] = $obj->fk_product_fils;
	        }
	    }

	    // Second pass: get all products excluding children
	    $sql = "SELECT DISTINCT p.rowid, p.ref, p.label, p.description, p.price, p.price_ttc,";
	    $sql .= " p.tosell, p.tobuy, p.fk_product_type, p.weight, p.length, p.surface, p.volume, p.fk_unit";
	    $sql .= " FROM ".MAIN_DB_PREFIX."product as p";
	    $sql .= " INNER JOIN ".MAIN_DB_PREFIX."categorie_product as cp ON cp.fk_product = p.rowid";
	    $sql .= " WHERE cp.fk_categorie = ".((int) $category_id);
	    $sql .= " AND p.tosell = 1";
	    $sql .= " AND p.entity IN (".getEntity('product').")";
	    if (!empty($child_ids)) {
	        $sql .= " AND p.rowid NOT IN (".implode(',', array_map('intval', $child_ids)).")";
	    }
	    $sql .= " ORDER BY p.label ASC";

	    $resql = $this->db->query($sql);
	    if ($resql) {
	        while ($obj = $this->db->fetch_object($resql)) {
	            $image = $this->getProductImage($obj->rowid, $obj->ref);

	            // Check if this product has variants
	            $variants = $this->getProductVariants($obj->rowid);
	            $parsed = $this->parseProductLabel($obj->label);

	            // Sale price (level 2) and unit for this product itself
	            $price_ttc_lvl2 = $this->getProductPriceLevel2($obj->rowid);
	            $unit_label = $this->getUnitLabel($obj->fk_unit);

	            // Determine display case for parent products: walk parent + all variants,
	            // if price and unit are identical everywhere it's shown once next to the
	            // brand badge (case 2); otherwise each variant row shows its own price/unit
	            // (case 1). Regular products (no variants) always show their own price/unit.
	            $same_price_unit = true;
	            if (!empty($variants)) {
	                $ref_price = round((float) $price_ttc_lvl2, 2);
	                $ref_unit = $unit_label;
	                foreach ($variants as $v) {
	                    $price_differs = $this->show_prices && abs(round((float) $v['price_ttc'], 2) - $ref_price) > 0.001;
	                    if ($price_differs || $v['unit_label'] !== $ref_unit) {
	                        $same_price_unit = false;
	                        break;
	                    }
	                }
	            }

	            $product = array(
	                'id' => $obj->rowid,
	                'ref' => $obj->ref,
	                'label' => $obj->label,
	                'description' => $obj->description,
	                'price' => $obj->price,
	                'price_ttc' => $obj->price_ttc,
	                'image' => $image,
	                'weight' => $obj->weight,
	                'length' => $obj->length,
	                'is_parent' => !empty($variants),
	                'parent_span' => $this->calculateParentSpan($variants),
	                'variants' => $variants,
	                'parsed_name' => $parsed['name'],
	                'parsed_variant' => $parsed['variant'],
	                'parsed_brand' => $parsed['brand'],
	                'parsed_extra' => $parsed['extra'],
	                'sale_price_ttc' => $price_ttc_lvl2,
	                'unit_label' => $unit_label,
	                'price_unit_html' => $this->formatPriceUnit($price_ttc_lvl2, $unit_label),
	                'same_price_unit' => $same_price_unit,
	            );

	            $products[] = $product;
	        }
	    }

	    return $products;
	}


	/**
	 * Get child/variant products of a parent product
	 *
	 * @param int $product_id Parent product ID
	 * @return array Child products data
	 */
	public function getProductVariants($product_id)
	{
	    $variants = array();

	    $sql = "SELECT p.rowid, p.ref, p.label, p.description, p.price, p.price_ttc, p.fk_unit";
	    $sql .= " FROM ".MAIN_DB_PREFIX."cataflip_group as pa";
	    $sql .= " INNER JOIN ".MAIN_DB_PREFIX."product as p ON p.rowid = pa.fk_product_child";
	    $sql .= " WHERE pa.entity = ".((int) $this->entity)." AND pa.fk_product_parent = ".((int) $product_id);
	    $sql .= " AND p.tosell = 1";
	    $sql .= " ORDER BY pa.rang ASC, p.label ASC";

	    $resql = $this->db->query($sql);
	    if ($resql) {
	        while ($obj = $this->db->fetch_object($resql)) {
	            $parsed = $this->parseProductLabel($obj->label);
	            $price_ttc = $this->getProductPriceLevel2($obj->rowid);
	            $unit_label = $this->getUnitLabel($obj->fk_unit);
	            $variants[] = array(
	                'id' => $obj->rowid,
	                'ref' => $obj->ref,
	                'label' => $obj->label,
	                'variant' => $parsed['variant'],
	                'extra' => $parsed['extra'],
	                'price_ttc' => $price_ttc,
	                'unit_label' => $unit_label,
	                'price_unit_html' => $this->formatPriceUnit($price_ttc, $unit_label),
	            );
	        }
	    }

	    return $variants;
	}


	/**
	 * Parse product label into parts separated by " - "
	 * Format: NAME - VARIANT - BRAND - EXTRA (Strict trim)
	 *
	 * @param string $label Product label
	 * @return array Parsed parts
	 */
	public function parseProductLabel($label)
	{
	    // Separamos por el guion
	    $parts = explode('-', $label);

	    // Limpiamos con una expresión regular para quitar espacios múltiples, tabulaciones o saltos de línea a ambos lados
	    return array(
	        'name'    => isset($parts[0]) ? preg_replace('/^\s+|\s+$/u', '', $parts[0]) : $label,
	        'variant' => isset($parts[1]) ? preg_replace('/^\s+|\s+$/u', '', $parts[1]) : '',
	        'brand'   => isset($parts[2]) ? preg_replace('/^\s+|\s+$/u', '', $parts[2]) : '',
	        'extra'   => isset($parts[3]) ? preg_replace('/^\s+|\s+$/u', '', $parts[3]) : '',
	    );
	}


	/**
	 * Get the sale price (price_ttc) for price level 2 of a product, most recent record
	 *
	 * @param int $product_id Product ID
	 * @return float|null Price with tax, or null if no price level 2 is defined
	 */
	public function getProductPriceLevel2($product_id)
	{
	    $sql = "SELECT price_ttc FROM ".MAIN_DB_PREFIX."product_price";
	    $sql .= " WHERE fk_product = ".((int) $product_id);
	    $sql .= " AND price_level = 2";
	    $sql .= " ORDER BY date_price DESC LIMIT 1";

	    $resql = $this->db->query($sql);
	    if ($resql) {
	        $obj = $this->db->fetch_object($resql);
	        if ($obj) {
	            return (float) $obj->price_ttc;
	        }
	    }

	    return null;
	}


	/**
	 * Convert a "RRGGBB" category color into an rgba() string, for accents (like the
	 * price badge border) that should pick up the category color without shouting as
	 * loud as the full-strength hex used for the brand badge / decorative lines.
	 *
	 * @param string $hex   Color without leading '#' (e.g. 'cccccc')
	 * @param float  $alpha Opacity, 0-1
	 * @return string rgba(r, g, b, alpha), or the alpha-less hex if it can't be parsed
	 */
	public function hexToRgba($hex, $alpha = 1)
	{
	    $hex = ltrim((string) $hex, '#');
	    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
	        return '#'.$hex;
	    }

	    $r = hexdec(substr($hex, 0, 2));
	    $g = hexdec(substr($hex, 2, 2));
	    $b = hexdec(substr($hex, 4, 2));

	    return 'rgba('.$r.', '.$g.', '.$b.', '.$alpha.')';
	}


	/**
	 * Get the normal (full) label of a unit (llx_c_units.label), cached per fk_unit
	 * for the request. Uses "label" rather than "short_label" on purpose: the catalog
	 * shows the full unit name (e.g. "Unidad", "Paquete"), not the abbreviated code.
	 *
	 * @param int $fk_unit Unit ID (product.fk_unit)
	 * @return string Unit label, or '' if none
	 */
	public function getUnitLabel($fk_unit)
	{
	    $fk_unit = (int) $fk_unit;
	    if ($fk_unit <= 0) {
	        return '';
	    }
	    if (isset($this->unit_label_cache[$fk_unit])) {
	        return $this->unit_label_cache[$fk_unit];
	    }

	    $label = '';
	    $sql = "SELECT label FROM ".MAIN_DB_PREFIX."c_units WHERE rowid = ".$fk_unit;
	    $resql = $this->db->query($sql);
	    if ($resql) {
	        $obj = $this->db->fetch_object($resql);
	        if ($obj) {
	            $label = $obj->label;
	        }
	    }

	    $this->unit_label_cache[$fk_unit] = $label;

	    return $label;
	}


	/**
	 * Format the badge fragment shown in the catalog: "S/ price UNIT" when show_prices is on,
	 * only "UNIT" otherwise. '' when there is nothing to show.
	 *
	 * @param float|null $price_ttc  Price with tax (price level 2)
	 * @param string     $unit_label Unit short label
	 * @param int        $gap        Space in px between price and unit
	 * @return string Small HTML fragment (price + unit, unit wrapped for spacing), or ''
	 */
	public function formatPriceUnit($price_ttc, $unit_label, $gap = 8)
	{
	    // Without ?price=1 only the unit is shown; the price is added when show_prices is on
	    if (!$this->show_prices) {
	        return !empty($unit_label) ? dol_escape_htmltag(strtoupper($unit_label)) : '';
	    }

	    $price_val = (float) $price_ttc;
	    if ($price_val <= 0) {
	        return '';
	    }

	    $html = dol_escape_htmltag('S/'.number_format($price_val, 2));
	    if (!empty($unit_label)) {
	        $html .= '<span style="margin-left:'.((int) $gap).'px;">'.dol_escape_htmltag(strtoupper($unit_label)).'</span>';
	    }

	    return $html;
	}


	/**
	 * Check if a product is a child of another product
	 *
	 * @param int $product_id Product ID
	 * @return bool True if it's a child product
	 */
	public function isChildProduct($product_id)
	{
	    $sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."cataflip_group";
	    $sql .= " WHERE entity = ".((int) $this->entity)." AND fk_product_child = ".((int) $product_id);
	    $resql = $this->db->query($sql);
	    if ($resql) {
	        $obj = $this->db->fetch_object($resql);
	        return ($obj->nb > 0);
	    }
	    return false;
	}


	/**
	 * Distribución exacta para Rejilla de 2 Columnas x 3 Filas (Máximo 6 slots por página).
	 * - Producto Regular = 1 columna (toma 1/2 fila)
	 * - Producto Parent  = 2 columnas (toma 1 fila completa)
	 *
	 * @param array $products
	 * @param int $per_page Límite de slots por página (para 2 cols x 3 filas = 6)
	 * @return array
	 */
	public function chunkProductsWithParents($products, $per_page = 6)
	{
	    // 1. ASIGNACIÓN DE ANCHO (SPAN)
	    foreach ($products as &$product) {
	        if (!empty($product['is_parent'])) {
	            $product['parent_span'] = 2; // En rejilla de 2 cols, todo Parent ocupa la fila entera
	        } else {
	            $product['parent_span'] = 1; // Regular ocupa la mitad de la fila
	        }
	    }
	    unset($product);

	    // 2. CONFIGURACIÓN PARA GRID DE 2 COLUMNAS
	    $cols_per_row = 2;              // <--- AHORA ES 2 COLUMNAS
	    $max_rows_per_page = 3;         // 3 filas por página (Total 6 slots)

	    $pages = array();
	    $current_page = array();

	    $current_row_count = 1;
	    $remaining_cols_in_row = $cols_per_row;

	    foreach ($products as $product) {
	        $span = (int)$product['parent_span'];

	        // Si el producto no entra en lo que queda de la fila actual (2 cols max)
	        if ($span > $remaining_cols_in_row) {
	            
	            // Verificamos si agregar una nueva fila supera el límite de 3 filas por página
	            if ($current_row_count + 1 > $max_rows_per_page) {
	                // Cerramos la página actual y creamos una nueva
	                if (!empty($current_page)) {
	                    $pages[] = $current_page;
	                    $current_page = array();
	                }
	                $current_row_count = 1;
	                $remaining_cols_in_row = $cols_per_row - $span;
	            } else {
	                // Saltamos a la siguiente fila de la misma página
	                $current_row_count++;
	                $remaining_cols_in_row = $cols_per_row - $span;
	            }
	        } else {
	            // Cabe en la fila actual
	            $remaining_cols_in_row -= $span;
	        }

	        $current_page[] = $product;
	    }

	    if (!empty($current_page)) {
	        $pages[] = $current_page;
	    }

	    return $pages;
	}

	/**
	 * Calculate how many grid columns a parent product should span
	 * based on the number of variants
	 *
	 * @param array $variants Variants array
	 * @return int Number of columns to span (2 or 3)
	 */
	public function calculateParentSpan($variants)
	{
	    if (empty($variants)) return 1;
	    
	    $total_variants = count($variants) + 1;
	    $rows_per_column = 5;
	    $var_columns = ceil($total_variants / $rows_per_column);
	    
	    // 1-2 variant columns = span 2, 3+ = span 3
	    if ($var_columns <= 2) {
	        return 2;
	    }
	    return 3;
	}

 
}