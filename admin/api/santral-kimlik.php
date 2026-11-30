<?php
/**
 * Santral Kimlik API
 *
 * Oturum açmış personele KENDİ dahilisinin WebRTC bağlantı bilgisini döner
 * (panel telefonu /admin/telefon bunu kullanır). Personel şifreyi görmez/yazmaz.
 *
 * - Yalnız POST + X-Requested-With (başka siteden okunmasın)
 * - "Başka kullanıcı olarak giriş" (impersonate) modunda verilmez: yöneticinin
 *   tarayıcısı personelin dahilisine kayıt olup çağrılarını almasın.
 * - Dahili henüz yoksa / kapalıysa senkron ile açılır.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/SantralDahiliServisi.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function santralKimlikCevap(int $kod, array $veri): void
{
    http_response_code($kod);
    echo json_encode($veri, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!Auth::check()) {
    santralKimlikCevap(401, ['success' => false, 'code' => 'OTURUM_BITTI', 'message' => 'Oturumunuz sona erdi.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest') {
    santralKimlikCevap(405, ['success' => false, 'message' => 'Geçersiz istek.']);
}
if (Auth::isImpersonating()) {
    santralKimlikCevap(403, ['success' => false, 'message' => 'Başka kullanıcı olarak girişte telefon kullanılamaz.']);
}

$kullaniciId = (int)($_SESSION['user_id'] ?? 0);
$servis      = new SantralDahiliServisi();
$ayar        = $servis->ayarlar();

if (empty($ayar['wss']) || empty($ayar['sip_domain'])) {
    santralKimlikCevap(503, ['success' => false, 'message' => 'Santral ayarları eksik (wss / sip_domain).']);
}

$kayit = $servis->kayit($kullaniciId);
if (!$kayit || (int)$kayit['Durum'] !== 1 || !empty($kayit['SantralDahilileri_SenkHata'])) {
    $sonuc = $servis->senkron($kullaniciId, $kullaniciId);
    if (!$sonuc['success']) {
        santralKimlikCevap(503, ['success' => false, 'message' => $sonuc['message']]);
    }
    $kayit = $servis->kayit($kullaniciId);
}

santralKimlikCevap(200, [
    'success'    => true,
    'dahili'     => $kayit['SantralDahilileri_DahiliNo'],
    'sifre'      => $kayit['SantralDahilileri_Sifre'],
    'ad'         => $_SESSION['user_name'] ?? '',
    'wss'        => $ayar['wss'],
    'sip_domain' => $ayar['sip_domain'],
    // Gelen çağrı bu kadar saniye çalıp açılmazsa temsilci "Cevapsız kaldı" durumuna geçer
    'cevapsiz_sn' => (int)($ayar['cevapsiz_sn'] ?? 15),
]);
