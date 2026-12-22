<?php
/** OAuth metadata (RFC 9728 / RFC 8414); web.config ile /.well-known/* adreslerinden sunulur */
require_once __DIR__ . '/../../admin/includes/DigiturkMcpBaglam.php';
McpSunucu::metadata(new DigiturkMcpBaglam());
