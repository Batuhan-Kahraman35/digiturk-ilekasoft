<?php
/**
 * MCP Yönetimi (Claude bağlayıcısı)
 *
 * Bağlantılar    : Mcp_Tokenlar (personel, istemci, son kullanım), token / personel bazında iptal
 * Yazma izinleri : Mcp_YazmaIzinleri (personel bazlı tek anahtar, varsayılan kapalı)
 * İşlem logu     : Mcp_IslemLog → hareket tablosu, DataTables SERVER-SIDE, iki aşamalı sorgu
 * Araçlar        : Mcp_Araclar (bağlı sayfa, gereken yetki, aktif/pasif)
 *
 * Görüntüleme gor, değişiklikler (iptal, izin, araç durumu) duzenle yetkisi ister.
 * birim_gor / kendi_kullanicini_gor açıksa bağlantı, izin ve loglar kullanıcının kapsamındaki personelle sınırlanır (GorunurlukYetki.php);
 * araç açma/kapatma herkesi etkilediği için kapsamı kısıtlı kullanıcıya kapalıdır.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/DigiturkMcpBaglam.php';
requireAuth();

$user = Auth::user();
$db = Database::getInstance();

$currentPageFile = basename($_SERVER['PHP_SELF']);
$pagePermissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPageFile);
if (!$pagePermissions['has_access']) {
    PageAuth::accessDenied($pagePermissions['error'] ?? 'Bu sayfaya erişim yetkiniz bulunmamaktadır.');
}

// Görünürlük kısıtı (kullanicilar alias'ı k)
$kisit = gorunurlukKisitiHesapla($db, $pagePermissions, (int)$user['kullanici_id']);
$kisitKosul = [];
$kisitParams = [];
uygulaGorunurlukKisiti($kisitKosul, $kisitParams, $kisit['birimKisitli'], $kisit['izinliBirimler'], $kisit['kendiKisitli'], $kisit['kullaniciId']);
$kisitSql = $kisitKosul ? ' AND ' . implode(' AND ', $kisitKosul) : '';
$aracDegistirir = $pagePermissions['can_edit'] && !$kisitKosul;

$pageInfo = $db->fetchOne("
    SELECT s.sayfalar_sayfa_adi, s.sayfalar_aciklama, m.menuler_menu_adi AS menu_adi
    FROM Menu_Sayfalar s LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPageFile]);
$pageTitle = $pageInfo['sayfalar_sayfa_adi'] ?? 'MCP Yönetimi';
$menuAdi = $pageInfo['menu_adi'] ?? null;
$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';

// İşlem logu sıralama: kolon index → kolon adı (istemciden gelen değer sorguya doğrudan girmez)
const MCP_LOG_SIRALAMA = [
    0 => 'l.OlusturmaTarihi',
    1 => 'l.Mcp_IslemLog_kullanici_id',
    2 => 'l.Mcp_IslemLog_Arac',
    3 => 'l.Mcp_IslemLog_Onizleme',
    4 => 'l.Mcp_IslemLog_Basarili',
    5 => 'l.Mcp_IslemLog_SureMs',
];

/** Kodda yazma aracı olanlar (McpYazmaAraci) */
function mcpYazmaAraclari(): array
{
    $liste = [];
    foreach ((new DigiturkMcpBaglam())->araclar() as $ad => $arac) {
        if ($arac instanceof McpYazmaAraci) {
            $liste[$ad] = true;
        }
    }
    return $liste;
}

