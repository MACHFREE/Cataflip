<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * Print catalog page - Generates PDF directly using jsPDF + html2canvas
 * Renders pages one by one to avoid memory issues
 * Shows progress bar and downloads PDF directly without print dialog
 */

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

if (empty($user->id)) {
	die('Not authenticated');
}
if (!$user->hasRight('cataflip', 'pdf', 'generate')) {
	http_response_code(403);
	die('Forbidden');
}

$langs->loadLangs(array("cataflip@cataflip"));

dol_include_once('/cataflip/class/Cataflipgenerator.class.php');

$generator = new CataflipGenerator($db, false, $user->hasRight('cataflip', 'prices', 'read'));
$num_pages = $generator->generate();

if ($num_pages <= 0) {
	die('No hay páginas para generar');
}

$catalog_title = $generator->catalog_title;
$total_pages = count($generator->pages);

$quality = GETPOST('quality', 'alpha');
if (empty($quality)) $quality = '0.7';
?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo dol_escape_htmltag($catalog_title); ?> - Generando PDF</title>
	<link rel="preconnect" href="https://fonts.googleapis.com">
	<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
	<link href="https://fonts.googleapis.com/css2?family=Heebo:wght@100..900&display=swap" rel="stylesheet">
<!-- 	<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.2/jspdf.umd.min.js"></script>
	<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script> -->

	<script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.2/dist/jspdf.umd.min.js"></script>
	<script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>


	<style>
		* { margin: 0; padding: 0; box-sizing: border-box; }
		body {
			background: #1a1a2e;
			font-family: 'Heebo', Arial, sans-serif;
			min-height: 100vh;
			display: flex;
			flex-direction: column;
			align-items: center;
			justify-content: center;
		}
		.generator-container {
			width: 90%;
			max-width: 500px;
			text-align: center;
		}
		.generator-title {
			color: #fff;
			font-size: 24px;
			font-weight: 700;
			letter-spacing: 2px;
			margin-bottom: 8px;
		}
		.generator-subtitle {
			color: rgba(255,255,255,0.4);
			font-size: 13px;
			letter-spacing: 1px;
			margin-bottom: 40px;
		}
		.progress-container {
			background: rgba(255,255,255,0.08);
			border-radius: 8px;
			padding: 30px;
			margin-bottom: 20px;
		}
		.progress-bar-outer {
			background: rgba(255,255,255,0.1);
			border-radius: 6px;
			height: 30px;
			overflow: hidden;
			margin-bottom: 16px;
		}
		.progress-bar-inner {
			background: linear-gradient(90deg, #0066b3, #00a651);
			height: 100%;
			width: 0%;
			border-radius: 6px;
			transition: width 0.3s ease;
			display: flex;
			align-items: center;
			justify-content: center;
		}
		.progress-percent {
			color: #fff;
			font-size: 12px;
			font-weight: 700;
		}
		.progress-status {
			color: rgba(255,255,255,0.6);
			font-size: 13px;
			margin-bottom: 8px;
		}
		.progress-detail {
			color: rgba(255,255,255,0.3);
			font-size: 11px;
		}
		.preview-container {
			margin-top: 20px;
			background: rgba(255,255,255,0.05);
			border-radius: 8px;
			padding: 15px;
		}
		.preview-label {
			color: rgba(255,255,255,0.3);
			font-size: 10px;
			letter-spacing: 1px;
			margin-bottom: 10px;
		}
		.preview-thumb {
			max-width: 200px;
			max-height: 280px;
			border-radius: 4px;
			box-shadow: 0 4px 15px rgba(0,0,0,0.3);
		}
		.completed-container {
			display: none;
			text-align: center;
		}
		.completed-icon { font-size: 48px; margin-bottom: 16px; }
		.completed-text {
			color: #00a651;
			font-size: 18px;
			font-weight: 700;
			margin-bottom: 8px;
		}
		.completed-info {
			color: rgba(255,255,255,0.4);
			font-size: 12px;
			margin-bottom: 24px;
		}
		.btn-download {
			background: #00a651;
			color: #fff;
			border: none;
			padding: 14px 32px;
			border-radius: 8px;
			font-size: 16px;
			font-weight: 600;
			cursor: pointer;
			margin-right: 10px;
		}
		.btn-download:hover { background: #008c44; }
		.btn-close {
			background: rgba(255,255,255,0.1);
			color: #fff;
			border: 1px solid rgba(255,255,255,0.2);
			padding: 14px 24px;
			border-radius: 8px;
			font-size: 16px;
			cursor: pointer;
		}
		.btn-close:hover { background: rgba(255,255,255,0.2); }
		.error-text {
			color: #e74c3c;
			font-size: 14px;
			margin-top: 16px;
			display: none;
		}
		#render-area {
			position: absolute;
			left: -9999px;
			top: 0;
			width: 595px;
		}
		#render-page {
			width: 595px;
			height: 842px;
			overflow: hidden;
			background: #fff;
		}
	</style>
