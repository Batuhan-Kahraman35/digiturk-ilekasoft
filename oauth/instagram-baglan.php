<?php
/**
 * Instagram OAuth — Başlat ("Instagram ile Bağlan", Unified login)
 *
 * Meta App'in Unified login yapılandırmasıyla (config_id) Facebook giriş penceresini açar.
 * Kullanıcı pencerede Instagram hesap(lar)ını ve reklam hesabını seçer.
 * Dönüş: oauth/instagram-callback.php (Meta App'te kayıtlı olmalı)
 *
 * ?e=<Entegrasyonlar_id> ile Meta App seçilebilir; yoksa ig_config_id tanımlı ilk entegrasyon.
 */

require_once __DIR__ . '/../admin/auth.php';
requireAuth();
require_once __DIR__ . '/../admin/includes/SiteAyarHelper.php';
require_once __DIR__ . '/../admin/includes/MetaInstagram.php';

$db  = Database::getInstance();
$cfg = MetaInstagram::config($db, (int)($_GET['e'] ?? 0));
if (!$cfg) {
    exit('Instagram (Unified login) ayarı bulunamadı: Meta kanalının Ayarlar alanında ig_config_id tanımlı değil.');
}

$state = MetaInstagram::stateUret((int)$cfg['EntegrasyonId'], (string)$cfg['AppSecret']);
$_SESSION['ig_oauth_state'] = $state;

// Dialog tabanı: graph.facebook.com → www.facebook.com (versiyonu koru)
$dialogBase = str_replace('graph.facebook.com', 'www.facebook.com', $cfg['BaseURL']);

header('Location: ' . $dialogBase . '/dialog/oauth?' . http_build_query([
    'client_id'                       => $cfg['AppId'],
    'redirect_uri'                    => SiteAyarHelper::instagramRedirectUri(),
    'config_id'                       => $cfg['ConfigId'],
    'response_type'                   => 'code',
    'override_default_response_type'  => 'true',
    'state'                           => $state,
]));
exit;
