<?php
/**
 * Admin Panel - Gelen Arama Grupları (ACD kuyrukları)
 *
 * Grup = santralde bir kuyruk (queues.name = grup-<id>). Bağlı hat(lar)a gelen çağrı bu kuyruğa düşer
 * (santral gelen_yonlendirme + dialplan [gelen-yonlendir]). Üyeler birim ve/veya personel; çözülmüş üye = aktif,
 * dahilisi olan personel. Kayıtta santrale hemen yazılır (SantralGelenGrupServisi), gece eşitlemesi
 * (voip_islemler / dahili) birim değişikliklerini yansıtır.
 * Temsilci "kuyrukta beklet" açık bir durumdaysa (Mola, Dispo, Çevrimdışı...) kuyruk ona çağrı vermez.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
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
$pageTitle = $pageinfo['sayfalar_sayfa_adi'] ?? 'Gelen Arama Grupları';
$menuAdi   = $pageinfo['menu_adi'] ?? null;

$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);
if (!$permissions['has_access']) PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok!');

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';
$kid    = (int)$user['kullanici_id'];
$servis = new SantralGelenGrupServisi($db);

// Seçenekler (DB'den)
$hatlar = $db->fetchAll("
    SELECT h.VoIPHesaplar_id AS id, h.VoIPHesaplar_TelefonNo AS no
    FROM VoIPHesaplar h WHERE h.Durum = 1 AND ISNULL(h.VoIPHesaplar_TelefonNo, '') <> ''
    ORDER BY h.VoIPHesaplar_TelefonNo
");
$birimler   = $db->fetchAll("SELECT KullaniciBirim_id AS id, KullaniciBirim_Adi AS ad FROM KullaniciBirim WHERE Durum = 1 ORDER BY KullaniciBirim_Adi");
$personeller = $db->fetchAll("
    SELECT k.kullanici_id AS id, LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS ad, d.SantralDahilileri_DahiliNo AS dahili
    FROM Kullanicilar k LEFT JOIN SantralDahilileri d ON d.SantralDahilileri_Kullanici_id = k.kullanici_id AND d.Durum = 1
    WHERE k.kullanici_durum = 1 ORDER BY ad
");

// ─── AJAX ───────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    try {
        switch ($action) {

            case 'list': {
                $w = ['1=1']; $p = [];
                if (($s = trim((string)($_POST['search'] ?? ''))) !== '') { $w[] = 'g.SantralGelenGruplari_Ad LIKE ?'; $p[] = "%$s%"; }
                if (($d = (string)($_POST['durum'] ?? '')) !== '') { $w[] = 'g.Durum = ?'; $p[] = (int)$d; }
                $gruplar = $db->fetchAll("
                    SELECT g.SantralGelenGruplari_id AS id, g.SantralGelenGruplari_Ad AS ad, g.SantralGelenGruplari_Strateji AS strateji,
                           g.SantralGelenGruplari_CalmaSn AS calma, g.SantralGelenGruplari_MaksBeklemeSn AS maks_bekleme,
                           g.SantralGelenGruplari_SenkHata AS hata, CONVERT(VARCHAR(16), g.SantralGelenGruplari_SonSenkTarihi, 120) AS senk,
                           g.SantralGelenGruplari_Sira AS sira, g.Durum AS aktif,
                           (SELECT STRING_AGG(v.VoIPHesaplar_TelefonNo, ', ') FROM SantralGelenGrupHatlari gh
                              INNER JOIN VoIPHesaplar v ON v.VoIPHesaplar_id = gh.SantralGelenGrupHatlari_VoIPHesaplar_id
                              WHERE gh.SantralGelenGrupHatlari_Grup_id = g.SantralGelenGruplari_id AND gh.Durum = 1) AS hatlar,
                           (SELECT STRING_AGG(ISNULL(b.KullaniciBirim_Adi, LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad)))), ', ')
                              FROM SantralGelenGrupUyeleri u
                              LEFT JOIN KullaniciBirim b ON b.KullaniciBirim_id = u.SantralGelenGrupUyeleri_Birim_id
                              LEFT JOIN Kullanicilar k   ON k.kullanici_id = u.SantralGelenGrupUyeleri_Kullanici_id
                              WHERE u.SantralGelenGrupUyeleri_Grup_id = g.SantralGelenGruplari_id AND u.Durum = 1) AS uye_tanimi
                    FROM SantralGelenGruplari g
                    WHERE " . implode(' AND ', $w) . "
                    ORDER BY g.SantralGelenGruplari_Sira, g.SantralGelenGruplari_Ad
                ", $p);
                foreach ($gruplar as &$g) {
                    $g['strateji_ad'] = SantralGelenGrupServisi::STRATEJILER[$g['strateji']] ?? $g['strateji'];
                    $g['uye_sayisi']  = count($servis->uyeler((int)$g['id']));
                    $g['kuyruk']      = SantralGelenGrupServisi::kuyrukAdi((int)$g['id']);
                    $g['test_no']     = SantralGelenGrupServisi::testNo((int)$g['id']);
                }
                unset($g);
                echo json_encode(['success' => true, 'data' => $gruplar], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'stats': {
                $r = $db->fetchOne("
                    SELECT COUNT(*) AS toplam, SUM(CASE WHEN Durum = 1 THEN 1 ELSE 0 END) AS aktif,
                           SUM(CASE WHEN SantralGelenGruplari_SenkHata IS NOT NULL AND Durum = 1 THEN 1 ELSE 0 END) AS hatali
                    FROM SantralGelenGruplari
                ");
                $hat = $db->fetchOne("
                    SELECT COUNT(*) AS n FROM SantralGelenGrupHatlari h
                    INNER JOIN SantralGelenGruplari g ON g.SantralGelenGruplari_id = h.SantralGelenGrupHatlari_Grup_id AND g.Durum = 1
                    WHERE h.Durum = 1
                ");
                $temsilci = [];
                foreach ($db->fetchAll("SELECT SantralGelenGruplari_id AS id FROM SantralGelenGruplari WHERE Durum = 1") as $g) {
                    foreach ($servis->uyeler((int)$g['id']) as $u) $temsilci[$u['kid']] = 1;
                }
                echo json_encode(['success' => true, 'data' => [
                    'toplam' => (int)$r['toplam'], 'aktif' => (int)$r['aktif'], 'hatali' => (int)$r['hatali'],
                    'hat' => (int)$hat['n'], 'temsilci' => count($temsilci),
                ]], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'get': {
                $id = (int)($_POST['id'] ?? 0);
                $g = $db->fetchOne("SELECT * FROM SantralGelenGruplari WHERE SantralGelenGruplari_id = ?", [$id]);
                if (!$g) throw new InvalidArgumentException('Grup bulunamadı.');
                $g['hatlar'] = array_map('intval', array_column($db->fetchAll(
                    "SELECT SantralGelenGrupHatlari_VoIPHesaplar_id AS v FROM SantralGelenGrupHatlari WHERE SantralGelenGrupHatlari_Grup_id = ? AND Durum = 1", [$id]), 'v'));
                $u = $db->fetchAll("SELECT SantralGelenGrupUyeleri_Birim_id AS b, SantralGelenGrupUyeleri_Kullanici_id AS k
                                    FROM SantralGelenGrupUyeleri WHERE SantralGelenGrupUyeleri_Grup_id = ? AND Durum = 1", [$id]);
                $g['birimler']    = array_values(array_map('intval', array_filter(array_column($u, 'b'))));
                $g['personeller'] = array_values(array_map('intval', array_filter(array_column($u, 'k'))));
                echo json_encode(['success' => true, 'data' => $g], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Çözülmüş üyeler + temsilci durumu + santraldeki kuyruk durumu
            case 'uyeler': {
                $id = (int)($_POST['id'] ?? 0);
                $uyeler = array_values($servis->uyeler($id));
                $santral = $servis->santralUyeDurumu($id);
                $durumlar = [];
                if ($uyeler) {
                    $kidler = array_column($uyeler, 'kid');
                    $yer = implode(',', array_fill(0, count($kidler), '?'));
                    foreach ($db->fetchAll("
                        SELECT g.SantralTemsilciDurumGecmisi_Kullanici_id AS kid, t.SantralTemsilciDurumlari_Ad AS ad, t.SantralTemsilciDurumlari_Renk AS renk
                        FROM SantralTemsilciDurumGecmisi g
                        INNER JOIN SantralTemsilciDurumlari t ON t.SantralTemsilciDurumlari_id = g.SantralTemsilciDurumGecmisi_Durum_ID
                        WHERE g.SantralTemsilciDurumGecmisi_Bitis IS NULL AND g.SantralTemsilciDurumGecmisi_Kullanici_id IN ($yer)
                    ", $kidler) as $r) $durumlar[(int)$r['kid']] = $r;
                }
                foreach ($uyeler as &$u) {
                    $u['durum'] = $durumlar[$u['kid']]['ad'] ?? 'Çevrimdışı';
                    $u['renk']  = $durumlar[$u['kid']]['renk'] ?? 'secondary';
                    $arayuz = 'PJSIP/' . $u['dahili'];
                    $u['kuyruk'] = array_key_exists($arayuz, $santral) ? ($santral[$arayuz] ? 'bekliyor' : 'acik') : 'yok';
                }
                unset($u);
                echo json_encode(['success' => true, 'data' => $uyeler], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'save': {
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) throw new RuntimeException('Düzenleme yetkiniz yok.');
                if ($id === 0 && !$permissions['can_add']) throw new RuntimeException('Ekleme yetkiniz yok.');

                $ad = trim((string)($_POST['ad'] ?? ''));
                if ($ad === '' || mb_strlen($ad) > 100) throw new InvalidArgumentException('Grup adı zorunlu (en fazla 100 karakter).');
                $strateji = (string)($_POST['strateji'] ?? '');
                if (!isset(SantralGelenGrupServisi::STRATEJILER[$strateji])) throw new InvalidArgumentException('Geçersiz strateji.');
                $sn = function (string $a, int $min, int $max, int $vars) {
                    $v = trim((string)($_POST[$a] ?? ''));
                    return $v === '' ? $vars : max($min, min($max, (int)$v));
                };
                $hatIdler = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['hatlar'] ?? [])))));
                $birimIdler = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['birimler'] ?? [])))));
                $kisiIdler = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['personeller'] ?? [])))));
                $gecerliHat = array_map('intval', array_column($hatlar, 'id'));
                $gecerliBirim = array_map('intval', array_column($birimler, 'id'));
                $gecerliKisi = array_map('intval', array_column($personeller, 'id'));
                foreach ($hatIdler as $h) if (!in_array($h, $gecerliHat, true)) throw new InvalidArgumentException('Geçersiz hat.');
                $birimIdler = array_values(array_intersect($birimIdler, $gecerliBirim));
                $kisiIdler  = array_values(array_intersect($kisiIdler, $gecerliKisi));

                // Bir hat yalnız bir grupta
                if ($hatIdler) {
                    $yer = implode(',', array_fill(0, count($hatIdler), '?'));
                    $cakisan = $db->fetchOne("
                        SELECT TOP 1 v.VoIPHesaplar_TelefonNo AS no, g.SantralGelenGruplari_Ad AS grup
                        FROM SantralGelenGrupHatlari h
                        INNER JOIN SantralGelenGruplari g ON g.SantralGelenGruplari_id = h.SantralGelenGrupHatlari_Grup_id
                        INNER JOIN VoIPHesaplar v ON v.VoIPHesaplar_id = h.SantralGelenGrupHatlari_VoIPHesaplar_id
                        WHERE h.Durum = 1 AND h.SantralGelenGrupHatlari_Grup_id <> ? AND h.SantralGelenGrupHatlari_VoIPHesaplar_id IN ($yer)
                    ", array_merge([$id], $hatIdler));
                    if ($cakisan) throw new InvalidArgumentException("{$cakisan['no']} hattı zaten \"{$cakisan['grup']}\" grubuna bağlı.");
                }

                $veri = [
                    'SantralGelenGruplari_Ad'            => $ad,
                    'SantralGelenGruplari_Strateji'      => $strateji,
                    'SantralGelenGruplari_CalmaSn'       => $sn('calma', 5, 120, 20),
                    'SantralGelenGruplari_TekrarSn'      => $sn('tekrar', 0, 60, 2),
                    'SantralGelenGruplari_ToparlanmaSn'  => $sn('toparlanma', 0, 300, 5),
                    'SantralGelenGruplari_MaksBeklemeSn' => $sn('maks_bekleme', 10, 3600, 120),
                    'SantralGelenGruplari_Sira'          => (int)($_POST['sira'] ?? 0),
                    'Durum'                              => !empty($_POST['aktif']) ? 1 : 0,
                ];
                if ($id > 0) {
                    $set = []; $p = [];
                    foreach ($veri as $k => $v) { $set[] = "$k = ?"; $p[] = $v; }
                    $p[] = $kid; $p[] = $id;
                    $db->execute("UPDATE SantralGelenGruplari SET " . implode(', ', $set) . ", GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE() WHERE SantralGelenGruplari_id = ?", $p);
                } else {
                    $id = (int)$db->insert('SantralGelenGruplari', $veri + ['OlusturanKullanici' => $kid]);
                }

                // Hatlar ve üyeler: tanım tablosu, baştan yazılır
                $db->execute("DELETE FROM SantralGelenGrupHatlari WHERE SantralGelenGrupHatlari_Grup_id = ?", [$id]);
                foreach ($hatIdler as $h) {
                    $db->insert('SantralGelenGrupHatlari', ['SantralGelenGrupHatlari_Grup_id' => $id, 'SantralGelenGrupHatlari_VoIPHesaplar_id' => $h,
                                                           'OlusturanKullanici' => $kid, 'Durum' => 1]);
                }
                $db->execute("DELETE FROM SantralGelenGrupUyeleri WHERE SantralGelenGrupUyeleri_Grup_id = ?", [$id]);
                foreach ($birimIdler as $b) {
                    $db->insert('SantralGelenGrupUyeleri', ['SantralGelenGrupUyeleri_Grup_id' => $id, 'SantralGelenGrupUyeleri_Birim_id' => $b,
                                                           'OlusturanKullanici' => $kid, 'Durum' => 1]);
                }
                foreach ($kisiIdler as $k) {
                    $db->insert('SantralGelenGrupUyeleri', ['SantralGelenGrupUyeleri_Grup_id' => $id, 'SantralGelenGrupUyeleri_Kullanici_id' => $k,
                                                           'OlusturanKullanici' => $kid, 'Durum' => 1]);
                }

                $r = $servis->senkron($id, $kid);
                echo json_encode(['success' => true, 'santral' => $r,
                    'message' => 'Grup kaydedildi. ' . ($r['success'] ? $r['message'] : 'Santrale yazılamadı: ' . $r['message'])], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'senkron': {
                if (!$permissions['can_edit']) throw new RuntimeException('Yetkiniz yok.');
                $r = $servis->senkron((int)($_POST['id'] ?? 0), $kid);
                echo json_encode(['success' => $r['success'], 'message' => $r['message']], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'sil': {
                if (!$permissions['can_delete']) throw new RuntimeException('Silme yetkiniz yok.');
                $id = (int)($_POST['id'] ?? 0);
                $db->execute("UPDATE SantralGelenGruplari SET Durum = 0, GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE() WHERE SantralGelenGruplari_id = ?", [$kid, $id]);
                $r = $servis->senkron($id, $kid); // santralden kaldır
                if (!$r['success']) throw new RuntimeException('Santralden kaldırılamadı, grup pasif yapıldı: ' . $r['message']);
                $db->execute("DELETE FROM SantralGelenGrupHatlari WHERE SantralGelenGrupHatlari_Grup_id = ?", [$id]);
                $db->execute("DELETE FROM SantralGelenGrupUyeleri WHERE SantralGelenGrupUyeleri_Grup_id = ?", [$id]);
                $db->execute("DELETE FROM SantralGelenGruplari WHERE SantralGelenGruplari_id = ?", [$id]);
                echo json_encode(['success' => true, 'message' => 'Grup silindi.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            default:
                throw new InvalidArgumentException('Geçersiz işlem.');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[gelen-arama-gruplari] ' . $action . ': ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'İşlem yapılamadı.'], JSON_UNESCAPED_UNICODE);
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
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">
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
                        ['stat-aktif', 'text-bg-primary', 'bi-diagram-3', 'Aktif Grup'],
                        ['stat-hat', 'text-bg-info', 'bi-telephone-inbound', 'Bağlı Hat'],
                        ['stat-temsilci', 'text-bg-success', 'bi-headset', 'Kuyruktaki Temsilci'],
                        ['stat-hatali', 'text-bg-danger', 'bi-exclamation-triangle', 'Senkron Hatası'],
                    ] as [$sid, $renk, $ikon, $baslik]): ?>
                    <div class="col-6 col-md-3">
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

                <div class="alert alert-info py-2 small">
                    <ul class="mb-0">
                        <li>Her grup santralde bir kuyruktur. Bağlı hatlara gelen çağrı, grubun <strong>stratejisine</strong> göre müsait üyelere dağıtılır.</li>
                        <li><strong>Üyeler:</strong> birim seçilirse o birimdeki tüm aktif personel (birime yeni katılan gece eşitlemesinde eklenir), personel seçilirse yalnız o kişi. Dahilisi olmayan personel kuyruğa giremez.</li>
                        <li>Temsilci <strong>"kuyrukta beklet"</strong> açık bir durumdaysa (Mola, Dispo, Çevrimdışı… — temsilci-durumlari &gt; Durum Tanımları) kuyruk ona çağrı vermez.</li>
                        <li>Müsait üye yoksa ya da <strong>en fazla bekleme</strong> süresi dolarsa arayana "sizi en kısa sürede arayacağız" anonsu çalınır, çağrı Cevapsız Gelen Çağrı olarak başvuruya yazılır.</li>
                        <li><strong>Deneme:</strong> panel telefonundan grubun test numarasını arayın (grup 1 → <code>801</code>); çağrı hat kullanmadan doğrudan kuyruğa girer.</li>
                        <li class="text-warning-emphasis">Bağlı hat santrale kayıtlı değilse (ör. hâlâ başka santralde çalışıyorsa) eşleme yazılır ama çağrı bu gruba gelmez; hat santrale taşındığında kendiliğinden devreye girer.</li>
                    </ul>
                </div>

                <div class="card card-primary card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                        <div class="card-tools"><button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filtre"><i class="bi bi-chevron-down"></i></button></div>
                    </div>
                    <div class="card-body collapse" id="filtre">
                        <form id="filtreForm" class="row g-3">
                            <div class="col-md-6"><label class="form-label">Ara</label><input type="text" class="form-control" name="search" placeholder="Grup adı..."></div>
                            <div class="col-md-3"><label class="form-label">Durum</label>
                                <select class="form-select" name="durum"><option value="">Tümü</option><option value="1">Aktif</option><option value="0">Pasif</option></select></div>
                            <div class="col-md-3 d-flex align-items-end gap-2">
                                <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                <button type="button" class="btn btn-secondary" id="filtreTemizle"><i class="bi bi-x-circle"></i> Temizle</button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title">Gelen arama grupları</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_add']): ?>
                            <button type="button" class="btn btn-primary btn-sm" onclick="grupAc(0)"><i class="bi bi-plus-circle"></i> Yeni Grup</button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="grupTable" class="table table-bordered table-striped table-hover w-100">
                            <thead><tr>
                                <th style="width:50px">Sıra</th><th>Grup</th><th>Hatlar</th><th>Üyeler</th><th class="text-end">Temsilci</th>
                                <th>Strateji</th><th>Çalma / Bekleme</th><th>Santral</th><th class="text-center">Aktif</th><th style="width:120px">İşlemler</th>
                            </tr></thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </main>
    <?php include __DIR__ . '/../includes/footer.php'; ?>
</div>

<!-- Grup modal -->
<div class="modal fade" id="grupModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="grupModalBaslik">Grup</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="grupForm">
                <div class="modal-body">
                    <input type="hidden" name="id" id="g_id">
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="g_ad">Grup adı <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="g_ad" name="ad" maxlength="100" required placeholder="Satış Hattı"></div>
                        <div class="col-md-4"><label class="form-label" for="g_strateji">Dağıtım stratejisi</label>
                            <select class="form-select" id="g_strateji" name="strateji">
                                <?php foreach (SantralGelenGrupServisi::STRATEJILER as $k => $a): ?><option value="<?= $k ?>"><?= htmlspecialchars($a) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-2"><label class="form-label" for="g_sira">Sıra</label><input type="number" class="form-control" id="g_sira" name="sira" value="0"></div>

                        <div class="col-md-12"><label class="form-label" for="g_hatlar">Bağlı hatlar <small class="text-muted">(bu numaralara gelen çağrı gruba düşer; bir hat yalnız bir grupta)</small></label>
                            <select class="form-select" id="g_hatlar" name="hatlar[]" multiple>
                                <?php foreach ($hatlar as $h): ?><option value="<?= (int)$h['id'] ?>"><?= htmlspecialchars($h['no']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-6"><label class="form-label" for="g_birimler">Üye birimler</label>
                            <select class="form-select" id="g_birimler" name="birimler[]" multiple>
                                <?php foreach ($birimler as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['ad']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-6"><label class="form-label" for="g_personeller">Üye personel</label>
                            <select class="form-select" id="g_personeller" name="personeller[]" multiple>
                                <?php foreach ($personeller as $p): ?><option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['ad'] . ($p['dahili'] ? ' (' . $p['dahili'] . ')' : ' — dahili yok')) ?></option><?php endforeach; ?>
                            </select></div>

                        <div class="col-md-3"><label class="form-label" for="g_calma">Temsilcide çalma (sn)</label><input type="number" min="5" max="120" class="form-control" id="g_calma" name="calma" value="20"></div>
                        <div class="col-md-3"><label class="form-label" for="g_tekrar">Sonrakine geçiş beklemesi (sn)</label><input type="number" min="0" max="60" class="form-control" id="g_tekrar" name="tekrar" value="2"></div>
                        <div class="col-md-3"><label class="form-label" for="g_toparlanma">Görüşme sonrası toparlanma (sn)</label><input type="number" min="0" max="300" class="form-control" id="g_toparlanma" name="toparlanma" value="5"></div>
                        <div class="col-md-3"><label class="form-label" for="g_maks">En fazla bekleme (sn)</label><input type="number" min="10" max="3600" class="form-control" id="g_maks" name="maks_bekleme" value="120"></div>
                        <div class="col-md-12">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="g_aktif" name="aktif" value="1" checked><label class="form-check-label" for="g_aktif">Aktif</label></div>
                        </div>
                    </div>

                    <div id="uyeAlan" class="mt-3 d-none">
                        <h6 class="border-top pt-3"><i class="bi bi-people"></i> Kuyruktaki temsilciler <small class="text-muted">(kayıtlı tanıma göre; değişiklik kaydedilince güncellenir)</small></h6>
                        <div class="table-responsive"><table class="table table-sm table-bordered mb-0">
                            <thead><tr><th>Personel</th><th>Dahili</th><th>Kaynak</th><th>Temsilci durumu</th><th>Kuyrukta</th></tr></thead>
                            <tbody id="uyeListe"></tbody>
                        </table></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
                    <?php if ($permissions['can_edit'] || $permissions['can_add']): ?>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Kaydet ve santrale yaz</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
<script src="/Admin/assets/js/adminlte.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
<script src="/Admin/assets/js/custom.js"></script>
<script>
    const yetki = {
        ekle: <?= $permissions['can_add'] ? 'true' : 'false' ?>,
        duzenle: <?= $permissions['can_edit'] ? 'true' : 'false' ?>,
        sil: <?= $permissions['can_delete'] ? 'true' : 'false' ?>
    };
    let tablo, grupModal, filtre = {};
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const rozetler = (metin, renk) => metin ? String(metin).split(', ').map(x => `<span class="badge text-bg-${renk} me-1">${esc(x)}</span>`).join('') : '<span class="text-muted">—</span>';

    function istatistik() {
        $.post('', { action: 'stats' }, r => {
            if (!r.success) return;
            $('#stat-aktif').text(r.data.aktif + ' / ' + r.data.toplam);
            $('#stat-hat').text(r.data.hat);
            $('#stat-temsilci').text(r.data.temsilci);
            $('#stat-hatali').text(r.data.hatali);
        }, 'json');
    }

    function yukle() {
        $.post('', Object.assign({ action: 'list' }, filtre), r => {
            if (!r.success) { showToast(r.message || 'Liste alınamadı', 'error'); return; }
            const satirlar = r.data.map(g => [
                g.sira,
                `<strong>${esc(g.ad)}</strong><div class="small text-muted font-monospace">${esc(g.kuyruk)}${g.test_no ? ' · test: ' + esc(g.test_no) : ''}</div>`,
                rozetler(g.hatlar, 'info'),
                rozetler(g.uye_tanimi, 'secondary'),
                g.uye_sayisi,
                esc(g.strateji_ad),
                `${g.calma} sn / ${g.maks_bekleme} sn`,
                g.hata ? `<span class="badge text-bg-danger" title="${esc(g.hata)}"><i class="bi bi-exclamation-triangle"></i> Hata</span>`
                       : (g.senk ? `<span class="badge text-bg-success" title="${esc(g.senk)}"><i class="bi bi-check2"></i> Yazıldı</span>` : '<span class="text-muted">—</span>'),
                g.aktif == 1 ? '<span class="badge text-bg-success">Aktif</span>' : '<span class="badge text-bg-secondary">Pasif</span>',
                `<button class="btn btn-sm btn-outline-primary" onclick="grupAc(${g.id})" title="Düzenle / üyeler"><i class="bi bi-pencil"></i></button> `
                + (yetki.duzenle ? `<button class="btn btn-sm btn-outline-secondary" onclick="senkron(${g.id})" title="Santrale yeniden yaz"><i class="bi bi-arrow-repeat"></i></button> ` : '')
                + (yetki.sil ? `<button class="btn btn-sm btn-outline-danger" onclick="sil(${g.id})" title="Sil"><i class="bi bi-trash"></i></button>` : '')
            ]);
            tablo.clear().rows.add(satirlar).draw(false);
        }, 'json');
    }

    function secimKur(sec, deger) { $(sec).val(deger).trigger('change'); }

    function uyeListele(id) {
        $('#uyeListe').html('<tr><td colspan="5" class="text-muted text-center">Yükleniyor…</td></tr>');
        $.post('', { action: 'uyeler', id }, r => {
            if (!r.success) return;
            if (!r.data.length) { $('#uyeListe').html('<tr><td colspan="5" class="text-muted text-center">Dahilisi olan üye yok.</td></tr>'); return; }
            const kuyruk = { acik: '<span class="badge text-bg-success">Çağrı alır</span>', bekliyor: '<span class="badge text-bg-warning">Beklemede</span>',
                             yok: '<span class="badge text-bg-secondary" title="Santrale henüz yazılmadı">Yazılmadı</span>' };
            $('#uyeListe').html(r.data.map(u => `<tr><td>${esc(u.ad)}</td><td class="font-monospace">${esc(u.dahili)}</td>
                <td>${u.kaynak === 'birim' ? 'Birim: ' + esc(u.birim || '') : 'Personel'}</td>
                <td><span class="badge text-bg-${esc(u.renk)}">${esc(u.durum)}</span></td><td>${kuyruk[u.kuyruk] || ''}</td></tr>`).join(''));
        }, 'json');
    }

    function grupAc(id) {
        $('#grupForm')[0].reset();
        $('#g_id').val(id || '');
        ['#g_hatlar', '#g_birimler', '#g_personeller'].forEach(s => secimKur(s, []));
        secimKur('#g_strateji', 'leastrecent');
        $('#uyeAlan').toggleClass('d-none', !id);
        $('#grupModalBaslik').text(id ? 'Grubu düzenle' : 'Yeni gelen arama grubu');
        if (!id) { $('#g_aktif').prop('checked', true); grupModal.show(); return; }
        $.post('', { action: 'get', id }, r => {
            if (!r.success) { showToast(r.message, 'error'); return; }
            const g = r.data;
            $('#g_ad').val(g.SantralGelenGruplari_Ad);
            secimKur('#g_strateji', g.SantralGelenGruplari_Strateji);
            $('#g_sira').val(g.SantralGelenGruplari_Sira);
            $('#g_calma').val(g.SantralGelenGruplari_CalmaSn);
            $('#g_tekrar').val(g.SantralGelenGruplari_TekrarSn);
            $('#g_toparlanma').val(g.SantralGelenGruplari_ToparlanmaSn);
            $('#g_maks').val(g.SantralGelenGruplari_MaksBeklemeSn);
            $('#g_aktif').prop('checked', g.Durum == 1);
            secimKur('#g_hatlar', g.hatlar.map(String));
            secimKur('#g_birimler', g.birimler.map(String));
            secimKur('#g_personeller', g.personeller.map(String));
            uyeListele(id);
            grupModal.show();
        }, 'json');
    }

    function senkron(id) {
        $.post('', { action: 'senkron', id }, r => { showToast(r.message, r.success ? 'success' : 'error'); yukle(); istatistik(); }, 'json');
    }

    function sil(id) {
        Swal.fire({ title: 'Grup silinsin mi?', text: 'Santraldeki kuyruğu da kaldırılır.', icon: 'warning', showCancelButton: true,
                    confirmButtonText: 'Sil', cancelButtonText: 'Vazgeç', confirmButtonColor: '#dc3545' })
            .then(s => { if (s.isConfirmed) $.post('', { action: 'sil', id }, r => { showToast(r.message, r.success ? 'success' : 'error'); yukle(); istatistik(); }, 'json'); });
    }

    $(document).ready(function () {
        grupModal = new bootstrap.Modal(document.getElementById('grupModal'));
        // Modal select'leri: custom.js'in otomatik init'i dropdownParent veremez → destroy + yeniden kur
        ['#g_strateji', '#g_hatlar', '#g_birimler', '#g_personeller'].forEach(function (sec) {
            if ($(sec).hasClass('select2-hidden-accessible')) $(sec).select2('destroy');
            $(sec).select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#grupModal'), placeholder: 'Seçiniz', closeOnSelect: !$(sec).prop('multiple') });
        });

        tablo = $('#grupTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' }, order: [[0, 'asc']], pageLength: 25,
            columnDefs: [{ orderable: false, targets: [2, 3, 7, 9] }, { className: 'text-end', targets: [4] }, { className: 'text-center', targets: [8] }]
        });
        yukle(); istatistik();

        $('#grupForm').on('submit', function (e) {
            e.preventDefault();
            const btn = $(this).find('button[type=submit]').prop('disabled', true);
            $.post('', $(this).serialize() + '&action=save', r => {
                showToast(r.message, r.success ? (r.santral && !r.santral.success ? 'warning' : 'success') : 'error');
                if (r.success) { grupModal.hide(); yukle(); istatistik(); }
            }, 'json').always(() => btn.prop('disabled', false));
        });

        $('#filtreForm').on('submit', function (e) {
            e.preventDefault();
            filtre = {}; $(this).serializeArray().forEach(x => { if (x.value !== '') filtre[x.name] = x.value; });
            yukle(); showToast('Filtre uygulandı', 'info');
        });
        $('#filtreTemizle').on('click', function () {
            $('#filtreForm')[0].reset(); $('#filtreForm select').val('').trigger('change');
            filtre = {}; yukle(); showToast('Filtreler temizlendi', 'info');
        });
    });
</script>
</body>
</html>
