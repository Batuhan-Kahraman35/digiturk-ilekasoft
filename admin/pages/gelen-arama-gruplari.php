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
require_once __DIR__ . '/../includes/SantralSesServisi.php';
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
$departmanlar = $db->fetchAll("SELECT departman_id AS id, departman_adi AS ad FROM dbo.Kullanici_Departmanlar WHERE departman_durum = 1 ORDER BY departman_adi");
$personeller = $db->fetchAll("
    SELECT k.kullanici_id AS id, LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS ad, d.SantralDahilileri_DahiliNo AS dahili
    FROM Kullanicilar k LEFT JOIN SantralDahilileri d ON d.SantralDahilileri_Kullanici_id = k.kullanici_id AND d.Durum = 1
    WHERE k.kullanici_durum = 1 ORDER BY ad
");

// Form etiketi bilgi ikonu (tooltip; stil: custom.css .bilgi-ikon / .bilgi-tooltip)
$bilgi = fn(string $m): string => '<i class="bi bi-info-circle bilgi-ikon" data-bs-toggle="tooltip" data-bs-custom-class="bilgi-tooltip" data-bs-title="' . htmlspecialchars($m, ENT_QUOTES) . '"></i>';
$sesServis = new SantralSesServisi($db);
$sesler = $db->fetchAll("
    SELECT SantralSesDosyalari_id AS id, SantralSesDosyalari_Ad AS ad, SantralSesDosyalari_SenkDurum AS durum
    FROM SantralSesDosyalari WHERE Durum = 1 ORDER BY SantralSesDosyalari_Ad
");

// Ses dinleme (panel kopyası; yetki sayfa erişimi)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ses_dinle'])) {
    $s = $db->fetchOne("SELECT SantralSesDosyalari_id AS id, SantralSesDosyalari_Uzanti AS uz FROM SantralSesDosyalari WHERE SantralSesDosyalari_id = ?", [(int)$_GET['ses_dinle']]);
    $yol = $s ? SantralSesServisi::yerelYol((int)$s['id'], $s['uz']) : '';
    if (!$s || !is_file($yol)) { http_response_code(404); exit; }
    header('Content-Type: ' . ($s['uz'] === 'mp3' ? 'audio/mpeg' : 'audio/wav'));
    header('Content-Length: ' . filesize($yol));
    header('Cache-Control: private, max-age=300');
    readfile($yol);
    exit;
}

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
                              WHERE u.SantralGelenGrupUyeleri_Grup_id = g.SantralGelenGruplari_id AND u.Durum = 1) AS uye_tanimi,
                           (SELECT STRING_AGG(dp.departman_adi, ', ') FROM SantralGelenGrupDepartmanlari gd
                              INNER JOIN Kullanici_Departmanlar dp ON dp.departman_id = gd.SantralGelenGrupDepartmanlari_Departman_id
                              WHERE gd.SantralGelenGrupDepartmanlari_Grup_id = g.SantralGelenGruplari_id AND gd.Durum = 1) AS departmanlar
                    FROM SantralGelenGruplari g
                    WHERE " . implode(' AND ', $w) . "
                    ORDER BY g.SantralGelenGruplari_Sira, g.SantralGelenGruplari_Ad
                ", $p);
                foreach ($gruplar as &$g) {
                    $g['strateji_ad'] = SantralGelenGrupServisi::STRATEJILER[$g['strateji']] ?? $g['strateji'];
                    $g['uye_sayisi']  = count($servis->uyeler((int)$g['id']));
                    $g['kuyruk']      = SantralGelenGrupServisi::kuyrukAdi((int)$g['id']);
                    $g['test_no']     = SantralGelenGrupServisi::testNo((int)$g['id']);
                    // Hat birimi: modu açıksa üyeler hattın teslim biriminden; kapalıysa uyuşmazlık uyarısı
                    $hb = $servis->hatBirimleri((int)$g['id']);
                    $g['hat_birimi']    = $servis->hatBirimiAcik((int)$g['id']);
                    $g['hat_birim_ad']  = implode(', ', $hb);
                    $g['birim_uyari']   = null;
                    if (!$g['hat_birimi'] && $hb) {
                        $grupBirim = array_map('intval', array_column($db->fetchAll(
                            "SELECT SantralGelenGrupUyeleri_Birim_id AS b FROM SantralGelenGrupUyeleri
                             WHERE SantralGelenGrupUyeleri_Grup_id = ? AND Durum = 1 AND SantralGelenGrupUyeleri_Birim_id IS NOT NULL", [(int)$g['id']]), 'b'));
                        $eksik = array_diff_key($hb, array_flip($grupBirim));
                        if ($eksik) $g['birim_uyari'] = 'Hat ' . implode(', ', $eksik) . ' birimine teslim edilmiş ama bu birim grubun üyeleri arasında yok.';
                    }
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
                $g['departmanlar'] = array_map('intval', array_column($db->fetchAll(
                    "SELECT SantralGelenGrupDepartmanlari_Departman_id AS d FROM SantralGelenGrupDepartmanlari WHERE SantralGelenGrupDepartmanlari_Grup_id = ? AND Durum = 1", [$id]), 'd'));
                $g['hat_birimi']   = $servis->hatBirimiAcik($id);
                $g['hat_birim_ad'] = implode(', ', $servis->hatBirimleri($id));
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
                $gecerliSes = array_map('intval', array_column($sesler, 'id'));
                $sesId = function (string $a) use ($gecerliSes) {
                    $v = (int)($_POST[$a] ?? 0);
                    return $v > 0 && in_array($v, $gecerliSes, true) ? $v : null;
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
                $depIdler   = array_values(array_intersect(array_unique(array_filter(array_map('intval', (array)($_POST['departmanlar'] ?? [])))),
                                                           array_map('intval', array_column($departmanlar, 'id'))));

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
                    'SantralGelenGruplari_KarsilamaSes_ID' => $sesId('karsilama_ses'),
                    'SantralGelenGruplari_BeklemeSes_ID'   => $sesId('bekleme_ses'),
                    'SantralGelenGruplari_PeriyodikSes_ID' => $sesId('periyodik_ses'),
                    'SantralGelenGruplari_PeriyodikSn'     => $sesId('periyodik_ses') ? $sn('periyodik_sn', 15, 600, 30) : null,
                    'SantralGelenGruplari_KimseYokSes_ID'  => $sesId('kimse_yok_ses'),
                    'Durum'                              => !empty($_POST['aktif']) ? 1 : 0,
                ];
                // Üyeler hattın teslim biriminden: birim seçimi yok sayılır (hat birimi her teslim / iadede güncellenir)
                $hatBirimi = !empty($_POST['hat_birimi']) && $servis->hatBirimiDestekli();
                if ($servis->hatBirimiDestekli()) $veri['SantralGelenGruplari_HatBirimi'] = $hatBirimi ? 1 : 0;
                if ($hatBirimi) {
                    if (!$hatIdler) throw new InvalidArgumentException('"Üyeler hattın biriminden" için en az bir bağlı hat seçin.');
                    $birimIdler = [];
                }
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
                $db->execute("DELETE FROM SantralGelenGrupDepartmanlari WHERE SantralGelenGrupDepartmanlari_Grup_id = ?", [$id]);
                foreach ($depIdler as $d) {
                    $db->insert('SantralGelenGrupDepartmanlari', ['SantralGelenGrupDepartmanlari_Grup_id' => $id, 'SantralGelenGrupDepartmanlari_Departman_id' => $d,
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
                $db->execute("DELETE FROM SantralGelenGrupDepartmanlari WHERE SantralGelenGrupDepartmanlari_Grup_id = ?", [$id]);
                $db->execute("DELETE FROM SantralGelenGruplari WHERE SantralGelenGruplari_id = ?", [$id]);
                echo json_encode(['success' => true, 'message' => 'Grup silindi.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // ─── Canlı kuyruk ───
            case 'canli': {
                $c = $servis->canli();
                if ($c === null) { echo json_encode(['success' => false, 'message' => 'Santral kuyruk kaydı (queue_log) okunamadı.'], JSON_UNESCAPED_UNICODE); exit; }
                $satir = [];
                foreach ($db->fetchAll("SELECT SantralGelenGruplari_id AS id, SantralGelenGruplari_Ad AS ad FROM SantralGelenGruplari WHERE Durum = 1 ORDER BY SantralGelenGruplari_Sira, SantralGelenGruplari_Ad") as $g) {
                    $satir[] = ['id' => (int)$g['id'], 'ad' => $g['ad']] + ($c[SantralGelenGrupServisi::kuyrukAdi((int)$g['id'])] ?? [
                        'bekleyen' => 0, 'en_uzun_sn' => 0, 'gorusmede' => 0, 'musait' => 0, 'uye' => 0,
                        'gelen' => 0, 'cevaplanan' => 0, 'kacan' => 0, 'ort_bekleme_sn' => 0]);
                }
                echo json_encode(['success' => true, 'data' => $satir, 'saat' => date('H:i:s')], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // ─── Sesler ───
            case 'ses_list': {
                $liste = $db->fetchAll("
                    SELECT s.SantralSesDosyalari_id AS id, s.SantralSesDosyalari_Ad AS ad, s.SantralSesDosyalari_Metin AS metin,
                           s.SantralSesDosyalari_OrijinalAd AS dosya, s.SantralSesDosyalari_Boyut AS boyut, s.SantralSesDosyalari_SureSn AS sure,
                           s.SantralSesDosyalari_SenkDurum AS durum, s.SantralSesDosyalari_SenkHata AS hata,
                           CONVERT(VARCHAR(16), s.SantralSesDosyalari_SonSenkTarihi, 120) AS senk,
                           (SELECT STRING_AGG(g.SantralGelenGruplari_Ad, ', ') FROM SantralGelenGruplari g
                             WHERE s.SantralSesDosyalari_id IN (g.SantralGelenGruplari_KarsilamaSes_ID, g.SantralGelenGruplari_BeklemeSes_ID,
                                                                g.SantralGelenGruplari_PeriyodikSes_ID, g.SantralGelenGruplari_KimseYokSes_ID)) AS gruplar
                    FROM SantralSesDosyalari s WHERE s.Durum = 1 ORDER BY s.SantralSesDosyalari_Ad
                ");
                echo json_encode(['success' => true, 'data' => $liste], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'ses_get': {
                $s = $db->fetchOne("SELECT SantralSesDosyalari_id AS id, SantralSesDosyalari_Ad AS ad, SantralSesDosyalari_Metin AS metin
                                    FROM SantralSesDosyalari WHERE SantralSesDosyalari_id = ?", [(int)($_POST['id'] ?? 0)]);
                if (!$s) throw new InvalidArgumentException('Ses bulunamadı.');
                echo json_encode(['success' => true, 'data' => $s], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'ses_save': {
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) throw new RuntimeException('Düzenleme yetkiniz yok.');
                if ($id === 0 && !$permissions['can_add']) throw new RuntimeException('Ekleme yetkiniz yok.');
                $ad = trim((string)($_POST['ad'] ?? ''));
                if ($ad === '' || mb_strlen($ad) > 100) throw new InvalidArgumentException('Ses adı zorunlu (en fazla 100 karakter).');
                $metin = trim((string)($_POST['metin'] ?? '')) ?: null;
                if ($metin !== null && mb_strlen($metin) > 1000) throw new InvalidArgumentException('Metin en fazla 1000 karakter.');

                $f = $_FILES['dosya'] ?? null;
                $dosyaVar = $f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
                if ($id === 0 && !$dosyaVar) throw new InvalidArgumentException('Ses dosyası seçin.');
                $dosya = null;
                if ($dosyaVar) {
                    if ($f['error'] !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Dosya yüklenemedi (kod ' . (int)$f['error'] . ').');
                    $uz = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
                    if (!in_array($uz, SantralSesServisi::UZANTILAR, true)) throw new InvalidArgumentException('Yalnız mp3 veya wav yüklenebilir.');
                    if ($f['size'] <= 0 || $f['size'] > SantralSesServisi::MAKS_BOYUT) throw new InvalidArgumentException('Dosya en fazla 20 MB olabilir.');
                    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
                    if (!preg_match('#^audio/|^application/octet-stream$#', $mime)) throw new InvalidArgumentException("Ses dosyası değil ($mime).");
                    $dosya = ['uz' => $uz, 'ad' => mb_substr(basename((string)$f['name']), 0, 255), 'boyut' => (int)$f['size'],
                              'sha' => hash_file('sha256', $f['tmp_name']), 'tmp' => $f['tmp_name']];
                }

                if ($id > 0) {
                    $eski = $db->fetchOne("SELECT SantralSesDosyalari_Uzanti AS uz FROM SantralSesDosyalari WHERE SantralSesDosyalari_id = ?", [$id]);
                    if (!$eski) throw new InvalidArgumentException('Ses bulunamadı.');
                    $db->execute("UPDATE SantralSesDosyalari SET SantralSesDosyalari_Ad = ?, SantralSesDosyalari_Metin = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
                                  WHERE SantralSesDosyalari_id = ?", [$ad, $metin, $kid, $id]);
                } else {
                    $id = (int)$db->insert('SantralSesDosyalari', [
                        'SantralSesDosyalari_Ad' => $ad, 'SantralSesDosyalari_Metin' => $metin,
                        'SantralSesDosyalari_OrijinalAd' => $dosya['ad'], 'SantralSesDosyalari_Uzanti' => $dosya['uz'],
                        'SantralSesDosyalari_Boyut' => $dosya['boyut'], 'SantralSesDosyalari_Sha256' => $dosya['sha'],
                        'SantralSesDosyalari_SenkDurum' => 'bekliyor', 'OlusturanKullanici' => $kid, 'Durum' => 1,
                    ]);
                    $eski = null;
                }

                $mesaj = 'Ses kaydedildi.';
                if ($dosya) {
                    if ($eski && $eski['uz'] !== $dosya['uz']) @unlink(SantralSesServisi::yerelYol($id, $eski['uz']));
                    if (!move_uploaded_file($dosya['tmp'], SantralSesServisi::yerelYol($id, $dosya['uz']))) throw new RuntimeException('Dosya panele kaydedilemedi.');
                    $db->execute("UPDATE SantralSesDosyalari SET SantralSesDosyalari_OrijinalAd = ?, SantralSesDosyalari_Uzanti = ?, SantralSesDosyalari_Boyut = ?,
                                         SantralSesDosyalari_Sha256 = ?, SantralSesDosyalari_SureSn = NULL WHERE SantralSesDosyalari_id = ?",
                                 [$dosya['ad'], $dosya['uz'], $dosya['boyut'], $dosya['sha'], $id]);
                    $r = $sesServis->gonder($id);
                    $mesaj .= ' ' . $r['message'];
                    echo json_encode(['success' => true, 'uyari' => !$r['success'], 'message' => $mesaj], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                echo json_encode(['success' => true, 'message' => $mesaj], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'ses_gonder': {
                if (!$permissions['can_edit']) throw new RuntimeException('Yetkiniz yok.');
                $r = $sesServis->gonder((int)($_POST['id'] ?? 0));
                echo json_encode($r, JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Santralde işlenmeyi bekleyen seslerin sonucu; hazır olanı kullanan gruplar yeniden yazılır
            case 'ses_durum': {
                $gruplar = $sesServis->durumGuncelle();
                foreach ($gruplar as $gid) $servis->senkron($gid, $kid);
                echo json_encode(['success' => true, 'grup' => count($gruplar)], JSON_UNESCAPED_UNICODE);
                exit;
            }

            case 'ses_sil': {
                if (!$permissions['can_delete']) throw new RuntimeException('Silme yetkiniz yok.');
                $id = (int)($_POST['id'] ?? 0);
                $s = $db->fetchOne("SELECT SantralSesDosyalari_Uzanti AS uz FROM SantralSesDosyalari WHERE SantralSesDosyalari_id = ?", [$id]);
                if (!$s) throw new InvalidArgumentException('Ses bulunamadı.');
                $kullanan = $db->fetchOne("SELECT TOP 1 SantralGelenGruplari_Ad AS ad FROM SantralGelenGruplari
                    WHERE ? IN (SantralGelenGruplari_KarsilamaSes_ID, SantralGelenGruplari_BeklemeSes_ID, SantralGelenGruplari_PeriyodikSes_ID, SantralGelenGruplari_KimseYokSes_ID)", [$id]);
                if ($kullanan) throw new InvalidArgumentException("Bu ses \"{$kullanan['ad']}\" grubunda kullanılıyor; önce gruptan kaldırın.");
                $r = $sesServis->santraldenSil($id);
                $db->execute("DELETE FROM SantralSesDosyalari WHERE SantralSesDosyalari_id = ?", [$id]);
                @unlink(SantralSesServisi::yerelYol($id, $s['uz']));
                echo json_encode(['success' => true, 'message' => 'Ses silindi.' . (empty($r['success']) ? ' (Santraldeki kopya silinemedi: ' . ($r['message'] ?? '') . ')' : '')], JSON_UNESCAPED_UNICODE);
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
                        <li><strong>Akış:</strong> karşılama anonsu → kuyrukta bekleme müziği (ayarlıysa X sn'de bir periyodik anons) → temsilci. Müsait üye yoksa ya da <strong>en fazla bekleme</strong> süresi dolarsa "kimse yok" anonsu çalınır, çağrı Cevapsız Gelen Çağrı olarak başvuruya yazılır. Sesler <strong>Sesler</strong> sekmesinden yüklenir; santralde hazır olmayan ses kullanılmaz.</li>
                        <li><strong>Deneme:</strong> panel telefonundan grubun test numarasını arayın (grup 1 → <code>801</code>); çağrı hat kullanmadan doğrudan kuyruğa girer.</li>
                        <li class="text-warning-emphasis">Bağlı hat santrale kayıtlı değilse (ör. hâlâ başka santralde çalışıyorsa) eşleme yazılır ama çağrı bu gruba gelmez; hat santrale taşındığında kendiliğinden devreye girer.</li>
                    </ul>
                </div>

                <ul class="nav nav-tabs mb-3" role="tablist">
                    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#sekmeGruplar" type="button"><i class="bi bi-diagram-3"></i> Gruplar</button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#sekmeSesler" type="button" id="sekmeSeslerBtn"><i class="bi bi-music-note-beamed"></i> Sesler</button></li>
                </ul>
                <div class="tab-content">
                <div class="tab-pane fade show active" id="sekmeGruplar">

                <div class="card card-success card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-broadcast"></i> Canlı kuyruk <small class="text-muted" id="canliSaat"></small></h3>
                        <div class="card-tools"><span class="small text-muted">5 sn'de bir yenilenir · bugünkü sayılar</span></div>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive"><table class="table table-sm table-hover mb-0 align-middle">
                            <thead><tr><th>Grup</th><th class="text-center">Bekleyen</th><th class="text-center">En uzun bekleme</th><th class="text-center">Görüşmede</th>
                                <th class="text-center">Çağrı alabilir / üye</th><th class="text-center">Bugün gelen</th><th class="text-center">Cevaplanan</th><th class="text-center">Kaçan</th><th class="text-center">Ort. bekleme</th></tr></thead>
                            <tbody id="canliListe"><tr><td colspan="9" class="text-muted text-center">Yükleniyor…</td></tr></tbody>
                        </table></div>
                    </div>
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
                                <th>Strateji</th><th>Çalma / Bekleme</th><th>Santral</th><th class="text-center">Aktif</th><th style="width:160px">İşlemler</th>
                            </tr></thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
                </div><!-- /sekmeGruplar -->

                <div class="tab-pane fade" id="sekmeSesler">
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">Anons ve bekleme müzikleri</h3>
                            <div class="card-tools">
                                <?php if ($permissions['can_add']): ?>
                                <button type="button" class="btn btn-primary btn-sm" onclick="sesAc(0)"><i class="bi bi-upload"></i> Ses Yükle</button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="card-body">
                            <p class="small text-muted mb-2">mp3 / wav, en fazla 20 MB. Santralde telefon kalitesine (8 kHz mono) çevrilir; aynı ses anons, periyodik anons ya da bekleme müziği olarak kullanılabilir.</p>
                            <audio id="sesOynatici" controls class="w-100 mb-3 d-none"></audio>
                            <table id="sesTable" class="table table-bordered table-striped table-hover w-100">
                                <thead><tr><th>Ad</th><th>Metin</th><th>Dosya</th><th class="text-end">Süre</th><th>Santral</th><th>Kullanan gruplar</th><th style="width:150px">İşlemler</th></tr></thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                </div><!-- /tab-content -->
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
                        <div class="col-md-6"><label class="form-label" for="g_ad">Grup adı <span class="text-danger">*</span><?= $bilgi('Grubun panelde görünen adı (ör. Satış Hattı). Santraldeki kuyruk adı grup numarasından üretilir (grup-1); ad değişse de çağrı akışı etkilenmez.') ?></label>
                            <input type="text" class="form-control" id="g_ad" name="ad" maxlength="100" required placeholder="Satış Hattı"></div>
                        <div class="col-md-4"><label class="form-label" for="g_strateji">Dağıtım stratejisi<?= $bilgi('Gelen çağrının müsait temsilcilere hangi sırayla verileceği. En uzun süredir çağrı almayan: yükü dengeli dağıtır (önerilen). En az çağrı alan: gün içinde en az çağrı alana verir. Hepsi aynı anda: tüm müsait telefonlar çalar, ilk açan alır. Sırayla: listede dönüşümlü ilerler. Rastgele: rastgele seçer.') ?></label>
                            <select class="form-select" id="g_strateji" name="strateji">
                                <?php foreach (SantralGelenGrupServisi::STRATEJILER as $k => $a): ?><option value="<?= $k ?>"><?= htmlspecialchars($a) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-2"><label class="form-label" for="g_sira">Sıra<?= $bilgi('Grubun listede ve canlı kuyruk kutusunda görünme sırası; küçük sayı üstte. Çağrı dağıtımını etkilemez.') ?></label><input type="number" class="form-control" id="g_sira" name="sira" value="0"></div>

                        <div class="col-md-12"><label class="form-label" for="g_hatlar">Bağlı hatlar <small class="text-muted">(bu numaralara gelen çağrı gruba düşer; bir hat yalnız bir grupta)</small><?= $bilgi('Bu numaralara gelen çağrılar bu gruba düşer. Bir hat yalnız bir grupta olabilir. Hat santrale kayıtlı değilse (hâlâ başka santralde çalışıyorsa) eşleme yazılır ama çağrı gelmez; hat taşınınca kendiliğinden devreye girer.') ?></label>
                            <select class="form-select" id="g_hatlar" name="hatlar[]" multiple>
                                <?php foreach ($hatlar as $h): ?><option value="<?= (int)$h['id'] ?>"><?= htmlspecialchars($h['no']) ?></option><?php endforeach; ?>
                            </select></div>
                        <?php if ($servis->hatBirimiDestekli()): ?>
                        <div class="col-md-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" id="g_hat_birimi" name="hat_birimi" value="1">
                                <label class="form-check-label" for="g_hat_birimi">Üyeler hattın teslim edildiği birimden gelsin<?= $bilgi('Açıkken üye birim elle seçilmez: bağlı hatların VoIP Hesapları sayfasında teslim edildiği birim kullanılır. Hat başka birime teslim edildiğinde ya da iade alındığında grup santrale anında yeniden yazılır; ileri tarihli teslimi gece eşitlemesi uygular. Departman filtresi ve tek tek eklenen personel aynen çalışır.') ?></label>
                                <div class="form-text" id="g_hat_birim_bilgi"></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div class="col-md-4"><label class="form-label" for="g_birimler">Üye birimler<?= $bilgi('Seçilen birimdeki aktif ve dahilisi olan personel kuyruğa girer (Departmanlar seçiliyse yalnız o departmanlardakiler). Birime sonradan katılan kişi gece eşitlemesinde otomatik eklenir, ayrılan çıkarılır.') ?></label>
                            <select class="form-select" id="g_birimler" name="birimler[]" multiple>
                                <?php foreach ($birimler as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['ad']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-4"><label class="form-label" for="g_departmanlar">Departmanlar <small class="text-muted">(boş = tümü)</small><?= $bilgi('Seçilen birimlerin içinden yalnız bu departmanlardaki personel kuyruğa girer (ör. Victory + Agent: BackOffice ve Takım Lideri çağrı almaz). Boşsa birimin tüm departmanları girer. Üye personel alanından tek tek eklenen kişiler bu filtreden etkilenmez.') ?></label>
                            <select class="form-select" id="g_departmanlar" name="departmanlar[]" multiple>
                                <?php foreach ($departmanlar as $dp): ?><option value="<?= (int)$dp['id'] ?>"><?= htmlspecialchars($dp['ad']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-4"><label class="form-label" for="g_personeller">Üye personel<?= $bilgi('Birimden bağımsız, tek tek eklenen kişiler. Dahilisi olmayan personel kuyruğa giremez. Hem birimden hem buradan eklenen kişi bir kez sayılır.') ?></label>
                            <select class="form-select" id="g_personeller" name="personeller[]" multiple>
                                <?php foreach ($personeller as $p): ?><option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['ad'] . ($p['dahili'] ? ' (' . $p['dahili'] . ')' : ' — dahili yok')) ?></option><?php endforeach; ?>
                            </select></div>

                        <div class="col-md-3"><label class="form-label" for="g_calma">Temsilcide çalma (sn)<?= $bilgi('Çağrı bir temsilcinin telefonunda kaç saniye çalar. Açmazsa stratejiye göre sıradaki müsait temsilciye geçer (5-120 sn).') ?></label><input type="number" min="5" max="120" class="form-control" id="g_calma" name="calma" value="20"></div>
                        <div class="col-md-3"><label class="form-label" for="g_tekrar">Sonrakine geçiş beklemesi (sn)<?= $bilgi('Bir temsilci açmadığında sıradakini çaldırmadan önce beklenen süre. 0 = hemen geç (0-60 sn).') ?></label><input type="number" min="0" max="60" class="form-control" id="g_tekrar" name="tekrar" value="2"></div>
                        <div class="col-md-3"><label class="form-label" for="g_toparlanma">Görüşme sonrası toparlanma (sn)<?= $bilgi('Temsilci görüşmeyi kapattıktan sonra kuyruğun ona yeni çağrı vermeden beklediği süre; not almak ve görüşme sonucunu (Dispo) girmek için pay (0-300 sn).') ?></label><input type="number" min="0" max="300" class="form-control" id="g_toparlanma" name="toparlanma" value="5"></div>
                        <div class="col-md-3"><label class="form-label" for="g_maks">En fazla bekleme (sn)<?= $bilgi('Arayan kuyrukta en çok bu kadar bekler. Süre dolarsa "Kimse yok" anonsu çalınır ve çağrı kapanır; numara Cevapsız Gelen Çağrı olarak başvuruya yazılır (10-3600 sn).') ?></label><input type="number" min="10" max="3600" class="form-control" id="g_maks" name="maks_bekleme" value="120"></div>

                        <div class="col-12"><h6 class="border-top pt-3 mb-0"><i class="bi bi-music-note-beamed"></i> Sesler <small class="text-muted">(boş = kullanılmaz; bekleme müziği boşsa santralin varsayılan müziği)</small></h6></div>
                        <?php $sesSecenek = function () use ($sesler) {
                            $o = '<option value="0">— Yok —</option>';
                            foreach ($sesler as $s) $o .= '<option value="' . (int)$s['id'] . '">' . htmlspecialchars($s['ad'] . ($s['durum'] !== 'hazir' ? ' (santralde hazır değil)' : '')) . '</option>';
                            return $o;
                        }; ?>
                        <div class="col-md-3"><label class="form-label" for="g_karsilama">Karşılama anonsu<?= $bilgi('Arayan kuyruğa girmeden önce bir kez çalınır (ör. hoş geldiniz ve görüşmenin kaydedildiği bilgisi). Boşsa arayan doğrudan kuyruğa girer. Yalnız santralde hazır olan ses kullanılır.') ?></label>
                            <select class="form-select" id="g_karsilama" name="karsilama_ses"><?= $sesSecenek() ?></select></div>
                        <div class="col-md-3"><label class="form-label" for="g_bekleme">Bekleme müziği<?= $bilgi('Arayan kuyrukta beklerken döngüde çalan müzik. Boşsa santralin varsayılan bekleme müziği çalar.') ?></label>
                            <select class="form-select" id="g_bekleme" name="bekleme_ses"><?= $sesSecenek() ?></select></div>
                        <div class="col-md-2"><label class="form-label" for="g_periyodik">Periyodik anons<?= $bilgi('Bekleme sırasında belirli aralıklarla müziğin arasına giren anons (ör. Tüm temsilcilerimiz görüşmede, lütfen bekleyin). Boşsa yalnız müzik çalar.') ?></label>
                            <select class="form-select" id="g_periyodik" name="periyodik_ses"><?= $sesSecenek() ?></select></div>
                        <div class="col-md-1"><label class="form-label" for="g_periyodikSn">Her (sn)<?= $bilgi('Periyodik anonsun kaç saniyede bir çalınacağı (15-600 sn). Yalnız periyodik anons seçiliyse kullanılır.') ?></label>
                            <input type="number" min="15" max="600" class="form-control" id="g_periyodikSn" name="periyodik_sn" value="30"></div>
                        <div class="col-md-3"><label class="form-label" for="g_kimseYok">"Kimse yok" anonsu<?= $bilgi('Müsait temsilci yoksa ya da en fazla bekleme süresi dolarsa çalınır, ardından çağrı kapanır. Boşsa çağrı anonssuz kapanır.') ?></label>
                            <select class="form-select" id="g_kimseYok" name="kimse_yok_ses"><?= $sesSecenek() ?></select></div>

                        <div class="col-md-12">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="g_aktif" name="aktif" value="1" checked><label class="form-check-label" for="g_aktif">Aktif<?= $bilgi('Pasif grup santralden kaldırılır; bağlı hatlara gelen çağrılar varsayılan (pilot) kuyruğa düşer.') ?></label></div>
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

<!-- Ses modal -->
<div class="modal fade" id="sesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="sesModalBaslik">Ses</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="sesForm" enctype="multipart/form-data">
                <div class="modal-body">
                    <input type="hidden" name="id" id="s_id">
                    <div class="mb-3"><label class="form-label" for="s_ad">Ad <span class="text-danger">*</span><?= $bilgi('Sesin listede ve grup ayarlarındaki seçimlerde görünen adı.') ?></label>
                        <input type="text" class="form-control" id="s_ad" name="ad" maxlength="100" required placeholder="KVKK karşılama"></div>
                    <div class="mb-3"><label class="form-label" for="s_metin">Okunan metin <small class="text-muted">(bilgi amaçlı)</small><?= $bilgi('Kayıtta söylenenler. Yalnız bilgi amaçlıdır (hangi sesin ne söylediğini görmek için); santrale gönderilmez.') ?></label>
                        <textarea class="form-control" id="s_metin" name="metin" rows="3" maxlength="1000"></textarea></div>
                    <div class="mb-1"><label class="form-label" for="s_dosya">Dosya (mp3 / wav) <span class="text-danger" id="s_dosyaZorunlu">*</span><?= $bilgi('mp3 veya wav, en fazla 20 MB. Santral telefon kalitesine (8 kHz mono) çevirir ve ses seviyesini dengeler. Düzenlemede yeni dosya seçilirse eskisinin yerine geçer ve santrale yeniden gönderilir.') ?></label>
                        <input type="file" class="form-control" id="s_dosya" name="dosya" accept=".mp3,.wav,audio/mpeg,audio/wav"></div>
                    <div class="small text-muted" id="s_dosyaNot">Düzenlemede dosya seçmezseniz mevcut dosya kalır; yeni dosya santrale yeniden gönderilir.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Kaydet</button>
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
    const SES_ALANLARI = ['#g_karsilama', '#g_bekleme', '#g_periyodik', '#g_kimseYok'];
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
                (g.hat_birimi
                    ? `<span class="badge text-bg-primary me-1" title="Üyeler hattın teslim edildiği birimden"><i class="bi bi-link-45deg"></i> Hattın birimi: ${esc(g.hat_birim_ad || 'teslim yok')}</span>`
                      + (g.uye_tanimi ? rozetler(g.uye_tanimi, 'secondary') : '')
                    : rozetler(g.uye_tanimi, 'secondary'))
                + (g.birim_uyari ? `<div class="mt-1"><span class="badge text-bg-warning" title="${esc(g.birim_uyari)}"><i class="bi bi-exclamation-triangle"></i> Hat birimi uyuşmuyor</span></div>` : '')
                + (g.departmanlar ? '<div class="mt-1">' + rozetler(g.departmanlar, 'light border text-dark') + '</div>' : ''),
                g.uye_sayisi,
                esc(g.strateji_ad),
                `${g.calma} sn / ${g.maks_bekleme} sn`,
                g.hata ? `<span class="badge text-bg-danger" title="${esc(g.hata)}"><i class="bi bi-exclamation-triangle"></i> Hata</span>`
                       : (g.senk ? `<span class="badge text-bg-success" title="${esc(g.senk)}"><i class="bi bi-check2"></i> Yazıldı</span>` : '<span class="text-muted">—</span>'),
                g.aktif == 1 ? '<span class="badge text-bg-success">Aktif</span>' : '<span class="badge text-bg-secondary">Pasif</span>',
                `<button class="btn btn-sm btn-outline-primary" onclick="grupAc(${g.id})" title="Düzenle / üyeler"><i class="bi bi-pencil"></i></button> `
                + (yetki.ekle ? `<button class="btn btn-sm btn-outline-info" onclick="grupAc(${g.id}, true)" title="Kopyala (hatlar hariç)"><i class="bi bi-copy"></i></button> ` : '')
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
                <td>${u.kaynak === 'birim' ? 'Birim: ' + esc(u.birim || '') : (u.kaynak === 'hat' ? 'Hattın birimi: ' + esc(u.birim || '') : 'Personel')}${u.departman ? ' <span class="text-muted">· ' + esc(u.departman) + '</span>' : ''}</td>
                <td><span class="badge text-bg-${esc(u.renk)}">${esc(u.durum)}</span></td><td>${kuyruk[u.kuyruk] || ''}</td></tr>`).join(''));
        }, 'json');
    }

    // "Üyeler hattın biriminden" açıkken birim seçimi devre dışı (kayıtta yok sayılır)
    function hatBirimiUygula() {
        const acik = $('#g_hat_birimi').is(':checked');
        $('#g_birimler').prop('disabled', acik).trigger('change.select2');
        $('#g_hat_birim_bilgi').toggleClass('d-none', !acik);
    }

    // kopya: kaynak grubun ayarlarıyla yeni grup açılır; hatlar kopyalanmaz (bir hat yalnız bir grupta olabilir)
    function grupAc(id, kopya) {
        $('#grupForm')[0].reset();
        $('#g_hat_birim_bilgi').text('Kayıttan sonra bağlı hatların teslim birimi kullanılır.');
        hatBirimiUygula();
        $('#g_id').val(id || '');
        ['#g_hatlar', '#g_birimler', '#g_departmanlar', '#g_personeller'].forEach(s => secimKur(s, []));
        SES_ALANLARI.forEach(s => secimKur(s, '0'));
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
            $('#g_hat_birimi').prop('checked', !!g.hat_birimi);
            $('#g_hat_birim_bilgi').text(g.hat_birim_ad ? 'Şu an: ' + g.hat_birim_ad : 'Bağlı hatların şu an geçerli teslim kaydı yok.');
            hatBirimiUygula();
            secimKur('#g_departmanlar', g.departmanlar.map(String));
            secimKur('#g_personeller', g.personeller.map(String));
            secimKur('#g_karsilama', String(g.SantralGelenGruplari_KarsilamaSes_ID || '0'));
            secimKur('#g_bekleme', String(g.SantralGelenGruplari_BeklemeSes_ID || '0'));
            secimKur('#g_periyodik', String(g.SantralGelenGruplari_PeriyodikSes_ID || '0'));
            secimKur('#g_kimseYok', String(g.SantralGelenGruplari_KimseYokSes_ID || '0'));
            $('#g_periyodikSn').val(g.SantralGelenGruplari_PeriyodikSn || 30);
            if (kopya) {
                $('#g_id').val('');
                $('#g_ad').val((g.SantralGelenGruplari_Ad + ' (kopya)').substring(0, 100));
                secimKur('#g_hatlar', []);
                if (g.hat_birimi) $('#g_hat_birim_bilgi').text('Kopyada hat yok: kaydetmeden önce en az bir hat seçin.');
                $('#uyeAlan').addClass('d-none');
                $('#grupModalBaslik').text('Grubu kopyala');
                grupModal.show();
                return;
            }
            uyeListele(id);
            grupModal.show();
        }, 'json');
    }

    // ─── Canlı kuyruk ───
    const sure = sn => { sn = parseInt(sn) || 0; return sn >= 60 ? Math.floor(sn / 60) + ' dk ' + (sn % 60) + ' sn' : sn + ' sn'; };
    function canli() {
        if (document.visibilityState !== 'visible' || !$('#sekmeGruplar').hasClass('active')) return;
        $.post('', { action: 'canli' }, r => {
            if (!r.success) { $('#canliListe').html(`<tr><td colspan="9" class="text-muted text-center">${esc(r.message)}</td></tr>`); return; }
            $('#canliSaat').text(r.saat);
            if (!r.data.length) { $('#canliListe').html('<tr><td colspan="9" class="text-muted text-center">Aktif grup yok.</td></tr>'); return; }
            $('#canliListe').html(r.data.map(g => `<tr>
                <td><strong>${esc(g.ad)}</strong></td>
                <td class="text-center">${g.bekleyen > 0 ? `<span class="badge text-bg-danger fs-6">${g.bekleyen}</span>` : '<span class="text-muted">0</span>'}</td>
                <td class="text-center">${g.bekleyen > 0 ? `<span class="${g.en_uzun_sn >= 60 ? 'text-danger fw-bold' : ''}">${sure(g.en_uzun_sn)}</span>` : '—'}</td>
                <td class="text-center">${g.gorusmede}</td>
                <td class="text-center"><span class="badge text-bg-${g.musait > 0 ? 'success' : 'secondary'}">${g.musait}</span> / ${g.uye}</td>
                <td class="text-center">${g.gelen}</td>
                <td class="text-center text-success">${g.cevaplanan}</td>
                <td class="text-center ${g.kacan > 0 ? 'text-danger' : ''}">${g.kacan}</td>
                <td class="text-center">${g.cevaplanan ? sure(g.ort_bekleme_sn) : '—'}</td></tr>`).join(''));
        }, 'json');
    }

    // ─── Sesler ───
    let sesTablo, sesModal, sesBekle = null;
    const SES_DURUM = {
        hazir: '<span class="badge text-bg-success"><i class="bi bi-check2"></i> Hazır</span>',
        bekliyor: '<span class="badge text-bg-warning"><span class="spinner-border spinner-border-sm"></span> Dönüştürülüyor</span>',
        hata: '<span class="badge text-bg-danger"><i class="bi bi-exclamation-triangle"></i> Hata</span>'
    };
    const boyut = b => b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';

    function sesYukle() {
        $.post('', { action: 'ses_list' }, r => {
            if (!r.success) { showToast(r.message || 'Ses listesi alınamadı', 'error'); return; }
            sesTablo.clear().rows.add(r.data.map(s => [
                `<strong>${esc(s.ad)}</strong>`,
                s.metin ? `<span class="small" title="${esc(s.metin)}">${esc(s.metin.length > 80 ? s.metin.slice(0, 80) + '…' : s.metin)}</span>` : '<span class="text-muted">—</span>',
                `<span class="small">${esc(s.dosya)}</span><div class="small text-muted">${boyut(s.boyut)}</div>`,
                s.sure ? parseFloat(s.sure).toFixed(1).replace('.', ',') + ' sn' : '—',
                (SES_DURUM[s.durum] || esc(s.durum)) + (s.hata ? `<div class="small text-danger">${esc(s.hata)}</div>` : ''),
                rozetler(s.gruplar, 'secondary'),
                `<button class="btn btn-sm btn-outline-success" onclick="sesDinle(${s.id})" title="Dinle"><i class="bi bi-play-fill"></i></button> `
                + (yetki.duzenle ? `<button class="btn btn-sm btn-outline-primary" onclick="sesAc(${s.id})" title="Düzenle"><i class="bi bi-pencil"></i></button> `
                                 + `<button class="btn btn-sm btn-outline-secondary" onclick="sesGonder(${s.id})" title="Santrale yeniden gönder"><i class="bi bi-arrow-repeat"></i></button> ` : '')
                + (yetki.sil ? `<button class="btn btn-sm btn-outline-danger" onclick="sesSil(${s.id})" title="Sil"><i class="bi bi-trash"></i></button>` : '')
            ])).draw(false);
            // grup modalındaki ses seçenekleri
            const secenek = '<option value="0">— Yok —</option>' + r.data.map(s => `<option value="${s.id}">${esc(s.ad)}${s.durum !== 'hazir' ? ' (santralde hazır değil)' : ''}</option>`).join('');
            SES_ALANLARI.forEach(sec => { const v = $(sec).val(); $(sec).html(secenek).val(v); });
            // dönüştürülmeyi bekleyen varsa santrale sor
            clearTimeout(sesBekle);
            if (r.data.some(s => s.durum === 'bekliyor')) sesBekle = setTimeout(() => $.post('', { action: 'ses_durum' }, d => { if (d.grup) yukle(); sesYukle(); }, 'json'), 4000);
        }, 'json');
    }

    function sesAc(id) {
        $('#sesForm')[0].reset();
        $('#s_id').val(id || '');
        $('#sesModalBaslik').text(id ? 'Sesi düzenle' : 'Ses yükle');
        $('#s_dosyaZorunlu').toggle(!id); $('#s_dosyaNot').toggle(!!id);
        if (!id) { sesModal.show(); return; }
        $.post('', { action: 'ses_get', id }, r => {
            if (!r.success) { showToast(r.message, 'error'); return; }
            $('#s_ad').val(r.data.ad); $('#s_metin').val(r.data.metin || '');
            sesModal.show();
        }, 'json');
    }

    function sesDinle(id) {
        const o = document.getElementById('sesOynatici');
        o.src = '?ses_dinle=' + id + '&t=' + Date.now();
        $(o).removeClass('d-none'); o.play();
    }

    function sesGonder(id) {
        $.post('', { action: 'ses_gonder', id }, r => { showToast(r.message, r.success ? 'success' : 'error'); sesYukle(); }, 'json');
    }

    function sesSil(id) {
        Swal.fire({ title: 'Ses silinsin mi?', text: 'Santraldeki kopyası da kaldırılır.', icon: 'warning', showCancelButton: true,
                    confirmButtonText: 'Sil', cancelButtonText: 'Vazgeç', confirmButtonColor: '#dc3545' })
            .then(s => { if (s.isConfirmed) $.post('', { action: 'ses_sil', id }, r => { showToast(r.message, r.success ? 'success' : 'error'); sesYukle(); }, 'json'); });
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
        $('#g_hat_birimi').on('change', hatBirimiUygula);
        // Modal select'leri: custom.js'in otomatik init'i dropdownParent veremez → destroy + yeniden kur
        ['#g_strateji', '#g_hatlar', '#g_birimler', '#g_departmanlar', '#g_personeller'].concat(SES_ALANLARI).forEach(function (sec) {
            if ($(sec).hasClass('select2-hidden-accessible')) $(sec).select2('destroy');
            $(sec).select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#grupModal'), placeholder: 'Seçiniz', closeOnSelect: !$(sec).prop('multiple') });
        });

        tablo = $('#grupTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' }, order: [[0, 'asc']], pageLength: 25,
            columnDefs: [{ orderable: false, targets: [2, 3, 7, 9] }, { className: 'text-end', targets: [4] }, { className: 'text-center', targets: [8] }]
        });
        yukle(); istatistik();
        canli(); setInterval(canli, 5000);
        document.addEventListener('visibilitychange', canli);

        sesModal = new bootstrap.Modal(document.getElementById('sesModal'));
        sesTablo = $('#sesTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' }, order: [[0, 'asc']], pageLength: 25,
            columnDefs: [{ orderable: false, targets: [1, 5, 6] }, { className: 'text-end', targets: [3] }]
        });
        let sesIlk = true;
        $('#sekmeSeslerBtn').on('shown.bs.tab', () => { if (sesIlk) { sesIlk = false; sesYukle(); } else sesTablo.columns.adjust(); });
        $('button[data-bs-target="#sekmeGruplar"]').on('shown.bs.tab', () => { tablo.columns.adjust(); canli(); });

        $('#sesForm').on('submit', function (e) {
            e.preventDefault();
            const btn = $(this).find('button[type=submit]').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Yükleniyor…');
            const fd = new FormData(this); fd.append('action', 'ses_save');
            $.ajax({ url: '', type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
                .done(r => {
                    showToast(r.message, r.success ? (r.uyari ? 'warning' : 'success') : 'error');
                    if (r.success) { sesModal.hide(); sesYukle(); }
                })
                .fail(() => showToast('Yükleme başarısız', 'error'))
                .always(() => btn.prop('disabled', false).html('<i class="bi bi-check2"></i> Kaydet'));
        });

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
