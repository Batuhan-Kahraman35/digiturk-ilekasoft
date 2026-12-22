<?php
/**
 * HTTP uç noktaları. Projedeki dosyalar yalnız bağlamı kurup ilgili metodu çağırır:
 *
 *   mcp/index.php           → McpSunucu::mcp($b)        Streamable HTTP, oturumsuz, yalnız JSON yanıt
 *   mcp/oauth/metadata.php  → McpSunucu::metadata($b)   RFC 9728 / RFC 8414
 *   mcp/oauth/register.php  → McpSunucu::kayit($b)      RFC 7591
 *   mcp/oauth/token.php     → McpSunucu::token($b)      authorization_code + refresh_token
 */

class McpSunucu
{
    public const MCP_SURUMLER = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private static function json(int $http, $govde = null): never
    {
        http_response_code($http);
        if ($govde !== null) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($govde, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        exit;
    }

    private static function hata($id, int $kod, string $mesaj): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $kod, 'message' => $mesaj]];
    }

    private static function secenekler(string $basliklar): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: ' . $basliklar);
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    // ------------------------------------------------------------------ MCP

    public static function mcp(McpBaglam $b): never
    {
        self::secenekler('Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version');
        header('Access-Control-Expose-Headers: WWW-Authenticate, Mcp-Session-Id');
        header('Access-Control-Allow-Methods: POST, GET, DELETE, OPTIONS');

        $baslik = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $token = preg_match('/^Bearer\s+(\S+)$/i', $baslik, $m) ? $m[1] : '';

        $kullanici = McpOAuth::tokenDogrula($b, $token);
        if (!$kullanici) {
            header('WWW-Authenticate: Bearer resource_metadata="' . $b->tabanUrl() . '/.well-known/oauth-protected-resource"'
                . ($token !== '' ? ', error="invalid_token"' : ''));
            self::json(401, ['error' => $token !== '' ? 'invalid_token' : 'unauthorized']);
        }

        // Sunucudan istemciye akış (SSE) ve oturum sonlandırma desteklenmiyor
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST, OPTIONS');
            self::json(405);
        }

        $istek = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($istek)) {
            self::json(400, self::hata(null, -32700, 'Parse error'));
        }

        $araclar = new McpAracKayit($b, $kullanici, (int)$kullanici['Mcp_Tokenlar_id']);

        try {
            if (array_is_list($istek)) {   // toplu istek (eski sürümler)
                $yanitlar = array_values(array_filter(array_map(
                    static fn($m) => is_array($m) ? self::isle($m, $b, $araclar, $kullanici) : self::hata(null, -32600, 'Invalid Request'),
                    $istek
                )));
                $yanitlar ? self::json(200, $yanitlar) : self::json(202);
            }
            $yanit = self::isle($istek, $b, $araclar, $kullanici);
            $yanit === null ? self::json(202) : self::json(200, $yanit);
        } catch (Throwable $e) {
            error_log('MCP hata: ' . $e->getMessage());
            self::json(500, self::hata($istek['id'] ?? null, -32603, 'Internal error'));
        }
    }

    /** Tek JSON-RPC mesajı. Bildirimse (id yok) null. */
    private static function isle(array $mesaj, McpBaglam $b, McpAracKayit $araclar, array $kullanici): ?array
    {
        $id = $mesaj['id'] ?? null;
        $bildirim = !array_key_exists('id', $mesaj);
        $yontem = (string)($mesaj['method'] ?? '');
        $p = is_array($mesaj['params'] ?? null) ? $mesaj['params'] : [];

        if (($mesaj['jsonrpc'] ?? '') !== '2.0' || $yontem === '') {
            return $bildirim ? null : self::hata($id, -32600, 'Invalid Request');
        }
        if ($bildirim) {
            return null;   // notifications/initialized, notifications/cancelled ...
        }

        $sonuc = static fn($r) => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $r];

        switch ($yontem) {
            case 'initialize':
                $istenen = (string)($p['protocolVersion'] ?? '');
                return $sonuc([
                    'protocolVersion' => in_array($istenen, self::MCP_SURUMLER, true) ? $istenen : self::MCP_SURUMLER[0],
                    'capabilities'    => ['tools' => ['listChanged' => false]],
                    'serverInfo'      => $b->sunucuBilgisi(),
                    'instructions'    => $b->talimat($kullanici)
                        . ' Yazma araclari iki adimlidir: once onay_kodu olmadan cagirip onizlemeyi kullaniciya gosterin, '
                        . 'kullanici onaylarsa ayni parametreler ve donen onay_kodu ile tekrar cagirin.',
                ]);

            case 'ping':
                return $sonuc(new stdClass());

            case 'tools/list':
                return $sonuc(['tools' => $araclar->listele()]);

            case 'tools/call':
                $ad = (string)($p['name'] ?? '');
                if ($ad === '') {
                    return self::hata($id, -32602, 'name zorunlu');
                }
                return $sonuc($araclar->cagir($ad, is_array($p['arguments'] ?? null) ? $p['arguments'] : []));

            case 'resources/list':
                return $sonuc(['resources' => []]);

            case 'prompts/list':
                return $sonuc(['prompts' => []]);
        }

        return self::hata($id, -32601, "Method not found: {$yontem}");
    }

    // ------------------------------------------------------------------ OAuth

    public static function metadata(McpBaglam $b): never
    {
        header('Access-Control-Allow-Origin: *');
        header('Cache-Control: public, max-age=3600');
        $taban = $b->tabanUrl();

        if (($_GET['tip'] ?? '') === 'kaynak') {
            self::json(200, [
                'resource'                 => McpOAuth::kaynakUrl($b),
                'authorization_servers'    => [$taban],
                'scopes_supported'         => [$b->kapsam()],
                'bearer_methods_supported' => ['header'],
                'resource_name'            => $b->sunucuBilgisi()['title'] ?? 'MCP',
            ]);
        }

        self::json(200, [
            'issuer'                                => $taban,
            'authorization_endpoint'                => $taban . $b->yetkilendirmeYolu(),
            'token_endpoint'                        => $taban . '/mcp/oauth/token.php',
            'registration_endpoint'                 => $taban . '/mcp/oauth/register.php',
            'scopes_supported'                      => [$b->kapsam()],
            'response_types_supported'              => ['code'],
            'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'      => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ]);
    }

    /** Kayıt erişim vermez; erişim yalnız personelin yetkilendirme ekranında izin vermesiyle oluşur */
    public static function kayit(McpBaglam $b): never
    {
        self::secenekler('Content-Type');
        header('Cache-Control: no-store');

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::json(405, ['error' => 'invalid_request', 'error_description' => 'POST gerekli']);
        }
        $istek = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($istek)) {
            self::json(400, ['error' => 'invalid_client_metadata', 'error_description' => 'JSON govde gerekli']);
        }

        try {
            self::json(201, McpOAuth::istemciKaydet($b, $istek));
        } catch (InvalidArgumentException $e) {
            self::json(400, ['error' => 'invalid_redirect_uri', 'error_description' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log('MCP register: ' . $e->getMessage());
            self::json(500, ['error' => 'server_error']);
        }
    }

    public static function token(McpBaglam $b): never
    {
        self::secenekler('Content-Type, Authorization');
        header('Cache-Control: no-store');
        header('Pragma: no-cache');

        $hata = static fn(string $kod, string $aciklama, int $http = 400) =>
            self::json($http, ['error' => $kod, 'error_description' => $aciklama]);

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $hata('invalid_request', 'POST gerekli', 405);
        }

        // application/x-www-form-urlencoded (standart) veya JSON
        $p = $_POST;
        if (!$p) {
            $json = json_decode((string)file_get_contents('php://input'), true);
            $p = is_array($json) ? $json : [];
        }
        // Basic auth ile client_id gönderen istemciler (secret kullanılmaz)
        if (empty($p['client_id']) && !empty($_SERVER['PHP_AUTH_USER'])) {
            $p['client_id'] = $_SERVER['PHP_AUTH_USER'];
        }

        try {
            $tur = (string)($p['grant_type'] ?? '');
            if ($tur === 'authorization_code') {
                self::json(200, McpOAuth::kodTakas($b, $p));
            }
            if ($tur === 'refresh_token') {
                self::json(200, McpOAuth::yenile($b, $p));
            }
            $hata('unsupported_grant_type', 'Desteklenen: authorization_code, refresh_token');
        } catch (McpOAuthHata $e) {
            $hata($e->kod, $e->getMessage(), $e->http);
        } catch (Throwable $e) {
            error_log('MCP token: ' . $e->getMessage());
            $hata('server_error', 'Sunucu hatasi', 500);
        }
    }
}
