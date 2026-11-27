<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 * Product grid page template (basic version - to be redesigned)
 * Variables: $category (array), $products (array), $layout (string), $contact_info (string)
 */

$color = $category['color'] ? $category['color'] : 'cccccc';
$header_color_text = $category['header_color_text'] ? $category['header_color_text'] : 'ffffff';

// Forzar comportamiento para grid de 2 columnas (3 filas por página = 6 slots)
switch ($layout) {
    case 'grid-4':
        $cols = 2;
        break;
    case 'grid-8':
        $cols = 4;
        break;
    case 'grid-6':
    default:
        $cols = 2; // 2 columnas por fila
        break;
}

// Detecta productos normales (sin parent) que quedan solos en su fila (porque la
// siguiente tarjeta es "parent" -que fuerza salto de fila- o porque es el último
// producto de la página), para poder centrarlos en el ancho completo de la fila.
if ($cols == 2) {
    $row_col = 0; // columna donde caería el próximo producto normal (0 o 1)
    $pending_alone_idx = null; // índice del producto que ocupa la columna 0 de la fila actual
    foreach ($products as $idx => $p) {
        if (!empty($p['is_parent'])) {
            if ($row_col == 1 && $pending_alone_idx !== null) {
                $products[$pending_alone_idx]['is_row_alone'] = true;
            }
            $row_col = 0;
            $pending_alone_idx = null;
            continue;
        }
        if ($row_col == 0) {
            $pending_alone_idx = $idx;
            $row_col = 1;
        } else {
            $row_col = 0;
            $pending_alone_idx = null;
        }
    }
    if ($row_col == 1 && $pending_alone_idx !== null) {
        $products[$pending_alone_idx]['is_row_alone'] = true;
    }
}
?>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Heebo:wght@100..900&display=swap" rel="stylesheet">

<style>
/* Lado Izquierdo (Línea vertical) */
.product-card::before {
    content: "";
    position: absolute;
    left: 0;
    top: 10%;    /* Controla qué tan corta es la línea arriba */
    bottom: 0;   /* Llega hasta el final */
    width: 1px;  /* Grosor del borde */
    background-color: var(--cat-color);
}

/* Lado Inferior (Línea horizontal regular - 1 columna) */
.product-card::after {
    content: "";
    position: absolute;
    bottom: 0;
    left: 0;
    right: 60%;  /* Controla qué tan corta es la línea a la derecha */
    height: 1px; /* Grosor del borde */
    background-color: var(--cat-color);
}

/* Las tarjetas Padre no usan el borde del contenedor completo: lo dibuja .parent-content */
.product-card.is-parent-card::before,
.product-card.is-parent-card::after {
    content: none;
}

/* El Círculo al final del lado inferior (1 columna) */
.product-card .info::after {
    content: "";
    position: absolute;
    bottom: -2px;
    left: 40%;
    width: 6px;
    height: 6px;
    background-color: var(--cat-color);
    border-radius: 50%;
    transform: translateX(-50%);
}

/* Fuerza a la tarjeta Parent a ocupar todo el ancho desde la izquierda */
.product-card.is-parent-card {
    grid-column: 1 / span 2 !important;
    width: 100% !important;
    margin-left: 0 !important;
    box-sizing: border-box !important;
    display: flex !important;
    justify-content: center !important; /* Centra el contenido (foto+texto) en medio de la hoja */
    align-items: center !important;
}

/* Envoltorio del contenido visible (foto+texto) de la tarjeta Padre: el borde
   izquierdo, derecho e inferior se anclan aquí para que queden centrados junto
   con el contenido, en vez de usar el ancho completo de las 2 columnas. */
.product-card.is-parent-card .parent-content {
    position: relative;
}

.product-card.is-parent-card .parent-content::before {
    content: "";
    position: absolute;
    left: 0;
    top: 10%;
    bottom: 0;
    width: 1px;
    background-color: var(--cat-color);
    z-index: 2; /* Por encima de la caja de la imagen, que si no la tapa */
}

