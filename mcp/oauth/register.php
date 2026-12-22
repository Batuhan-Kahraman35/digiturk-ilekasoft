<?php
/** OAuth dinamik istemci kaydı (RFC 7591). Kayıt erişim vermez; erişim personelin izniyle oluşur. */
require_once __DIR__ . '/../../admin/includes/DigiturkMcpBaglam.php';
McpSunucu::kayit(new DigiturkMcpBaglam());
