<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 * Category separator page template
 * Variables: $category (array with label, color, separator_image, subcategories), $catalog_title
 */

$sep_dir = $GLOBALS['conf']->cataflip->multidir_output[$GLOBALS['conf']->entity].'/cataflip/separators';
$has_image = !empty($category['separator_image']) && file_exists($sep_dir.'/'.$category['separator_image']);
$sep_url = $has_image ? $this->imgUrl('page', 'cataflip/separators/'.$category['separator_image']) : '';
$color = $category['color'] ? $category['color'] : 'cccccc';
?>
<div class="cataflip-separator" style="width:100%; height:100%; position:relative; overflow:hidden;">
	<?php if ($has_image) { ?>
		<img <?php echo $this->lazyImgAttr($sep_url); ?> alt="<?php echo dol_escape_htmltag($category['label']); ?>" style="width:100%; height:100%; object-fit:cover;">
	<?php } else { ?>
		<div style="width:100%; height:100%; background-color:#<?php echo $color; ?>; display:flex; flex-direction:column; align-items:center; justify-content:center; text-align:center; padding:40px;">
			<div style="font-size:42px; font-weight:bold; color:#fff; letter-spacing:4px; text-shadow:0 2px 10px rgba(0,0,0,0.2);">
				<?php echo dol_escape_htmltag(strtoupper($category['label'])); ?>
			</div>
			<div style="font-size:12px; color:rgba(255,255,255,0.7); letter-spacing:2px; margin-top:8px;">
				<?php echo dol_escape_htmltag($catalog_title); ?>
			</div>
			<?php if (!empty($category['subcategories'])) { ?>
				<div style="width:40px; height:2px; background:rgba(255,255,255,0.5); margin:20px auto;"></div>
				<div style="margin-top:10px;">
					<?php foreach ($category['subcategories'] as $sub) { ?>
						<div style="font-size:11px; color:rgba(255,255,255,0.8); padding:3px 0;">
							<?php echo dol_escape_htmltag($sub); ?>
						</div>
					<?php } ?>
				</div>
			<?php } ?>
		</div>
	<?php } ?>
</div>