.product-card.is-parent-card .parent-content::after {
    content: "";
    position: absolute;
    bottom: 0;
    left: 0;
    right: 0;
    height: 1px;
    background-color: var(--cat-color);
    z-index: 2;
}

.product-card.is-parent-card .parent-content .info::after {
    left: 100% !important; /* Coloca el punto al final de la línea (borde derecho) */
}


</style>

<div class="cataflip-products" style="width:100%; height:100%; display:flex; flex-direction:column; background:#fff;">
    <!-- Header -->
    <div style="padding:20px 30px; display:flex; align-items:center; justify-content:center; position:relative;">
        <?php if (!empty($category['header_image'])) {
            $header_dir = $GLOBALS['conf']->cataflip->multidir_output[$GLOBALS['conf']->entity].'/cataflip/separators';
            $header_url = $this->imgUrl('page', 'cataflip/separators/'.$category['header_image']);
            if (file_exists($header_dir.'/'.$category['header_image'])) { ?>
                <img <?php echo $this->lazyImgAttr($header_url); ?> alt="Header" style="width:100%; display:block;">
            <?php } else { ?>
                <img src="<?php echo 'img/cabecera.webp'; ?>" alt="Header" style="width:100%; display:block;">
            <?php }
        } else { ?>
            <img src="<?php echo 'img/cabecera.webp'; ?>" alt="Header" style="width:100%; display:block;">
        <?php } ?>
        
       <span style="position: absolute; left: 70px; right: 35%; top: 50%; transform: translateY(-50%); font-size: 32px; font-family: 'Heebo', sans-serif; font-weight: 700; color: #<?php echo $header_color_text; ?>; letter-spacing: 2px; z-index: 10; line-height: 1.15; text-align: left; display: block;">
        <?php 
            if (!empty($category['subcategory_label'])) {
                echo dol_escape_htmltag(strtoupper($category['subcategory_label']));
            } else {
                echo dol_escape_htmltag(strtoupper($category['label']));
            }
        ?>
    </span>
    </div>

    <!-- Products grid -->
   <div style="flex: 1; margin-left: 30px; margin-right: 20px; padding: 5px; margin-top: -40px; display: grid; grid-template-columns: repeat(<?php echo $cols; ?>, 1fr); gap: 10px; align-content: space-evenly; overflow: hidden;">

        <?php foreach ($products as $product) { ?>

            <?php if (!empty($product['is_parent'])) { ?>
                <!-- Parent product with variants -->
                <div class="product-card is-parent-card" style="--cat-color: #<?php echo $color; ?>; grid-column-start: 1; grid-column-end: span 2; width: 100%; padding: 10px 20px; margin-top: 10px; text-align: left; position: relative; background: #fff; display: flex; align-items: center; justify-content: center; box-sizing: border-box;">

                    <div class="parent-content" style="display: flex; align-items: center; gap: 30px;">

                    <!-- Product image -->
                    <div style="width: 140px; min-width: 140px; height: 140px; background: #fff; border-radius: 3px; display: flex; align-items: center; justify-content: center; overflow: hidden; position: relative; flex-shrink: 0;">
                        <?php if (!empty($product['image'])) {
                            $catalog_logo_water = getDolGlobalString('CATAFLIP_CATALOG_LOGO_WATER', '');
                            $logo_water_url = $this->imgUrl('page', 'cataflip/logo_water/'.$catalog_logo_water);
                        ?>
                            <img <?php echo $this->lazyImgAttr($logo_water_url); ?> alt="Sello de agua" style="max-width:90%; max-height:90%; object-fit:contain; z-index:2; position:absolute; opacity:0.5;">
                            <img <?php echo $this->lazyImgAttr($product['image']); ?> alt="<?php echo dol_escape_htmltag($product['ref']); ?>" style="max-width:100%; max-height:100%; object-fit:contain; z-index:1;">
                        <?php } else { ?>
                            <span style="font-size:28px; color:#ddd;">📦</span>
                        <?php } ?>
                    </div>

                    <!-- Product details -->
                    <div style="flex: 0 1 auto; max-width: 400px;">
                        <!-- Brand badge (+ price/unit when all variants share the same price and unit) -->
                        <?php if (!empty($product['parsed_brand']) || (!empty($product['same_price_unit']) && !empty($product['price_unit_html']))) { ?>
                            <div style="display:flex; align-items:center; gap:8px; margin-bottom:6px; padding-right:3px; box-sizing:border-box;">
                                <?php if (!empty($product['parsed_brand'])) { ?>
                                    <div style="display:inline-block; background-color:#<?php echo $color; ?>; color:#fff; font-size:9px; font-weight:700; padding:3px 10px; border-radius:3px; font-family:'Heebo',sans-serif; letter-spacing:0.5px;">
                                        <?php echo dol_escape_htmltag(strtoupper($product['parsed_brand'])); ?>
                                    </div>
                                <?php } ?>
                                <?php if (!empty($product['same_price_unit']) && !empty($product['price_unit_html'])) { ?>
                                    <div style="display:inline-block; background:#fff; box-shadow: inset 0 0 0 1px rgba(0,0,0,0.35); color:#1a1a1a; font-size:12px; font-weight:800; padding:2px 5px; border-radius:2px; font-family:'Heebo',sans-serif; white-space:nowrap; margin-left:auto; flex-shrink:0;">
                                        <?php echo $product['price_unit_html']; ?>
                                    </div>
                                <?php } ?>
                            </div>
                        <?php } ?>

                        <!-- Product name -->
                        <div style="font-size:12px; font-weight:800; color:#114066; font-family:'Heebo',sans-serif; margin-bottom:8px; line-height:1.3;">
                            <?php echo dol_escape_htmltag($product['parsed_name']); ?>
                        </div>

                        <!-- Variants list -->
                        <?php
                        $total_variants = count($product['variants']) + (!empty($product['parsed_variant']) ? 1 : 0);
                        $rows_per_column = 5;
                        $var_columns = ceil($total_variants / $rows_per_column);
                        if ($var_columns < 1) $var_columns = 1;
                        ?>
                        <div style="font-size:9px; font-family:'Heebo',sans-serif; column-count:<?php echo $var_columns; ?>; column-gap:12px;">
                            <?php
                            // Parent product as first variant
                            if (!empty($product['parsed_variant'])) {
                                echo '<div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 2px 0; border-bottom: 1px dotted #eee; break-inside: avoid; width: 100%;">';
                                echo '<span style="display:inline-flex; align-items:center; gap:3px; min-width:0; overflow:hidden;">';
                                echo '<span style="color:#'.$color.'; font-weight:800; background:#f0f0f0; padding:2px 5px; border-radius:2px; font-size:9px; min-width:36px; text-align:center; flex-shrink:0;">'.dol_escape_htmltag($product['ref']).'</span>';
                                echo '<span style="font-weight:600; color:#333; font-size:8.5px; white-space:nowrap;">'.dol_escape_htmltag($product['parsed_variant']).'</span>';
                                if (!empty($product['parsed_extra'])) {
                                    echo '<span style="color:#888; font-size:8px; white-space:nowrap;">'.dol_escape_htmltag($product['parsed_extra']).'</span>';
                                }
                                echo '</span>';
                                if (empty($product['same_price_unit']) && !empty($product['price_unit_html'])) {
                                    $compact_price = $this->formatPriceUnit($product['sale_price_ttc'], $product['unit_label'], 4);
                                    echo '<span style="display:inline-block; background:#fff; box-shadow: inset 0 0 0 1px rgba(0,0,0,0.35); color:#1a1a1a; font-weight:800; font-size:8.5px; padding:1px 3px; border-radius:2px; white-space:nowrap; flex-shrink:0;">'.$compact_price.'</span>';
                                }
                                echo '</div>';
                            }

                            // Child variants
                            foreach ($product['variants'] as $variant) {
                                echo '<div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 2px 0; border-bottom: 1px dotted #eee; break-inside: avoid; width: 100%;">';
                                echo '<span style="display:inline-flex; align-items:center; gap:3px; min-width:0; overflow:hidden;">';
                                echo '<span style="color:#'.$color.'; font-weight:800; background:#f0f0f0; padding:2px 5px; border-radius:2px; font-size:9px; min-width:36px; text-align:center; flex-shrink:0;">'.dol_escape_htmltag($variant['ref']).'</span>';
                                echo '<span style="font-weight:600; color:#333; font-size:8.5px; white-space:nowrap;">'.dol_escape_htmltag($variant['variant']).'</span>';
                                if (!empty($variant['extra'])) {
                                    echo '<span style="color:#888; font-size:8px; white-space:nowrap;">'.dol_escape_htmltag($variant['extra']).'</span>';
                                }
                                echo '</span>';
                                if (empty($product['same_price_unit']) && !empty($variant['price_unit_html'])) {
                                    $compact_price = $this->formatPriceUnit($variant['price_ttc'], $variant['unit_label'], 4);
                                    echo '<span style="display:inline-block; background:#fff; box-shadow: inset 0 0 0 1px rgba(0,0,0,0.35); color:#1a1a1a; font-weight:800; font-size:8.5px; padding:1px 3px; border-radius:2px; white-space:nowrap; flex-shrink:0;">'.$compact_price.'</span>';
                                }
                                echo '</div>';
                            }
                            ?>
                        </div>
                    </div>

                    <div class="info"></div>
                    </div>
                </div>

            <?php } else if (!empty($product['is_row_alone'])) { ?>
                <!-- Regular product, alone in its row: layout foto-izquierda/texto-derecha como las tarjetas Padre -->
                <div class="product-card is-parent-card" style="--cat-color: #<?php echo $color; ?>; grid-column-start: 1; grid-column-end: span 2; width: 100%; padding: 10px 20px; margin-top: 10px; text-align: left; position: relative; background: #fff; display: flex; align-items: center; justify-content: center; box-sizing: border-box;">

                    <div class="parent-content" style="display: flex; align-items: center; gap: 30px;">

                    <!-- Product image -->
                    <div style="width: 140px; min-width: 140px; height: 140px; background: #fff; border-radius: 3px; display: flex; align-items: center; justify-content: center; overflow: hidden; position: relative; flex-shrink: 0;">
                        <?php if (!empty($product['image'])) {
                            $catalog_logo_water = getDolGlobalString('CATAFLIP_CATALOG_LOGO_WATER', '');
                            $logo_water_url = $this->imgUrl('page', 'cataflip/logo_water/'.$catalog_logo_water);
                        ?>
                            <img <?php echo $this->lazyImgAttr($logo_water_url); ?> alt="Sello de agua" style="max-width:90%; max-height:90%; object-fit:contain; z-index:2; position:absolute; opacity:0.5;">
                            <img <?php echo $this->lazyImgAttr($product['image']); ?> alt="<?php echo dol_escape_htmltag($product['ref']); ?>" style="max-width:100%; max-height:100%; object-fit:contain; z-index:1;">
                        <?php } else { ?>
                            <span style="font-size:28px; color:#ddd;">📦</span>
                        <?php } ?>
                    </div>

                    <!-- Product details -->
                    <div style="flex: 0 1 auto; max-width: 400px;">
                        <div style="font-size:12px; font-weight:800; color:#<?php echo $color; ?>; font-family:'Heebo',sans-serif; display:flex; align-items:center; gap:8px; padding-right:3px; box-sizing:border-box;">
                            <span>CÓD: <?php echo dol_escape_htmltag($product['ref']); ?></span>
                            <?php if (!empty($product['price_unit_html'])) { ?>
                                <span style="display:inline-block; background:#fff; box-shadow: inset 0 0 0 1px rgba(0,0,0,0.35); color:#1a1a1a; font-size:12px; font-weight:800; padding:2px 5px; border-radius:2px; white-space:nowrap; margin-left:auto; flex-shrink:0;"><?php echo $product['price_unit_html']; ?></span>
                            <?php } ?>
                        </div>
                        <div style="font-size:11px; font-weight:600; color:#114066; font-family:'Heebo',sans-serif; margin-top:4px;">
                            <?php echo dol_escape_htmltag(substr($product['label'], 0, 95)); ?>
                        </div>
                    </div>

                    <div class="info"></div>
                    </div>
                </div>

            <?php } else { ?>
                <!-- Regular product (single column) -->
                <div class="product-card" style="--cat-color: #<?php echo $color; ?>; padding:8px; margin-top:10px; text-align:center; position:relative; background:#fff;">

                    <!-- Product image -->
                    <div style="width:100%; height:120px; background:#fff; border-radius:3px; margin:-10px 0; display:flex; align-items:center; justify-content:center; overflow:hidden; position:relative;">
                        <?php if (!empty($product['image'])) {
                            $catalog_logo_water = getDolGlobalString('CATAFLIP_CATALOG_LOGO_WATER', '');
                            $logo_water_url = $this->imgUrl('page', 'cataflip/logo_water/'.$catalog_logo_water);
                        ?>
                            <img <?php echo $this->lazyImgAttr($logo_water_url); ?> alt="Sello de agua" style="max-width:90%; max-height:90%; object-fit:contain; z-index:2; position:absolute; opacity:0.5;">
                            <img <?php echo $this->lazyImgAttr($product['image']); ?> alt="<?php echo dol_escape_htmltag($product['ref']); ?>" style="max-width:100%; max-height:100%; object-fit:contain; z-index:1;">
                        <?php } else { ?>
                            <span style="font-size:28px; color:#ddd;">📦</span>
                        <?php } ?>
                    </div>
                    <div class="info" style="margin-top:15px; text-align:left;">
                        <div style="font-size:12px; font-weight:800; color:#<?php echo $color; ?>; font-family:'Heebo',sans-serif; display:flex; align-items:center; gap:8px; padding-right:3px; box-sizing:border-box;">
                            <span>CÓD: <?php echo dol_escape_htmltag($product['ref']); ?></span>
                            <?php if (!empty($product['price_unit_html'])) { ?>
                                <span style="display:inline-block; background:#fff; box-shadow: inset 0 0 0 1px rgba(0,0,0,0.35); color:#1a1a1a; font-size:12px; font-weight:800; padding:2px 5px; border-radius:2px; white-space:nowrap; margin-left:auto; flex-shrink:0;"><?php echo $product['price_unit_html']; ?></span>
                            <?php } ?>
                        </div>
                        <div style="font-size:11px; font-weight:600; color:#114066; font-family:'Heebo',sans-serif; line-height:1.3; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;">
                            <?php echo dol_escape_htmltag(substr($product['label'], 0, 95)); ?>
                        </div>
                    </div>
                </div>
            <?php } ?>

        <?php } ?>
    </div>

    <!-- Footer -->
    <div style="display:flex; align-items:center; justify-content:space-between; margin-top:auto;">
        <?php if (!empty($category['footer_image'])) {
            $footer_dir = $GLOBALS['conf']->cataflip->multidir_output[$GLOBALS['conf']->entity].'/cataflip/separators';
            $footer_url = $this->imgUrl('page', 'cataflip/separators/'.$category['footer_image']);
            if (file_exists($footer_dir.'/'.$category['footer_image'])) { ?>
                <img <?php echo $this->lazyImgAttr($footer_url); ?> alt="Footer" width="100%">
            <?php } else { ?>
                <img src="<?php echo 'img/pie-de-pagina.webp'; ?>" alt="Footer" width="100%">
            <?php }
        } else { ?>
            <img src="<?php echo 'img/pie-de-pagina.webp'; ?>" alt="Footer" width="100%">
        <?php } ?>
    </div>

</div>