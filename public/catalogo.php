<?php
/* Copyright (C) 2026 JOSE ARMANDO MACHUCA
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    cataflip/public/catalogo.php
 * \ingroup cataflip
 * \brief   Legacy URL kept for compatibility (old links/QR codes). The catalog now
 *          lives at index.php so it's served automatically at the domain root.
 */

header('Location: index.php'.(empty($_SERVER['QUERY_STRING']) ? '' : '?'.$_SERVER['QUERY_STRING']), true, 302);
exit;
