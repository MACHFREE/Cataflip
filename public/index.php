<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/public/index.php
 * \ingroup cataflip
 * \brief   Public catalog page - Fullscreen flipbook without login. Named index.php
 *          (not catalogo.php) so it's served automatically when the masking subdomain
 *          (e.g. https://catalogo.example.com/) is hit with no filename.
 */

// Dolibarr environment (public mode)
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOLOGIN')) {
	define('NOLOGIN', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}
if (!defined('NOIPCHECK')) {
	define('NOIPCHECK', '1');
}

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

global $conf, $db, $langs, $mysoc;

$langs->loadLangs(array("cataflip@cataflip"));

// Check if public access is enabled
$public_enabled = getDolGlobalString('CATAFLIP_PUBLIC_ENABLED', '0');
$catalog_title = getDolGlobalString('CATAFLIP_CATALOG_TITLE', 'Catálogo');
$contact_info = getDolGlobalString('CATAFLIP_CONTACT_INFO', '');

// Note: getDolGlobalString()'s 2nd (default) argument is ignored in this Dolibarr
// version, so an unset/blank value must be defaulted here explicitly instead.
$catalog_description = trim(getDolGlobalString('CATAFLIP_CATALOG_DESCRIPTION'));
if ($catalog_description === '') {
	$catalog_description = 'Catálogo de productos'.(!empty($mysoc->name) ? ' de '.$mysoc->name : '').'.';
}
$catalog_share_image = getDolGlobalString('CATAFLIP_CATALOG_SHARE_IMAGE');

// Maintenance mode
if (!$public_enabled) {
	showMaintenancePage($catalog_title);
	exit;
}

// Load generator
require_once dirname(__FILE__).'/../class/Cataflipgenerator.class.php';
require_once dirname(__FILE__).'/../class/CataflipCache.class.php';

// Prices are hidden by default on the public catalog. They are only shown through a
// temporary price link (?pl=<token>) created in the admin: each one has its own expiry
// and can be revoked. An invalid/expired/revoked token silently falls back to the plain
// catalog (no error, so it doesn't reveal whether the link ever existed). A bare ?price=1
// no longer works here; the admin-only PDF (print_catalog_1.php) still honours it.
$show_prices = false;
$price_token = GETPOST('pl', 'aZ09');
if ($price_token !== '') {
	require_once dirname(__FILE__).'/../class/CataflipPriceLink.class.php';
	$show_prices = (new CataflipPriceLink($db, $conf->entity))->validate($price_token);
}
// A price link was used but is no longer valid (expired, revoked, deleted or just wrong).
// One generic notice for all cases so it doesn't reveal whether the token ever existed.
$link_expired = ($price_token !== '' && !$show_prices);
if ($show_prices) {
	// Priced view is for the link holder only: keep it out of shared caches
	header('Cache-Control: private, no-store');
}

$generator = new CataflipGenerator($db, true, $show_prices);

// The DB queries + filesystem scans behind generate() are expensive and this page is
// public: any number of anonymous visitors could hit it in parallel. So the rendered
// pages are cached to disk and only rebuilt when stale/purged (see CataflipCache).
// Priced and unpriced renderings are cached separately so a price link doesn't
// serve (or overwrite) the other variant's cache.
$cache = new CataflipCache($generator->upload_dir, $conf->entity, null, $show_prices ? 'price' : '');
$catalog_data = $cache->getOrBuild(function () use ($generator) {
	$num_pages = $generator->generate();

	// Table of contents: one entry per top-level category, pointing at the 0-based
	// index of its separator page (the index St.PageFlip's flip() expects).
	$pages_html = array();
	$toc = array();
	$page_num = 1;
	foreach ($generator->pages as $page) {
		$pages_html[] = $generator->renderPage($page, $page_num);
		if ($page['type'] === 'separator') {
			$toc[] = array(
				'page' => $page_num - 1,
				'label' => $page['data']['label'],
				'color' => !empty($page['data']['color']) ? $page['data']['color'] : 'cccccc',
			);
		}
		$page_num++;
	}

	return array(
		'total_pages' => $num_pages,
		'pages_html' => $pages_html,
		'toc' => $toc,
	);
});

if (empty($catalog_data['total_pages'])) {
	showMaintenancePage($catalog_title);
	exit;
}

// Cache written before the 'toc' key existed won't have it yet.
$toc = isset($catalog_data['toc']) ? $catalog_data['toc'] : array();

// Render the public page
showCatalogPage($catalog_data['pages_html'], $catalog_data['total_pages'], $catalog_title, $contact_info, $catalog_description, $catalog_share_image, $toc);
exit;


/**
 * Build the absolute base URL (scheme + host + path to this folder) for the current
 * request. Needed for Open Graph/Twitter tags, which crawlers fetch directly and must
 * therefore be absolute. Deliberately does NOT use DOL_URL_ROOT: that's computed by
 * Dolibarr from $_SERVER paths and is wrong behind the masking subdomain's aliased
 * document root (see CataflipGenerator::imgUrl() for the same issue on image URLs).
 *
 * @return string Absolute base URL, always ending in '/'
 */
function cataflipPublicBaseUrl()
{
	$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
	$host = empty($_SERVER['HTTP_HOST']) ? '' : $_SERVER['HTTP_HOST'];
	$path = empty($_SERVER['PHP_SELF']) ? '/' : rtrim(dirname($_SERVER['PHP_SELF']), '/').'/';
	return $scheme.'://'.$host.$path;
}

/**
 * Show the fullscreen flipbook catalog
 *
 * @param array  $pages_html           Pre-rendered HTML for each page (from cache or freshly built)
 * @param int    $total_pages          Number of pages
 * @param string $catalog_title        Catalog title
 * @param string $contact_info         Contact info footer text
 * @param string $catalog_description  Meta description / social sharing text
 * @param string $catalog_share_image  Filename of the dedicated Open Graph image (cataflip/share/), if any
 * @param array  $toc                  Category table of contents: array of ['page'=>int (0-based), 'label'=>string, 'color'=>hex]
 */
function showCatalogPage($pages_html, $total_pages, $catalog_title, $contact_info, $catalog_description = '', $catalog_share_image = '', $toc = array())
{
	global $conf, $link_expired;

	// Relative path (no DOL_URL_ROOT / no leading slash) so this resolves correctly whether
	// the page is reached through the ERP domain (/custom/cataflip/public/index.php) or
	// through the masking public subdomain, whose document root points straight at this
	// public/ folder. DOL_URL_ROOT is computed by Dolibarr from $_SERVER paths and gets it
	// wrong in that second case.
	$stpageflip_url = 'js/stpageflip/page-flip.browser.js';

	$base_url = cataflipPublicBaseUrl();
	$page_url = $base_url; // the canonical/shareable URL is the catalog root itself

	// Resolve the best available Open Graph image: dedicated share image > catalog logo
	// > company favicon. Must be an ABSOLUTE URL (crawlers fetch it directly).
	$og_image = $base_url.'image.php?type=company';
	if (!empty($catalog_share_image)) {
		$share_dir = $conf->cataflip->multidir_output[$conf->entity].'/cataflip/share';
		if (file_exists($share_dir.'/'.$catalog_share_image)) {
			$og_image = $base_url.'image.php?type=page&file='.urlencode('cataflip/share/'.$catalog_share_image);
		}
	} else {
		$catalog_logo = getDolGlobalString('CATAFLIP_CATALOG_LOGO');
		$logo_dir = $conf->cataflip->multidir_output[$conf->entity].'/cataflip/logo';
		if (!empty($catalog_logo) && file_exists($logo_dir.'/'.$catalog_logo)) {
			$og_image = $base_url.'image.php?type=page&file='.urlencode('cataflip/logo/'.$catalog_logo);
		}
	}
?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo dol_escape_htmltag($catalog_title); ?></title>
	<meta name="description" content="<?php echo dol_escape_htmltag($catalog_description); ?>">
	<link rel="icon" href="image.php?type=company">
	<link rel="shortcut icon" href="image.php?type=company">

	<!-- Open Graph (WhatsApp, Facebook, LinkedIn preview) -->
	<meta property="og:type" content="website">
	<meta property="og:site_name" content="<?php echo dol_escape_htmltag($catalog_title); ?>">
	<meta property="og:title" content="<?php echo dol_escape_htmltag($catalog_title); ?>">
	<meta property="og:description" content="<?php echo dol_escape_htmltag($catalog_description); ?>">
	<meta property="og:image" content="<?php echo dol_escape_htmltag($og_image); ?>">
	<meta property="og:url" content="<?php echo dol_escape_htmltag($page_url); ?>">

	<!-- Twitter Card -->
	<meta name="twitter:card" content="summary_large_image">
	<meta name="twitter:title" content="<?php echo dol_escape_htmltag($catalog_title); ?>">
	<meta name="twitter:description" content="<?php echo dol_escape_htmltag($catalog_description); ?>">
	<meta name="twitter:image" content="<?php echo dol_escape_htmltag($og_image); ?>">

	<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700&display=swap" rel="stylesheet">
	<style>
		* { margin: 0; padding: 0; box-sizing: border-box; }

		body {
			font-family: 'Montserrat', -apple-system, BlinkMacSystemFont, sans-serif;
			background: #4a4a4a;
			min-height: 100vh;
			display: flex;
			flex-direction: column;
			overflow-x: hidden;
		}

		/* Header */
		/*.catalog-header {
			padding: 12px 24px;
			display: flex;
			align-items: center;
			justify-content: space-between;
			background: rgba(0,0,0,0.3);
			border-bottom: 1px solid rgba(255,255,255,0.06);
		}*/

		.catalog-header {
		    display: none;
		}


		.catalog-title {
			font-size: 18px;
			font-weight: 700;
			color: #fff;
			letter-spacing: 2px;
		}

		.catalog-title span {
			color: #e84393;
			font-weight: 300;
		}

		.catalog-badge {
			font-size: 10px;
			color: rgba(255,255,255,0.4);
			letter-spacing: 1px;
		}

		/* Main container */
		.catalog-main {
			flex: 1;
			display: flex;
			flex-direction: column;
			align-items: center;
			justify-content: center;
			padding: 20px;
			/* Top/bottom padding is set dynamically in JS (see computeBaseScale()), measured
			   against the fixed toolbar's real height so the book sits as close to the top
			   and bottom of the viewport as possible without ever going under the toolbar. */
		}

		/* Flipbook */
		#flipbook-container {
			max-width: 100%;
		}

		.cataflip-flip-page {
			background: #6e8ee1;
		}

		/* Navigation — fixed to the viewport so zooming the page can never grow over it and
		   trap the user without a way to reach zoom-out/thumbnails/reset controls again. */
		.catalog-nav {
			position: fixed;
			left: 0;
			right: 0;
			bottom: 0;
			display: flex;
			align-items: center;
			justify-content: center;
			gap: 10px;
			padding: 10px 14px;
			background: rgba(20,20,35,0.85);
			backdrop-filter: blur(6px);
			-webkit-backdrop-filter: blur(6px);
			z-index: 2000;
		}

		.nav-btn {
			width: 32px;
			height: 32px;
			border-radius: 50%;
			border: 1px solid rgba(93, 93, 207, 0.15);
			background: rgba(255,255,255,0.05);
			color: rgba(133, 141, 166, 0.7);
			cursor: pointer;
			font-size: 14px;
			transition: all 0.3s;
			display: flex;
			align-items: center;
			justify-content: center;
		}

		.nav-btn:hover {
			background: rgba(255,255,255,0.12);
			border-color: rgba(255,255,255,0.3);
			color: #e99d9d;
		}

		.nav-btn:disabled {
			opacity: 0.3;
			cursor: not-allowed;
		}

		/* Page-turn arrows docked to the left/right viewport edges (not the bottom toolbar),
		   fixed + high z-index so they stay reachable no matter how the book is zoomed/panned —
		   same reasoning as .catalog-nav above. */
		.side-nav-btn {
			position: fixed;
			top: 50%;
			transform: translateY(-50%);
			width: 38px;
			height: 38px;
			border-radius: 50%;
			border: 1px solid rgba(255,255,255,0.12);
			background: rgba(20,20,35,0.55);
			backdrop-filter: blur(4px);
			-webkit-backdrop-filter: blur(4px);
			color: rgba(255,255,255,0.75);
			font-size: 22px;
			line-height: 1;
			cursor: pointer;
			display: flex;
			align-items: center;
			justify-content: center;
			z-index: 2000;
			transition: all 0.2s;
		}

		.side-nav-btn:hover,
		.side-nav-btn:active,
		.side-nav-btn:focus {
			/* Stays dark (never white) on purpose: this button floats over both the light
			   page and the dark surrounding background depending on scroll/zoom position, and
			   a translucent WHITE hover fill (tried before) made the (also white/near-white)
			   arrow glyph disappear completely whenever it landed over the page. Mobile
			   browsers also keep :hover "stuck" after a tap (no real mouse to leave with), so
			   this state is effectively "was just tapped," not just "cursor over it" — it has
			   to stay legible on its own, not just as a transient desktop hover cue. */
			background: rgba(20,20,35,0.75);
			border-color: rgba(255,255,255,0.25);
			color: #fff;
		}

		.side-nav-prev { left: 16px; }
		.side-nav-next { right: 16px; }

		.page-info {
			color: rgba(50, 99, 191, 0.5);
			font-size: 12px;
			font-weight: 500;
			letter-spacing: 1px;
			min-width: 80px;
			text-align: center;
		}

		.zoom-info {
			color: rgba(255, 255, 255, 0.55);
			font-size: 12px;
			font-weight: 600;
			letter-spacing: 0.5px;
			min-width: 42px;
			text-align: center;
			user-select: none;
		}

		.nav-dots {
			display: flex;
			gap: 4px;
			align-items: center;
		}

		.nav-dot {
			width: 6px;
			height: 6px;
			border-radius: 50%;
			background: rgba(68, 20, 214, 0.15);
			transition: all 0.3s;
			cursor: pointer;
		}

		.nav-dot.active {
			background: #436ce8;
			width: 18px;
			border-radius: 3px;
		}

		.nav-dots,
		.page-info {
		    display: none;
		}

		/* Toolbar */
		.catalog-toolbar {
			display: flex;
			gap: 8px;
			align-items: center;
		}

		.toolbar-btn {
			width: 36px;
			height: 36px;
			border-radius: 6px;
			border: 1px solid rgba(255,255,255,0.1);
			background: rgba(255,255,255,0.04);
			color: rgba(255,255,255,0.5);
			cursor: pointer;
			font-size: 14px;
			display: flex;
			align-items: center;
			justify-content: center;
			transition: all 0.2s;
		}

		.toolbar-btn:hover {
			background: rgba(255,255,255,0.1);
			color: #fff;
		}

		/* Footer */
		.catalog-footer {
			padding: 8px 24px;
			text-align: center;
			font-size: 9px;
			color: rgba(255,255,255,0.2);
			letter-spacing: 1px;
		}

        /* Force flipbook container to fit. Sizing to the viewport is now handled entirely by
           the JS baseScale transform (computeBaseScale()) since the book renders at a fixed
           native pixel size (autoSize:false) — a CSS max-height/overflow:hidden here would
           clip the native, pre-scale box before that transform ever gets to shrink it. */
        #flipbook-container {
            position: relative;
            max-width: 100%;
        }

        #flipbook-container .stf__parent {
            max-width: 100% !important;
            margin: 0 auto !important;
        }

        /* While zoomed, this transparent layer sits over the book and turns drag gestures
           into panning instead of letting St.PageFlip interpret them as a page turn. */
        #zoom-pan-overlay {
            position: absolute;
            inset: 0;
            z-index: 50;
            display: none;
            cursor: grab;
            touch-action: none;
            user-select: none;
            -webkit-user-select: none;
            -webkit-user-drag: none;
        }

        #zoom-pan-overlay.active {
            display: block;
        }

        #zoom-pan-overlay.dragging {
            cursor: grabbing;
        }

		/* Responsive */
		@media (max-width: 768px) {
			.catalog-header { padding: 8px 16px; }
			.catalog-title { font-size: 14px; }
			.catalog-badge { display: none; }
			.catalog-main { padding: 10px; }
			.nav-btn { width: 28px; height: 28px; font-size: 12px; }
			.side-nav-btn { width: 30px; height: 30px; font-size: 18px; }
			.side-nav-prev { left: 6px; }
			.side-nav-next { right: 6px; }
			.nav-dots { display: none; }
			.catalog-toolbar { display: none; }
		}

		#flipbook-container {
		    display: flex;
		    justify-content: center;
		    align-items: center;
		    margin: 0 auto;
		    max-width: 100%;
		    transition: transform 0.2s ease;
		}

		.catalog-main {
		    overflow: auto;
		}

		/* Índice / Miniaturas panels — docked side panel (like a PDF reader's sidebar), so
		   the catalog stays visible/usable while it's open. Desktop: sits over the empty
		   margin at the left, transparent everywhere except the panel itself (pointer-events
		   trick below) so the flipbook underneath stays clickable. Mobile: becomes a
		   full off-canvas drawer with a dimming backdrop, since there's no spare margin. */
		.cataflip-panel-overlay {
			position: fixed;
			inset: 0;
			z-index: 3000;
			background: transparent;
			pointer-events: none;
			visibility: hidden;
			transition: background 0.2s ease, visibility 0s linear 0.3s;
		}

		.cataflip-panel-overlay.active {
			visibility: visible;
			transition: background 0.2s ease;
		}

		.cataflip-panel {
			pointer-events: auto;
			position: absolute;
			top: 0;
			left: 0;
			width: 320px;
			max-width: 85vw;
			height: 100%;
			background: #26263f;
			box-shadow: 6px 0 30px rgba(0,0,0,0.45);
			transform: translateX(-100%);
			transition: transform 0.3s ease;
			display: flex;
			flex-direction: column;
		}

		.cataflip-panel-overlay.active .cataflip-panel {
			transform: translateX(0);
		}

		/* Stays put while .cataflip-panel-body scrolls, so the close button is always
		   reachable no matter how far down a long category/page list the user has scrolled. */
		.cataflip-panel-header {
			position: relative;
			flex-shrink: 0;
			padding: 24px 20px 0;
		}

		.cataflip-panel-body {
			flex: 1;
			overflow-y: auto;
			padding: 0 20px 24px;
		}

		.cataflip-panel-close {
			position: absolute;
			top: 10px;
			right: 14px;
			background: none;
			border: none;
			color: rgba(255,255,255,0.6);
			font-size: 22px;
			cursor: pointer;
			line-height: 1;
		}

		.cataflip-panel-close:hover {
			color: #fff;
		}

		.cataflip-panel-title {
			color: #fff;
			font-size: 15px;
			font-weight: 600;
			letter-spacing: 1px;
			margin-bottom: 18px;
			padding-right: 20px;
		}

		@media (max-width: 768px) {
			.cataflip-panel-overlay.active {
				background: rgba(0,0,0,0.6);
				pointer-events: auto;
			}
			.cataflip-panel {
				width: 85vw;
			}
		}

		.cataflip-index-list {
			display: flex;
			flex-direction: column;
			gap: 4px;
		}

		.cataflip-index-item {
			display: flex;
			align-items: center;
			gap: 10px;
			padding: 10px 14px;
			border-radius: 6px;
			cursor: pointer;
			color: #fff;
			background: rgba(255,255,255,0.04);
			transition: background 0.2s;
		}

		.cataflip-index-item:hover {
			background: rgba(255,255,255,0.14);
		}

		.cataflip-index-item.active {
			background: rgba(77,208,225,0.18);
			box-shadow: inset 0 0 0 1px rgba(77,208,225,0.5);
		}

		.cataflip-index-dot {
			width: 12px;
			height: 12px;
			border-radius: 50%;
			flex-shrink: 0;
		}

		.cataflip-index-label {
			font-size: 13px;
			font-weight: 500;
			letter-spacing: 0.5px;
		}

		.cataflip-index-page {
			margin-left: auto;
			font-size: 11px;
			color: rgba(255,255,255,0.4);
		}

		/* Browser-PDF-viewer-style page list: fixed 2-per-row grid, active page gets a
		   highlighted border + filled page-number pill, like Firefox's built-in PDF sidebar. */
		.cataflip-thumbs-grid {
			display: grid;
			grid-template-columns: repeat(2, 1fr);
			gap: 18px 10px;
		}

		.cataflip-thumb-wrap {
			display: flex;
			flex-direction: column;
			align-items: center;
			gap: 6px;
			cursor: pointer;
		}

		.cataflip-thumb {
			width: 100%;
			border-radius: 6px;
			overflow: hidden;
			border: 2px solid transparent;
			background: #fff;
			position: relative;
			transition: border-color 0.15s ease, box-shadow 0.15s ease;
		}

		.cataflip-thumb-wrap:hover .cataflip-thumb {
			border-color: rgba(255,255,255,0.35);
		}

		.cataflip-thumb-wrap.active .cataflip-thumb {
			border-color: #4dd0e1;
			box-shadow: 0 0 0 3px rgba(77,208,225,0.25);
		}

		.cataflip-thumb-inner {
			position: absolute;
			top: 0;
			left: 0;
			transform-origin: top left;
			pointer-events: none;
		}

		.cataflip-thumb-num {
			font-size: 11px;
			font-weight: 600;
			color: rgba(255,255,255,0.55);
			background: rgba(255,255,255,0.07);
			padding: 2px 12px;
			border-radius: 10px;
			transition: background 0.15s ease, color 0.15s ease;
		}

		.cataflip-thumb-wrap.active .cataflip-thumb-num {
			background: #4dd0e1;
			color: #1a1a2e;
		}

	</style>
