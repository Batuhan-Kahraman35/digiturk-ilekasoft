<?php
/**
 * Admin Panel - Çağrı Raporu (santral CDR)
 *
 * Kaynak: SantralCagrilari (panel telefonu + CDR eşitlemesi; her gelen/giden çağrı).
 * Sekmeler: Çağrılar (server-side, iki aşamalı) · Temsilci Özeti · Saat / Gün dağılımı (ApexCharts).
 * InfoBox'lar ayrı stats işlemiyle gelir. Ses kaydı ▶ yalnız dinleme yetkisi olana (SantralKayit).
 * Kapsam: admin tümü (temsilcisi olmayan çağrılar dahil), "birim görür" kendi birimi, diğerleri yalnız kendi çağrıları.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/SantralAramaSonuc.php';
require_once __DIR__ . '/../includes/SantralKayit.php';
require_once __DIR__ . '/../includes/SantralGelenGrupServisi.php';
requireAuth();

$user = Auth::user();
$db   = Database::getInstance();

$currentPagefile = basename($_SERVER['PHP_SELF']);
$pageinfo = $db->fetchOne("
    SELECT s.sayfalar_sayfa_adi, m.menuler_menu_adi AS menu_adi
    FROM Menu_Sayfalar s LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);
$pageTitle = $pageinfo['sayfalar_sayfa_adi'] ?? 'Çağrı Raporu';
$menuAdi   = $pageinfo['menu_adi'] ?? null;

$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);
if (!$permissions['has_access']) PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok!');

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';

$kid       = (int)$user['kullanici_id'];
$departman = (int)($user['departman_id'] ?? 0);
$benimBirim = (int)($db->fetchOne("SELECT kullanici_birim_id FROM Kullanicilar WHERE kullanici_id = ?", [$kid])['kullanici_birim_id'] ?? 0);
// Kuyruk raporu grup geneli veridir: yalnız admin ve birim görüşü olan (takım lideri) görür
$kuyrukGorur = !empty($permissions['is_admin']) || !empty($permissions['can_view_birim']);

/** Görüş kapsamı (c = SantralCagrilari) */
function cagriKapsam(array $permissions, int $kid, int $birim): array
{
    if (!empty($permissions['is_admin'])) return ['1=1', []];
    if (!empty($permissions['can_view_birim'])) {
        return ["c.SantralCagrilari_Kullanici_id IN (SELECT kullanici_id FROM Kullanicilar WHERE kullanici_birim_id = ?)", [$birim]];
    }
    return ['c.SantralCagrilari_Kullanici_id = ?', [$kid]];
}

/** Filtre WHERE'i (yalnız ana tablo kolonları + alt sorgular; JOIN yok) */
function cagriFiltre(array $permissions, int $kid, int $birim): array
{
    [$ks, $kp] = cagriKapsam($permissions, $kid, $birim);
    $w = [$ks, 'c.Durum = 1']; $p = $kp;

    $bas = DateTime::createFromFormat('Y-m-d', (string)($_POST['tarih_bas'] ?? '')) ?: new DateTime('today');
    $bit = DateTime::createFromFormat('Y-m-d', (string)($_POST['tarih_bit'] ?? '')) ?: clone $bas;
    if ($bit < $bas) $bit = clone $bas;
    $w[] = 'c.SantralCagrilari_BaslangicTarihi >= ?'; $p[] = $bas->format('Y-m-d') . ' 00:00:00';
    $w[] = 'c.SantralCagrilari_BaslangicTarihi < ?';  $p[] = (clone $bit)->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

    if (in_array($_POST['yon'] ?? '', ['giden', 'gelen'], true)) { $w[] = 'c.SantralCagrilari_Yon = ?'; $p[] = $_POST['yon']; }
    if (($v = (int)($_POST['kullanici_id'] ?? 0)) > 0) { $w[] = 'c.SantralCagrilari_Kullanici_id = ?'; $p[] = $v; }
    if (($v = (int)($_POST['birim_id'] ?? 0)) > 0) {
        $w[] = 'c.SantralCagrilari_Kullanici_id IN (SELECT kullanici_id FROM Kullanicilar WHERE kullanici_birim_id = ?)'; $p[] = $v;
    }
    $sonuc = (string)($_POST['sonuc'] ?? '');
    if ($sonuc === 'cevaplandi') $w[] = 'c.SantralCagrilari_Cevaplandi = 1';
    elseif ($sonuc === 'cevapsiz') $w[] = 'c.SantralCagrilari_Cevaplandi = 0';
    elseif (SantralAramaSonuc::gecerliMi($sonuc)) { $w[] = 'c.SantralCagrilari_Sonuc = ?'; $p[] = $sonuc; }
    if (in_array($_POST['kaynak'] ?? '', ['panel', 'cdr'], true)) { $w[] = 'c.SantralCagrilari_Kaynak = ?'; $p[] = $_POST['kaynak']; }
    $no = preg_replace('/\D/', '', (string)($_POST['numara'] ?? ''));
    if ($no !== '') { $w[] = 'c.SantralCagrilari_Numara LIKE ?'; $p[] = '%' . $no . '%'; }
    return [implode(' AND ', $w), $p];
}

