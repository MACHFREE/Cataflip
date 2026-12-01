-- Copyright (C) 2026 JOSE ARMANDO MACHUCA
ALTER TABLE llx_cataflip_group ADD UNIQUE INDEX uk_cataflip_group_pair (entity, fk_product_parent, fk_product_child);
ALTER TABLE llx_cataflip_group ADD INDEX idx_cataflip_group_parent (fk_product_parent);
ALTER TABLE llx_cataflip_group ADD INDEX idx_cataflip_group_child (fk_product_child);