</head>
<body>

    <!-- Loader -->
    <div id="cataflip-loader" style="position:fixed; top:0; left:0; width:100%; height:100%; background:#1a1a2e; z-index:9999; display:flex; flex-direction:column; align-items:center; justify-content:center;">
        <div style="width:50px; height:50px; border:3px solid rgba(255,255,255,0.1); border-top-color:#e84393; border-radius:50%; animation:spin 0.8s linear infinite;"></div>
        <div style="color:rgba(255,255,255,0.5); font-size:13px; margin-top:20px; letter-spacing:2px;">Cargando catálogo...</div>
    </div>
    <style>
        @keyframes spin { to { transform: rotate(360deg); } }
    </style>


	<?php if (!empty($link_expired)) { ?>
	<div id="cataflip-expired-notice" role="status" style="position:fixed; top:12px; left:12px; right:12px; margin:0 auto; width:fit-content; max-width:460px; z-index:5000; box-sizing:border-box; background:#fff8e1; color:#5d4a00; border:1px solid #f0c36d; border-radius:8px; padding:10px 40px 10px 14px; font-size:14px; line-height:1.4; box-shadow:0 4px 16px rgba(0,0,0,0.25);">
		Este enlace de precios ha caducado o ya no está disponible. Solicita uno nuevo para ver los precios.
		<button type="button" aria-label="Cerrar" onclick="document.getElementById('cataflip-expired-notice').remove();" style="position:absolute; top:4px; right:6px; background:none; border:0; font-size:22px; line-height:1; color:#5d4a00; cursor:pointer;">&times;</button>
	</div>
	<?php } ?>

	<!-- Header -->
	<header class="catalog-header">
		<div class="catalog-title"><?php echo dol_escape_htmltag($catalog_title); ?></div>
	</header>

	<!-- Main -->
	<main class="catalog-main">
		<div id="flipbook-container"></div>

		<!-- Page-turn arrows, docked to the viewport edges (not the bottom toolbar) so
		     they're always within reach at the natural place a reader's eye/hand goes,
		     regardless of zoom/pan. -->
		<button class="side-nav-btn side-nav-prev" id="btn-prev" title="Anterior">‹</button>
		<button class="side-nav-btn side-nav-next" id="btn-next" title="Siguiente">›</button>

		<!-- Navigation -->
		<div class="catalog-nav">
			<div class="nav-dots" id="nav-dots"></div>
			<span class="page-info" id="page-info">1 / <?php echo $total_pages; ?></span>

			<?php if (!empty($toc)) { ?>
			<button class="nav-btn" id="btn-index" title="Índice de categorías">☰</button>
			<?php } ?>
			<button class="nav-btn" id="btn-thumbnails" title="Páginas">⊞</button>
			<button class="nav-btn" id="btn-zoomin" title="Acercar">+</button>
			<span class="zoom-info" id="zoom-info" title="Nivel de zoom actual">100%</span>
			<button class="nav-btn" id="btn-zoomout" title="Alejar">−</button>
			<button class="nav-btn" id="btn-fullscreen" title="Pantalla completa">⛶</button>
		</div>
	</main>

	<?php if (!empty($toc)) { ?>
	<!-- Índice de categorías -->
	<div class="cataflip-panel-overlay" id="panel-index">
		<div class="cataflip-panel">
			<div class="cataflip-panel-header">
				<button class="cataflip-panel-close" data-close-panel>&times;</button>
				<div class="cataflip-panel-title">ÍNDICE DE CATEGORÍAS</div>
			</div>
			<div class="cataflip-panel-body">
				<div class="cataflip-index-list">
					<?php foreach ($toc as $item) { ?>
					<div class="cataflip-index-item" data-page="<?php echo (int) $item['page']; ?>">
						<span class="cataflip-index-dot" style="background:#<?php echo dol_escape_htmltag($item['color']); ?>"></span>
						<span class="cataflip-index-label"><?php echo dol_escape_htmltag($item['label']); ?></span>
						<span class="cataflip-index-page"><?php echo (int) $item['page'] + 1; ?></span>
					</div>
					<?php } ?>
				</div>
			</div>
		</div>
	</div>
	<?php } ?>

	<!-- Páginas -->
	<div class="cataflip-panel-overlay" id="panel-thumbnails">
		<div class="cataflip-panel">
			<div class="cataflip-panel-header">
				<button class="cataflip-panel-close" data-close-panel>&times;</button>
				<div class="cataflip-panel-title">PÁGINAS</div>
			</div>
			<div class="cataflip-panel-body">
				<div class="cataflip-thumbs-grid" id="cataflip-thumbs-grid"></div>
			</div>
		</div>
	</div>

	<!-- Footer -->
