-- Copyright (C) 2026 JOSE ARMANDO MACHUCA
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see https://www.gnu.org/licenses/.

ALTER TABLE llx_cataflip_category ADD UNIQUE INDEX uk_cataflip_category (fk_category, entity);
ALTER TABLE llx_cataflip_category ADD INDEX idx_cataflip_category_entity (entity);
ALTER TABLE llx_cataflip_category ADD INDEX idx_cataflip_category_active (active);
ALTER TABLE llx_cataflip_category ADD CONSTRAINT fk_cataflip_category_fk_category FOREIGN KEY (fk_category) REFERENCES llx_categorie(rowid);


ALTER TABLE llx_cataflip_category  ADD COLUMN header_color_text  varchar(25) DEFAULT NULL AFTER header_image ;
