<?php
/**
 * Santral ses kaydı: yetki kontrolü → santral.ornekyazilim.com/kayit.php imzalı bağlantısına 302.
 * <audio src="/admin/api/santral-kayit.php?id=<SantralCagrilari_id>"> ile kullanılır (yalnız okuma, GET).
 * "Başka kullanıcı olarak giriş" modunda kapalı (dinleme kimin adına yapıldığı belirsiz olmasın).
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/SantralKayit.php';

header('Cache-Control: no-store');

function santralKayitHata(int $kod, string $mesaj): void
{
    http_response_code($kod);
    header('Content-Type: text/plain; charset=utf-8');
    echo $mesaj;
    exit;
}

if (!Auth::check()) santralKayitHata(401, 'Oturum yok');
if (Auth::isImpersonating()) santralKayitHata(403, 'Başka kullanıcı olarak girişte kayıt dinlenemez');

$db  = Database::getInstance();
$kid = (int)($_SESSION['user_id'] ?? 0);
$dep = (int)($_SESSION['user_departman_id'] ?? 0);

$c = $db->fetchOne("
    SELECT SantralCagrilari_KayitDosyasi AS dosya, SantralCagrilari_Kullanici_id AS temsilci
    FROM SantralCagrilari WHERE SantralCagrilari_id = ? AND Durum = 1
", [(int)($_GET['id'] ?? 0)]);
if (!$c || !$c['dosya']) santralKayitHata(404, 'Kayıt yok');

$temsilci = $c['temsilci'] !== null ? (int)$c['temsilci'] : null;
if (!SantralKayit::dinleyebilirMi($db, $kid, $dep, $temsilci)) santralKayitHata(403, 'Bu kaydı dinleme yetkiniz yok');

$url = SantralKayit::imzaliUrl($db, (string)$c['dosya']);
if (!$url) santralKayitHata(503, 'Kayıt sunucusu yapılandırılmamış');

header('Location: ' . $url, true, 302);
