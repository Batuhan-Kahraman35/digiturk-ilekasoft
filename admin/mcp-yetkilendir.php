<?php
/**
 * MCP OAuth yetkilendirme ekranı (authorization_endpoint)
 * Giriş yoksa panel girişine gider, giriş sonrası buraya döner (giris_sonrasi_url).
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/DigiturkMcpBaglam.php';

$girisIste = static function (): void {
    requireAuth();
    // Başka kullanıcının hesabına geçilmişken bağlantı o kişinin adına açılırdı
    if (Auth::isImpersonating()) {
        PageAuth::accessDenied('Başka bir kullanıcının hesabındayken Claude bağlantısı kurulamaz. Önce kendi hesabınıza dönün.');
    }
};

McpYetkiEkrani::calistir(new DigiturkMcpBaglam(), $girisIste, static fn() => (int)($_SESSION['user_id'] ?? 0));
