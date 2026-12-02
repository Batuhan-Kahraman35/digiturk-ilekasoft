<?php
/**
 * Oturum Durum / Uzatma API
 *
 * action=durum  -> kalan sureyi doner (oturuma dokunmaz)
 * action=uzat   -> son_aktivite'yi tazeler, sure ayardaki deger kadar yeniden baslar
 *                  (cagiranlar: oturum-takip.js kullanici etkilesimi / uyari dugmesi, panel telefonu)
 *
 * NOT: Bilerek requireAuth() kullanilmaz. requireAuth() sure doldugunda login.php'ye
 * 302 dondurur; bu uc noktanin her zaman JSON donmesi gerekir.
 */

require_once __DIR__ . '/../auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = $_POST['action'] ?? $_GET['action'] ?? 'durum';
$omur   = oturumTimeoutSaniye();

// Oturum hic yoksa (cikis yapilmis / session temizlenmis)
if (empty($_SESSION['logged_in']) || oturumSonAktivite() <= 0) {
    echo json_encode(['oturum' => false, 'kalan' => 0, 'omur' => $omur]);
    exit;
}

$kalan = $omur - (time() - oturumSonAktivite());

if ($action === 'uzat') {
    if ($kalan <= 0) {
        // Suresi dolmus bir oturum uzatilamaz
        Auth::logout();
        echo json_encode(['oturum' => false, 'kalan' => 0, 'omur' => $omur]);
        exit;
    }

    // Uzatma miktari da ayardan gelir; hicbir yerde sabit sure yoktur
    oturumAktiviteYenile();
    $kalan = $omur;
}

echo json_encode([
    'oturum' => $kalan > 0,
    'kalan'  => max(0, $kalan),
    'omur'   => $omur
]);
