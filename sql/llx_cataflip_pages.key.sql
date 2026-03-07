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

ALTER TABLE llx_cataflip_pages ADD INDEX idx_cataflip_pages_entity (entity);
ALTER TABLE llx_cataflip_pages ADD INDEX idx_cataflip_pages_type (page_type);
ALTER TABLE llx_cataflip_pages ADD INDEX idx_cataflip_pages_active (active);
