<?php
/** OAuth token uç noktası: authorization_code (PKCE S256) ve refresh_token */
require_once __DIR__ . '/../../admin/includes/DigiturkMcpBaglam.php';
McpSunucu::token(new DigiturkMcpBaglam());