/** Personel, sayfayı açan kullanıcının kapsamında mı (kısıt yoksa her zaman true) */
function mcpPersonelKapsamda($db, array $kisit, int $kullaniciId): bool
{
    return kayitKapsamdaMi($db, $kullaniciId, $kisit['birimKisitli'], $kisit['izinliBirimler'], $kisit['kendiKisitli'], $kisit['kullaniciId']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    $simdi = date('Y-m-d H:i:s');
    $duzenleGerekli = ['token_iptal', 'personel_iptal', 'izin_degistir', 'arac_durum'];
    if (in_array($action, $duzenleGerekli, true) && !$pagePermissions['can_edit']) {
        echo json_encode(['success' => false, 'message' => 'Bu işlem için düzenleme yetkiniz yok.']);
        exit;
    }

    // Log kaydı kapsamı (l = Mcp_IslemLog)
    $kisitLog = $kisitSql === '' ? '' : " AND EXISTS (SELECT 1 FROM kullanicilar k WHERE k.kullanici_id = l.Mcp_IslemLog_kullanici_id{$kisitSql})";

    try {
        switch ($action) {
            // ---------------------------------------------------------- InfoBox
            case 'stats':
                $s = $db->fetchOne(
                    "SELECT COUNT(DISTINCT t.Mcp_Tokenlar_kullanici_id) AS bagli_personel, COUNT(*) AS aktif_baglanti
                     FROM Mcp_Tokenlar t INNER JOIN kullanicilar k ON k.kullanici_id = t.Mcp_Tokenlar_kullanici_id
                     WHERE t.Durum = 1 AND t.Mcp_Tokenlar_IptalTarihi IS NULL AND t.Mcp_Tokenlar_YenilemeBitis > ?{$kisitSql}",
                    array_merge([$simdi], $kisitParams)
                );
                $l = $db->fetchOne(
                    "SELECT COUNT(*) AS cagri, SUM(CASE WHEN Mcp_IslemLog_Basarili = 0 THEN 1 ELSE 0 END) AS hata
                     FROM Mcp_IslemLog l WHERE l.OlusturmaTarihi >= CAST(GETDATE() AS DATE){$kisitLog}",
                    $kisitParams
                );
                $y = $db->fetchOne(
                    "SELECT COUNT(*) AS n FROM Mcp_YazmaIzinleri y INNER JOIN kullanicilar k ON k.kullanici_id = y.Mcp_YazmaIzinleri_kullanici_id
                     WHERE y.Durum = 1{$kisitSql}",
                    $kisitParams
                );
                echo json_encode(['success' => true, 'data' => [
                    'bagli_personel' => (int)($s['bagli_personel'] ?? 0),
                    'aktif_baglanti' => (int)($s['aktif_baglanti'] ?? 0),
                    'bugun_cagri'    => (int)($l['cagri'] ?? 0),
                    'bugun_hata'     => (int)($l['hata'] ?? 0),
                    'yazma_izinli'   => (int)($y['n'] ?? 0),
                ]]);
                break;

            // ---------------------------------------------------------- Bağlantılar (tanım boyutunda tablo, client-side)
            case 'baglantilar':
                $veri = $db->fetchAll(
                    "SELECT t.Mcp_Tokenlar_id AS id, t.Mcp_Tokenlar_kullanici_id AS kullanici_id,
                            k.kullanici_ad + ' ' + k.kullanici_soyad AS personel, d.departman_adi AS departman,
                            i.Mcp_Istemciler_Ad AS istemci,
                            CONVERT(VARCHAR(16), t.OlusturmaTarihi, 120) AS baglanti_tarihi,
                            CONVERT(VARCHAR(16), t.Mcp_Tokenlar_SonKullanim, 120) AS son_kullanim,
                            t.Mcp_Tokenlar_SonIp AS son_ip,
                            CONVERT(VARCHAR(16), t.Mcp_Tokenlar_YenilemeBitis, 120) AS gecerlilik,
                            CONVERT(VARCHAR(16), t.Mcp_Tokenlar_IptalTarihi, 120) AS iptal_tarihi,
                            CASE WHEN t.Mcp_Tokenlar_IptalTarihi IS NOT NULL OR t.Durum = 0 THEN 'iptal'
                                 WHEN t.Mcp_Tokenlar_YenilemeBitis <= ? THEN 'suresi_doldu' ELSE 'aktif' END AS durum,
                            ISNULL(c.cagri, 0) AS cagri_30g
                     FROM Mcp_Tokenlar t
                     INNER JOIN kullanicilar k ON k.kullanici_id = t.Mcp_Tokenlar_kullanici_id
                     LEFT JOIN Kullanici_Departmanlar d ON d.departman_id = k.kullanici_departman_id
                     LEFT JOIN Mcp_Istemciler i ON i.Mcp_Istemciler_id = t.Mcp_Tokenlar_Istemci_id
                     OUTER APPLY (SELECT COUNT(*) AS cagri FROM Mcp_IslemLog l
                                  WHERE l.Mcp_IslemLog_Token_id = t.Mcp_Tokenlar_id AND l.OlusturmaTarihi >= DATEADD(DAY, -30, GETDATE())) c
                     WHERE 1 = 1{$kisitSql}
                     ORDER BY CASE WHEN t.Mcp_Tokenlar_IptalTarihi IS NULL THEN 0 ELSE 1 END, t.Mcp_Tokenlar_SonKullanim DESC",
                    array_merge([$simdi], $kisitParams)
                );
                echo json_encode(['success' => true, 'data' => $veri]);
                break;

            case 'token_iptal':
                $id = (int)($_POST['id'] ?? 0);
                $t = $db->fetchOne("SELECT Mcp_Tokenlar_kullanici_id FROM Mcp_Tokenlar WHERE Mcp_Tokenlar_id = ?", [$id]);
                if (!$t || !mcpPersonelKapsamda($db, $kisit, (int)$t['Mcp_Tokenlar_kullanici_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Bağlantı bulunamadı.']);
                    break;
                }
                if (!$db->execute(
                    "UPDATE Mcp_Tokenlar SET Mcp_Tokenlar_IptalTarihi = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                     WHERE Mcp_Tokenlar_id = ? AND Mcp_Tokenlar_IptalTarihi IS NULL",
                    [$simdi, $user['kullanici_id'], $simdi, $id]
                )) {
                    throw new Exception('Kayıt güncellenemedi.');
                }
                echo json_encode(['success' => true, 'message' => 'Bağlantı iptal edildi. Claude bir sonraki istekte yeniden izin ister.']);
                break;

            case 'personel_iptal':
                $kid = (int)($_POST['kullanici_id'] ?? 0);
                if (!$kid || !mcpPersonelKapsamda($db, $kisit, $kid)) {
                    echo json_encode(['success' => false, 'message' => 'Personel bulunamadı.']);
                    break;
                }
                if (!$db->execute(
                    "UPDATE Mcp_Tokenlar SET Mcp_Tokenlar_IptalTarihi = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                     WHERE Mcp_Tokenlar_kullanici_id = ? AND Mcp_Tokenlar_IptalTarihi IS NULL",
                    [$simdi, $user['kullanici_id'], $simdi, $kid]
                )) {
                    throw new Exception('Kayıt güncellenemedi.');
                }
                echo json_encode(['success' => true, 'message' => 'Personelin tüm Claude bağlantıları iptal edildi.']);
                break;

            // ---------------------------------------------------------- Yazma izinleri
            case 'izinler':
                // İzin kaydı olan veya en az bir bağlantısı olan personel
                $veri = $db->fetchAll(
                    "SELECT k.kullanici_id, k.kullanici_ad + ' ' + k.kullanici_soyad AS personel, d.departman_adi AS departman, b.KullaniciBirim_Adi AS birim,
                            CAST(ISNULL(y.Durum, 0) AS INT) AS izin,
                            CONVERT(VARCHAR(16), y.GuncellemeTarihi, 120) AS degisiklik_tarihi,
                            g.kullanici_ad + ' ' + g.kullanici_soyad AS degistiren,
                            CASE WHEN EXISTS (SELECT 1 FROM Mcp_Tokenlar t WHERE t.Mcp_Tokenlar_kullanici_id = k.kullanici_id
                                                AND t.Mcp_Tokenlar_IptalTarihi IS NULL AND t.Durum = 1 AND t.Mcp_Tokenlar_YenilemeBitis > ?)
                                 THEN 1 ELSE 0 END AS bagli
                     FROM kullanicilar k
                     LEFT JOIN Mcp_YazmaIzinleri y ON y.Mcp_YazmaIzinleri_kullanici_id = k.kullanici_id
                     LEFT JOIN kullanicilar g ON g.kullanici_id = y.GuncelleyenKullanici
                     LEFT JOIN Kullanici_Departmanlar d ON d.departman_id = k.kullanici_departman_id
                     LEFT JOIN KullaniciBirim b ON b.KullaniciBirim_id = k.kullanici_birim_id
                     WHERE k.kullanici_durum = 1
                       AND (y.Mcp_YazmaIzinleri_id IS NOT NULL OR EXISTS (SELECT 1 FROM Mcp_Tokenlar t2 WHERE t2.Mcp_Tokenlar_kullanici_id = k.kullanici_id))
                       {$kisitSql}
                     ORDER BY CAST(ISNULL(y.Durum, 0) AS INT) DESC, k.kullanici_ad, k.kullanici_soyad",
                    array_merge([$simdi], $kisitParams)
                );
                echo json_encode(['success' => true, 'data' => $veri]);
                break;

            case 'izin_degistir':
                $kid = (int)($_POST['kullanici_id'] ?? 0);
                $durum = !empty($_POST['durum']) ? 1 : 0;
                $aktif = $db->fetchOne("SELECT kullanici_id FROM kullanicilar WHERE kullanici_id = ? AND kullanici_durum = 1", [$kid]);
                if (!$aktif || !mcpPersonelKapsamda($db, $kisit, $kid)) {
                    echo json_encode(['success' => false, 'message' => 'Aktif personel bulunamadı.']);
                    break;
                }
                $tamam = $db->execute(
                    "MERGE Mcp_YazmaIzinleri AS h
                     USING (SELECT ? AS kid) AS s ON h.Mcp_YazmaIzinleri_kullanici_id = s.kid
                     WHEN MATCHED THEN UPDATE SET Durum = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                     WHEN NOT MATCHED THEN INSERT (Mcp_YazmaIzinleri_kullanici_id, OlusturanKullanici, OlusturmaTarihi, GuncelleyenKullanici, GuncellemeTarihi, Durum)
                          VALUES (s.kid, ?, ?, ?, ?, ?);",
                    [$kid, $durum, $user['kullanici_id'], $simdi, $user['kullanici_id'], $simdi, $user['kullanici_id'], $simdi, $durum]
                );
                if (!$tamam) {
                    throw new Exception('Yazma izni kaydedilemedi.');
                }
                echo json_encode(['success' => true, 'message' => $durum
                    ? 'Yazma izni açıldı. Yazma araçları her seferinde önizleme ve onay ister.'
                    : 'Yazma izni kapatıldı.']);
                break;

            case 'personel_ara':
                $q = trim((string)($_POST['q'] ?? ''));
                $veri = $db->fetchAll(
                    "SELECT TOP 30 k.kullanici_id AS id, k.kullanici_ad + ' ' + k.kullanici_soyad + ISNULL(' (' + d.departman_adi + ')', '') AS text
                     FROM kullanicilar k LEFT JOIN Kullanici_Departmanlar d ON d.departman_id = k.kullanici_departman_id
                     WHERE k.kullanici_durum = 1 AND (k.kullanici_ad + ' ' + k.kullanici_soyad LIKE ?){$kisitSql}
                     ORDER BY k.kullanici_ad, k.kullanici_soyad",
                    array_merge(['%' . $q . '%'], $kisitParams)
                );
                echo json_encode(['results' => $veri]);
                break;

            // ---------------------------------------------------------- İşlem logu (server-side)
            case 'log':
                $draw = (int)($_POST['draw'] ?? 0);
                $start = max(0, (int)($_POST['start'] ?? 0));
                $length = (int)($_POST['length'] ?? 25);
                if ($length <= 0 || $length > 200) {
                    $length = 25;
                }
                $siraKol = MCP_LOG_SIRALAMA[(int)($_POST['order'][0]['column'] ?? 0)] ?? 'l.OlusturmaTarihi';
                $siraYon = strtolower($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
                $orderSql = "{$siraKol} {$siraYon}, l.Mcp_IslemLog_id DESC";

                $w = '1 = 1' . $kisitLog;
                $p = $kisitParams;
                if (!empty($_POST['bas'])) {
                    $w .= ' AND l.OlusturmaTarihi >= ?';
                    $p[] = $_POST['bas'];
                }
                if (!empty($_POST['bit'])) {
                    $w .= ' AND l.OlusturmaTarihi < DATEADD(DAY, 1, CAST(? AS DATE))';
                    $p[] = $_POST['bit'];
                }
                if (!empty($_POST['kullanici_id'])) {
                    $w .= ' AND l.Mcp_IslemLog_kullanici_id = ?';
                    $p[] = (int)$_POST['kullanici_id'];
                }
                if (!empty($_POST['arac'])) {
                    $w .= ' AND l.Mcp_IslemLog_Arac = ?';
                    $p[] = (string)$_POST['arac'];
                }
                if (($_POST['sonuc'] ?? '') !== '') {
                    $w .= ' AND l.Mcp_IslemLog_Basarili = ?';
                    $p[] = $_POST['sonuc'] === '1' ? 1 : 0;
                }
                if (($_POST['tur'] ?? '') !== '') {
                    $w .= ' AND l.Mcp_IslemLog_Onizleme = ?';
                    $p[] = $_POST['tur'] === 'onizleme' ? 1 : 0;
                }
                if (($ara = trim((string)($_POST['ara'] ?? ''))) !== '') {
                    $ara = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], mb_substr($ara, 0, 100)) . '%';
                    $w .= ' AND (l.Mcp_IslemLog_KayitRef LIKE ? OR l.Mcp_IslemLog_Hata LIKE ? OR l.Mcp_IslemLog_Parametreler LIKE ?)';
                    array_push($p, $ara, $ara, $ara);
                }

                $toplam = $db->fetchOne("SELECT COUNT(*) AS n FROM Mcp_IslemLog l WHERE 1 = 1{$kisitLog}", $kisitParams);
                $filtreli = $db->fetchOne("SELECT COUNT(*) AS n FROM Mcp_IslemLog l WHERE {$w}", $p);
                $satirlar = $db->fetchAll(
                    "WITH sayfa AS (
                         SELECT l.Mcp_IslemLog_id FROM Mcp_IslemLog l WHERE {$w}
                         ORDER BY {$orderSql} OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                     )
                     SELECT l.Mcp_IslemLog_id AS id, CONVERT(VARCHAR(19), l.OlusturmaTarihi, 120) AS tarih,
                            k.kullanici_ad + ' ' + k.kullanici_soyad AS personel, l.Mcp_IslemLog_Arac AS arac, a.Mcp_Araclar_Baslik AS arac_baslik,
                            CAST(l.Mcp_IslemLog_Onizleme AS INT) AS onizleme, CAST(l.Mcp_IslemLog_Basarili AS INT) AS basarili,
                            l.Mcp_IslemLog_SureMs AS sure_ms, l.Mcp_IslemLog_KayitRef AS kayit_ref,
                            LEFT(l.Mcp_IslemLog_Parametreler, 160) AS parametreler, LEFT(l.Mcp_IslemLog_Hata, 160) AS hata
                     FROM sayfa x
                     INNER JOIN Mcp_IslemLog l ON l.Mcp_IslemLog_id = x.Mcp_IslemLog_id
                     LEFT JOIN kullanicilar k ON k.kullanici_id = l.Mcp_IslemLog_kullanici_id
                     LEFT JOIN Mcp_Araclar a ON a.Mcp_Araclar_Ad = l.Mcp_IslemLog_Arac
                     ORDER BY {$orderSql}",
                    array_merge($p, [$start, $length])
                );
                echo json_encode([
                    'draw' => $draw,
                    'recordsTotal' => (int)($toplam['n'] ?? 0),
                    'recordsFiltered' => (int)($filtreli['n'] ?? 0),
                    'data' => $satirlar,
                ], JSON_UNESCAPED_UNICODE);
                break;

            case 'log_detay':
                $d = $db->fetchOne(
                    "SELECT l.Mcp_IslemLog_id AS id, CONVERT(VARCHAR(19), l.OlusturmaTarihi, 120) AS tarih,
                            k.kullanici_ad + ' ' + k.kullanici_soyad AS personel, l.Mcp_IslemLog_Arac AS arac,
                            CAST(l.Mcp_IslemLog_Onizleme AS INT) AS onizleme, CAST(l.Mcp_IslemLog_Basarili AS INT) AS basarili,
                            l.Mcp_IslemLog_SureMs AS sure_ms, l.Mcp_IslemLog_KayitRef AS kayit_ref, l.Mcp_IslemLog_Ip AS ip,
                            l.Mcp_IslemLog_Parametreler AS parametreler, l.Mcp_IslemLog_Hata AS hata, l.Mcp_IslemLog_Token_id AS token_id
                     FROM Mcp_IslemLog l LEFT JOIN kullanicilar k ON k.kullanici_id = l.Mcp_IslemLog_kullanici_id
                     WHERE l.Mcp_IslemLog_id = ?{$kisitLog}",
                    array_merge([(int)($_POST['id'] ?? 0)], $kisitParams)
                );
                echo json_encode($d ? ['success' => true, 'data' => $d] : ['success' => false, 'message' => 'Kayıt bulunamadı.'], JSON_UNESCAPED_UNICODE);
                break;

            // ---------------------------------------------------------- Araçlar
            case 'araclar':
                $yazma = mcpYazmaAraclari();
                $veri = $db->fetchAll(
                    "SELECT a.Mcp_Araclar_id AS id, a.Mcp_Araclar_Ad AS ad, a.Mcp_Araclar_Baslik AS baslik, a.Mcp_Araclar_Aciklama AS aciklama,
                            s.sayfalar_sayfa_adi AS sayfa, s.sayfalar_sayfa_url AS sayfa_url, a.Mcp_Araclar_Yetki AS yetki,
                            CAST(a.Durum AS INT) AS aktif, ISNULL(c.cagri, 0) AS cagri_30g, ISNULL(c.hata, 0) AS hata_30g
                     FROM Mcp_Araclar a
                     LEFT JOIN Menu_Sayfalar s ON s.sayfalar_id = a.Mcp_Araclar_sayfa_id
                     OUTER APPLY (SELECT COUNT(*) AS cagri, SUM(CASE WHEN l.Mcp_IslemLog_Basarili = 0 THEN 1 ELSE 0 END) AS hata
                                  FROM Mcp_IslemLog l WHERE l.Mcp_IslemLog_Arac = a.Mcp_Araclar_Ad AND l.OlusturmaTarihi >= DATEADD(DAY, -30, GETDATE())) c
                     ORDER BY a.Mcp_Araclar_Sira, a.Mcp_Araclar_id"
                );
                foreach ($veri as &$a) {
                    $a['yazma'] = isset($yazma[$a['ad']]) ? 1 : 0;
                }
                unset($a);
                echo json_encode(['success' => true, 'data' => $veri], JSON_UNESCAPED_UNICODE);
                break;

            case 'arac_durum':
                if (!$aracDegistirir) {
                    echo json_encode(['success' => false, 'message' => 'Araç durumu tüm personeli etkiler; kapsamı kısıtlı kullanıcı değiştiremez.']);
                    break;
                }
                if (!$db->execute(
                    "UPDATE Mcp_Araclar SET Durum = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = ? WHERE Mcp_Araclar_id = ?",
                    [!empty($_POST['durum']) ? 1 : 0, $user['kullanici_id'], $simdi, (int)($_POST['id'] ?? 0)]
                )) {
                    throw new Exception('Kayıt güncellenemedi.');
                }
                echo json_encode(['success' => true, 'message' => !empty($_POST['durum'])
                    ? 'Araç açıldı. Claude yeni sohbette görür.' : 'Araç kapatıldı; hiçbir personel kullanamaz.']);
                break;

            default:
                echo json_encode(['success' => false, 'message' => 'Geçersiz işlem.']);
        }
    } catch (Throwable $e) {
        error_log('mcp-yonetimi: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Hata: ' . $e->getMessage()]);
    }
    exit;
}

