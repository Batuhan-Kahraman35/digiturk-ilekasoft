<?php
/**
 * Panel telefonu çağrı kaydı API (admin/includes/SantralCagriServisi.php)
 *
 *   bitti     : çağrı bitti → başvuru bul/aç, SantralCagrilari, cevaplanmadıysa otomatik iletişim kaydı
 *   bekleyen  : sonucu girilmemiş cevaplanan çağrı (Dispo) + seçilebilir iletişim durumları
 *   sonuc     : Dispo kaydı (cagri_id, basvuru_id, durum_id, not, randevu)
 *
 * Yalnız POST + X-Requested-With; "başka kullanıcı olarak giriş" modunda kapalı.
 * Yanıttaki iletisim.html, başvuru formu açık sekmelerde İletişim Geçmişi'ni yenilemek için
 * telefon penceresi tarafından BroadcastChannel'a verilir.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/SantralCagriServisi.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function santralCagriCevap(int $kod, array $veri): void
{
    http_response_code($kod);
    echo json_encode($veri, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!Auth::check()) {
    santralCagriCevap(401, ['success' => false, 'code' => 'OTURUM_BITTI', 'message' => 'Oturumunuz sona erdi.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest') {
    santralCagriCevap(405, ['success' => false, 'message' => 'Geçersiz istek.']);
}
if (Auth::isImpersonating()) {
    santralCagriCevap(403, ['success' => false, 'message' => 'Başka kullanıcı olarak girişte kullanılamaz.']);
}

$db        = Database::getInstance();
$kid       = (int)($_SESSION['user_id'] ?? 0);
$departman = (int)($_SESSION['user_departman_id'] ?? 0);
$admin     = $departman === 1;
$servis    = new SantralCagriServisi($db);
$action    = (string)($_POST['action'] ?? '');

/** Başvurunun İletişim Geçmişi HTML'i (bu kullanıcının düzenleme yetkisiyle) */
$gecmisHtml = fn(int $basvuruId) => iletisimCizelgeHtml($db, $basvuruId, $departman, $admin, $kid);

try {
    switch ($action) {
        case 'bitti':
            $o = $servis->bitti($_POST, $kid);
            if ($o['basvuru']) { // açık başvuru formunda çağrı hemen görünsün (Dispo kaydı sonra bağlanır)
                $o['iletisim'] = ['basvuru_id' => $o['basvuru']['id'], 'html' => $gecmisHtml($o['basvuru']['id'])];
            }
            if ($o['dispo']) $o['durumlar'] = iletisimDurumlariSecilebilir($db, $departman, $admin);
            santralCagriCevap(200, ['success' => true] + $o);

        case 'bekleyen':
            $o = $servis->bekleyenDispo($kid);
            if ($o) $o['durumlar'] = iletisimDurumlariSecilebilir($db, $departman, $admin);
            santralCagriCevap(200, ['success' => true, 'cagri' => $o]);

        case 'sonuc':
            $basvuruId = $servis->sonucYaz(
                (int)($_POST['cagri_id'] ?? 0), $kid, $departman, $admin,
                (int)($_POST['basvuru_id'] ?? 0), (int)($_POST['durum_id'] ?? 0),
                (string)($_POST['not'] ?? ''), (string)($_POST['randevu'] ?? '')
            );
            santralCagriCevap(200, [
                'success'  => true,
                'message'  => 'Görüşme sonucu kaydedildi.',
                'iletisim' => ['basvuru_id' => $basvuruId, 'html' => $gecmisHtml($basvuruId)],
            ]);

        default:
            santralCagriCevap(400, ['success' => false, 'message' => 'Geçersiz işlem.']);
    }
} catch (InvalidArgumentException | RuntimeException $e) {
    santralCagriCevap(422, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[SantralCagri] ' . $action . ': ' . $e->getMessage());
    santralCagriCevap(500, ['success' => false, 'message' => 'Çağrı kaydedilemedi.']);
}
