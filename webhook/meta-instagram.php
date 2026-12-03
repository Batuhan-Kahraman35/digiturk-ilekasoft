<?php
/**
 * Meta Instagram Webhook Alıcısı (Mesaj Merkezi — Instagram DM + yorumlar)
 *
 * URL: https://proje.ornekyazilim.com/webhook/meta-instagram.php
 * Meta App → Instagram API → Unified login → "Configure webhooks" adımına girilir.
 * Lead webhook'undan (meta-lead.php) tamamen ayrıdır; lead akışını etkilemez.
 *
 * GET  → Meta doğrulaması: verify token, aktif Meta entegrasyonlarından birininkiyle eşleşmeli
 * POST → X-Hub-Signature-256 her Meta App Secret ile denenir (Unified login aynı App Secret'ı kullanır)
 *        → object=instagram → her entry MesajMerkezi::isleEntry(..., 'IG')
 *
 * Yalnız MesajHesaplari'nda kayıtlı (Kanal=IG, Durum=1) hesapların olayları işlenir.
 */

require_once __DIR__ . '/../admin/db.php';
require_once __DIR__ . '/../admin/includes/MetaLeadIsle.php';

function igwLog(string $mesaj): void
{
    @file_put_contents(__DIR__ . '/../logs/meta-instagram.log', date('Y-m-d H:i:s') . ' ' . $mesaj . PHP_EOL, FILE_APPEND);
}

$db    = Database::getInstance();
$liste = MetaLeadIsle::configListesi($db);
if (!$liste) {
    http_response_code(500);
    igwLog('HATA: aktif Meta entegrasyonu bulunamadi.');
    exit('config yok');
}

// ── GET: doğrulama ─────────────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $mode      = $_GET['hub_mode']         ?? ($_GET['hub.mode']         ?? '');
    $token     = $_GET['hub_verify_token'] ?? ($_GET['hub.verify_token'] ?? '');
    $challenge = $_GET['hub_challenge']    ?? ($_GET['hub.challenge']    ?? '');
    if ($mode === 'subscribe') {
        foreach ($liste as $c) {
            $vt = (string)($c['VerifyToken'] ?? '');
            if ($vt !== '' && hash_equals($vt, (string)$token)) {
                igwLog('Dogrulama OK. entegrasyon=' . $c['EntegrasyonId']);
                header('Content-Type: text/plain');
                echo $challenge;
                exit;
            }
        }
    }
    http_response_code(403);
    igwLog('Dogrulama RED.');
    exit('forbidden');
}

// ── POST: olaylar ──────────────────────────────────────────────────────────────
$raw  = (string)file_get_contents('php://input');
$imza = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$cfg  = null;
if ($imza !== '') {
    foreach ($liste as $c) {
        $s = (string)($c['AppSecret'] ?? '');
        if ($s !== '' && hash_equals('sha256=' . hash_hmac('sha256', $raw, $s), $imza)) { $cfg = $c; break; }
    }
}
if (!$cfg) {
    http_response_code(403);
    igwLog('Imza RED. gelen=' . $imza);
    exit('bad signature');
}

$payload = json_decode($raw, true);
if (!is_array($payload) || ($payload['object'] ?? '') !== 'instagram') {
    http_response_code(200);
    exit('ignored');
}

try {
    require_once __DIR__ . '/../admin/includes/MesajMerkezi.php';
    foreach (($payload['entry'] ?? []) as $entry) {
        $sonuc = MesajMerkezi::isleEntry($db, $entry, $cfg, 'IG');
        if ($sonuc === null) igwLog('Kayitsiz hesap ig=' . ($entry['id'] ?? '?') . ' (yok sayildi)');
    }
} catch (Throwable $e) {
    igwLog('HATA ' . $e->getMessage());
}

http_response_code(200);
echo 'EVENT_RECEIVED';
