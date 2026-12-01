-- Copyright (C) 2026 JOSE ARMANDO MACHUCA
--
-- Catalog grouping: a parent product shown together with its variants/children.
-- Purely visual. Independent of Dolibarr kits (llx_product_association), so it
-- never touches stock.
CREATE TABLE llx_cataflip_group(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_product_parent integer NOT NULL,
	fk_product_child integer NOT NULL,
	rang integer DEFAULT 0 NOT NULL,
	date_creation datetime NOT NULL,
	fk_user_creat integer DEFAULT NULL
) ENGINE=innodb;