<!-- 	<footer class="catalog-footer">
		Generado con CATAFLIP — Módulo Dolibarr
	</footer> -->

	<!-- Hidden pages data -->
	<div id="pages-data" style="display:none;">
		<?php
		$page_num = 1;
		foreach ($pages_html as $page_html) {
            echo '<div class="page-content" data-page="'.$page_num.'" style="width:100%; height:100%; overflow:hidden;">';
			echo $page_html;
			echo '</div>';
			$page_num++;
		}
		?>
	</div>

	<script src="<?php echo $stpageflip_url; ?>"></script>
	<script>
	document.addEventListener('DOMContentLoaded', function() {
		var container = document.getElementById('flipbook-container');
		var pagesData = document.querySelectorAll('#pages-data .page-content');
		var indexItems = document.querySelectorAll('#panel-index .cataflip-index-item');
		var totalPages = <?php echo $total_pages; ?>;
		var pageFlip = null;
		var currentPage = 0;

		// --- CONGELACIÓN ABSOLUTA DE MEDIDAS ---
        // Forzamos un tamaño nativo de renderizado ideal para tu estructura de 3x3 productos.
        // No importa el tamaño de pantalla del cliente, internamente medirá esto.
        var pageWidth = 595;   // Incrementado ligeramente para dar aire a las 3 columnas
        var pageHeight = 842;  // Proporción ideal para contener el header y las 3 filas
        var vw = window.innerWidth; // Se mantiene solo para la condicional de modo Portrait

        // St.PageFlip shows a single page (portrait) below 768px and a two-page landscape
        // spread at/above it — fixed at construction time, not responsive to later resizes.
        // Its own minWidth becomes pageWidth*2 in spread mode, so any calc that needs the
        // book's REAL rendered width (fit-to-screen scale, pan clamping) must account for it.
        var isPortraitBook = (vw < 768);
        var bookRenderWidth = pageWidth * (isPortraitBook ? 1 : 2);

		// Build pages
		var pages = [];
		pagesData.forEach(function(el) {
			var div = document.createElement('div');
			div.className = 'cataflip-flip-page';
			div.style.cssText = 'width:100%; height:100%; overflow:hidden; background:#fff;';
			div.innerHTML = el.innerHTML;
			pages.push(div);
		});

		// Lazy image loading: setting innerHTML above already starts <img src> network
		// fetches for every page, whether the element is attached to the document or
		// not — that's why a several-hundred-page catalog was downloading its entire
		// product photo library (hundreds of MB) on first paint. Templates now emit
		// data-src instead of src (see Cataflipgenerator::lazyImgAttr()), so a page's
		// images are only actually fetched here, a handful of pages at a time, as the
		// user actually reaches them.
		function loadPageImages(idx) {
			if (idx < 0 || idx >= pages.length) {
				return;
			}
			var pageEl = pages[idx];
			if (pageEl.dataset.imgLoaded) {
				return;
			}
			pageEl.dataset.imgLoaded = '1';
			pageEl.querySelectorAll('img[data-src]').forEach(function(img) {
				img.src = img.getAttribute('data-src');
			});
		}

		// Loads the target page plus a buffer wide enough to cover a couple of spreads
		// in each direction, so flipping fast through several sheets in a row doesn't
		// outrun the images loading, without ever forcing the whole catalog to download
		// at once.
		function preloadAround(idx) {
			for (var d = -4; d <= 6; d++) {
				loadPageImages(idx + d);
			}
		}

		preloadAround(0);

		// Try StPageFlip
		if (typeof St !== 'undefined' && typeof St.PageFlip !== 'undefined') {
            pageFlip = new St.PageFlip(container, {
                width: Math.round(pageWidth),
                height: Math.round(pageHeight),
                size: 'fixed', // <-- CAMBIADO de 'stretch' a 'fixed' para bloquear la deformación
                maxShadowOpacity: 0.5,
                showCover: true,
                mobileScrollSupport: true,
                flippingTime: 800,
                useMouseEvents: true,
                swipeDistance: 30,
                clickEventForward: true,
                usePortrait: (vw < 768),
                autoSize: false, // <-- CAMBIADO de true a false para evitar recalcular con el zoom
            });

            pageFlip.loadFromHTML(pages);

			pageFlip.on('flip', function(e) {
				// With showCover:true, StPageFlip pairs pages into two-page spreads and
				// flip(idx) snaps to the spread containing idx, but reports the spread's
				// LEFT page as e.data — off by one whenever idx is the spread's right/second
				// page. goToPage() already knows the exact intended target and sets
				// currentPage itself, so only trust e.data here for flips it didn't cause
				// (prev/next buttons, keyboard, drag/swipe).
				if (!suppressFlipSync) {
					currentPage = e.data;
				}
				suppressFlipSync = false;
				preloadAround(currentPage);
				updateNav();
			});

			document.getElementById('btn-prev').addEventListener('click', function() {
				preloadAround(currentPage - 1);
				pageFlip.flipPrev();
			});

			document.getElementById('btn-next').addEventListener('click', function() {
				preloadAround(currentPage + 1);
				pageFlip.flipNext();
			});

			// Zoom-pan overlay: St.PageFlip treats a drag on the book as "start turning the
			// page", which fights with wanting to drag around a zoomed-in page to read it.
			// This transparent layer sits on top of the book and, while zoomed, intercepts
			// that drag before St.PageFlip's own listeners ever see it. Panning is done with
			// our own translate() (not scrollLeft/scrollTop): a translated+scaled element's
			// contribution to a scrollable ancestor's overflow is inconsistent across
			// browsers, whereas a JS-driven translate is exact and deterministic everywhere.
			var zoomPanOverlay = document.createElement('div');
			zoomPanOverlay.id = 'zoom-pan-overlay';
			container.appendChild(zoomPanOverlay);

			var isPanning = false;
			var panStartX = 0, panStartY = 0, panOriginX = 0, panOriginY = 0;

			zoomPanOverlay.addEventListener('pointerdown', function(e) {
				isPanning = true;
				zoomPanOverlay.classList.add('dragging');
				panStartX = e.clientX;
				panStartY = e.clientY;
				panOriginX = panX;
				panOriginY = panY;
				zoomPanOverlay.setPointerCapture(e.pointerId);
				e.preventDefault();
			});

			zoomPanOverlay.addEventListener('pointermove', function(e) {
				if (!isPanning) {
					return;
				}
				// Content follows the finger/cursor 1:1, like any standard pan-zoom viewer
				// (photo apps, maps, PDF readers) — dragging left slides the page left with
				// your finger, revealing what was cut off on the right, and so on.
				panX = panOriginX + (e.clientX - panStartX);
				panY = panOriginY + (e.clientY - panStartY);
				setTransform();
				e.preventDefault();
			});

			function endPan() {
				isPanning = false;
				zoomPanOverlay.classList.remove('dragging');
			}
			zoomPanOverlay.addEventListener('pointerup', endPan);
			zoomPanOverlay.addEventListener('pointercancel', endPan);

		} else {
			// Fallback: simple viewer
			container.style.cssText = 'width:' + Math.round(pageWidth) + 'px; height:' + Math.round(pageHeight) + 'px; margin:0 auto; background:#fff; border-radius:4px; overflow:hidden; box-shadow:0 10px 40px rgba(0,0,0,0.3);';

			function showPage(num) {
				if (num >= 0 && num < pages.length) {
					currentPage = num;
					preloadAround(num);
					container.innerHTML = '';
					container.appendChild(pages[num].cloneNode(true));
					updateNav();
				}
			}

			showPage(0);

			document.getElementById('btn-prev').addEventListener('click', function() {
				showPage(currentPage - 1);
			});

			document.getElementById('btn-next').addEventListener('click', function() {
				showPage(currentPage + 1);
			});
		}

		// Jump to a given 0-based page index, used by dots, category index and thumbnails
		var suppressFlipSync = false;
		function goToPage(idx) {
			if (pageFlip) {
				currentPage = idx;
				preloadAround(idx);
				suppressFlipSync = true;
				pageFlip.flip(idx);
				updateNav();
			} else {
				showPage(idx);
			}
		}

		// Update navigation
		function updateNav() {
			document.getElementById('page-info').textContent = (currentPage + 1) + ' / ' + totalPages;

			// Update dots (show max 20)
			var dotsContainer = document.getElementById('nav-dots');
			dotsContainer.innerHTML = '';
			var step = Math.max(1, Math.floor(totalPages / 20));
			for (var i = 0; i < totalPages; i += step) {
				var dot = document.createElement('div');
				dot.className = 'nav-dot' + (i === currentPage || (currentPage >= i && currentPage < i + step) ? ' active' : '');
				dot.setAttribute('data-page', i);
				dot.addEventListener('click', function() {
					goToPage(parseInt(this.getAttribute('data-page')));
				});
				dotsContainer.appendChild(dot);
			}

			// Highlight current page in the "Páginas" panel, if it's been built already, and
			// keep it scrolled into view — like the browser's built-in PDF page sidebar
			var thumbWraps = document.querySelectorAll('#cataflip-thumbs-grid .cataflip-thumb-wrap');
			thumbWraps.forEach(function(wrap, idx) {
				var isActive = idx === currentPage;
				wrap.classList.toggle('active', isActive);
				if (isActive && document.getElementById('panel-thumbnails').classList.contains('active')) {
					wrap.scrollIntoView({ block: 'nearest' });
				}
			});

			// Highlight whichever category range the current page falls in
			if (indexItems.length) {
				var activeIndex = 0;
				indexItems.forEach(function(item, idx) {
					if (parseInt(item.getAttribute('data-page')) <= currentPage) {
						activeIndex = idx;
					}
				});
				indexItems.forEach(function(item, idx) {
					item.classList.toggle('active', idx === activeIndex);
				});
			}
		}

		updateNav();

		// Keyboard navigation
		document.addEventListener('keydown', function(e) {
			if (e.key === 'Escape') {
				closeAllPanels();
				return;
			}
			// Don't hijack arrow keys while a panel is open
			if (document.querySelector('.cataflip-panel-overlay.active')) {
				return;
			}
			if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
				if (pageFlip) { preloadAround(currentPage + 1); pageFlip.flipNext(); } else showPage(currentPage + 1);
			}
			if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
				if (pageFlip) { preloadAround(currentPage - 1); pageFlip.flipPrev(); } else showPage(currentPage - 1);
			}
		});

		// Fullscreen
		document.getElementById('btn-fullscreen').addEventListener('click', function() {
			if (!document.fullscreenElement) {
				document.documentElement.requestFullscreen();
			} else {
				document.exitFullscreen();
			}
		});

		// Zoom. The book is rendered at a fixed native size (pageWidth x pageHeight, see
		// "CONGELACIÓN ABSOLUTA DE MEDIDAS" above) regardless of screen size, so on a phone
		// it's wider than the viewport. baseScale shrinks it to fit the current
		// viewport/toolbar space; zoomLevel is then the user's own zoom on TOP of that fit,
		// so 1x always means "fits the screen" on any device, not "native 595px". minZoom is
		// deliberately 1, not <1: zooming OUT past "fits the screen" would just shrink the book
		// inside a bigger empty frame, which isn't useful — 100% is already the smallest
		// sensible view.
		var zoomLevel = 1;
		var minZoom = 1;
		var maxZoom = 2.5;
		var zoomStep = 0.15;
		var panX = 0;
		var panY = 0;
		var baseScale = 1;
		var centerOffsetX = 0;
		var centerOffsetY = 0;
		var mainTopPadding = 0; // kept in sync with computeBaseScale()'s topMargin, used by applyZoom() below
		var mainBottomPadding = 0; // kept in sync with computeBaseScale()'s bottomMargin, used by applyZoom() below
		var isMobileLayout = false; // kept in sync with computeBaseScale()'s isMobile, used by applyZoom() below
		var panYMin = 0;
		var panYMax = 0;

		var catalogMain = document.querySelector('.catalog-main');
		var catalogNav = document.querySelector('.catalog-nav');

		// Fits the book into whatever room is actually available, top/bottom padding included,
		// instead of guessing a fixed reserve — a hardcoded number drifts out of sync the moment
		// the toolbar's own CSS (button size, padding) changes, leaving needless dead space above
		// and below the book (or, if guessed too small, letting the book sit under the toolbar).
		// Deliberately uncapped at 1: the book's "native" pageWidth/pageHeight is just an internal
		// rendering resolution (see "CONGELACIÓN ABSOLUTA DE MEDIDAS" above), not a quality ceiling
		// — the page content is live HTML/CSS, not a fixed-resolution raster, so scaling it past 1
		// to actually fill the screen is preferable to leaving the fit-to-screen size stuck below
		// the available space.
		function computeBaseScale() {
			var isMobile = window.innerWidth <= 768;
			var horizontalMargin = isMobile ? 20 : 40; // matches .catalog-main's left+right padding
			var topMargin = isMobile ? 6 : 8;
			var toolbarHeight = catalogNav ? catalogNav.getBoundingClientRect().height : (isMobile ? 64 : 72);
			var bottomMargin = toolbarHeight + topMargin;

			mainTopPadding = topMargin;
			mainBottomPadding = bottomMargin;
			isMobileLayout = isMobile;

			if (catalogMain) {
				catalogMain.style.paddingTop = topMargin + 'px';
				catalogMain.style.paddingBottom = bottomMargin + 'px';
			}

			var verticalReserve = topMargin + bottomMargin;
			var availableWidth = window.innerWidth - horizontalMargin;
			var availableHeight = window.innerHeight - verticalReserve;
			var scale = Math.min(availableWidth / bookRenderWidth, availableHeight / pageHeight);
			return scale > 0 ? scale : 1;
		}

		// Keep at least the whole book's edge reachable but never draggable entirely off
		// past that edge into empty space, so the user can't pan it out of view and "lose"
		// it. X is analytic (symmetric around the window's horizontal center, which
		// centerOffsetX below guarantees). Y can't use the same symmetric analytic formula:
		// .catalog-main has asymmetric top/bottom padding (a small top margin vs. the taller
		// bottom margin reserved for the fixed toolbar, set dynamically in computeBaseScale()),
		// so the book's natural resting position is NOT vertically centered on the window, and
		// a "±(scaledHeight-viewport)/2" formula under-allows panning toward whichever edge
		// sits closer to that natural position (bottom row/footer
		// unreachable). panYMin/panYMax are measured instead, in applyZoom() below.
		//
		// edgePanSlack adds a bit of extra travel PAST the point where the content's edge
		// exactly touches the viewport edge — requested directly (2026-09-01): a hard stop
		// exactly at the edge felt too tight/restrictive when zoomed in a lot, so give some
		// breathing room on the sides instead of clamping right at the content boundary.
		var edgePanSlack = 80;
		function clampPan() {
			var scaledWidth = bookRenderWidth * baseScale * zoomLevel;
			var maxPanX = Math.max(0, (scaledWidth - window.innerWidth) / 2) + edgePanSlack;
			panX = Math.min(maxPanX, Math.max(-maxPanX, panX));
			panY = Math.min(panYMax, Math.max(panYMin, panY));
		}

		// Shows the user's own zoom (zoomLevel), not the combined baseScale*zoomLevel —
		// baseScale is an internal fit-to-screen factor that varies by device/window size and
		// means nothing to the user, whereas zoomLevel=1 ("100%") consistently means "fits the
		// screen" on any device, matching the +/- buttons' own step. Surfacing this was asked
		// for specifically because pan/clamp behavior differs by zoom level (more of the book
		// overflows the viewport — and needs panning to reach — the higher it is).
		var zoomInfoEl = document.getElementById('zoom-info');
		function updateZoomIndicator() {
			if (zoomInfoEl) {
				zoomInfoEl.textContent = Math.round(zoomLevel * 100) + '%';
			}
		}

		// translate() first (applied last/outermost) means these move the book by exact
		// screen pixels regardless of the scale factor also in this transform.
		function setTransform() {
			clampPan();
			container.style.transform = 'translate(' + (centerOffsetX + panX) + 'px, ' + (centerOffsetY + panY) + 'px) scale(' + (baseScale * zoomLevel).toFixed(3) + ')';
			container.style.transformOrigin = 'center center';
		}

		// anchor (optional) = { fracX, fracY, screenX, screenY } — fracX/fracY identify WHICH
		// point of the page (as a 0..1 fraction of its own box, captured by the caller from
		// the box's rect BEFORE this zoom change) should end up back under screen position
		// (screenX, screenY) after the zoom. This is what makes zooming go straight to the
		// spot the user pinched/clicked on instead of always re-expanding from the book's own
		// centered/anchored rest position, forcing a separate manual pan afterward — matches
		// how the dflip reference viewer's zoom behaves, requested directly (2026-09-01).
		// Omit anchor (e.g. on window resize) to just preserve the current pan as before.
		function applyZoom(anchor) {
			// #flipbook-container has a CSS `transition: transform 0.2s ease` for a smooth
			// zoom-button animation — but this function calibrates centerOffsetX/panYMin/
			// panYMax by setting transform, then immediately reading getBoundingClientRect().
			// With the transition active, that read can land mid-animation (still easing from
			// the *previous* transform) instead of the just-set target, silently throwing off
			// every measurement below by a few px — which is exactly why the amount of header/
			// footer clipping when fully panned varied from one zoom level to the next. Disable
			// the transition for the whole calibration dance so every intermediate transform is
			// applied and measured instantly, then restore it — since the final correct value is
			// already in place before it's restored, this doesn't re-trigger any animation.
			var prevTransition = container.style.transition;
			container.style.transition = 'none';

			// The book's native (pre-scale) layout box can be much wider AND taller/shorter
			// than its visual, scaled size — transform:scale() never changes layout size, only
			// paint — so flexbox centers/positions it based on that oversized (or undersized)
			// native box, not the actually-visible scaled content. On X that just meant
			// horizontal drift; on Y, with transform-origin:center center, it shrinks the
			// content toward the native box's own center — which on mobile portrait (baseScale
			// well under 1) left a huge empty gap above the book and pushed its bottom to
			// nearly touch/hide under the fixed toolbar, ignoring the small/large asymmetric
			// top/bottom padding computeBaseScale() set up specifically to control this. Measure
			// where the content actually landed and correct both axes: X back to the window's
			// horizontal center (matches the symmetric left/right padding); Y depends on
			// isMobileLayout (see desiredTop below).
			//
			// panX/panY are zeroed for this whole measure-and-correct pass, not just
			// centerOffsetX/Y. They used to be left as-is, which meant this measurement baked
			// the user's CURRENT pan position into centerOffsetX/Y as if it were part of the
			// native-box centering artifact — since the very next setTransform() then adds
			// panX/panY back on top of that, the two silently canceled out and the book
			// snapped back to dead center on every applyZoom() call (every zoom +/- click,
			// pinch frame, or resize) while the user was panned, discarding whatever they'd
			// just dragged to look at. Zeroing them here isolates the measurement to just the
			// centering artifact; the real pan position is restored and re-clamped (not
			// reset) further below.
			var savedPanX = panX;
			var savedPanY = panY;
			panX = 0;
			panY = 0;

			centerOffsetX = 0;
			centerOffsetY = 0;
			setTransform();
			var rect = container.getBoundingClientRect();
			centerOffsetX = (window.innerWidth / 2) - (rect.left + rect.width / 2);

			// desiredTop is expressed relative to the WINDOW (not .catalog-main's own
			// getBoundingClientRect()) — .catalog-main is a flex item whose content is the
			// book's NATIVE (unscaled) box, which forces the flex container itself to grow
			// past 100vh on mobile (flex items don't shrink below their content's min size by
			// default), so .catalog-main's own rect.height/top can't be trusted as "the
			// viewport". window.innerHeight is reliable and .catalog-main has no preceding
			// sibling taking up space, so its top is always effectively 0.
			var desiredTop;
			if (isMobileLayout) {
				// On mobile, width is almost always the binding constraint on baseScale (the
				// book's native aspect ratio doesn't match a typical phone viewport's), which
				// leaves a lot of vertical slack. Top-anchoring (like desktop/tablet, below)
				// dumped ALL of that slack below the book — asked directly (2026-09-01) to
				// split it evenly above/below instead, since on mobile it read as too much
				// empty space specifically at the bottom.
				var availableH = window.innerHeight - mainTopPadding - mainBottomPadding;
				desiredTop = mainTopPadding + Math.max(0, (availableH - rect.height) / 2);
			} else {
				// Desktop/tablet: keep the book anchored as close to the top as possible
				// (the usual case there is much less leftover slack, and it reads better
				// hugging the top than centered with a gap above).
				desiredTop = mainTopPadding;
			}
			centerOffsetY = desiredTop - rect.top;
			setTransform();

			// Recompute how far panY is allowed to travel at the new zoom level, by measuring
			// where the book actually sits (at panY=0) relative to the viewport, instead of
			// assuming it's vertically centered (see clampPan() comment above).
			panYMin = -Infinity;
			panYMax = Infinity;
			setTransform(); // panY is still 0 from above
			var vRect = container.getBoundingClientRect();
			if (vRect.height > window.innerHeight) {
				panYMax = -vRect.top;
				panYMin = window.innerHeight - vRect.bottom;
			} else {
				panYMin = 0;
				panYMax = 0;
			}

			if (anchor) {
				// vRect is the box's "rest" position at the NEW scale (panX=panY=0, just
				// measured above for the panYMin/panYMax pass) — find where anchor's fraction
				// of the box now sits there, and pan by the difference to land it back under
				// (anchor.screenX, anchor.screenY). clampPan() (inside setTransform() below)
				// still applies, so an anchor near the page edge just clamps like any other
				// pan instead of overshooting past the book.
				var targetX = vRect.left + anchor.fracX * vRect.width;
				var targetY = vRect.top + anchor.fracY * vRect.height;
				panX = anchor.screenX - targetX;
				panY = anchor.screenY - targetY;
			} else {
				// No anchor given: restore the user's actual pan and let clampPan() (inside
				// setTransform() below) fit it into the new zoom level's bounds — preserves
				// position instead of recentering.
				panX = savedPanX;
				panY = savedPanY;
			}
			setTransform();

			// Force layout to flush before handing the transition back, so the browser has no
			// "previous" transform value left to animate from on the next change.
			void container.offsetHeight;
			container.style.transition = prevTransition;

			if (zoomPanOverlay) {
				var zoomed = zoomLevel > 1;
				zoomPanOverlay.classList.toggle('active', zoomed);
				if (!zoomed) {
					// Resetting the variables alone doesn't move anything on screen — nothing
					// re-applies them to the CSS transform after this point otherwise, so the
					// book stayed visually panned/off-center even after returning to 100%
					// (reported directly). The transition is back on by now (restored just
					// above), so this snaps back to center with the same smooth animation as
					// any other zoom change, not an abrupt jump.
					panX = 0;
					panY = 0;
					setTransform();
				}
			}

			updateZoomIndicator();
		}

		// The fallback viewer (no St.PageFlip) always shows a single page regardless of
		// screen width — only the real St.PageFlip spreads two pages side by side.
		if (!pageFlip) {
			bookRenderWidth = pageWidth;
		}

		baseScale = computeBaseScale();
		applyZoom();

		var baseScaleResizeTimer = null;
		window.addEventListener('resize', function() {
			clearTimeout(baseScaleResizeTimer);
			baseScaleResizeTimer = setTimeout(function() {
				baseScale = computeBaseScale();
				applyZoom();
			}, 150);
		});

		// Pinch-to-zoom. St.PageFlip's own touch handling only ever sees single-finger
		// touches (a real pinch always has 2), so this only needs to intercept the
		// 2-finger case — normal one-finger swipe-to-flip at 1x zoom is untouched. Listened
		// for on the capture phase of #flipbook-container, an ancestor of St.PageFlip's own
		// touch target, so stopPropagation() here keeps the gesture from ever reaching it.
		function touchDistance(touches) {
			var dx = touches[0].clientX - touches[1].clientX;
			var dy = touches[0].clientY - touches[1].clientY;
			return Math.sqrt(dx * dx + dy * dy);
		}

		var isPinching = false;
		// Stays true for the WHOLE pinch gesture, including the tail end where fingers lift
		// one at a time — unlike isPinching (which flips false as soon as touches drop below
		// 2), this only clears once every finger is off the screen. Needed because touchend
		// events must keep being blocked from reaching St.PageFlip through that entire lift
		// sequence (see the touchend listener below for why).
		var pinchActive = false;
		var pinchStartDist = 0;
		var pinchStartZoom = 1;
		var pinchRafPending = false;
		var singleTouchStartPos = null;

		// St.PageFlip listens on `window` (not `container`) for touchend, per its vendored
		// source (`window.addEventListener("touchend", this.onTouchEnd)`) — it commits a
		// flip only if the touch moved more than swipeDistance from its own internally
		// stored start point, then ALWAYS calls `userStop()`, which is what resolves/settles
		// the drag-curl animation either way. Dispatching a synthetic touchend positioned AT
		// that same start point keeps its measured delta ~0 (well under swipeDistance), so it
		// safely reverts instead of committing a flip, while still fully resetting its
		// internal state (`this.touchPoint = null`) and finishing the animation. Needed
		// because the very first finger's real touchstart always reaches St.PageFlip
		// untouched (needed for normal one-finger swipe-to-flip at 1x zoom to keep working),
		// so by the time a second finger confirms this is a pinch, it may already be mid-way
		// through animating a drag-curl from that first finger — and since every subsequent
		// real touch event gets blocked for our own pinch handling from here on, it would
		// otherwise never receive anything telling it the gesture ended, leaving the curl
		// frozen mid-page forever (reported directly: "el cambio de hojas se queda pegado").
		function cancelStPageFlipTouch(x, y) {
			if (typeof Touch === 'undefined' || typeof TouchEvent === 'undefined') {
				return;
			}
			try {
				var fakeTouch = new Touch({ identifier: -9999, target: container, clientX: x, clientY: y, pageX: x, pageY: y, screenX: x, screenY: y });
				var evt = new TouchEvent('touchend', {
					bubbles: true,
					cancelable: true,
					touches: [],
					targetTouches: [],
					changedTouches: [fakeTouch]
				});
				window.dispatchEvent(evt);
			} catch (err) {
				// Touch/TouchEvent constructors aren't available in every browser (notably
				// desktop Safari) — nothing more to do if construction fails; those browsers
				// don't deliver real multi-touch pinch gestures the same way either.
			}
		}

		container.addEventListener('touchstart', function(e) {
			if (e.touches.length === 1) {
				singleTouchStartPos = { x: e.touches[0].clientX, y: e.touches[0].clientY };
			} else if (e.touches.length === 2) {
				isPinching = true;
				pinchActive = true;

				if (singleTouchStartPos) {
					cancelStPageFlipTouch(singleTouchStartPos.x, singleTouchStartPos.y);
				}

				// A pinch usually starts with one finger landing slightly before the other,
				// which may have already kicked off a single-finger pan on zoomPanOverlay
				// (each touch also fires its own pointer event there) — cancel it so the
				// two gestures don't fight over panX/panY.
				isPanning = false;
				if (zoomPanOverlay) {
					zoomPanOverlay.classList.remove('dragging');
				}
				pinchStartDist = touchDistance(e.touches);
				pinchStartZoom = zoomLevel;
				e.preventDefault();
				e.stopPropagation();
			}
		}, { passive: false, capture: true });

		var pinchLastTouch1 = null, pinchLastTouch2 = null;

		container.addEventListener('touchmove', function(e) {
			if (!isPinching || e.touches.length !== 2) {
				return;
			}
			var ratio = touchDistance(e.touches) / pinchStartDist;
			zoomLevel = Math.min(maxZoom, Math.max(minZoom, +(pinchStartZoom * ratio).toFixed(2)));
			// Keep the latest finger positions around for the rAF callback below — several
			// touchmove events can fire before a frame executes, and by then this handler's
			// own local e.touches would be stale, so the callback reads these instead.
			pinchLastTouch1 = { x: e.touches[0].clientX, y: e.touches[0].clientY };
			pinchLastTouch2 = { x: e.touches[1].clientX, y: e.touches[1].clientY };
			if (!pinchRafPending) {
				pinchRafPending = true;
				requestAnimationFrame(function() {
					// The pinch midpoint is the natural "point of interest" — anchoring zoom
					// there is what makes the content under your fingers stay under your
					// fingers as you pinch, instead of the whole page re-expanding from its
					// own center and leaving you to pan afterward to find what you wanted.
					var midX = (pinchLastTouch1.x + pinchLastTouch2.x) / 2;
					var midY = (pinchLastTouch1.y + pinchLastTouch2.y) / 2;
					// Measured against the box's CURRENT (pre-this-zoom-step) rendered rect —
					// setTransform() only ever runs inside applyZoom(), so this still reflects
					// the previous frame's scale/position right up until applyZoom() below
					// changes it.
					var rectBefore = container.getBoundingClientRect();
					applyZoom({
						fracX: (midX - rectBefore.left) / rectBefore.width,
						fracY: (midY - rectBefore.top) / rectBefore.height,
						screenX: midX,
						screenY: midY
					});
					pinchRafPending = false;
				});
			}
			e.preventDefault();
			e.stopPropagation();
		}, { passive: false, capture: true });

		// touchend/touchcancel must ALSO be blocked from reaching St.PageFlip for the whole
		// pinch, not just touchstart/touchmove — the first finger's touchstart (before the
		// second finger lands) always reaches St.PageFlip's own drag-to-flip listener
		// untouched (that's needed for normal one-finger swipe-to-flip at 1x zoom to keep
		// working), so it starts tracking a potential flip from that very first contact
		// point. Blocking only touchmove starves it of further position updates but leaves
		// its drag-start reference alive; if the un-blocked touchend below then reached it,
		// it would evaluate that stale start point against wherever the lifted finger ended
		// up — which after spreading two fingers apart in a pinch can easily be far enough
		// to cross the flip's swipe threshold, changing the page from a pinch that happened
		// entirely in the center of the page, nowhere near its edge. Block every touchend
		// until every finger is off the screen (pinchActive), not just until the count drops
		// below 2 (isPinching) — the final single-finger-lift touchend needs blocking too.
		function endPinchTouch(e) {
			if (pinchActive) {
				e.preventDefault();
				e.stopPropagation();
			}
			if (e.touches.length < 2) {
				isPinching = false;
			}
			if (e.touches.length === 0) {
				pinchActive = false;
				singleTouchStartPos = null;
			}
		}
		container.addEventListener('touchend', endPinchTouch, { passive: false, capture: true });
		container.addEventListener('touchcancel', endPinchTouch, { passive: false, capture: true });

		// A button press has no touch/cursor position of its own to anchor to — the viewport
		// center is the closest equivalent to "the spot the user is currently looking at",
		// so +/- zoom in/out on whatever's currently centered in view instead of jumping back
		// to the book's own centered/anchored rest position each time.
		function zoomFromViewportCenter() {
			var rectBefore = container.getBoundingClientRect();
			var cx = window.innerWidth / 2;
			var cy = window.innerHeight / 2;
			applyZoom({
				fracX: (cx - rectBefore.left) / rectBefore.width,
				fracY: (cy - rectBefore.top) / rectBefore.height,
				screenX: cx,
				screenY: cy
			});
		}

		document.getElementById('btn-zoomin').addEventListener('click', function() {
			zoomLevel = Math.min(maxZoom, +(zoomLevel + zoomStep).toFixed(2));
			zoomFromViewportCenter();
		});

		document.getElementById('btn-zoomout').addEventListener('click', function() {
			zoomLevel = Math.max(minZoom, +(zoomLevel - zoomStep).toFixed(2));
			zoomFromViewportCenter();
		});

		// Panels (category index + thumbnails)
		function closeAllPanels() {
			document.querySelectorAll('.cataflip-panel-overlay').forEach(function(panel) {
				panel.classList.remove('active');
			});
		}

		document.querySelectorAll('.cataflip-panel-overlay').forEach(function(panel) {
			panel.addEventListener('click', function(e) {
				if (e.target === panel) {
					closeAllPanels();
				}
			});
		});

		document.querySelectorAll('[data-close-panel]').forEach(function(btn) {
			btn.addEventListener('click', closeAllPanels);
		});

		// Category index. Stays open after picking a category — same as the "Páginas"
		// panel — so the user can keep jumping around without reopening it each time.
		var btnIndex = document.getElementById('btn-index');
		if (btnIndex) {
			btnIndex.addEventListener('click', function() {
				closeAllPanels();
				document.getElementById('panel-index').classList.add('active');
			});

			indexItems.forEach(function(item) {
				item.addEventListener('click', function() {
					goToPage(parseInt(this.getAttribute('data-page')));
				});
			});
		}

		// Páginas panel (built lazily from the same page HTML used by the flipbook, scaled
		// down). Stays open after picking a page, like a browser's built-in PDF page
		// sidebar, so the user can keep browsing while it's open.
		var thumbsBuilt = false;

		// Thumbnails reuse the same page HTML (full-resolution photos, just scaled down
		// visually) — cloning it via innerHTML for every page at once would re-trigger the
		// same "download everything" problem preloadAround() above exists to avoid. Instead
		// each thumbnail's <img data-src> is only resolved once it actually scrolls into the
		// panel's viewport.
		var thumbObserver = (typeof IntersectionObserver !== 'undefined') ? new IntersectionObserver(function(entries) {
			entries.forEach(function(entry) {
				if (!entry.isIntersecting) {
					return;
				}
				entry.target.querySelectorAll('img[data-src]').forEach(function(img) {
					img.src = img.getAttribute('data-src');
				});
				thumbObserver.unobserve(entry.target);
			});
		}, { root: document.querySelector('#panel-thumbnails .cataflip-panel-body'), rootMargin: '200px' }) : null;

		function buildThumbnails() {
			if (thumbsBuilt) {
				return;
			}
			thumbsBuilt = true;

			var grid = document.getElementById('cataflip-thumbs-grid');
			// 2 columns, sized to whatever width the docked/drawer panel actually has
			var gap = 10;
			var thumbWidth = Math.floor((grid.clientWidth - gap) / 2) || 100;
			var scale = thumbWidth / pageWidth;
			var thumbHeight = Math.round(pageHeight * scale);

			pagesData.forEach(function(el, idx) {
				var wrap = document.createElement('div');
				wrap.className = 'cataflip-thumb-wrap' + (idx === currentPage ? ' active' : '');

				var thumb = document.createElement('div');
				thumb.className = 'cataflip-thumb';
				thumb.style.height = thumbHeight + 'px';

				var inner = document.createElement('div');
				inner.className = 'cataflip-thumb-inner';
				inner.style.width = pageWidth + 'px';
				inner.style.height = pageHeight + 'px';
				inner.style.transform = 'scale(' + scale + ')';
				inner.innerHTML = el.innerHTML;
				// Ask image.php for the small cached variant instead of the full-res photo
				// used by the flipbook page itself — this grid can end up rendering every
				// page of the catalog as the user scrolls, so reusing the full-size URL
				// here would multiply the catalog's bandwidth by however many pages get
				// scrolled past, just to show a tiny preview.
				inner.querySelectorAll('img[data-src]').forEach(function(img) {
					var src = img.getAttribute('data-src');
					img.setAttribute('data-src', src + (src.indexOf('?') === -1 ? '?' : '&') + 'thumb=1');
				});
				if (thumbObserver) {
					thumbObserver.observe(inner);
				} else {
					inner.querySelectorAll('img[data-src]').forEach(function(img) {
						img.src = img.getAttribute('data-src');
					});
				}

				var num = document.createElement('div');
				num.className = 'cataflip-thumb-num';
				num.textContent = idx + 1;

				thumb.appendChild(inner);
				wrap.appendChild(thumb);
				wrap.appendChild(num);
				wrap.addEventListener('click', function() {
					goToPage(idx);
				});
				grid.appendChild(wrap);
			});
		}

		document.getElementById('btn-thumbnails').addEventListener('click', function() {
			buildThumbnails();
			closeAllPanels();
			document.getElementById('panel-thumbnails').classList.add('active');
		});

        // Hide loader when ready
        setTimeout(function() {
            var loader = document.getElementById('cataflip-loader');
            loader.style.opacity = '0';
            loader.style.transition = 'opacity 0.5s';
            setTimeout(function() { loader.style.display = 'none'; }, 500);
        }, 500);

	});
	</script>

