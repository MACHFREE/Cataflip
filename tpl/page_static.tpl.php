<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 * Static page template (cover, about, back cover, custom)
 * Variables: $static_page (array with image_url, label, type), $catalog_title
 */
?>
<div class="cataflip-static" style="width:100%; height:100%; display:flex; align-items:center; justify-content:center; background:#f5f5f5; position:relative;">
	<?php if (!empty($static_page['image_url'])) { ?>
		<img <?php echo $this->lazyImgAttr($static_page['image_url']); ?> alt="<?php echo dol_escape_htmltag($static_page['label']); ?>" style="width:100%; height:100%; object-fit:cover;">
	<?php } else { ?>
		<div style="text-align:center; padding:40px; color:#888;">
			<div style="font-size:24px; font-weight:bold; margin-bottom:10px;"><?php echo dol_escape_htmltag($static_page['label']); ?></div>
			<div style="font-size:14px; opacity:0.6;"><?php echo dol_escape_htmltag($catalog_title); ?></div>
		</div>
	<?php } ?>
</div>