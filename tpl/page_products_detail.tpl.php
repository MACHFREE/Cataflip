<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 * Product detail page template (basic version - to be redesigned)
 * Variables: $category (array), $products (array), $contact_info (string)
 */

$color = $category['color'] ? $category['color'] : 'cccccc';
?>
<div class="cataflip-products-detail" style="width:100%; height:100%; display:flex; flex-direction:column; background:#fff;">
	<!-- Header -->
	<div style="background-color:#<?php echo $color; ?>; padding:10px 16px; display:flex; align-items:center; justify-content:space-between;">
		<span style="font-size:16px; font-weight:bold; color:#fff; letter-spacing:2px;">
			<?php echo dol_escape_htmltag(strtoupper($category['label'])); ?>
		</span>
	</div>

	<!-- Products detail -->
	<div style="flex:1; padding:12px; display:flex; flex-direction:column; gap:10px;">
		<?php foreach ($products as $product) { ?>
			<div style="border:1px solid #e0e0e0; border-radius:4px; padding:12px; display:flex; gap:12px; align-items:flex-start; flex:1;">
				<!-- Product image -->
				<div style="width:120px; min-height:100px; background:#f8f8f8; border-radius:3px; display:flex; align-items:center; justify-content:center; overflow:hidden; flex-shrink:0;">
					<?php if (!empty($product['image'])) { ?>
						<img <?php echo $this->lazyImgAttr($product['image']); ?> alt="<?php echo dol_escape_htmltag($product['ref']); ?>" style="max-width:100%; max-height:100%; object-fit:contain;">
					<?php } else { ?>
						<span style="font-size:36px; color:#ddd;">📦</span>
					<?php } ?>
				</div>

				<!-- Product info -->
				<div style="flex:1;">
					<div style="display:inline-block; background-color:#<?php echo $color; ?>; color:#fff; font-size:10px; font-weight:bold; padding:2px 8px; border-radius:3px; margin-bottom:6px;">
						<?php echo dol_escape_htmltag($product['ref']); ?>
					</div>
					<div style="font-size:13px; font-weight:bold; color:#333; margin-bottom:6px;">
						<?php echo dol_escape_htmltag($product['label']); ?>
					</div>
					<?php if (!empty($product['description'])) { ?>
						<div style="font-size:10px; color:#666; line-height:1.4;">
							<?php echo dol_escape_htmltag(dol_trunc($product['description'], 200)); ?>
						</div>
					<?php } ?>
					<?php if (!empty($product['weight'])) { ?>
						<div style="font-size:9px; color:#888; margin-top:4px;">
							Peso: <?php echo $product['weight']; ?> kg
						</div>
					<?php } ?>
				</div>
			</div>
		<?php } ?>
	</div>

	<!-- Footer -->
	<div style="background-color:#<?php echo $color; ?>; padding:6px 16px; display:flex; align-items:center; justify-content:space-between;">
		<span style="font-size:8px; color:rgba(255,255,255,0.8);"><?php echo dol_escape_htmltag($contact_info); ?></span>
	</div>
</div>