</body>
</html>
<?php
}


/**
 * Show maintenance page when catalog is disabled
 */
function showMaintenancePage($catalog_title)
{
	global $langs;
?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo dol_escape_htmltag($catalog_title); ?> - Mantenimiento</title>
	<meta name="robots" content="noindex">
	<link rel="icon" href="image.php?type=company">
	<link rel="shortcut icon" href="image.php?type=company">
	<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;600;700&display=swap" rel="stylesheet">
	<style>
		* { margin: 0; padding: 0; box-sizing: border-box; }
		body {
			font-family: 'Montserrat', sans-serif;
			background: #1a1a2e;
			min-height: 100vh;
			display: flex;
			align-items: center;
			justify-content: center;
			color: #fff;
			text-align: center;
			padding: 40px;
		}
		.maintenance {
			max-width: 500px;
		}
		.maintenance-icon {
			font-size: 64px;
			margin-bottom: 24px;
			opacity: 0.6;
		}
		.maintenance-title {
			font-size: 28px;
			font-weight: 700;
			letter-spacing: 3px;
			margin-bottom: 16px;
		}
		.maintenance-msg {
			font-size: 16px;
			color: rgba(255,255,255,0.5);
			line-height: 1.6;
		}
		.maintenance-bar {
			width: 60px;
			height: 3px;
			background: #e84393;
			margin: 24px auto;
			border-radius: 2px;
		}
		.maintenance-footer {
			margin-top: 40px;
			font-size: 10px;
			color: rgba(255,255,255,0.15);
			letter-spacing: 2px;
		}
	</style>
</head>
<body>
	<div class="maintenance">
		<div class="maintenance-icon">📖</div>
		<div class="maintenance-title"><?php echo dol_escape_htmltag($catalog_title); ?></div>
		<div class="maintenance-bar"></div>
		<div class="maintenance-msg"><?php echo $langs->trans("CataflipMaintenanceMessage"); ?></div>
		<div class="maintenance-footer">CATAFLIP</div>
	</div>
</body>
</html>
<?php
}