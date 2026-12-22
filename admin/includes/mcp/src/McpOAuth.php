<?php
/**
 * OAuth 2.1 yetki sunucusu (claude.ai özel bağlayıcısı için)
 *
 * - Dinamik istemci kaydı (RFC 7591), PKCE S256 zorunlu tek kullanımlık yetki kodu
 * - Erişim token 1 saat, yenileme token 30 gün (her yenilemede döndürülür)
 * - Token'lar ve kodlar yalnız SHA-256 özetiyle saklanır
 */

class McpOAuth
{
    public const KOD_OMRU_SN      = 300;       // 5 dk
    public const ERISIM_OMRU_SN   = 3600;      // 1 saat
    public const YENILEME_OMRU_SN = 2592000;   // 30 gün

    public static function kaynakUrl(McpBaglam $b): string
    {
        return $b->tabanUrl() . '/mcp';
    }

    public static function ozet(string $deger): string
    {
        return hash('sha256', $deger);
    }

    public static function rastgele(int $bayt = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bayt)), '+/', '-_'), '=');
    }

    public static function istemciIp(): string
    {
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 50);
    }

    public static function tarih(McpBaglam $b, int $ekSaniye = 0): string
    {
        return date('Y-m-d H:i:s', strtotime($b->simdi()) + $ekSaniye);
    }

    /** sqlsrv DateTime nesnesi veya metin → 'Y-m-d H:i:s' */
    public static function tarihMetni($deger): string
    {
        return $deger instanceof DateTimeInterface ? $deger->format('Y-m-d H:i:s') : (string)$deger;
    }

    public static function gectiMi(McpBaglam $b, $tarih): bool
    {
        return strtotime(self::tarihMetni($tarih)) < strtotime($b->simdi());
    }

    /** Yönlendirme adresi: https veya yerel (localhost / 127.0.0.1) http */
    public static function yonlendirmeGecerliMi(string $uri): bool
    {
        $p = parse_url($uri);
        if (!$p || empty($p['scheme']) || empty($p['host']) || isset($p['fragment'])) {
            return false;
        }
        $sema = strtolower($p['scheme']);
        if ($sema === 'https') {
            return true;
        }
        return $sema === 'http' && in_array(strtolower($p['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** RFC 7591 dinamik istemci kaydı */
    public static function istemciKaydet(McpBaglam $b, array $istek): array
    {
        $uriler = $istek['redirect_uris'] ?? null;
        if (!is_array($uriler) || !$uriler || count($uriler) > 10) {
            throw new InvalidArgumentException('redirect_uris zorunlu (en fazla 10).');
        }
        foreach ($uriler as $u) {
            if (!is_string($u) || strlen($u) > 500 || !self::yonlendirmeGecerliMi($u)) {
                throw new InvalidArgumentException('Gecersiz redirect_uri: ' . (is_string($u) ? $u : '?'));
            }
        }

        $ad = mb_substr(trim((string)($istek['client_name'] ?? 'MCP istemcisi')), 0, 200, 'UTF-8');
        $clientId = 'mcp_' . self::rastgele(18);
        $now = $b->simdi();

        $b->db()->insert('Mcp_Istemciler', [
            'Mcp_Istemciler_ClientId'             => $clientId,
            'Mcp_Istemciler_Ad'                   => $ad,
            'Mcp_Istemciler_YonlendirmeAdresleri' => json_encode(array_values($uriler), JSON_UNESCAPED_SLASHES),
            'Mcp_Istemciler_KayitIp'              => self::istemciIp(),
            'OlusturmaTarihi'                     => $now,
            'GuncellemeTarihi'                    => $now,
            'Durum'                               => 1,
        ]);

        return [
            'client_id'                  => $clientId,
            'client_id_issued_at'        => time(),
            'client_name'                => $ad,
            'redirect_uris'              => array_values($uriler),
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
    }

    public static function istemciGetir(McpBaglam $b, string $clientId): ?array
    {
        $satir = $b->db()->fetchOne(
            "SELECT * FROM Mcp_Istemciler WHERE Mcp_Istemciler_ClientId = ? AND Durum = 1",
            [$clientId]
        );
        if (!$satir) {
            return null;
        }
        $satir['uriler'] = json_decode((string)$satir['Mcp_Istemciler_YonlendirmeAdresleri'], true) ?: [];
        return $satir;
    }

    /**
     * Yetkilendirme isteğini doğrular.
     * redirect_uri güvenilir değilse InvalidArgumentException (ekranda gösterilir),
     * diğer hatalar 'hata' alanında döner (istemciye yönlendirmeyle bildirilir).
     */
    public static function yetkiIstegiDogrula(McpBaglam $b, array $q): array
    {
        $clientId = (string)($q['client_id'] ?? '');
        $istemci = $clientId !== '' ? self::istemciGetir($b, $clientId) : null;
        if (!$istemci) {
            throw new InvalidArgumentException('Tanimsiz istemci (client_id).');
        }

        $redirect = (string)($q['redirect_uri'] ?? '');
        if ($redirect === '' && count($istemci['uriler']) === 1) {
            $redirect = $istemci['uriler'][0];
        }
        if (!in_array($redirect, $istemci['uriler'], true)) {
            throw new InvalidArgumentException('redirect_uri istemci kaydiyla eslesmiyor.');
        }

        $istek = [
            'istemci'      => $istemci,
            'redirect_uri' => $redirect,
            'state'        => isset($q['state']) ? (string)$q['state'] : null,
            'scope'        => trim((string)($q['scope'] ?? $b->kapsam())) ?: $b->kapsam(),
            'resource'     => isset($q['resource']) ? (string)$q['resource'] : null,
            'challenge'    => (string)($q['code_challenge'] ?? ''),
            'hata'         => null,
        ];

        if (($q['response_type'] ?? '') !== 'code') {
            $istek['hata'] = 'unsupported_response_type';
        } elseif ($istek['challenge'] === '' || ($q['code_challenge_method'] ?? '') !== 'S256'
            || !preg_match('/^[A-Za-z0-9\-_]{43,128}$/', $istek['challenge'])) {
            $istek['hata'] = 'invalid_request';
        } elseif ($istek['resource'] !== null && rtrim($istek['resource'], '/') !== self::kaynakUrl($b)) {
            $istek['hata'] = 'invalid_target';
        }

        return $istek;
    }

    public static function yonlendirmeAdresi(string $redirect, array $parametre): string
    {
        $parametre = array_filter($parametre, static fn($v) => $v !== null);
        return $redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($parametre);
    }

    public static function kodOlustur(McpBaglam $b, array $istek, int $kullaniciId): string
    {
        $kod = self::rastgele(32);
        $now = $b->simdi();
        $b->db()->insert('Mcp_YetkiKodlari', [
            'Mcp_YetkiKodlari_KodHash'           => self::ozet($kod),
            'Mcp_YetkiKodlari_Istemci_id'        => (int)$istek['istemci']['Mcp_Istemciler_id'],
            'Mcp_YetkiKodlari_kullanici_id'      => $kullaniciId,
            'Mcp_YetkiKodlari_YonlendirmeAdresi' => $istek['redirect_uri'],
            'Mcp_YetkiKodlari_KodMeydanOkuma'    => $istek['challenge'],
            'Mcp_YetkiKodlari_Kapsam'            => mb_substr($istek['scope'], 0, 200, 'UTF-8'),
            'Mcp_YetkiKodlari_Kaynak'            => $istek['resource'],
            'Mcp_YetkiKodlari_SonGecerlilik'     => self::tarih($b, self::KOD_OMRU_SN),
            'OlusturanKullanici'                 => $kullaniciId,
            'OlusturmaTarihi'                    => $now,
            'GuncelleyenKullanici'               => $kullaniciId,
            'GuncellemeTarihi'                   => $now,
            'Durum'                              => 1,
        ]);
        return $kod;
    }

    private static function tokenUret(McpBaglam $b, int $istemciId, int $kullaniciId, string $kapsam, ?int $tokenId = null): array
    {
        $erisim   = self::rastgele(32);
        $yenileme = self::rastgele(32);
        $now = $b->simdi();

        $alanlar = [
            'Mcp_Tokenlar_ErisimHash'    => self::ozet($erisim),
            'Mcp_Tokenlar_ErisimBitis'   => self::tarih($b, self::ERISIM_OMRU_SN),
            'Mcp_Tokenlar_YenilemeHash'  => self::ozet($yenileme),
            'Mcp_Tokenlar_YenilemeBitis' => self::tarih($b, self::YENILEME_OMRU_SN),
            'GuncelleyenKullanici'       => $kullaniciId,
            'GuncellemeTarihi'           => $now,
        ];

        if ($tokenId) {
            $b->db()->update('Mcp_Tokenlar', $alanlar, ['Mcp_Tokenlar_id' => $tokenId]);
        } else {
            $b->db()->insert('Mcp_Tokenlar', $alanlar + [
                'Mcp_Tokenlar_Istemci_id'   => $istemciId,
                'Mcp_Tokenlar_kullanici_id' => $kullaniciId,
                'Mcp_Tokenlar_Kapsam'       => $kapsam,
                'OlusturanKullanici'        => $kullaniciId,
                'OlusturmaTarihi'           => $now,
                'Durum'                     => 1,
            ]);
        }

        return [
            'access_token'  => $erisim,
            'token_type'    => 'Bearer',
            'expires_in'    => self::ERISIM_OMRU_SN,
            'refresh_token' => $yenileme,
            'scope'         => $kapsam,
        ];
    }

    /** grant_type=authorization_code */
    public static function kodTakas(McpBaglam $b, array $p): array
    {
        $db = $b->db();
        $istemci = self::istemciGetir($b, (string)($p['client_id'] ?? ''));
        if (!$istemci) {
            throw new McpOAuthHata('invalid_client', 'Tanimsiz istemci.', 401);
        }

        $kod = $db->fetchOne(
            "SELECT * FROM Mcp_YetkiKodlari WHERE Mcp_YetkiKodlari_KodHash = ? AND Durum = 1",
            [self::ozet((string)($p['code'] ?? ''))]
        );
        if (!$kod || (int)$kod['Mcp_YetkiKodlari_Istemci_id'] !== (int)$istemci['Mcp_Istemciler_id']) {
            throw new McpOAuthHata('invalid_grant', 'Gecersiz yetki kodu.');
        }

        // Tek kullanım: önce işaretle, sonra kontrol et (yarışta ikinci istek düşer)
        $isaretlenen = $db->fetchOne(
            "UPDATE Mcp_YetkiKodlari SET Mcp_YetkiKodlari_KullanimTarihi = ?, GuncellemeTarihi = ?
             OUTPUT INSERTED.Mcp_YetkiKodlari_id
             WHERE Mcp_YetkiKodlari_id = ? AND Mcp_YetkiKodlari_KullanimTarihi IS NULL",
            [$b->simdi(), $b->simdi(), (int)$kod['Mcp_YetkiKodlari_id']]
        );
        if (!$isaretlenen) {
            throw new McpOAuthHata('invalid_grant', 'Yetki kodu daha once kullanilmis.');
        }
        if (self::gectiMi($b, $kod['Mcp_YetkiKodlari_SonGecerlilik'])) {
            throw new McpOAuthHata('invalid_grant', 'Yetki kodunun suresi dolmus.');
        }
        if (($p['redirect_uri'] ?? $kod['Mcp_YetkiKodlari_YonlendirmeAdresi']) !== $kod['Mcp_YetkiKodlari_YonlendirmeAdresi']) {
            throw new McpOAuthHata('invalid_grant', 'redirect_uri eslesmiyor.');
        }

        $dogrulayici = (string)($p['code_verifier'] ?? '');
        $hesap = rtrim(strtr(base64_encode(hash('sha256', $dogrulayici, true)), '+/', '-_'), '=');
        if ($dogrulayici === '' || !hash_equals((string)$kod['Mcp_YetkiKodlari_KodMeydanOkuma'], $hesap)) {
            throw new McpOAuthHata('invalid_grant', 'PKCE dogrulamasi basarisiz.');
        }

        $kullaniciId = (int)$kod['Mcp_YetkiKodlari_kullanici_id'];
        if (!$b->kullanici($kullaniciId)) {
            throw new McpOAuthHata('invalid_grant', 'Kullanici aktif degil.');
        }

        return self::tokenUret($b, (int)$istemci['Mcp_Istemciler_id'], $kullaniciId,
            (string)($kod['Mcp_YetkiKodlari_Kapsam'] ?: $b->kapsam()));
    }

    /** grant_type=refresh_token */
    public static function yenile(McpBaglam $b, array $p): array
    {
        $istemci = self::istemciGetir($b, (string)($p['client_id'] ?? ''));
        if (!$istemci) {
            throw new McpOAuthHata('invalid_client', 'Tanimsiz istemci.', 401);
        }

        $token = $b->db()->fetchOne(
            "SELECT * FROM Mcp_Tokenlar WHERE Mcp_Tokenlar_YenilemeHash = ? AND Durum = 1 AND Mcp_Tokenlar_IptalTarihi IS NULL",
            [self::ozet((string)($p['refresh_token'] ?? ''))]
        );
        if (!$token || (int)$token['Mcp_Tokenlar_Istemci_id'] !== (int)$istemci['Mcp_Istemciler_id']
            || self::gectiMi($b, $token['Mcp_Tokenlar_YenilemeBitis'])) {
            throw new McpOAuthHata('invalid_grant', 'Gecersiz veya suresi dolmus yenileme tokeni.');
        }

        $kullaniciId = (int)$token['Mcp_Tokenlar_kullanici_id'];
        if (!$b->kullanici($kullaniciId)) {
            throw new McpOAuthHata('invalid_grant', 'Kullanici aktif degil.');
        }

        return self::tokenUret($b, (int)$istemci['Mcp_Istemciler_id'], $kullaniciId,
            (string)$token['Mcp_Tokenlar_Kapsam'], (int)$token['Mcp_Tokenlar_id']);
    }

    /**
     * Bearer token'ı doğrular. Geçerliyse kullanıcı + Mcp_Tokenlar_id döner, değilse null.
     */
    public static function tokenDogrula(McpBaglam $b, string $erisim): ?array
    {
        if ($erisim === '') {
            return null;
        }
        $db = $b->db();
        $token = $db->fetchOne(
            "SELECT Mcp_Tokenlar_id, Mcp_Tokenlar_kullanici_id, Mcp_Tokenlar_ErisimBitis
             FROM Mcp_Tokenlar
             WHERE Mcp_Tokenlar_ErisimHash = ? AND Durum = 1 AND Mcp_Tokenlar_IptalTarihi IS NULL",
            [self::ozet($erisim)]
        );
        if (!$token || self::gectiMi($b, $token['Mcp_Tokenlar_ErisimBitis'])) {
            return null;
        }
        $kullanici = $b->kullanici((int)$token['Mcp_Tokenlar_kullanici_id']);
        if (!$kullanici) {
            return null;
        }

        $db->execute(
            "UPDATE Mcp_Tokenlar SET Mcp_Tokenlar_SonKullanim = ?, Mcp_Tokenlar_SonIp = ? WHERE Mcp_Tokenlar_id = ?",
            [$b->simdi(), self::istemciIp(), (int)$token['Mcp_Tokenlar_id']]
        );
        return $kullanici + ['Mcp_Tokenlar_id' => (int)$token['Mcp_Tokenlar_id']];
    }
}

class McpOAuthHata extends Exception
{
    public string $kod;
    public int $http;

    public function __construct(string $kod, string $mesaj, int $http = 400)
    {
        parent::__construct($mesaj);
        $this->kod = $kod;
        $this->http = $http;
    }
}