// Filtre seçenekleri
[$ksF, $kpF] = cagriKapsam($permissions, $kid, $benimBirim);
$temsilciler = $db->fetchAll("
    SELECT k.kullanici_id AS id, LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS ad
    FROM Kullanicilar k
    WHERE EXISTS (SELECT 1 FROM SantralDahilileri d WHERE d.SantralDahilileri_Kullanici_id = k.kullanici_id)
      AND " . str_replace('c.SantralCagrilari_Kullanici_id', 'k.kullanici_id', $ksF) . "
    ORDER BY ad
", $kpF);
$birimler = !empty($permissions['is_admin'])
    ? $db->fetchAll("SELECT KullaniciBirim_id AS id, KullaniciBirim_Adi AS ad FROM KullaniciBirim WHERE Durum = 1 ORDER BY KullaniciBirim_Adi") : [];

// ─── AJAX ───────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    try {
        [$where, $params] = cagriFiltre($permissions, $kid, $benimBirim);

        switch ($action) {
            case 'stats': {
                $r = $db->fetchOne("
                    SELECT COUNT(*) AS toplam,
                           SUM(CASE WHEN c.SantralCagrilari_Yon = 'giden' THEN 1 ELSE 0 END) AS giden,
                           SUM(CASE WHEN c.SantralCagrilari_Yon = 'gelen' THEN 1 ELSE 0 END) AS gelen,
                           SUM(CAST(c.SantralCagrilari_Cevaplandi AS INT)) AS cevaplanan,
                           SUM(CASE WHEN c.SantralCagrilari_Yon = 'gelen' AND c.SantralCagrilari_Cevaplandi = 0 THEN 1 ELSE 0 END) AS cevapsiz_gelen,
                           SUM(c.SantralCagrilari_KonusmaSn) AS konusma_sn,
                           AVG(CASE WHEN c.SantralCagrilari_Cevaplandi = 1 THEN CAST(c.SantralCagrilari_KonusmaSn AS FLOAT) END) AS ort_konusma,
                           AVG(CASE WHEN c.SantralCagrilari_Cevaplandi = 1 THEN CAST(c.SantralCagrilari_CalmaSn AS FLOAT) END) AS ort_calma
                    FROM SantralCagrilari c WHERE $where
                ", $params);
                foreach ($r as $k => $v) $r[$k] = $v === null ? 0 : (float)$v;
                echo json_encode(['success' => true, 'data' => $r], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Çağrı listesi: 1) ucuz CTE (filtre + sıralama + sayfa) 2) JOIN'ler yalnız o satırlara
            case 'liste': {
                $siralama = [
                    0 => 'c.SantralCagrilari_BaslangicTarihi', 1 => 'c.SantralCagrilari_Yon', 2 => 'c.SantralCagrilari_Numara',
                    3 => 'c.SantralCagrilari_Kullanici_id', 5 => 'c.SantralCagrilari_Cevaplandi',
                    6 => 'c.SantralCagrilari_CalmaSn', 7 => 'c.SantralCagrilari_KonusmaSn',
                ];
                $kolon = $siralama[(int)($_POST['order'][0]['column'] ?? 0)] ?? $siralama[0];
                $yon   = strtolower($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
                $start = max(0, (int)($_POST['start'] ?? 0));
                $len   = (int)($_POST['length'] ?? 25);
                $len   = $len < 1 || $len > 500 ? 25 : $len;

                [$ks, $kp] = cagriKapsam($permissions, $kid, $benimBirim);
                $toplam = (int)($db->fetchOne("SELECT COUNT(*) AS n FROM SantralCagrilari c WHERE $ks AND c.Durum = 1", $kp)['n'] ?? 0);
                $filtre = (int)($db->fetchOne("SELECT COUNT(*) AS n FROM SantralCagrilari c WHERE $where", $params)['n'] ?? 0);

                $veri = $db->fetchAll("
                    WITH sayfa AS (
                        SELECT c.SantralCagrilari_id AS id FROM SantralCagrilari c
                        WHERE $where
                        ORDER BY $kolon $yon, c.SantralCagrilari_id DESC
                        OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                    )
                    SELECT c.SantralCagrilari_id AS id, CONVERT(VARCHAR(19), c.SantralCagrilari_BaslangicTarihi, 120) AS tarih,
                           c.SantralCagrilari_Yon AS yon, c.SantralCagrilari_Numara AS numara, c.SantralCagrilari_Dahili AS dahili,
                           c.SantralCagrilari_Kullanici_id AS temsilci_id,
                           LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS temsilci,
                           c.SantralCagrilari_Basvuru_id AS basvuru_id, LTRIM(RTRIM(CONCAT(b.Isim, ' ', b.Soyisim))) AS basvuru_ad,
                           c.SantralCagrilari_BasvuruOlusturuldu AS olusturuldu,
                           c.SantralCagrilari_Cevaplandi AS cevaplandi, c.SantralCagrilari_Sonuc AS sonuc, c.SantralCagrilari_SipKodu AS sip,
                           c.SantralCagrilari_CalmaSn AS calma, c.SantralCagrilari_KonusmaSn AS konusma,
                           c.SantralCagrilari_Aciklama AS aciklama, c.SantralCagrilari_Kaynak AS kaynak,
                           c.SantralCagrilari_KayitDosyasi AS kayit,
                           COALESCE(gd.BasvuruIletisimDurum_Mesaj, cd.BasvuruIletisimDurum_Mesaj) AS iletisim,
                           COALESCE(gd.BasvuruIletisimDurum_Renk, cd.BasvuruIletisimDurum_Renk) AS iletisim_renk,
                           g.BasvuruIletisimGecmisi_Not AS dispo_not
                    FROM sayfa s
                    INNER JOIN SantralCagrilari c ON c.SantralCagrilari_id = s.id
                    LEFT JOIN Kullanicilar k ON k.kullanici_id = c.SantralCagrilari_Kullanici_id
                    LEFT JOIN Basvurular b   ON b.Basvurular_id = c.SantralCagrilari_Basvuru_id
                    LEFT JOIN BasvuruIletisimDurum cd ON cd.BasvuruIletisimDurum_id = c.SantralCagrilari_IletisimDurum_ID
                    LEFT JOIN BasvuruIletisimGecmisi g ON g.BasvuruIletisimGecmisi_id = c.SantralCagrilari_IletisimGecmisi_id
                    LEFT JOIN BasvuruIletisimDurum gd ON gd.BasvuruIletisimDurum_id = g.BasvuruIletisimGecmisi_IletisimDurum_ID
                    ORDER BY $kolon $yon, c.SantralCagrilari_id DESC
                ", array_merge($params, [$start, $len]));

                foreach ($veri as &$v) {
                    $v['sonuc_ad'] = (int)$v['cevaplandi'] === 1 ? ($v['sonuc'] === SantralAramaSonuc::AKTARILDI ? 'Cevaplandı · Aktarıldı' : 'Cevaplandı') : ($v['sonuc'] ? SantralAramaSonuc::etiket($v['sonuc']) : 'Cevaplanmadı');
                    // Ses kaydı ▶: dosya var, çağrıda ses oldu, kullanıcı dinleyebilir
                    $v['dinle'] = !empty($v['kayit']) && ((int)$v['calma'] + (int)$v['konusma']) > 0
                        && SantralKayit::dinleyebilirMi($db, $kid, $departman, $v['temsilci_id'] !== null ? (int)$v['temsilci_id'] : null);
                    unset($v['kayit']);
                }
                unset($v);
                echo json_encode(['draw' => (int)($_POST['draw'] ?? 0), 'recordsTotal' => $toplam, 'recordsFiltered' => $filtre, 'data' => $veri],
                    JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Temsilci özeti (seçili aralık)
            case 'temsilci': {
                $veri = $db->fetchAll("
                    SELECT x.kid, ISNULL(LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))), N'(temsilci yok)') AS ad,
                           kb.KullaniciBirim_Adi AS birim, x.toplam, x.giden, x.giden_cev, x.gelen, x.gelen_cev, x.konusma_sn,
                           x.ort_konusma, x.ort_calma, x.dispo
                    FROM (
                        SELECT c.SantralCagrilari_Kullanici_id AS kid, COUNT(*) AS toplam,
                               SUM(CASE WHEN c.SantralCagrilari_Yon = 'giden' THEN 1 ELSE 0 END) AS giden,
                               SUM(CASE WHEN c.SantralCagrilari_Yon = 'giden' AND c.SantralCagrilari_Cevaplandi = 1 THEN 1 ELSE 0 END) AS giden_cev,
                               SUM(CASE WHEN c.SantralCagrilari_Yon = 'gelen' THEN 1 ELSE 0 END) AS gelen,
                               SUM(CASE WHEN c.SantralCagrilari_Yon = 'gelen' AND c.SantralCagrilari_Cevaplandi = 1 THEN 1 ELSE 0 END) AS gelen_cev,
                               SUM(c.SantralCagrilari_KonusmaSn) AS konusma_sn,
                               AVG(CASE WHEN c.SantralCagrilari_Cevaplandi = 1 THEN c.SantralCagrilari_KonusmaSn END) AS ort_konusma,
                               AVG(CASE WHEN c.SantralCagrilari_Cevaplandi = 1 THEN c.SantralCagrilari_CalmaSn END) AS ort_calma,
                               SUM(CASE WHEN c.SantralCagrilari_Cevaplandi = 1 AND c.SantralCagrilari_IletisimGecmisi_id IS NOT NULL THEN 1 ELSE 0 END) AS dispo
                        FROM SantralCagrilari c WHERE $where
                        GROUP BY c.SantralCagrilari_Kullanici_id
                    ) x
                    LEFT JOIN Kullanicilar k ON k.kullanici_id = x.kid
                    LEFT JOIN KullaniciBirim kb ON kb.KullaniciBirim_id = k.kullanici_birim_id
                    ORDER BY x.toplam DESC
                ", $params);
                echo json_encode(['success' => true, 'data' => $veri], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Saat ve gün dağılımı (grafik)
            case 'dagilim': {
                $saat = $db->fetchAll("
                    SELECT DATEPART(HOUR, c.SantralCagrilari_BaslangicTarihi) AS saat,
                           SUM(CASE WHEN c.SantralCagrilari_Yon = 'giden' THEN 1 ELSE 0 END) AS giden,
                           SUM(CASE WHEN c.SantralCagrilari_Yon = 'gelen' THEN 1 ELSE 0 END) AS gelen,
                           SUM(CAST(c.SantralCagrilari_Cevaplandi AS INT)) AS cevaplanan
                    FROM SantralCagrilari c WHERE $where
                    GROUP BY DATEPART(HOUR, c.SantralCagrilari_BaslangicTarihi)
                ", $params);
                $gun = $db->fetchAll("
                    SELECT CONVERT(VARCHAR(10), c.SantralCagrilari_BaslangicTarihi, 120) AS gun,
                           SUM(CASE WHEN c.SantralCagrilari_Yon = 'giden' THEN 1 ELSE 0 END) AS giden,
                           SUM(CASE WHEN c.SantralCagrilari_Yon = 'gelen' THEN 1 ELSE 0 END) AS gelen,
                           SUM(CAST(c.SantralCagrilari_Cevaplandi AS INT)) AS cevaplanan
                    FROM SantralCagrilari c WHERE $where
                    GROUP BY CONVERT(VARCHAR(10), c.SantralCagrilari_BaslangicTarihi, 120)
                    ORDER BY gun
                ", $params);
                echo json_encode(['success' => true, 'saat' => $saat, 'gun' => $gun], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Kuyruk (gelen arama grupları) özeti: santral queue_log, yalnız tarih filtresi uygulanır
            case 'kuyruk': {
                if (!$kuyrukGorur) throw new RuntimeException('Kuyruk raporunu görme yetkiniz yok.');
                $bas = DateTime::createFromFormat('Y-m-d', (string)($_POST['tarih_bas'] ?? '')) ?: new DateTime('today');
                $bit = DateTime::createFromFormat('Y-m-d', (string)($_POST['tarih_bit'] ?? '')) ?: clone $bas;
                if ($bit < $bas) $bit = clone $bas;
                $rapor = (new SantralGelenGrupServisi($db))->kuyrukRaporu($bas->format('Y-m-d') . ' 00:00:00', (clone $bit)->modify('+1 day')->format('Y-m-d') . ' 00:00:00');
                if ($rapor === null) throw new RuntimeException('Santral kuyruk kaydı (queue_log) okunamadı.');

                $gruplar = [];
                foreach ($db->fetchAll("SELECT SantralGelenGruplari_id AS id, SantralGelenGruplari_Ad AS ad, Durum AS aktif FROM SantralGelenGruplari ORDER BY SantralGelenGruplari_Sira, SantralGelenGruplari_Ad") as $g) {
                    $k = SantralGelenGrupServisi::kuyrukAdi((int)$g['id']);
                    if (!isset($rapor['gruplar'][$k]) && !(int)$g['aktif']) continue;
                    $gruplar[] = ['ad' => $g['ad'], 'kuyruk' => $k] + ($rapor['gruplar'][$k] ?? ['gelen' => 0, 'cevaplanan' => 0, 'kapatti' => 0,
                        'sure_doldu' => 0, 'kimse_yok' => 0, 'sl20' => 0, 'ort_bekleme' => null, 'en_uzun' => null, 'ort_kapatma' => null]);
                }
                // PJSIP/<dahili> → personel
                $kisiler = [];
                foreach ($db->fetchAll("
                    SELECT d.SantralDahilileri_DahiliNo AS dahili, LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS ad, kb.KullaniciBirim_Adi AS birim
                    FROM SantralDahilileri d
                    INNER JOIN Kullanicilar k ON k.kullanici_id = d.SantralDahilileri_Kullanici_id
                    LEFT JOIN KullaniciBirim kb ON kb.KullaniciBirim_id = k.kullanici_birim_id
                ") as $r) $kisiler['PJSIP/' . $r['dahili']] = $r;
                $temsilciler = array_map(fn($t) => $t + ['dahili' => preg_replace('#^PJSIP/#', '', $t['ad']), 'birim' => $kisiler[$t['ad']]['birim'] ?? null]
                                                      + ['personel' => $kisiler[$t['ad']]['ad'] ?? $t['ad']], $rapor['temsilciler']);
                echo json_encode(['success' => true, 'gruplar' => $gruplar, 'temsilciler' => $temsilciler], JSON_UNESCAPED_UNICODE);
                exit;
            }

            default:
                throw new InvalidArgumentException('Geçersiz işlem.');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[cagri-raporu] ' . $action . ': ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Rapor alınamadı.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> - <?= htmlspecialchars($siteTitle) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/Admin/assets/css/adminlte.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">
    <style>.ozet-tablo td, .ozet-tablo th { white-space: nowrap; font-variant-numeric: tabular-nums; }</style>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
<div class="app-wrapper">
    <?php include __DIR__ . '/../includes/header.php'; ?>
    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="app-main">
        <div class="app-content-header">
            <div class="container-fluid">
                <div class="row">
                    <div class="col-sm-6"><h3 class="mb-0"><?= htmlspecialchars($pageTitle) ?></h3></div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-end">
                            <?php if ($menuAdi): ?><li class="breadcrumb-item"><?= htmlspecialchars($menuAdi) ?></li><?php endif; ?>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($pageTitle) ?></li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <div class="app-content">
            <div class="container-fluid">

                <div class="row mb-3">
                    <?php foreach ([
                        ['stat-toplam', 'text-bg-primary', 'bi-telephone', 'Toplam Çağrı'],
                        ['stat-giden', 'text-bg-info', 'bi-telephone-outbound', 'Giden'],
                        ['stat-gelen', 'text-bg-secondary', 'bi-telephone-inbound', 'Gelen'],
                        ['stat-cevap', 'text-bg-success', 'bi-check2-circle', 'Cevaplanma'],
                        ['stat-cevapsiz', 'text-bg-danger', 'bi-telephone-x', 'Cevapsız Gelen'],
                        ['stat-konusma', 'text-bg-warning', 'bi-stopwatch', 'Konuşma (top. / ort.)'],
                    ] as [$sid, $renk, $ikon, $baslik]): ?>
                    <div class="col-6 col-md-4 col-xl-2">
                        <div class="info-box <?= $renk ?>">
                            <span class="info-box-icon"><i class="bi <?= $ikon ?>"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text"><?= $baslik ?></span>
                                <span class="info-box-number" id="<?= $sid ?>">0</span>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="card card-primary card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                        <div class="card-tools"><button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filtre"><i class="bi bi-chevron-down"></i></button></div>
                    </div>
                    <div class="card-body collapse show" id="filtre">
                        <form id="filtreForm" class="row g-3">
                            <div class="col-md-2"><label class="form-label">Başlangıç</label><input type="date" class="form-control" name="tarih_bas" value="<?= date('Y-m-d') ?>"></div>
                            <div class="col-md-2"><label class="form-label">Bitiş</label><input type="date" class="form-control" name="tarih_bit" value="<?= date('Y-m-d') ?>"></div>
                            <div class="col-md-2"><label class="form-label">Yön</label>
                                <select class="form-select" name="yon"><option value="">Tümü</option><option value="giden">Giden</option><option value="gelen">Gelen</option></select></div>
                            <div class="col-md-3"><label class="form-label">Sonuç</label>
                                <select class="form-select" name="sonuc">
                                    <option value="">Tümü</option><option value="cevaplandi">Cevaplandı</option><option value="cevapsiz">Cevaplanmadı (tümü)</option>
                                    <?php foreach (SantralAramaSonuc::KODLAR as $k => [$etiket]): ?><option value="<?= $k ?>"><?= htmlspecialchars($etiket) ?></option><?php endforeach; ?>
                                </select></div>
                            <div class="col-md-3"><label class="form-label">Temsilci</label>
                                <select class="form-select" name="kullanici_id"><option value="">Tümü</option>
                                    <?php foreach ($temsilciler as $t): ?><option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['ad']) ?></option><?php endforeach; ?>
                                </select></div>
                            <?php if ($birimler): ?>
                            <div class="col-md-3"><label class="form-label">Birim</label>
                                <select class="form-select" name="birim_id"><option value="">Tümü</option>
                                    <?php foreach ($birimler as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['ad']) ?></option><?php endforeach; ?>
                                </select></div>
                            <?php endif; ?>
                            <div class="col-md-3"><label class="form-label">Numara</label><input type="text" class="form-control" name="numara" placeholder="Numaranın bir kısmı"></div>
                            <div class="col-md-2"><label class="form-label">Kaynak</label>
                                <select class="form-select" name="kaynak"><option value="">Tümü</option><option value="panel">Panel telefonu</option><option value="cdr">Santral (CDR)</option></select></div>
                            <div class="col-12 d-flex gap-2">
                                <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                <button type="button" class="btn btn-secondary" id="filtreTemizle"><i class="bi bi-x-circle"></i> Temizle</button>
                            </div>
                        </form>
                    </div>
                </div>

                <ul class="nav nav-tabs" role="tablist">
                    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-liste" type="button"><i class="bi bi-list-ul"></i> Çağrılar</button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-temsilci" type="button" id="tabTemsilciBtn"><i class="bi bi-people"></i> Temsilci Özeti</button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-dagilim" type="button" id="tabDagilimBtn"><i class="bi bi-bar-chart"></i> Saat / Gün</button></li>
                    <?php if ($kuyrukGorur): ?>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-kuyruk" type="button" id="tabKuyrukBtn"><i class="bi bi-people-fill"></i> Kuyruk</button></li>
                    <?php endif; ?>
                </ul>
                <div class="tab-content bg-body p-3 border border-top-0 rounded-bottom">
                    <div class="tab-pane fade show active" id="tab-liste">
                        <table id="cagriTable" class="table table-bordered table-striped table-hover w-100">
                            <thead><tr>
                                <th>Tarih</th><th>Yön</th><th>Numara</th><th>Temsilci</th><th>Başvuru</th><th>Sonuç</th>
                                <th class="text-end">Çalma</th><th class="text-end">Konuşma</th><th>İletişim / Not</th><th>Kayıt</th>
                            </tr></thead>
                            <tbody></tbody>
                        </table>
                    </div>
                    <div class="tab-pane fade" id="tab-temsilci">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-hover ozet-tablo mb-0">
                                <thead><tr>
                                    <th>Temsilci</th><th>Birim</th><th class="text-end">Toplam</th>
                                    <th class="text-end">Giden</th><th class="text-end">Giden cevap</th><th class="text-end">Gelen</th><th class="text-end">Gelen cevap</th>
                                    <th class="text-end">Konuşma</th><th class="text-end">Ort. konuşma</th><th class="text-end">Ort. çalma</th>
                                    <th class="text-end" title="Cevaplanan görüşmelerden sonucu girilenler">Dispo</th>
                                </tr></thead>
                                <tbody id="temsilciGovde"></tbody>
                            </table>
                        </div>
                    </div>
                    <div class="tab-pane fade" id="tab-dagilim">
                        <div class="row">
                            <div class="col-lg-6"><h6>Saate göre</h6><div id="grafikSaat"></div></div>
                            <div class="col-lg-6"><h6>Güne göre</h6><div id="grafikGun"></div></div>
                        </div>
                    </div>
                    <?php if ($kuyrukGorur): ?>
                    <div class="tab-pane fade" id="tab-kuyruk">
                        <div class="small text-muted mb-2"><i class="bi bi-info-circle"></i> Gelen arama gruplarına (ACD) düşen çağrılar; santral kuyruk kaydından okunur. Yalnız <strong>tarih</strong> filtresi uygulanır, dahiliden yapılan test aramaları (801…) sayılmaz.</div>
                        <h6>Gruplar</h6>
                        <div class="table-responsive mb-4">
                            <table class="table table-sm table-bordered table-hover ozet-tablo mb-0">
                                <thead><tr>
                                    <th>Grup</th><th class="text-end">Gelen</th><th class="text-end">Cevaplanan</th>
                                    <th class="text-end" title="Arayan kuyrukta beklerken kapattı">Kapatıp gitti</th>
                                    <th class="text-end" title="En fazla bekleme süresi doldu, Kimse yok anonsu çalındı">Süre doldu</th>
                                    <th class="text-end" title="Beklerken müsait temsilci kalmadı">Kimse yok</th>
                                    <th class="text-end" title="Cevaplanan / gelen">Cevaplanma</th>
                                    <th class="text-end" title="20 saniye içinde cevaplanan / gelen (servis seviyesi)">20 sn içinde</th>
                                    <th class="text-end" title="Cevaplanan çağrıların kuyrukta ortalama bekleme süresi">Ort. bekleme</th>
                                    <th class="text-end">En uzun bekleme</th>
                                    <th class="text-end" title="Kapatıp gidenlerin kapatmadan önce ortalama beklediği süre">Kapatan ort. bekleme</th>
                                </tr></thead>
                                <tbody id="kuyrukGrupGovde"></tbody>
                            </table>
                        </div>
                        <h6>Temsilciler <small class="text-muted">(kuyruktan gelen çağrılar)</small></h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-hover ozet-tablo mb-0">
                                <thead><tr>
                                    <th>Temsilci</th><th>Dahili</th><th>Birim</th><th class="text-end">Bağlanan</th>
                                    <th class="text-end" title="Telefonu çaldı ama açmadı; çağrı sıradakine geçti">Çaldı, açmadı</th>
                                    <th class="text-end" title="Bağlanan / (bağlanan + açmadı)">Açma oranı</th><th class="text-end">Ort. konuşma</th>
                                </tr></thead>
                                <tbody id="kuyrukTemsilciGovde"></tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </main>
    <?php include __DIR__ . '/../includes/footer.php'; ?>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
<script src="/Admin/assets/js/adminlte.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
<script src="/Admin/assets/js/custom.js"></script>
<script>
    let filtre = {}, tablo = null, grafikler = {};
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const sure = sn => { sn = Math.round(+sn || 0); const h = Math.floor(sn / 3600), m = Math.floor(sn % 3600 / 60), s = sn % 60;
                         return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0'); };
    const tarih = t => t ? t.replace(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2}:\d{2})$/, '$3.$2.$1 $4') : '';
    function formVeri() { const o = {}; $('#filtreForm').serializeArray().forEach(x => { if (x.value !== '') o[x.name] = x.value; }); return o; }

    function istatistik() {
        $.post('', Object.assign({ action: 'stats' }, filtre), r => {
            if (!r.success) return;
            const d = r.data;
            $('#stat-toplam').text(d.toplam);
            $('#stat-giden').text(d.giden);
            $('#stat-gelen').text(d.gelen);
            $('#stat-cevap').text(d.toplam ? '%' + Math.round(d.cevaplanan / d.toplam * 100) + ' (' + d.cevaplanan + ')' : '-');
            $('#stat-cevapsiz').text(d.cevapsiz_gelen);
            $('#stat-konusma').text(sure(d.konusma_sn) + ' / ' + sure(d.ort_konusma));
        }, 'json');
    }

    function listeKur() {
        if (tablo) { tablo.ajax.reload(); return; }
        tablo = $('#cagriTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            serverSide: true, processing: true, dom: 'lrtip', order: [[0, 'desc']], pageLength: 25,
            ajax: { url: '', type: 'POST', data: d => Object.assign(d, { action: 'liste' }, filtre) },
            columns: [
                { data: 'tarih', render: tarih },
                { data: 'yon', render: v => v === 'gelen' ? '<span class="badge text-bg-secondary"><i class="bi bi-telephone-inbound"></i> Gelen</span>'
                                                          : '<span class="badge text-bg-info"><i class="bi bi-telephone-outbound"></i> Giden</span>' },
                { data: 'numara', render: v => `<span class="font-monospace">${esc(v)}</span>` },
                { data: 'temsilci', render: (v, t, r) => v ? esc(v) + (r.dahili ? ` <small class="text-muted">${esc(r.dahili)}</small>` : '') : '<span class="text-muted">—</span>' },
                { data: 'basvuru_id', orderable: false, render: (v, t, r) => v
                    ? `<a href="/admin/basvuru-form?id=${+v}" target="_blank">#${+v}</a> ${esc(r.basvuru_ad || '')}` + (r.olusturuldu == 1 ? ' <span class="badge bg-light text-dark border">yeni açıldı</span>' : '')
                    : '<span class="text-muted">—</span>' },
                { data: 'sonuc_ad', render: (v, t, r) => `<span class="badge text-bg-${r.cevaplandi == 1 ? 'success' : 'danger'}">${esc(v)}</span>`
                                                        + (r.sip ? ` <small class="text-muted">SIP ${+r.sip}</small>` : '')
                                                        + (r.aciklama ? `<div class="small text-muted">${esc(r.aciklama)}</div>` : '') },
                { data: 'calma', className: 'text-end', render: v => sure(v) },
                { data: 'konusma', className: 'text-end', render: (v, t, r) => r.cevaplandi == 1 ? sure(v) : '—' },
                { data: 'iletisim', orderable: false, render: (v, t, r) => (v ? `<span class="badge" style="background:${/^#[0-9a-f]{6}$/i.test(r.iletisim_renk || '') ? r.iletisim_renk : '#6c757d'}">${esc(v)}</span>` : '')
                                                                         + (r.dispo_not ? `<div class="small text-muted">${esc(r.dispo_not)}</div>` : '')
                                                                         + (r.cevaplandi == 1 && !v && r.kaynak === 'panel' ? '<span class="badge text-bg-warning">Dispo bekliyor</span>' : '') },
                { data: 'dinle', orderable: false, render: (v, t, r) => v ? `<button type="button" class="btn btn-sm btn-link p-0 kayit-oynat" data-cagri="${+r.id}"><i class="bi bi-play-circle-fill"></i> Dinle</button>` : '' }
            ]
        });
    }

    function temsilciYukle() {
        $.post('', Object.assign({ action: 'temsilci' }, filtre), r => {
            if (!r.success) return;
            if (!r.data.length) { $('#temsilciGovde').html('<tr><td colspan="11" class="text-center text-muted p-3">Bu aralıkta çağrı yok.</td></tr>'); return; }
            const oran = (a, b) => b ? ` <small class="text-muted">%${Math.round(a / b * 100)}</small>` : '';
            $('#temsilciGovde').html(r.data.map(x => `<tr>
                <td>${esc(x.ad)}</td><td>${esc(x.birim || '')}</td><td class="text-end fw-bold">${x.toplam}</td>
                <td class="text-end">${x.giden}</td><td class="text-end">${x.giden_cev}${oran(x.giden_cev, x.giden)}</td>
                <td class="text-end">${x.gelen}</td><td class="text-end">${x.gelen_cev}${oran(x.gelen_cev, x.gelen)}</td>
                <td class="text-end">${sure(x.konusma_sn)}</td><td class="text-end">${x.ort_konusma !== null ? sure(x.ort_konusma) : '—'}</td>
                <td class="text-end">${x.ort_calma !== null ? sure(x.ort_calma) : '—'}</td>
                <td class="text-end">${x.dispo}${oran(x.dispo, +x.giden_cev + +x.gelen_cev)}</td></tr>`).join(''));
        }, 'json');
    }

    function dagilimYukle() {
        $.post('', Object.assign({ action: 'dagilim' }, filtre), r => {
            if (!r.success) return;
            const saatler = [...Array(24).keys()];
            const bul = (liste, anahtar, deger, alan) => +((liste.find(x => +x[anahtar] === deger) || {})[alan] || 0);
            const ayar = (kategoriler, seriler) => ({
                chart: { type: 'bar', height: 300, stacked: true, toolbar: { show: false } },
                series: seriler, xaxis: { categories: kategoriler }, colors: ['#0dcaf0', '#6c757d'],
                plotOptions: { bar: { columnWidth: '60%' } }, dataLabels: { enabled: false }, legend: { position: 'top' }
            });
            const saatAyar = ayar(saatler.map(s => String(s).padStart(2, '0') + ':00'), [
                { name: 'Giden', data: saatler.map(s => bul(r.saat, 'saat', s, 'giden')) },
                { name: 'Gelen', data: saatler.map(s => bul(r.saat, 'saat', s, 'gelen')) }]);
            const gunler = r.gun.map(g => g.gun.split('-').reverse().slice(0, 2).join('.'));
            const gunAyar = ayar(gunler, [
                { name: 'Giden', data: r.gun.map(g => +g.giden) }, { name: 'Gelen', data: r.gun.map(g => +g.gelen) }]);
            ['grafikSaat', 'grafikGun'].forEach((id, i) => {
                if (grafikler[id]) grafikler[id].destroy();
                grafikler[id] = new ApexCharts(document.getElementById(id), i ? gunAyar : saatAyar);
                grafikler[id].render();
            });
        }, 'json');
    }

    function kuyrukYukle() {
        $.post('', Object.assign({ action: 'kuyruk' }, filtre), r => {
            if (!r.success) { $('#kuyrukGrupGovde').html(`<tr><td colspan="11" class="text-center text-muted p-3">${esc(r.message)}</td></tr>`); $('#kuyrukTemsilciGovde').empty(); return; }
            const yuzde = (a, b) => b ? '%' + Math.round(a / b * 100) : '—';
            const sn = v => v === null || v === undefined ? '—' : sure(v);
            $('#kuyrukGrupGovde').html(r.gruplar.length ? r.gruplar.map(g => `<tr>
                <td>${esc(g.ad)} <small class="text-muted font-monospace">${esc(g.kuyruk)}</small></td>
                <td class="text-end fw-bold">${g.gelen}</td><td class="text-end text-success">${g.cevaplanan}</td>
                <td class="text-end ${g.kapatti ? 'text-danger' : ''}">${g.kapatti}</td>
                <td class="text-end ${g.sure_doldu ? 'text-danger' : ''}">${g.sure_doldu}</td>
                <td class="text-end ${g.kimse_yok ? 'text-danger' : ''}">${g.kimse_yok}</td>
                <td class="text-end">${yuzde(g.cevaplanan, g.gelen)}</td><td class="text-end">${yuzde(g.sl20, g.gelen)}</td>
                <td class="text-end">${sn(g.ort_bekleme)}</td><td class="text-end">${sn(g.en_uzun)}</td><td class="text-end">${sn(g.ort_kapatma)}</td></tr>`).join('')
                : '<tr><td colspan="11" class="text-center text-muted p-3">Gelen arama grubu yok.</td></tr>');
            $('#kuyrukTemsilciGovde').html(r.temsilciler.length ? r.temsilciler.map(t => `<tr>
                <td>${esc(t.personel)}</td><td class="font-monospace">${esc(t.dahili)}</td><td>${esc(t.birim || '')}</td>
                <td class="text-end fw-bold">${t.baglanan}</td><td class="text-end ${t.acmadi ? 'text-danger' : ''}">${t.acmadi}</td>
                <td class="text-end">${yuzde(t.baglanan, t.baglanan + t.acmadi)}</td><td class="text-end">${sn(t.ort_konusma)}</td></tr>`).join('')
                : '<tr><td colspan="7" class="text-center text-muted p-3">Bu aralıkta kuyruktan çağrı alan temsilci yok.</td></tr>');
        }, 'json');
    }

    function hepsiniYukle() {
        istatistik(); listeKur();
        if ($('#tab-temsilci').hasClass('active')) temsilciYukle();
        if ($('#tab-dagilim').hasClass('active')) dagilimYukle();
        if ($('#tab-kuyruk').hasClass('active')) kuyrukYukle();
    }

    $(document).ready(function () {
        filtre = formVeri();
        hepsiniYukle();
        $('#tabTemsilciBtn').on('shown.bs.tab', temsilciYukle);
        $('#tabDagilimBtn').on('shown.bs.tab', dagilimYukle);
        $('#tabKuyrukBtn').on('shown.bs.tab', kuyrukYukle);
        $('button[data-bs-toggle="tab"]').on('shown.bs.tab', () => $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust());

        $('#filtreForm').on('submit', function (e) { e.preventDefault(); filtre = formVeri(); hepsiniYukle(); showToast('Filtre uygulandı', 'info'); });
        $('#filtreTemizle').on('click', function () {
            const f = $('#filtreForm')[0]; f.reset(); $(f).find('select').val('').trigger('change');
            filtre = formVeri(); hepsiniYukle(); showToast('Filtreler temizlendi', 'info');
        });

        // Ses kaydı: yetki kontrolü api'de; santralin süreli imzalı bağlantısına yönlendirir
        $(document).on('click', '.kayit-oynat', function () {
            const $ses = $('<audio controls autoplay preload="none" style="height:30px;max-width:220px"></audio>')
                .attr('src', '/admin/api/santral-kayit.php?id=' + encodeURIComponent($(this).data('cagri')));
            $ses.on('error', function () { $(this).replaceWith('<span class="small text-danger">Kayıt açılamadı</span>'); });
            $(this).replaceWith($ses);
        });
    });
</script>
</body>
</html>
