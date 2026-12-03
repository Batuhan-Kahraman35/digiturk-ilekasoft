<?php
/**
 * Instagram API (Unified login) — ortak ayar ve Graph yardımcıları.
 *
 * Unified login, Meta App'in Facebook Login for Business yapılandırmasıyla (config_id) çalışır:
 *   - Token: sistem kullanıcısı token'ı (SUAT), süresi dolmaz → yenileme cron'u yok.
 *   - Facebook sayfası gerekmez; Instagram hesabı doğrudan işletme portföyünden verilir.
 *   - Graph tabanı ve App Secret mevcut Meta entegrasyonuyla aynıdır (graph.facebook.com).
 *
 * Ayar kaynağı (kodda sabit değer yok):
 *   Entegrasyonlar (Tip='meta')                          → BaseURL, App Secret (ApiKey), WebhookVerifyToken
 *   EntegrasyonKanallari_Instance                        → App ID
 *   EntegrasyonKanallari_Ayarlar (JSON) {"ig_config_id"} → Unified login yapılandırma kimliği
 */
class MetaInstagram
{
    /** Instagram hesabının abone edileceği webhook alanları */
    public const ABONE_ALANLARI = ['messages', 'messaging_postbacks', 'messaging_seen', 'comments'];

    /**
     * ig_config_id tanımlı Meta entegrasyonu. $entegrasyonId > 0 ise o entegrasyon.
     * @return array|null ['EntegrasyonId','AppId','BaseURL','AppSecret','ConfigId']
     */
    public static function config(Database $db, int $entegrasyonId = 0): ?array
    {
        $sql = "
            SELECT e.Entegrasyonlar_id             AS EntegrasyonId,
                   k.EntegrasyonKanallari_Instance AS AppId,
                   e.Entegrasyonlar_BaseURL        AS BaseURL,
                   e.Entegrasyonlar_ApiKey         AS AppSecret,
                   k.EntegrasyonKanallari_Ayarlar  AS Ayarlar
            FROM Entegrasyonlar e
            JOIN EntegrasyonKanallari k
                 ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id AND k.Durum = 1
            WHERE e.Entegrasyonlar_Tip = 'meta' AND e.Durum = 1";
        $params = [];
        if ($entegrasyonId > 0) { $sql .= " AND e.Entegrasyonlar_id = ?"; $params[] = $entegrasyonId; }
        $sql .= " ORDER BY e.Entegrasyonlar_id";

        foreach ($db->fetchAll($sql, $params) as $r) {
            $ayar = json_decode((string)($r['Ayarlar'] ?? ''), true) ?: [];
            $cid  = trim((string)($ayar['ig_config_id'] ?? ''));
            if ($cid === '' || empty($r['AppId'])) continue;
            unset($r['Ayarlar']);
            $r['ConfigId'] = $cid;
            $r['BaseURL']  = rtrim((string)$r['BaseURL'], '/');
            return $r;
        }
        return null;
    }

    /**
     * Aday Instagram hesapları (id => username).
     * Unified login'in sistem kullanıcısı token'ı seçilen hesabı debug_token'da (target_ids) her zaman vermez;
     * adaylar mevcut Meta kanal token'ıyla reklam hesaplarına bağlı Instagram hesaplarından
     * (connected_instagram_accounts) ve MesajHesaplari'ndaki kayıtlı IG hesaplarından toplanır.
     * Hangilerinin seçildiği, yeni token'la tek tek okunarak anlaşılır (callback).
     */
    public static function adayHesaplar(Database $db, int $entegrasyonId): array
    {
        $aday = [];
        foreach ($db->fetchAll("
            SELECT h.MesajHesaplari_HesapID AS id, h.MesajHesaplari_KullaniciAdi AS kadi
            FROM MesajHesaplari h
            JOIN tanim_MesajKanallari k ON k.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
            WHERE k.tanim_MesajKanallari_Kod = 'IG'") as $r) {
            $aday[(string)$r['id']] = (string)($r['kadi'] ?? '');
        }

        $k = $db->fetchOne("
            SELECT k.EntegrasyonKanallari_Sifre AS Token, e.Entegrasyonlar_BaseURL AS BaseURL, e.Entegrasyonlar_ApiKey AS AppSecret
            FROM EntegrasyonKanallari k
            JOIN Entegrasyonlar e ON e.Entegrasyonlar_id = k.EntegrasyonKanallari_Entegrasyon_id
            WHERE e.Entegrasyonlar_id = ? AND k.Durum = 1 AND e.Durum = 1
              AND NULLIF(k.EntegrasyonKanallari_Sifre, '') IS NOT NULL
            ORDER BY k.EntegrasyonKanallari_id", [$entegrasyonId]);
        if (!$k) return $aday;

        $b = rtrim((string)$k['BaseURL'], '/');
        $t = (string)$k['Token'];
        $p = self::proof($t, (string)$k['AppSecret']);
        $ac = self::istek($b . '/me/adaccounts?' . http_build_query(['fields' => 'id', 'limit' => 200, 'access_token' => $t, 'appsecret_proof' => $p]));
        foreach (($ac['data']['data'] ?? []) as $a) {
            $r = self::istek($b . '/' . rawurlencode((string)$a['id']) . '/connected_instagram_accounts?' . http_build_query([
                'fields' => 'id,username', 'limit' => 200, 'access_token' => $t, 'appsecret_proof' => $p,
            ]));
            foreach (($r['data']['data'] ?? []) as $i) $aday[(string)$i['id']] = (string)($i['username'] ?? '');
        }
        return $aday;
    }

    /** CSRF state: "<entegrasyonId>.<nonce>.<hmac>" (App Secret ile; cross-site dönüşte session'a bağlı kalmaz) */
    public static function stateUret(int $entId, string $secret): string
    {
        $nonce = bin2hex(random_bytes(16));
        return $entId . '.' . $nonce . '.' . substr(hash_hmac('sha256', 'ig.' . $entId . '.' . $nonce, $secret), 0, 32);
    }

    public static function stateGecerli(string $state, string $secret): bool
    {
        $p = explode('.', $state);
        if (count($p) !== 3) return false;
        return hash_equals(substr(hash_hmac('sha256', 'ig.' . $p[0] . '.' . $p[1], $secret), 0, 32), $p[2]);
    }

    public static function proof(string $token, string $secret): string
    {
        return hash_hmac('sha256', $token, $secret);
    }

    /** GET (post null) veya POST → ['ok','kod','data'] */
    public static function istek(string $url, ?array $post = null): array
    {
        $ch  = curl_init($url);
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_SSL_VERIFYPEER => false];
        if ($post !== null) { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = http_build_query($post); }
        curl_setopt_array($ch, $opt);
        $cevap = curl_exec($ch);
        $kod   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hata  = curl_error($ch);
        $data  = json_decode((string)$cevap, true) ?: [];
        return ['ok' => ($kod >= 200 && $kod < 300 && !$hata && !isset($data['error'])), 'kod' => $kod, 'data' => $data];
    }

    /** Graph hata mesajı (yoksa HTTP kodu) */
    public static function hata(array $r): string
    {
        return (string)($r['data']['error']['message'] ?? ('HTTP ' . $r['kod']));
    }

    public static function log(string $mesaj): void
    {
        @file_put_contents(__DIR__ . '/../../logs/instagram-oauth.log', date('Y-m-d H:i:s') . ' ' . $mesaj . PHP_EOL, FILE_APPEND);
    }
}
