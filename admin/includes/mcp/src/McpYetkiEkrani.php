<?php
/**
 * OAuth yetkilendirme ekranı (authorization_endpoint)
 *
 * 1) claude.ai OAuth parametreleriyle gelir → doğrulanır, oturuma saklanır, temiz adrese yönlendirilir
 * 2) Giriş yoksa panel girişine gider ($girisIste), giriş sonrası buraya döner
 * 3) Personel izin verirse tek kullanımlık kod üretilip claude.ai'ye geri yönlendirilir
 *
 * Projedeki sayfa:
 *   require_once __DIR__ . '/auth.php';
 *   require_once __DIR__ . '/includes/mcp/mcp.php';   // modül + proje bağlamı
 *   McpYetkiEkrani::calistir(new PortalMcpBaglam(), 'requireAuth', static fn() => (int)$_SESSION['user_id']);
 */

class McpYetkiEkrani
{
    public static function calistir(McpBaglam $b, callable $girisIste, callable $oturumKullanici): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $hata = null;
        $istek = null;
        $anahtar = null;
        $yol = $b->yetkilendirmeYolu();

        $yonlendir = static function (string $adres): never {
            header('Location: ' . $adres, true, 302);
            exit;
        };

        // 1) OAuth parametreleriyle ilk geliş
        if (isset($_GET['client_id'])) {
            try {
                $dogrulanan = McpOAuth::yetkiIstegiDogrula($b, $_GET);
                if ($dogrulanan['hata']) {
                    $yonlendir(McpOAuth::yonlendirmeAdresi($dogrulanan['redirect_uri'], [
                        'error' => $dogrulanan['hata'], 'state' => $dogrulanan['state'], 'iss' => $b->tabanUrl(),
                    ]));
                }
                $anahtar = bin2hex(random_bytes(12));
                $_SESSION['mcp_oauth'] = array_slice($_SESSION['mcp_oauth'] ?? [], -4, null, true);
                $_SESSION['mcp_oauth'][$anahtar] = ['q' => $_GET, 'zaman' => time()];
                $yonlendir($yol . '?istek=' . $anahtar);
            } catch (InvalidArgumentException $e) {
                $hata = $e->getMessage();
            }
        }

        // 2) Oturumdaki istek
        if ($hata === null) {
            $anahtar = preg_replace('/[^a-f0-9]/', '', (string)($_GET['istek'] ?? $_POST['istek'] ?? ''));
            $kayit = $_SESSION['mcp_oauth'][$anahtar] ?? null;

            if (!$kayit || time() - (int)$kayit['zaman'] > 900) {
                $hata = 'Yetkilendirme istegi bulunamadi veya suresi doldu. Claude uzerinden baglanmayi yeniden baslatin.';
            } else {
                $girisIste();
                try {
                    $istek = McpOAuth::yetkiIstegiDogrula($b, $kayit['q']);
                } catch (InvalidArgumentException $e) {
                    $hata = $e->getMessage();
                }
            }
        }

        $kullanici = null;
        $araclar = [];
        $yazmaIzni = false;
        if ($istek) {
            $kullanici = $b->kullanici((int)$oturumKullanici());
            if (!$kullanici) {
                $hata = 'Kullanici aktif degil.';
                $istek = null;
            } else {
                $kayitci = new McpAracKayit($b, $kullanici);
                $araclar = $kayitci->listele();
                $yazmaIzni = $kayitci->yazmaIzniVar();
            }
        }

