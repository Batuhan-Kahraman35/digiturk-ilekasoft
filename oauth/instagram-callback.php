<?php
/**
 * Instagram OAuth — Callback (Unified login)
 *
 * code → sistem kullanıcısı token'ı (süresiz) → izin verilen Instagram hesapları (debug_token
 * granular_scopes) → her hesap: MesajHesaplari UPSERT (Kanal=IG) + webhook aboneliği.
 * Bitince Reklam Yönetimi'ne sonuç parametreleriyle döner.
 *
 * Lead akışıyla ilgisi yoktur: ReklamFacebookSayfalari'na ve sayfa aboneliklerine dokunmaz.
 * Ayrıntılı iz: logs/instagram-oauth.log (token yazılmaz).
 */

require_once __DIR__ . '/../admin/auth.php';
requireAuth();
require_once __DIR__ . '/../admin/includes/SiteAyarHelper.php';
require_once __DIR__ . '/../admin/includes/MetaInstagram.php';

const IG_DONUS = '/admin/reklam-yonetimi';

$user        = Auth::user();
$kullaniciId = (int)($user['kullanici_id'] ?? 1);
$db          = Database::getInstance();

function igDonus(string $durum, array $ekstra = []): void
{
    header('Location: ' . IG_DONUS . '?' . http_build_query(array_merge(['ig_baglan' => $durum], $ekstra)));
    exit;
}

// ── İptal / hata ──
$state = (string)($_GET['state'] ?? '');
if ($state === '') igDonus('hata', ['mesaj' => 'state']);
if (isset($_GET['error']) || !isset($_GET['code'])) {
    MetaInstagram::log('IPTAL ' . ($_GET['error_reason'] ?? $_GET['error'] ?? 'code yok'));
    igDonus('iptal');
}

// ── Config + state doğrulama (HMAC birincil, session yedek) ──
$cfg = MetaInstagram::config($db, (int)explode('.', $state)[0]);
if (!$cfg) igDonus('hata', ['mesaj' => 'config']);

$secret     = (string)$cfg['AppSecret'];
$base       = $cfg['BaseURL'];
$oturumOk   = !empty($_SESSION['ig_oauth_state']) && hash_equals((string)$_SESSION['ig_oauth_state'], $state);
if (!MetaInstagram::stateGecerli($state, $secret) && !$oturumOk) igDonus('hata', ['mesaj' => 'state']);
unset($_SESSION['ig_oauth_state']);

// ── 1) code → token (Unified login: sistem kullanıcısı token'ı) ──
$r = MetaInstagram::istek($base . '/oauth/access_token?' . http_build_query([
    'client_id'     => $cfg['AppId'],
    'redirect_uri'  => SiteAyarHelper::instagramRedirectUri(),
    'client_secret' => $secret,
    'code'          => (string)$_GET['code'],
]));
$token = (string)($r['data']['access_token'] ?? '');
if ($token === '') {
    MetaInstagram::log('TOKEN HATA ' . MetaInstagram::hata($r));
    igDonus('hata', ['mesaj' => 'token']);
}
$expiresIn = (int)($r['data']['expires_in'] ?? 0);

// ── 2) Token'ın kapsamı: hangi Instagram hesaplarına izin verildi ──
$dbg = MetaInstagram::istek($base . '/debug_token?' . http_build_query([
    'input_token'  => $token,
    'access_token' => $cfg['AppId'] . '|' . $secret,
]));
$d = $dbg['data']['data'] ?? [];
$igIdler = [];
foreach (($d['granular_scopes'] ?? []) as $g) {
    if (strpos((string)($g['scope'] ?? ''), 'instagram') !== 0) continue;
    foreach (($g['target_ids'] ?? []) as $tid) $igIdler[(string)$tid] = true;
}
$igIdler = array_keys($igIdler);
$bitis   = !empty($d['expires_at']) ? date('Y-m-d H:i:s', (int)$d['expires_at']) : ($expiresIn > 0 ? date('Y-m-d H:i:s', time() + $expiresIn) : null);

MetaInstagram::log('TOKEN tip=' . ($d['type'] ?? '?') . ' bitis=' . ($bitis ?? 'suresiz')
    . ' izinler=' . implode(',', $d['scopes'] ?? []) . ' ig=' . implode(',', $igIdler)
    . (isset($dbg['data']['error']) ? ' dbgHata=' . MetaInstagram::hata($dbg) : ''));

