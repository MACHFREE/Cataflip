<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * Print catalog page - Renders all catalog pages in A4 format
 * Uses the same templates as the flipbook web view
 * The browser handles PDF generation via print dialog
 */

// A valid single-use pdf_token (see CataflipPdfToken) replaces the login for server-side PDF
// generation; NOLOGIN only skips the login here, the token is still enforced below.
$cataflip_pdf_token = isset($_GET['pdf_token']) ? (string) $_GET['pdf_token'] : '';
if ($cataflip_pdf_token !== '') {
	if (!defined('NOLOGIN')) define('NOLOGIN', '1');
	if (!defined('NOIPCHECK')) define('NOIPCHECK', '1');
}

// Load Dolibarr environment (minimal, no menu)
if (!defined('NOREQUIREMENU')) define('NOREQUIREMENU', '1');
if (!defined('NOCSRFCHECK')) define('NOCSRFCHECK', '1');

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

global $conf, $db, $langs, $user;

// Check login, or a valid one-time token
$token_data = false;
if ($cataflip_pdf_token !== '') {
	dol_include_once('/cataflip/class/CataflipPdfToken.class.php');
	$token_data = (new CataflipPdfToken($conf->cataflip->multidir_output[$conf->entity]))->consume($cataflip_pdf_token);
	if (!$token_data) {
		http_response_code(403);
		die('Invalid or expired token');
	}
} elseif (empty($user->id)) {
	die('Not authenticated');
} elseif (!$user->hasRight('cataflip', 'pdf', 'generate')) {
	http_response_code(403);
	die('Forbidden');
}

$langs->loadLangs(array("cataflip@cataflip"));

// Load generator
dol_include_once('/cataflip/class/Cataflipgenerator.class.php');

// Prices are hidden by default (e.g. a catalog handed out to a distributor's own
// customers); append &price=1 (or &price=yes) to get the priced PDF instead.
$show_prices = in_array(GETPOST('price', 'aZ09'), array('1', 'yes'), true) && $user->hasRight('cataflip', 'prices', 'read');
if ($token_data) {
	$show_prices = $token_data['show_prices']; // fixed when the token was issued
}

// Token access is anonymous, so use the public image proxy (document.php needs rights)
$generator = new CataflipGenerator($db, (bool) $token_data, $show_prices);
$num_pages = $generator->generate();

if ($num_pages <= 0) {
	die('No hay páginas para generar');
}