</head>
<body>

	<!-- Progress UI -->
	<div class="generator-container" id="progress-ui">
		<div class="generator-title">CATAFLIP</div>
		<div class="generator-subtitle"><?php echo dol_escape_htmltag($catalog_title); ?></div>
		<div class="progress-container">
			<div class="progress-status" id="progress-status">Preparando catálogo...</div>
			<div class="progress-bar-outer">
				<div class="progress-bar-inner" id="progress-bar">
					<span class="progress-percent" id="progress-percent">0%</span>
				</div>
			</div>
			<div class="progress-detail" id="progress-detail"><?php echo $total_pages; ?> páginas por procesar</div>
		</div>
		<div class="preview-container">
			<div class="preview-label">VISTA PREVIA DE PÁGINA ACTUAL</div>
			<canvas class="preview-thumb" id="preview-thumb" width="150" height="212"></canvas>
		</div>
		<div class="error-text" id="error-text"></div>
	</div>

	<!-- Completed UI -->
	<div class="generator-container completed-container" id="completed-ui">
		<div class="completed-icon">✅</div>
		<div class="completed-text">PDF Generado Correctamente</div>
		<div class="completed-info" id="completed-info"></div>
		<button class="btn-download" id="btn-download">📥 Descargar PDF</button>
		<button class="btn-close" onclick="window.close();">Cerrar</button>
	</div>

	<!-- Hidden render area -->
	<div id="render-area">
		<div id="render-page"></div>
	</div>

	<!-- All pages data (hidden individually) -->
	<?php
	$page_num = 1;
	foreach ($generator->pages as $page) {
		echo '<div class="source-page" id="source-page-'.$page_num.'" style="display:none;">';
		echo $generator->renderPage($page, $page_num);
		echo '</div>';
		$page_num++;
	}
	?>

	<script>
	document.addEventListener('DOMContentLoaded', function() {

		// 1. CREAMOS UNA BANDERA DE CONTROL AL INICIO
	    if (window.pdfGenerationStarted) {
	        console.log('Generación de PDF ya en proceso. Bloqueando duplicado.');
	        return; 
	    }
	    window.pdfGenerationStarted = true; // Marcamos como iniciado
    
		var totalPages = <?php echo $total_pages; ?>;
		var quality = <?php echo (float)$quality; ?>;
		var catalogTitle = '<?php echo addslashes($catalog_title); ?>';

		var progressBar = document.getElementById('progress-bar');
		var progressPercent = document.getElementById('progress-percent');
		var progressStatus = document.getElementById('progress-status');
		var progressDetail = document.getElementById('progress-detail');
		var previewThumb = document.getElementById('preview-thumb');
		var errorText = document.getElementById('error-text');
		var progressUI = document.getElementById('progress-ui');
		var completedUI = document.getElementById('completed-ui');
		var completedInfo = document.getElementById('completed-info');
		var renderPage = document.getElementById('render-page');
		var pdfBlob = null;

		var A4_WIDTH = 595.28;
		var A4_HEIGHT = 841.89;

		setTimeout(generatePDF, 300);

		async function generatePDF() {
			try {
				// Validación fallback para asegurar que encuentre la librería en el entorno global
		        var jspdfClass = window.jspdf ? window.jspdf.jsPDF : window.jsPDF;
		        
		        if (!jspdfClass) {
		            throw new Error("No se pudo cargar la librería jsPDF globalmente.");
		        }

		        var pdf = new jspdfClass({
		            orientation: 'portrait',
		            unit: 'pt',
		            format: 'a4',
		            compress: true
		        });

				for (var i = 1; i <= totalPages; i++) {
					var percent = Math.round((i / totalPages) * 100);
					progressBar.style.width = percent + '%';
					progressPercent.textContent = percent + '%';
					progressStatus.textContent = 'Procesando página ' + i + ' de ' + totalPages + '...';
					progressDetail.textContent = 'Capturando contenido y agregando al PDF';

					var sourcePage = document.getElementById('source-page-' + i);
					if (!sourcePage) continue;

					renderPage.innerHTML = sourcePage.innerHTML;

					// sourcePage's <img> tags are data-src/placeholder-src (see
					// Cataflipgenerator::lazyImgAttr(), used by the renderPage() that built
					// #source-page-N) so the web flipbook only loads a few pages at a time.
					// html2canvas needs the real photo painted, so resolve it before capturing.
					renderPage.querySelectorAll('img[data-src]').forEach(function(img) {
						img.src = img.getAttribute('data-src');
					});

					await waitForImages(renderPage);
					await sleep(100);

					var canvas = await html2canvas(renderPage, {
						width: 595,
						height: 842,
						scale: 2,
						useCORS: true,
						allowTaint: true,
						backgroundColor: '#ffffff',
						logging: false
					});

					// Update preview
					var thumbCtx = previewThumb.getContext('2d');
					previewThumb.width = 150;
					previewThumb.height = 212;
					thumbCtx.drawImage(canvas, 0, 0, 150, 212);

					if (i > 1) {
						pdf.addPage();
					}

					var imgData = canvas.toDataURL('image/jpeg', quality);
					pdf.addImage(imgData, 'JPEG', 0, 0, A4_WIDTH, A4_HEIGHT, undefined, 'FAST');

					canvas = null;
					imgData = null;
					renderPage.innerHTML = '';

					await sleep(50);
				}

				progressStatus.textContent = 'Finalizando PDF...';
				progressBar.style.width = '100%';
				progressPercent.textContent = '100%';

				pdfBlob = pdf.output('blob');
				var sizeMB = (pdfBlob.size / (1024 * 1024)).toFixed(1);

				progressUI.style.display = 'none';
				completedUI.style.display = 'block';
				completedInfo.textContent = totalPages + ' páginas — ' + sizeMB + ' MB';

				document.getElementById('btn-download').addEventListener('click', function() {
					var url = URL.createObjectURL(pdfBlob);
					var a = document.createElement('a');
					a.href = url;
					a.download = catalogTitle.replace(/[^a-zA-Z0-9_\-\s]/g, '') + '.pdf';
					a.click();
					URL.revokeObjectURL(url);
				});

			} catch (err) {
				console.error('Error generating PDF:', err);
				errorText.textContent = 'Error: ' + err.message;
				errorText.style.display = 'block';
				progressStatus.textContent = 'Error al generar el PDF';
				progressBar.style.background = '#e74c3c';
			}
		}

		function waitForImages(container) {
			var images = container.querySelectorAll('img');
			var promises = [];
			images.forEach(function(img) {
				if (!img.complete) {
					promises.push(new Promise(function(resolve) {
						img.addEventListener('load', resolve);
						img.addEventListener('error', resolve);
					}));
				}
			});
			if (promises.length === 0) return Promise.resolve();
			return Promise.race([
				Promise.all(promises),
				sleep(5000)
			]);
		}

		function sleep(ms) {
			return new Promise(function(resolve) { setTimeout(resolve, ms); });
		}
	});
	</script>

</body>
</html>
<?php
$db->close();