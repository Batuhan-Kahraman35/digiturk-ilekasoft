<?php
/**
 * MCP uç noktası. claude.ai > Ayarlar > Bağlayıcılar > Özel bağlayıcı ekle: https://proje.ornekyazilim.com/mcp
 */
require_once __DIR__ . '/../admin/includes/DigiturkMcpBaglam.php';
McpSunucu::mcp(new DigiturkMcpBaglam());
