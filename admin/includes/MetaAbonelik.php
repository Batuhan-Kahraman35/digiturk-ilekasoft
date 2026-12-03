<?php
/**
 * Meta sayfa webhook aboneliği (subscribed_apps) — mevcut alanları koruyarak abone etme.
 *
 * Meta, POST /{page}/subscribed_apps isteğinde gönderilen alan listesini mevcut listenin
 * YERİNE yazar. Yalnız 'leadgen' gönderilirse Mesaj Merkezi'nin messages/feed aboneliği
 * sessizce düşer (lead akışı çalışmaya devam ettiği için fark edilmez).
 *
 * Abonelik yazan her yer bu sınıfı kullanmalıdır:
 *   admin/pages/reklam-yonetimi.php (webhook penceresi + bağlantı testi), oauth/meta-callback.php
 */
class MetaAbonelik
{
    /**
     * Sayfayı token'ın ait olduğu uygulamaya abone eder; o uygulamanın mevcut alanlarına
     * $eklenecek alanları ekler. Uygulama tespit edilemezse ve sayfada başka alan varsa durur.
     *
     * @return array ['ok'=>bool, 'kod'=>int, 'data'=>array, 'alanlar'=>string[], 'mesaj'=>?string]
     */
    public static function aboneEt(string $baseURL, string $pageId, string $pgToken, string $secret, array $eklenecek = ['leadgen']): array
    {
        $baseURL = rtrim($baseURL, '/');
        $proof   = hash_hmac('sha256', $pgToken, $secret);
        $kimlik  = '&access_token=' . urlencode($pgToken) . '&appsecret_proof=' . $proof;

        $app   = self::istek($baseURL . '/app?fields=id' . $kimlik);
        $appId = (string)($app['data']['id'] ?? '');

        $subs = self::istek($baseURL . '/' . $pageId . '/subscribed_apps?fields=id,name,subscribed_fields' . $kimlik);
        if (!$subs['ok']) {
            return ['ok' => false, 'kod' => $subs['kod'], 'data' => $subs['data'], 'alanlar' => [],
                    'mesaj' => 'Mevcut abonelik okunamadı: ' . ($subs['data']['error']['message'] ?? ('HTTP ' . $subs['kod']))];
        }

        $mevcut = []; $digerAlanVar = false;
        foreach (($subs['data']['data'] ?? []) as $a) {
            $alanlar = $a['subscribed_fields'] ?? [];
            if ($appId !== '' && (string)($a['id'] ?? '') === $appId) $mevcut = $alanlar;
            if (array_diff($alanlar, $eklenecek)) $digerAlanVar = true;
        }
        if ($appId === '' && $digerAlanVar) {
            return ['ok' => false, 'kod' => 0, 'data' => $app['data'], 'alanlar' => [],
                    'mesaj' => 'Token\'ın uygulaması tespit edilemedi; sayfadaki diğer abonelikleri ezmemek için işlem yapılmadı.'];
        }

        $alanlar = array_values(array_unique(array_merge($mevcut, $eklenecek)));
        $r = self::istek($baseURL . '/' . $pageId . '/subscribed_apps', [
            'subscribed_fields' => implode(',', $alanlar),
            'access_token'      => $pgToken,
            'appsecret_proof'   => $proof,
        ]);
        return ['ok' => $r['ok'], 'kod' => $r['kod'], 'data' => $r['data'], 'alanlar' => $alanlar,
                'mesaj' => $r['ok'] ? null : ($r['data']['error']['message'] ?? ('HTTP ' . $r['kod']))];
    }

    /** GET (post null) veya POST → ['ok','kod','data'] */
    private static function istek(string $url, ?array $post = null): array
    {
        $ch = curl_init($url);
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_SSL_VERIFYPEER => false];
        if ($post !== null) { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = http_build_query($post); }
        curl_setopt_array($ch, $opt);
        $cevap = curl_exec($ch);
        $kod   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hata  = curl_error($ch);
        return ['ok' => ($kod >= 200 && $kod < 300 && !$hata), 'kod' => $kod, 'data' => json_decode((string)$cevap, true) ?: []];
    }
}
