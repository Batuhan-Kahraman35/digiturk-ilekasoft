<?php
/**
 * Santral temsilci durumu API
 *
 * Temsilci (telefon penceresi):
 *   anlik                     : anlık durum + son talep + seçilebilir durumlar
 *   gec       kod, aciklama   : sistem geçişleri (caliyor, cagrida, dispo, cevapsiz, cevrimdisi) ve onaysız durumlar
 *   talep     kod, aciklama   : onaylı duruma geçiş talebi
 *   talep_iptal
 *   talep_goruldu talep_id    : reddedilen talep mesajı kapatıldı
 *   onayli_gec talep_id       : onaylanan talebi uygula
 *   nabiz                     : pencere açık (her dakika)
 *   dinleme_mod dahili, mod   : canlı dinlemede mod değişimi (kısmi yetki: dinleme yeniden başlatılır)
 *
 * Takım lideri (header):
 *   bekleyenler               : onaylayabileceği talepler
 *   karar     talep_id, onay(1/0), not
 *
 * Yalnız POST + X-Requested-With. "Başka kullanıcı olarak giriş" modunda temsilci işlemleri kapalı.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/SantralTemsilciDurum.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function santralDurumCevap(int $kod, array $veri): void
{
    http_response_code($kod);
    echo json_encode($veri, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!Auth::check()) {
    santralDurumCevap(401, ['success' => false, 'code' => 'OTURUM_BITTI', 'message' => 'Oturumunuz sona erdi.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest') {
    santralDurumCevap(405, ['success' => false, 'message' => 'Geçersiz istek.']);
}

$kid        = (int)($_SESSION['user_id'] ?? 0);
$departman  = (int)($_SESSION['user_departman_id'] ?? 0);
$action     = (string)($_POST['action'] ?? '');
$servis     = new SantralTemsilciDurum();

$temsilciIslemleri = ['anlik', 'gec', 'talep', 'talep_iptal', 'talep_goruldu', 'onayli_gec', 'nabiz', 'otomatik_mola', 'otomatik_donus', 'dinleme_mod'];
if (in_array($action, $temsilciIslemleri, true) && Auth::isImpersonating()) {
    santralDurumCevap(403, ['success' => false, 'message' => 'Başka kullanıcı olarak girişte kullanılamaz.']);
}

try {
    switch ($action) {
        case 'anlik':
            santralDurumCevap(200, ['success' => true]
                + $servis->anlik($kid)
                + ['secilebilir' => $servis->secilebilirler($kid), 'otomatik' => $servis->otomatikKurallar()]);

        case 'gec':
            $kod = (string)($_POST['kod'] ?? '');
            $t = $servis->tanim($kod);
            if (!$t) santralDurumCevap(400, ['success' => false, 'message' => 'Tanımsız durum.']);
            // Onaylı durumlara doğrudan geçilemez: talep → onay → onayli_gec
            if (!$t['sistem'] && $t['onay_departman'] !== null) {
                santralDurumCevap(403, ['success' => false, 'message' => 'Bu durum takım lideri onayı gerektiriyor.']);
            }
            $aciklama = isset($_POST['aciklama']) ? (string)$_POST['aciklama'] : null;
            santralDurumCevap(200, ['success' => true] + $servis->gec($kid, $kod, $kid, $aciklama));

        case 'talep':
            $r = $servis->talepOlustur($kid, (string)($_POST['kod'] ?? ''), $_POST['aciklama'] ?? null);
            santralDurumCevap(200, ['success' => true, 'message' => 'Onay talebiniz gönderildi.'] + $r);

        case 'talep_iptal':
            $servis->talepIptal($kid);
            santralDurumCevap(200, ['success' => true] + $servis->anlik($kid));

        case 'talep_goruldu':
            $servis->talepGoruldu($kid, (int)($_POST['talep_id'] ?? 0));
            santralDurumCevap(200, ['success' => true]);

        case 'onayli_gec':
            santralDurumCevap(200, ['success' => true] + $servis->onayliGec($kid, (int)($_POST['talep_id'] ?? 0)));

        case 'nabiz':
            $servis->nabiz($kid);
            santralDurumCevap(200, ['success' => true] + $servis->anlik($kid) + ['otomatik' => $servis->otomatikKurallar()]);

        // Otomatik mola: telefon penceresi hareketsizlik / ekran kilidi bildirir (yalnız Hazır'dan, sunucu doğrular)
        case 'otomatik_mola':
            santralDurumCevap(200, ['success' => true] + $servis->otomatikMola($kid, (string)($_POST['sebep'] ?? ''), (string)($_POST['kaynak'] ?? '')));

        // Temsilci döndü: otomatik moladaysa Hazır'a (elle seçilen molaya dokunulmaz)
        case 'otomatik_donus':
            santralDurumCevap(200, ['success' => true] + $servis->otomatikDonus($kid));

        // Kör aktarma: telefon penceresindeki "Aktar" listesi
        case 'aktarma_hedefleri':
            santralDurumCevap(200, ['success' => true, 'hedefler' => $servis->aktarmaHedefleri($kid)]);

        // Canlı dinleme: telefon penceresinde mod değişimi (yetki ve kapsam servis içinde)
        case 'dinleme_mod':
            require_once __DIR__ . '/../includes/SantralDinlemeServisi.php';
            $r = (new SantralDinlemeServisi())->modDegistir($kid, $departman, (string)($_POST['dahili'] ?? ''), (string)($_POST['mod'] ?? ''));
            santralDurumCevap(200, ['success' => true, 'message' => $r['mesaj']]);

        case 'bekleyenler':
            if (!$servis->onayciDepartmanMi($departman)) santralDurumCevap(200, ['success' => true, 'talepler' => []]);
            santralDurumCevap(200, ['success' => true, 'talepler' => $servis->bekleyenler($kid, $departman)]);

        case 'karar':
            $servis->karar((int)($_POST['talep_id'] ?? 0), $kid, $departman,
                ($_POST['onay'] ?? '') === '1', $_POST['not'] ?? null);
            santralDurumCevap(200, ['success' => true, 'message' => ($_POST['onay'] ?? '') === '1' ? 'Talep onaylandı.' : 'Talep reddedildi.']);

        default:
            santralDurumCevap(400, ['success' => false, 'message' => 'Geçersiz işlem.']);
    }
} catch (InvalidArgumentException | RuntimeException $e) {
    santralDurumCevap(422, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[SantralDurum] ' . $action . ': ' . $e->getMessage());
    santralDurumCevap(500, ['success' => false, 'message' => 'İşlem yapılamadı.']);
}