// Yedek: Unified login'in sistem kullanıcısı token'ı target_ids vermeyebilir → aday hesaplar
// yeni token'la tek tek okunur; okunabilenler pencerede seçilmiş hesaplardır (token loglanmaz).
if (!$igIdler) {
    $aday = MetaInstagram::adayHesaplar($db, (int)$cfg['EntegrasyonId']);
    $pr   = MetaInstagram::proof($token, $secret);
    foreach ($aday as $id => $kadi) {
        $y = MetaInstagram::istek($base . '/' . rawurlencode((string)$id) . '?' . http_build_query([
            'fields' => 'id', 'access_token' => $token, 'appsecret_proof' => $pr,
        ]));
        if ($y['ok'] && (string)($y['data']['id'] ?? '') === (string)$id) $igIdler[] = (string)$id;
    }
    MetaInstagram::log('ADAY ' . count($aday) . ' hesap denendi, erisilen ig=' . implode(',', $igIdler));
}

if (!$igIdler) igDonus('hata', ['mesaj' => 'hesap_yok']);

// ── 3) Her hesap: profil → UPSERT → webhook aboneliği ──
$kanal = $db->fetchOne("SELECT tanim_MesajKanallari_id AS id FROM tanim_MesajKanallari WHERE tanim_MesajKanallari_Kod = 'IG' AND Durum = 1");
if (!$kanal) igDonus('hata', ['mesaj' => 'kanal']);

$proof = MetaInstagram::proof($token, $secret);
$kaydedilen = 0; $abone = 0; $adlar = []; $hatalar = [];
$now = date('Y-m-d H:i:s');

foreach ($igIdler as $igId) {
    $p = MetaInstagram::istek($base . '/' . rawurlencode($igId) . '?' . http_build_query([
        'fields' => 'id,username,name,profile_picture_url', 'access_token' => $token, 'appsecret_proof' => $proof,
    ]));
    if (!$p['ok']) {
        MetaInstagram::log("PROFIL HATA ig=$igId " . MetaInstagram::hata($p));
        $hatalar[] = $igId;
        continue;
    }
    $kAdi = (string)($p['data']['username'] ?? '');
    $ad   = trim((string)($p['data']['name'] ?? '')) ?: $kAdi;

    // Webhook aboneliği (hesap bazlı)
    $s = MetaInstagram::istek($base . '/' . rawurlencode($igId) . '/subscribed_apps', [
        'subscribed_fields' => implode(',', MetaInstagram::ABONE_ALANLARI),
        'access_token'      => $token,
        'appsecret_proof'   => $proof,
    ]);
    $aboneOk = $s['ok'] && !empty($s['data']['success']);
    MetaInstagram::log("HESAP ig=$igId @$kAdi abone=" . ($aboneOk ? 'E' : 'H ' . MetaInstagram::hata($s)));

    $alan = [
        'MesajHesaplari_HesapAdi'         => mb_substr($ad, 0, 200),
        'MesajHesaplari_KullaniciAdi'     => $kAdi !== '' ? mb_substr($kAdi, 0, 100) : null,
        'MesajHesaplari_ProfilResmi'      => isset($p['data']['profile_picture_url']) ? mb_substr((string)$p['data']['profile_picture_url'], 0, 1000) : null,
        'MesajHesaplari_Token'            => $token,
        'MesajHesaplari_TokenBitis'       => $bitis,
        'MesajHesaplari_TokenSonYenileme' => $now,
        'MesajHesaplari_TokenHata'        => null,
        'MesajHesaplari_WebhookAbone'     => $aboneOk ? 1 : 0,
        'MesajHesaplari_AbonelikTarihi'   => $aboneOk ? $now : null,
    ];

    $mevcut = $db->fetchOne(
        "SELECT MesajHesaplari_id FROM MesajHesaplari WHERE MesajHesaplari_Kanal_id = ? AND MesajHesaplari_HesapID = ?",
        [$kanal['id'], $igId]
    );
    try {
        if ($mevcut) {
            $db->update('MesajHesaplari', $alan + ['GuncelleyenKullanici' => $kullaniciId, 'GuncellemeTarihi' => $now],
                        ['MesajHesaplari_id' => $mevcut['MesajHesaplari_id']]);
        } else {
            $db->insert('MesajHesaplari', $alan + [
                'MesajHesaplari_Kanal_id'      => $kanal['id'],
                'MesajHesaplari_HesapID'       => $igId,
                'MesajHesaplari_OtomatikYanit' => 0,      // şablonlar hazır olana kadar kapalı
                'OlusturanKullanici'           => $kullaniciId,
                'OlusturmaTarihi'              => $now,
                'Durum'                        => 1,
            ]);
        }
    } catch (Throwable $e) {
        MetaInstagram::log("KAYIT HATA ig=$igId " . $e->getMessage());
        $hatalar[] = $igId;
        continue;
    }

    $kaydedilen++;
    if ($aboneOk) $abone++;
    $adlar[] = '@' . ($kAdi !== '' ? $kAdi : $igId);
}

igDonus($kaydedilen > 0 ? 'ok' : 'hata', [
    'hesap'   => $kaydedilen,
    'abone'   => $abone,
    'adlar'   => implode(', ', $adlar),
    'mesaj'   => $kaydedilen > 0 ? null : 'kayit',
]);