// Filtre listeleri (DB'den)
$aracListesi = $db->fetchAll("SELECT Mcp_Araclar_Ad AS ad, Mcp_Araclar_Baslik AS baslik FROM Mcp_Araclar ORDER BY Mcp_Araclar_Sira, Mcp_Araclar_id");
$logPersonel = $db->fetchAll(
    "SELECT DISTINCT k.kullanici_id, k.kullanici_ad + ' ' + k.kullanici_soyad AS ad
     FROM Mcp_IslemLog l INNER JOIN kullanicilar k ON k.kullanici_id = l.Mcp_IslemLog_kullanici_id
     WHERE 1 = 1{$kisitSql} ORDER BY ad",
    $kisitParams
);
$mcpAdres = (new DigiturkMcpBaglam())->tabanUrl() . '/mcp';
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $e($pageTitle) ?> - <?= $e($siteTitle) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/Admin/assets/css/adminlte.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">
    <style>
        .info-box { transition: transform .2s; }
        .info-box:hover { transform: translateY(-5px); box-shadow: 0 4px 6px rgba(0,0,0,.1); }
        .kod { font-family: SFMono-Regular, Consolas, monospace; font-size: .8rem; }
        .param-ozet { max-width: 360px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        pre.detay { max-height: 360px; overflow: auto; background: var(--bs-tertiary-bg); padding: .75rem; border-radius: .375rem; font-size: .8rem; }
        .table td { vertical-align: middle; }
    </style>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
<div class="app-wrapper">
    <?php include __DIR__ . '/../includes/header.php'; ?>
    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="app-main">
        <div class="app-content-header">
            <div class="container-fluid">
                <div class="row">
                    <div class="col-sm-6"><h3 class="mb-0"><?= $e($pageTitle) ?></h3></div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-end">
                            <?php if ($menuAdi): ?><li class="breadcrumb-item"><?= $e($menuAdi) ?></li><?php endif; ?>
                            <li class="breadcrumb-item active"><?= $e($pageTitle) ?></li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <div class="app-content">
            <div class="container-fluid">

                <!-- InfoBox -->
                <div class="row mb-3">
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-primary shadow-sm"><i class="bi bi-people"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Bağlı Personel</span><span class="info-box-number" id="statBagliPersonel">-</span></div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-info shadow-sm"><i class="bi bi-plug"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Aktif Bağlantı</span><span class="info-box-number" id="statAktifBaglanti">-</span></div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-success shadow-sm"><i class="bi bi-lightning-charge"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Bugünkü Çağrı</span><span class="info-box-number" id="statBugunCagri">-</span></div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-danger shadow-sm"><i class="bi bi-exclamation-triangle"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Bugünkü Hata</span><span class="info-box-number" id="statBugunHata">-</span></div>
                        </div>
                    </div>
                    <div class="col-12 col-sm-6 col-lg">
                        <div class="info-box">
                            <span class="info-box-icon text-bg-warning shadow-sm"><i class="bi bi-pencil-square"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Yazma İzinli</span><span class="info-box-number" id="statYazmaIzinli">-</span></div>
                        </div>
                    </div>
                </div>

                <div class="alert alert-light border small mb-3">
                    <i class="bi bi-info-circle me-1"></i>
                    claude.ai → Ayarlar → Bağlayıcılar → Özel bağlayıcı ekle: <span class="kod"><?= $e($mcpAdres) ?></span>.
                    Personel kendi panel hesabıyla bağlanır; araçlar departmanının sayfa yetkilerine göre görünür.
                    Kayıt yazan araçlar yalnız yazma izni açık personelde görünür ve her seferinde önce önizleme gösterir.
                </div>

                <div class="card card-primary card-outline">
                    <div class="card-header p-0 border-bottom-0">
                        <ul class="nav nav-tabs" role="tablist">
                            <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#sekmeBaglanti" type="button"><i class="bi bi-plug"></i> Bağlantılar</button></li>
                            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#sekmeIzin" type="button"><i class="bi bi-pencil-square"></i> Yazma İzinleri</button></li>
                            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#sekmeLog" type="button" id="logSekmeBtn"><i class="bi bi-journal-text"></i> İşlem Logu</button></li>
                            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#sekmeArac" type="button"><i class="bi bi-tools"></i> Araçlar</button></li>
                        </ul>
                    </div>
                    <div class="card-body">
                        <div class="tab-content">

                            <!-- Bağlantılar -->
                            <div class="tab-pane fade show active" id="sekmeBaglanti">
                                <table class="table table-bordered table-striped table-hover w-100" id="tblBaglanti">
                                    <thead><tr>
                                        <th>Personel</th><th>İstemci</th><th>Bağlantı</th><th>Son Kullanım</th><th>Son IP</th>
                                        <th class="text-end">Çağrı (30g)</th><th>Durum</th><th width="110">İşlem</th>
                                    </tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>

                            <!-- Yazma izinleri -->
                            <div class="tab-pane fade" id="sekmeIzin">
                                <?php if ($pagePermissions['can_edit']): ?>
                                <div class="row g-2 mb-3">
                                    <div class="col-md-5">
                                        <select class="form-select" id="izinPersonel"></select>
                                    </div>
                                    <div class="col-md-auto">
                                        <button type="button" class="btn btn-warning" id="btnIzinVer"><i class="bi bi-pencil-square"></i> Yazma İzni Ver</button>
                                    </div>
                                </div>
                                <?php endif; ?>
                                <table class="table table-bordered table-striped table-hover w-100" id="tblIzin">
                                    <thead><tr>
                                        <th>Personel</th><th>Departman</th><th>Birim</th><th>Bağlı</th><th>Son Değişiklik</th><th width="110" class="text-center">Yazma İzni</th>
                                    </tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>

                            <!-- İşlem logu -->
                            <div class="tab-pane fade" id="sekmeLog">
                                <div class="d-flex justify-content-end mb-2">
                                    <button type="button" class="btn btn-sm btn-secondary" data-bs-toggle="collapse" data-bs-target="#filterCard"><i class="bi bi-funnel"></i> Filtrele</button>
                                </div>
                                <div class="card card-primary card-outline mb-3 collapse" id="filterCard">
                                    <div class="card-header"><h3 class="card-title"><i class="bi bi-funnel"></i> Filtreler</h3></div>
                                    <div class="card-body">
                                        <form id="filterForm">
                                            <div class="row g-3">
                                                <div class="col-md-2"><label class="form-label">Başlangıç</label><input type="date" class="form-control" id="fBas"></div>
                                                <div class="col-md-2"><label class="form-label">Bitiş</label><input type="date" class="form-control" id="fBit"></div>
                                                <div class="col-md-2">
                                                    <label class="form-label">Personel</label>
                                                    <select class="form-select" id="fPersonel"><option value="">Tümü</option>
                                                        <?php foreach ($logPersonel as $p): ?><option value="<?= (int)$p['kullanici_id'] ?>"><?= $e($p['ad']) ?></option><?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div class="col-md-2">
                                                    <label class="form-label">Araç</label>
                                                    <select class="form-select" id="fArac"><option value="">Tümü</option>
                                                        <?php foreach ($aracListesi as $a): ?><option value="<?= $e($a['ad']) ?>"><?= $e($a['baslik']) ?></option><?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div class="col-md-1">
                                                    <label class="form-label">Sonuç</label>
                                                    <select class="form-select" id="fSonuc"><option value="">Tümü</option><option value="1">Başarılı</option><option value="0">Hatalı</option></select>
                                                </div>
                                                <div class="col-md-1">
                                                    <label class="form-label">Tür</label>
                                                    <select class="form-select" id="fTur"><option value="">Tümü</option><option value="onizleme">Önizleme</option><option value="uygulama">Çağrı / Uygulama</option></select>
                                                </div>
                                                <div class="col-md-2"><label class="form-label">Arama</label><input type="text" class="form-control" id="fAra" placeholder="Parametre, hata, kayıt..."></div>
                                                <div class="col-12">
                                                    <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                                    <button type="button" class="btn btn-secondary" id="clearFilters"><i class="bi bi-x-circle"></i> Temizle</button>
                                                </div>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                                <table class="table table-bordered table-striped table-hover w-100" id="tblLog">
                                    <thead><tr>
                                        <th>Tarih</th><th>Personel</th><th>Araç</th><th>Tür</th><th>Sonuç</th><th class="text-end">Süre</th><th>Parametreler / Hata</th><th width="50"></th>
                                    </tr></thead>
                                </table>
                            </div>

                            <!-- Araçlar -->
                            <div class="tab-pane fade" id="sekmeArac">
                                <table class="table table-bordered table-striped table-hover w-100" id="tblArac">
                                    <thead><tr>
                                        <th>Araç</th><th>Bağlı Sayfa</th><th>Gereken Yetki</th><th>Tür</th>
                                        <th class="text-end">Çağrı (30g)</th><th class="text-end">Hata (30g)</th><th width="90" class="text-center">Aktif</th>
                                    </tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>

                        </div>
                    </div>
                </div>

            </div>
        </div>
    </main>
    <?php include __DIR__ . '/../includes/footer.php'; ?>
</div>

<!-- Log detay -->
<div class="modal fade" id="modalLog" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">İşlem Detayı</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body" id="logDetay"></div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
<script src="/Admin/assets/js/adminlte.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="/Admin/assets/js/custom.js"></script>
<script>
// Tablolar custom.js hazır olduktan ve dil dosyası indikten sonra kurulur (dil sonradan yüklenirse DataTables çift çizim / columns.adjust hatası verir)
$(function () {
$.getJSON('https://cdn.datatables.net/plug-ins/1.13.7/i18n/tr.json').then(baslat, () => baslat({}));

function baslat(dilTr) {
// tr.json'daki infoPostFix bilgi metnini tekrarlıyor
dilTr.infoPostFix = '';
const yetki = <?= json_encode(['duzenle' => (bool)$pagePermissions['can_edit'], 'arac' => (bool)$aracDegistirir]) ?>;
const select2Dil = { noResults: () => 'Sonuç bulunamadı', searching: () => 'Aranıyor...', inputTooShort: () => 'En az 2 karakter yazın' };
const kacis = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
// Ekranda GG.AA.YYYY SS:DD, sıralamada ham değer
const tarih = (s, tur) => !s ? (tur === 'sort' || tur === 'type' ? '' : '-') : (tur === 'sort' || tur === 'type') ? s
    : kacis(s.substring(8, 10) + '.' + s.substring(5, 7) + '.' + s.substring(0, 4) + s.substring(10));
const DURUM = { aktif: ['text-bg-success', 'Aktif'], suresi_doldu: ['text-bg-secondary', 'Süresi doldu'], iptal: ['text-bg-danger', 'İptal'] };
const YETKI = { gor: 'Görüntüleme', ekle: 'Ekleme', duzenle: 'Düzenleme', sil: 'Silme' };

function loadStats() {
    $.post('', { action: 'stats' }, r => {
        if (!r.success) return;
        $('#statBagliPersonel').text(r.data.bagli_personel);
        $('#statAktifBaglanti').text(r.data.aktif_baglanti);
        $('#statBugunCagri').text(r.data.bugun_cagri);
        $('#statBugunHata').text(r.data.bugun_hata);
        $('#statYazmaIzinli').text(r.data.yazma_izinli);
    }, 'json');
}

// ------------------------------------------------------------ Bağlantılar
const tblBaglanti = $('#tblBaglanti').DataTable({
    scrollX: true, dom: 'lrtip', order: [[3, 'desc']], pageLength: 25, language: dilTr,
    columns: [
        { data: 'personel', render: (d, t, r) => kacis(d) + '<br><small class="text-muted">' + kacis(r.departman || '') + '</small>' },
        { data: 'istemci', render: d => kacis(d || '-') },
        { data: 'baglanti_tarihi', render: tarih },
        { data: 'son_kullanim', render: tarih },
        { data: 'son_ip', render: d => '<span class="kod">' + kacis(d || '-') + '</span>' },
        { data: 'cagri_30g', className: 'text-end' },
        { data: 'durum', render: (d, t, r) => {
            const h = DURUM[d] || ['text-bg-light', d];
            return '<span class="badge ' + h[0] + '">' + h[1] + '</span>' + (d === 'aktif' ? '<br><small class="text-muted">' + tarih(r.gecerlilik) + ' kadar</small>' : '');
        } },
        { data: 'id', orderable: false, className: 'text-center', render: (d, t, r) => {
            if (!yetki.duzenle || r.durum === 'iptal') return '';
            return '<button class="btn btn-sm btn-outline-danger btn-token-iptal" data-id="' + d + '" title="Bu bağlantıyı iptal et"><i class="bi bi-x-circle"></i></button>'
                 + '<button class="btn btn-sm btn-danger btn-personel-iptal" data-kid="' + r.kullanici_id + '" data-ad="' + kacis(r.personel) + '" title="Personelin tüm bağlantılarını iptal et"><i class="bi bi-person-x"></i></button>';
        } }
    ]
});
function loadBaglantilar() {
    $.post('', { action: 'baglantilar' }, r => r.success ? tblBaglanti.clear().rows.add(r.data).draw() : showToast(r.message, 'error'), 'json');
}
$('#tblBaglanti').on('click', '.btn-token-iptal', function () {
    const id = $(this).data('id');
    confirmAction('Bağlantı iptal edilsin mi?', 'Claude bu bağlantıyla artık işlem yapamaz; personel yeniden izin vermelidir.', () => {
        $.post('', { action: 'token_iptal', id }, r => { showToast(r.message, r.success ? 'success' : 'error'); loadBaglantilar(); loadStats(); }, 'json');
    });
});
$('#tblBaglanti').on('click', '.btn-personel-iptal', function () {
    const kid = $(this).data('kid'), ad = $(this).data('ad');
    confirmAction(ad + ' — tüm bağlantılar iptal edilsin mi?', 'Personelin bütün Claude oturumları kapanır.', () => {
        $.post('', { action: 'personel_iptal', kullanici_id: kid }, r => { showToast(r.message, r.success ? 'success' : 'error'); loadBaglantilar(); loadIzinler(); loadStats(); }, 'json');
    });
});

// ------------------------------------------------------------ Yazma izinleri
const tblIzin = $('#tblIzin').DataTable({
    scrollX: true, dom: 'lrtip', order: [[0, 'asc']], pageLength: 25, language: dilTr,
    columns: [
        { data: 'personel', render: d => kacis(d) },
        { data: 'departman', render: d => kacis(d || '-') },
        { data: 'birim', render: d => kacis(d || '-') },
        { data: 'bagli', render: d => d == 1 ? '<span class="badge text-bg-success">Bağlı</span>' : '<span class="badge text-bg-light">-</span>' },
        { data: 'degisiklik_tarihi', render: (d, t, r) => t === 'sort' || t === 'type' ? (d || '') : d ? tarih(d) + '<br><small class="text-muted">' + kacis(r.degistiren || '') + '</small>' : '-' },
        { data: 'izin', orderable: false, render: (d, t, r) =>
            '<div class="form-check form-switch d-flex justify-content-center">'
            + '<input class="form-check-input izin-switch" type="checkbox" role="switch" id="izin_' + r.kullanici_id + '" value="1" data-kid="' + r.kullanici_id + '"'
            + (d == 1 ? ' checked' : '') + (yetki.duzenle ? '' : ' disabled') + '>'
            + '<label class="form-check-label" for="izin_' + r.kullanici_id + '"></label></div>' }
    ]
});
function loadIzinler() {
    $.post('', { action: 'izinler' }, r => r.success ? tblIzin.clear().rows.add(r.data).draw() : showToast(r.message, 'error'), 'json');
}
function izinDegistir(kid, durum, geriAl) {
    $.post('', { action: 'izin_degistir', kullanici_id: kid, durum: durum ? 1 : 0 }, r => {
        showToast(r.message, r.success ? 'success' : 'error');
        if (!r.success && geriAl) geriAl();
        loadIzinler(); loadStats();
    }, 'json').fail(() => { showToast('İşlem başarısız', 'error'); if (geriAl) geriAl(); });
}
$('#tblIzin').on('change', '.izin-switch', function () {
    const kutu = $(this), acik = kutu.is(':checked');
    if (!acik) { izinDegistir(kutu.data('kid'), false, () => kutu.prop('checked', true)); return; }
    Swal.fire({
        title: 'Yazma izni açılsın mı?', icon: 'warning', showCancelButton: true,
        text: 'Personel Claude üzerinden kayıt yazan araçları kullanabilir. Her işlem önce önizleme ve onay ister; panel sayfa yetkileri yine geçerlidir.',
        confirmButtonText: 'Evet, aç', cancelButtonText: 'Vazgeç'
    }).then(s => s.isConfirmed ? izinDegistir(kutu.data('kid'), true, () => kutu.prop('checked', false)) : kutu.prop('checked', false));
});
$('#btnIzinVer').on('click', function () {
    const kid = $('#izinPersonel').val();
    if (!kid) { showToast('Personel seçin', 'warning'); return; }
    Swal.fire({
        title: 'Yazma izni verilsin mi?', icon: 'warning', showCancelButton: true,
        text: $('#izinPersonel option:selected').text() + ' Claude üzerinden kayıt yazan araçları kullanabilir.',
        confirmButtonText: 'Evet, ver', cancelButtonText: 'Vazgeç'
    }).then(s => { if (s.isConfirmed) { izinDegistir(kid, true); $('#izinPersonel').val(null).trigger('change'); } });
});

// ------------------------------------------------------------ İşlem logu (server-side)
function logFiltre(d) {
    return Object.assign(d, { action: 'log', bas: $('#fBas').val(), bit: $('#fBit').val(), kullanici_id: $('#fPersonel').val(),
        arac: $('#fArac').val(), sonuc: $('#fSonuc').val(), tur: $('#fTur').val(), ara: $('#fAra').val() });
}
let tblLog = null;
function logTablosu() {
    if (tblLog) { tblLog.ajax.reload(); return; }
    tblLog = $('#tblLog').DataTable({
        serverSide: true, processing: true, scrollX: true, dom: 'lrtip', order: [[0, 'desc']], pageLength: 25,
        lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]], language: dilTr,
        ajax: { url: '', type: 'POST', data: logFiltre, error: () => showToast('Log yüklenemedi', 'error') },
        columns: [
            { data: 'tarih', render: tarih },
            { data: 'personel', render: d => kacis(d || '-') },
            { data: 'arac', render: (d, t, r) => kacis(r.arac_baslik || d) + '<br><small class="text-muted kod">' + kacis(d) + '</small>' },
            { data: 'onizleme', render: d => d == 1 ? '<span class="badge text-bg-info">Önizleme</span>' : '<span class="badge text-bg-light">Çağrı</span>' },
            { data: 'basarili', render: d => d == 1 ? '<span class="badge text-bg-success">Başarılı</span>' : '<span class="badge text-bg-danger">Hatalı</span>' },
            { data: 'sure_ms', className: 'text-end', render: d => d === null ? '-' : kacis(d) + ' ms' },
            { data: 'parametreler', orderable: false, render: (d, t, r) =>
                '<div class="param-ozet kod" title="' + kacis(d) + '">' + kacis(d || '') + '</div>'
                + (r.hata ? '<div class="param-ozet text-danger small" title="' + kacis(r.hata) + '">' + kacis(r.hata) + '</div>' : '')
                + (r.kayit_ref ? '<small class="text-muted">' + kacis(r.kayit_ref) + '</small>' : '') },
            { data: 'id', orderable: false, className: 'text-center',
              render: d => '<button class="btn btn-sm btn-link p-0 btn-log-detay" data-id="' + d + '" title="Detay"><i class="bi bi-search"></i></button>' }
        ]
    });
    tblLog.on('draw', loadStats);
}
$('#logSekmeBtn').on('shown.bs.tab', () => { logTablosu(); tblLog.columns.adjust(); });
$('#filterForm').on('submit', e => { e.preventDefault(); logTablosu(); showToast('Filtre uygulandı', 'info'); });
$('#clearFilters').on('click', () => {
    $('#filterForm')[0].reset();
    $('#fPersonel, #fArac, #fSonuc, #fTur').val('').trigger('change.select2');
    logTablosu(); showToast('Filtreler temizlendi', 'info');
});
$('#tblLog').on('click', '.btn-log-detay', function () {
    $.post('', { action: 'log_detay', id: $(this).data('id') }, r => {
        if (!r.success) { showToast(r.message, 'error'); return; }
        const d = r.data;
        let param = d.parametreler || '';
        try { param = JSON.stringify(JSON.parse(param), null, 2); } catch (e) {}
        $('#logDetay').html(
            '<dl class="row mb-2">'
            + '<dt class="col-sm-3">Tarih</dt><dd class="col-sm-9">' + tarih(d.tarih) + '</dd>'
            + '<dt class="col-sm-3">Personel</dt><dd class="col-sm-9">' + kacis(d.personel || '-') + '</dd>'
            + '<dt class="col-sm-3">Araç</dt><dd class="col-sm-9 kod">' + kacis(d.arac) + '</dd>'
            + '<dt class="col-sm-3">Tür / Sonuç</dt><dd class="col-sm-9">' + (d.onizleme == 1 ? 'Önizleme' : 'Çağrı') + ' · ' + (d.basarili == 1 ? 'Başarılı' : 'Hatalı') + ' · ' + kacis(d.sure_ms ?? '-') + ' ms</dd>'
            + '<dt class="col-sm-3">Kayıt</dt><dd class="col-sm-9">' + kacis(d.kayit_ref || '-') + '</dd>'
            + '<dt class="col-sm-3">IP / Bağlantı</dt><dd class="col-sm-9 kod">' + kacis(d.ip || '-') + ' · #' + kacis(d.token_id || '-') + '</dd>'
            + '</dl><h6>Parametreler</h6><pre class="detay">' + kacis(param || '-') + '</pre>'
            + (d.hata ? '<h6 class="text-danger">Hata</h6><pre class="detay text-danger">' + kacis(d.hata) + '</pre>' : ''));
        new bootstrap.Modal('#modalLog').show();
    }, 'json');
});

// ------------------------------------------------------------ Araçlar
const tblArac = $('#tblArac').DataTable({
    scrollX: true, dom: 'lrtip', ordering: false, pageLength: 50, language: dilTr,
    columns: [
        { data: 'baslik', render: (d, t, r) => '<span class="fw-semibold">' + kacis(d) + '</span> <small class="text-muted kod">' + kacis(r.ad) + '</small><br><small class="text-muted">' + kacis(r.aciklama) + '</small>' },
        { data: 'sayfa', render: (d, t, r) => kacis(d || '-') + '<br><small class="text-muted kod">' + kacis(r.sayfa_url || '') + '</small>' },
        { data: 'yetki', render: d => kacis(YETKI[d] || d) },
        { data: 'yazma', render: d => d == 1 ? '<span class="badge text-bg-warning">Yazma</span>' : '<span class="badge text-bg-info">Okuma</span>' },
        { data: 'cagri_30g', className: 'text-end' },
        { data: 'hata_30g', className: 'text-end', render: d => d > 0 ? '<span class="text-danger fw-semibold">' + d + '</span>' : d },
        { data: 'aktif', render: (d, t, r) =>
            '<div class="form-check form-switch d-flex justify-content-center">'
            + '<input class="form-check-input arac-switch" type="checkbox" role="switch" id="arac_' + r.id + '" value="1" data-id="' + r.id + '"'
            + (d == 1 ? ' checked' : '') + (yetki.arac ? '' : ' disabled') + '>'
            + '<label class="form-check-label" for="arac_' + r.id + '"></label></div>' }
    ]
});
function loadAraclar() {
    $.post('', { action: 'araclar' }, r => r.success ? tblArac.clear().rows.add(r.data).draw() : showToast(r.message, 'error'), 'json');
}
$('#tblArac').on('change', '.arac-switch', function () {
    const kutu = $(this);
    $.post('', { action: 'arac_durum', id: kutu.data('id'), durum: kutu.is(':checked') ? 1 : 0 }, r => {
        showToast(r.message, r.success ? 'success' : 'error');
        if (!r.success) kutu.prop('checked', !kutu.is(':checked'));
    }, 'json');
});

$('a[data-bs-toggle="tab"], button[data-bs-toggle="tab"]').on('shown.bs.tab', () => $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust());

$(function () {
    // custom.js tüm .form-select'leri Select2 yapar; AJAX aramalı personel seçimi kaldırılıp yeniden kurulur
    if ($('#izinPersonel').hasClass('select2-hidden-accessible')) $('#izinPersonel').select2('destroy');
    $('#izinPersonel').select2({
        theme: 'bootstrap-5', width: '100%', placeholder: 'Personel seçin (bağlantısı olmayan personele de izin verilebilir)', allowClear: true,
        minimumInputLength: 2, language: select2Dil,
        ajax: { url: '', type: 'POST', dataType: 'json', delay: 250, data: p => ({ action: 'personel_ara', q: p.term }) }
    });
    loadStats();
    loadBaglantilar();
    loadIzinler();
    loadAraclar();
});
}
});
</script>
</body>
</html>