$catalog_title = $generator->catalog_title;
if ($show_prices) {
	$catalog_title = 'CATÁLOGO CON PRECIOS - '.$catalog_title;
}
$total_pages = count($generator->pages);
?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo dol_escape_htmltag($catalog_title); ?> - PDF</title>

	<!-- Load same fonts used in flipbook templates -->
	<link rel="preconnect" href="https://fonts.googleapis.com">
	<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
	<link href="https://fonts.googleapis.com/css2?family=Heebo:wght@100..900&display=swap" rel="stylesheet">

	<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }

    body { background: #4a4a4a; font-family: 'Heebo', Arial, sans-serif; }

    .print-toolbar {
        position: fixed; top: 0; left: 0; right: 0; z-index: 1000;
        background: #1a1a2e; padding: 12px 24px;
        display: flex; align-items: center; justify-content: space-between;
        box-shadow: 0 2px 10px rgba(0,0,0,0.3);
    }
    .print-toolbar-title { color: #fff; font-size: 16px; font-weight: 600; letter-spacing: 1px; }
    .print-toolbar-info { color: rgba(255,255,255,0.5); font-size: 12px; }
    .print-toolbar-actions { display: flex; gap: 10px; }
    .btn-print {
        background: #00a651; color: #fff; border: none; padding: 10px 24px;
        border-radius: 6px; font-size: 14px; font-weight: 600; cursor: pointer;
    }
    .btn-print:hover { background: #008c44; }
    .btn-close {
        background: rgba(255,255,255,0.1); color: #fff;
        border: 1px solid rgba(255,255,255,0.2); padding: 10px 20px;
        border-radius: 6px; font-size: 14px; cursor: pointer;
    }
    .btn-close:hover { background: rgba(255,255,255,0.2); }

    .pages-container {
        padding-top: 70px; display: flex; flex-direction: column;
        align-items: center; gap: 20px; padding-bottom: 40px;
    }

    .loading-overlay {
        position: fixed; top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(26,26,46,0.95); z-index: 2000;
        display: flex; flex-direction: column; align-items: center; justify-content: center;
    }
    .loading-spinner {
        width: 40px; height: 40px; border: 3px solid rgba(255,255,255,0.1);
        border-top-color: #00a651; border-radius: 50%; animation: spin 0.8s linear infinite;
    }
    .loading-text { color: rgba(255,255,255,0.6); font-size: 14px; margin-top: 16px; }
    @keyframes spin { to { transform: rotate(360deg); } }

    /* Page container = A4 */
    .catalog-page {
        width: 210mm;
        height: 297mm;
        overflow: hidden;
        background: #fff;
        box-shadow: 0 4px 20px rgba(0,0,0,0.3);
    }

    /* Inner page = flipbook dimensions, scaled to fill A4 */
    .page-inner {
        width: 595px;
        height: 842px;
        transform: scale(1.334, 1.334);
        transform-origin: top left;
    }

    @media print {
        body { background: #fff; }
        .print-toolbar, .loading-overlay { display: none !important; }
        .pages-container { padding: 0; gap: 0; }
        .catalog-page {
            box-shadow: none;
            page-break-after: always;
            page-break-inside: avoid;
        }
        .catalog-page:last-child { page-break-after: auto; }
        * {
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
            color-adjust: exact !important;
        }
    }

    @page { size: A4 portrait; margin: 0; }
</style>

	
</head>
<body>

	<!-- Loading overlay -->
	<div class="loading-overlay" id="loading">
		<div class="loading-spinner"></div>
		<div class="loading-text">Preparando catálogo para impresión...</div>
	</div>

	<!-- Toolbar (hidden when printing) -->
	<div class="print-toolbar">
		<div>
			<div class="print-toolbar-title"><?php echo dol_escape_htmltag($catalog_title); ?></div>
			<div class="print-toolbar-info"><?php echo $total_pages; ?> páginas — Vista de impresión</div>
		</div>
		<div class="print-toolbar-actions">
			<button class="btn-print" onclick="window.print();">📄 Guardar como PDF</button>
			<button class="btn-close" onclick="window.close();">Cerrar</button>
		</div>
	</div>

	<!-- Catalog pages -->
	<div class="pages-container">
		<?php
		// Server-side PDF (token access only): ?pages=1-20 renders just that slice so a huge
		// catalog can be printed by chunks; numbering keeps the original page numbers.
		$from = 1;
		$to = $total_pages;
		if ($token_data && preg_match('/^(\d+)-(\d+)$/', (string) GETPOST('pages', 'alphanohtml'), $m)) {
		    $from = max(1, (int) $m[1]);
		    $to = min($total_pages, (int) $m[2]);
		}
		$page_num = 1;
		foreach ($generator->pages as $page) {
		    if ($page_num < $from || $page_num > $to) {
		        $page_num++;
		        continue;
		    }
		    echo '<div class="catalog-page">';
		    echo '<div class="page-inner">';
		    echo $generator->renderPage($page, $page_num);
		    echo '</div>';
		    echo '</div>';
		    $page_num++;
		}
		?>
	</div>

	<script>
		// Page images come as <img data-src="..."> with a transparent placeholder src
		// (see Cataflipgenerator::lazyImgAttr(), used by the same renderPage() this page
		// calls) so the web flipbook can lazy-load a handful of pages at a time. This
		// print view needs every photo up front, so resolve them all immediately.
		document.querySelectorAll('.catalog-page img[data-src]').forEach(function(img) {
			img.src = img.getAttribute('data-src');
		});

		// Hide loading and auto-trigger print when all images are loaded
		window.addEventListener('load', function() {
			// Wait for all images to finish loading
			var images = document.querySelectorAll('.catalog-page img');
			var loaded = 0;
			var total = images.length;

			if (total === 0) {
				ready();
				return;
			}

			function checkReady() {
				loaded++;
				if (loaded >= total) {
					ready();
				}
			}

			images.forEach(function(img) {
				if (img.complete) {
					checkReady();
				} else {
					img.addEventListener('load', checkReady);
					img.addEventListener('error', checkReady);
				}
			});

			// Fallback timeout (30 seconds max wait)
			setTimeout(ready, 30000);
		});

		var printTriggered = false;
		function ready() {
			if (printTriggered) return;
			printTriggered = true;

			var loading = document.getElementById('loading');
			loading.style.opacity = '0';
			loading.style.transition = 'opacity 0.5s';
			setTimeout(function() {
				loading.style.display = 'none';
				// Small delay then open print dialog
				setTimeout(function() {
					//window.print();
				}, 500);
			}, 500);
		}
	</script>

</body>
</html>
<?php
$db->close();