        // 3) Karar
        if ($istek && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if (!hash_equals((string)($_SESSION['mcp_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
                $hata = 'Guvenlik dogrulamasi basarisiz. Sayfayi yenileyip tekrar deneyin.';
                $istek = null;
            } else {
                unset($_SESSION['mcp_oauth'][$anahtar]);
                if (($_POST['karar'] ?? '') === 'izin' && $araclar) {
                    $kod = McpOAuth::kodOlustur($b, $istek, (int)$kullanici['kullanici_id']);
                    $yonlendir(McpOAuth::yonlendirmeAdresi($istek['redirect_uri'], [
                        'code' => $kod, 'state' => $istek['state'], 'iss' => $b->tabanUrl(),
                    ]));
                }
                $yonlendir(McpOAuth::yonlendirmeAdresi($istek['redirect_uri'], [
                    'error' => 'access_denied', 'state' => $istek['state'], 'iss' => $b->tabanUrl(),
                ]));
            }
        }

        $_SESSION['mcp_csrf'] = $_SESSION['mcp_csrf'] ?? bin2hex(random_bytes(16));

        if ($hata !== null || !$istek) {
            http_response_code(400);
        }
        self::gorunum($b, $hata ?? ($istek ? null : 'Gecersiz istek.'), $istek, $kullanici, $araclar, $yazmaIzni, (string)$anahtar);
    }

    private static function gorunum(McpBaglam $b, ?string $hata, ?array $istek, ?array $kullanici, array $araclar, bool $yazmaIzni, string $anahtar): void
    {
        $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $baslik = $b->sunucuBilgisi()['title'] ?? 'MCP';
        $hedefHost = $istek ? parse_url($istek['redirect_uri'], PHP_URL_HOST) : '';
        ?>
<!doctype html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Claude Erişim İzni | <?= $e($baslik) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= $e($b->cssAdresi()) ?>">
    <style>.login-box { width: 460px; max-width: 100%; } .arac-liste { max-height: 260px; overflow-y: auto; }</style>
</head>
<body class="login-page bg-body-secondary">
<div class="login-box">
    <div class="login-logo"><b><?= $e($baslik) ?></b></div>
    <div class="card">
        <div class="card-body login-card-body">
            <?php if ($hata !== null): ?>
                <div class="alert alert-danger mb-0"><i class="bi bi-exclamation-triangle me-1"></i><?= $e($hata) ?></div>
            <?php else: ?>
                <p class="login-box-msg mb-2"><i class="bi bi-shield-lock me-1"></i>Claude erişim izni</p>
                <p class="mb-2">
                    <b><?= $e($istek['istemci']['Mcp_Istemciler_Ad'] ?: 'MCP istemcisi') ?></b>
                    (<span class="text-secondary"><?= $e($hedefHost) ?></span>) hesabınıza erişmek istiyor.
                </p>
                <div class="border rounded p-2 mb-3 small">
                    <div><i class="bi bi-person me-1"></i><?= $e(trim($kullanici['kullanici_ad'] . ' ' . $kullanici['kullanici_soyad'])) ?></div>
                    <div class="text-secondary"><?= $e($kullanici['kullanici_email']) ?></div>
                </div>

                <?php if ($araclar): ?>
                    <p class="small mb-1">İşlemler <b>sizin adınıza</b> ve panel yetkilerinizle yapılır. Kullanılabilecek araçlar:</p>
                    <ul class="list-group list-group-flush small mb-2 arac-liste">
                        <?php foreach ($araclar as $a): ?>
                            <li class="list-group-item px-1 py-1">
                                <i class="bi <?= $a['annotations']['readOnlyHint'] ? 'bi-eye text-info' : 'bi-pencil-square text-warning' ?> me-1"></i>
                                <?= $e($a['title']) ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="small text-secondary mb-3">
                        <?php if ($yazmaIzni): ?>
                            <i class="bi bi-pencil-square text-warning me-1"></i>Kayıt yazan araçlar her seferinde önce önizleme gösterir, onayınızla uygulanır.
                        <?php else: ?>
                            <i class="bi bi-eye me-1"></i>Yalnız okuma. Kayıt yazma izniniz kapalı.
                        <?php endif; ?>
                    </p>
                <?php else: ?>
                    <div class="alert alert-warning small">Hesabınızın Claude ile kullanabileceği bir yetkisi yok. Yöneticinize başvurun.</div>
                <?php endif; ?>

                <form method="post" action="<?= $e($b->yetkilendirmeYolu()) ?>">
                    <input type="hidden" name="istek" value="<?= $e($anahtar) ?>">
                    <input type="hidden" name="csrf" value="<?= $e($_SESSION['mcp_csrf']) ?>">
                    <div class="d-flex gap-2">
                        <button type="submit" name="karar" value="ret" class="btn btn-outline-secondary w-50">Reddet</button>
                        <button type="submit" name="karar" value="izin" class="btn btn-primary w-50" <?= $araclar ? '' : 'disabled' ?>>İzin ver</button>
                    </div>
                </form>
                <p class="small text-secondary mt-3 mb-0">Bağlantıyı istediğiniz zaman MCP Yönetimi ekranından iptal edebilirsiniz.</p>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
        <?php
    }
}
