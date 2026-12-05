<?php
/**
 * Admin Panel - Temsilci Durumları (santral)
 *
 * Sekmeler:
 *   Canlı Panel     : temsilcilerin anlık durumu + bekleyen onay talepleri (10 sn'de bir yenilenir)
 *   Durum Geçmişi   : her durum geçişi (server-side) + seçilen aralıkta temsilci × durum süre özeti
 *   Onay Talepleri  : talep / karar geçmişi (server-side)
 *   Durum Tanımları : SantralTemsilciDurumlari (ad, renk, çağrı alır, süre sınırları, onaylayan departman)
 *
 * Kapsam: admin tümünü, "birim görür" yetkisi olan (takım lideri) kendi birimini, diğerleri yalnız kendini görür.
 * Onay/red yetkisi sayfa yetkisinden değil SantralTemsilciDurum::onaylayabilirMi'den gelir.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/SantralTemsilciDurum.php';
require_once __DIR__ . '/../includes/SantralDinlemeServisi.php';
requireAuth();

$user = Auth::user();
$db   = Database::getInstance();

$currentPagefile = basename($_SERVER['PHP_SELF']);
$pageinfo = $db->fetchOne("
    SELECT s.sayfalar_sayfa_adi, s.sayfalar_aciklama, m.menuler_menu_adi AS menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle = $pageinfo['sayfalar_sayfa_adi'] ?? 'Temsilci Durumları';
$menuAdi   = $pageinfo['menu_adi'] ?? null;

$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);
if (!$permissions['has_access']) {
    PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok!');
}

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';

$kid       = (int)$user['kullanici_id'];
$departman = (int)($user['departman_id'] ?? 0);
$servis    = new SantralTemsilciDurum($db);
$onayci    = $servis->onayciDepartmanMi($departman);

$benimBirim = $db->fetchOne("SELECT kullanici_birim_id FROM dbo.Kullanicilar WHERE kullanici_id = ?", [$kid]);
$benimBirim = $benimBirim && $benimBirim['kullanici_birim_id'] !== null ? (int)$benimBirim['kullanici_birim_id'] : 0;

// Canlı dinleme (SantralDinlemeYetkileri): yetkili kullanıcı Canlı Panel'de dinleyebileceği temsilcileri de görür
$dinleme      = new SantralDinlemeServisi($db);
$dinlemeYetki = $dinleme->yetki($departman);

/** Görüş kapsamı: $kol = kullanıcı id kolonu */
function kapsam(string $kol, array $permissions, int $kid, int $birim): array
{
    if (!empty($permissions['is_admin'])) return ['1=1', []];
    if (!empty($permissions['can_view_birim'])) {
        return ["$kol IN (SELECT kullanici_id FROM dbo.Kullanicilar WHERE kullanici_birim_id = ?)", [$birim]];
    }
    return ["$kol = ?", [$kid]];
}

/** Filtre tarih aralığı: [başlangıç, bitiş+1 gün) — varsayılan bugün */
function tarihAraligi(): array
{
    $bas = DateTime::createFromFormat('Y-m-d', (string)($_POST['tarih_bas'] ?? '')) ?: new DateTime('today');
    $bit = DateTime::createFromFormat('Y-m-d', (string)($_POST['tarih_bit'] ?? '')) ?: clone $bas;
    if ($bit < $bas) $bit = clone $bas;
    return [$bas->format('Y-m-d') . ' 00:00:00', (clone $bit)->modify('+1 day')->format('Y-m-d') . ' 00:00:00'];
}

// Filtre seçenekleri (kapsamdaki personel, birimler, departmanlar)
[$kpsSql, $kpsPrm] = kapsam('k.kullanici_id', $permissions, $kid, $benimBirim);
$personeller = $db->fetchAll("
    SELECT k.kullanici_id AS id, LTRIM(RTRIM(ISNULL(k.kullanici_ad,'') + ' ' + ISNULL(k.kullanici_soyad,''))) AS ad
    FROM dbo.Kullanicilar k
    WHERE k.kullanici_durum = 1 AND EXISTS (SELECT 1 FROM dbo.SantralDahilileri d WHERE d.SantralDahilileri_Kullanici_id = k.kullanici_id)
      AND $kpsSql
    ORDER BY ad
", $kpsPrm);
$birimler = !empty($permissions['is_admin'])
    ? $db->fetchAll("SELECT KullaniciBirim_id AS id, KullaniciBirim_Adi AS ad FROM dbo.KullaniciBirim WHERE Durum = 1 ORDER BY KullaniciBirim_Adi")
    : [];
$departmanlar = $db->fetchAll("SELECT departman_id AS id, departman_adi AS ad FROM dbo.Kullanici_Departmanlar WHERE departman_durum = 1 ORDER BY departman_adi");
$tanimlarTum  = $db->fetchAll("
    SELECT SantralTemsilciDurumlari_id AS id, SantralTemsilciDurumlari_Ad AS ad, SantralTemsilciDurumlari_SistemDurumu AS sistem,
           SantralTemsilciDurumlari_Kod AS kod, Durum AS aktif
    FROM dbo.SantralTemsilciDurumlari ORDER BY SantralTemsilciDurumlari_Sira
");
// Form etiketi bilgi ikonu (tooltip; stil: custom.css .bilgi-ikon / .bilgi-tooltip)
$bilgi = fn(string $m): string => '<i class="bi bi-info-circle bilgi-ikon" data-bs-toggle="tooltip" data-bs-custom-class="bilgi-tooltip" data-bs-title="' . htmlspecialchars($m, ENT_QUOTES) . '"></i>';
$RENKLER = ['success' => 'Yeşil', 'primary' => 'Mavi', 'info' => 'Açık mavi', 'warning' => 'Sarı',
            'danger' => 'Kırmızı', 'secondary' => 'Gri', 'dark' => 'Siyah'];
// Otomatik geçiş kural kolonları (kaynak durum üzerinde: HareketsizDk + HareketsizHedef_ID, KilitHedef_ID) eklendi mi
$otoKolon = (bool)($db->fetchOne("SELECT COL_LENGTH('dbo.SantralTemsilciDurumlari', 'SantralTemsilciDurumlari_HareketsizHedef_ID') AS v")['v'] ?? null);
// Otomatik geçişin hedefi olabilecek durumlar: elle seçilen, aktif (sistem durumları olamaz)
$otoHedefler = array_values(array_filter($tanimlarTum, fn($t) => (int)$t['sistem'] === 0 && (int)$t['aktif'] === 1));

// ─── AJAX ───────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {

            // ── Canlı panel: temsilciler + bekleyen talepler (InfoBox'lar istemcide sayılır)
            case 'canli':
                $servis->zamanAsimiTemizle();
                $tanimlar = [];
                foreach ($servis->tanimlar() as $t) $tanimlar[$t['id']] = $t;

                $birimFiltre = (int)($_POST['birim_id'] ?? 0);
                // Görüş kapsamı + dinleme kapsamı
                $canliKapsam = function (string $kol, array $kps) use ($dinleme, $kid, $departman) {
                    $dk = $dinleme->kapsamSql($kid, $departman, $kol);
                    return $dk ? ['(' . $kps[0] . ' OR ' . $dk[0] . ')', array_merge($kps[1], $dk[1])] : $kps;
                };
                [$cks, $ckp] = $canliKapsam('k.kullanici_id', [$kpsSql, $kpsPrm]);
                $w = [$cks, 'k.kullanici_durum = 1', 'd.Durum = 1'];
                $p = $ckp;
                if ($birimFiltre > 0) { $w[] = 'k.kullanici_birim_id = ?'; $p[] = $birimFiltre; }

                $satirlar = $db->fetchAll("
                    SELECT k.kullanici_id AS kid,
                           LTRIM(RTRIM(ISNULL(k.kullanici_ad,'') + ' ' + ISNULL(k.kullanici_soyad,''))) AS ad,
                           b.KullaniciBirim_Adi AS birim, k.kullanici_birim_id AS birim_id, d.SantralDahilileri_DahiliNo AS dahili,
                           g.SantralTemsilciDurumGecmisi_Durum_ID AS durum_id,
                           DATEDIFF(SECOND, g.SantralTemsilciDurumGecmisi_Baslangic, GETDATE()) AS sure_sn,
                           g.SantralTemsilciDurumGecmisi_Aciklama AS aciklama
                    FROM dbo.SantralDahilileri d
                    INNER JOIN dbo.Kullanicilar k ON k.kullanici_id = d.SantralDahilileri_Kullanici_id
                    LEFT JOIN dbo.KullaniciBirim b ON b.KullaniciBirim_id = k.kullanici_birim_id
                    LEFT JOIN dbo.SantralTemsilciDurumGecmisi g
                           ON g.SantralTemsilciDurumGecmisi_Kullanici_id = k.kullanici_id AND g.SantralTemsilciDurumGecmisi_Bitis IS NULL
                    WHERE " . implode(' AND ', $w) . "
                    ORDER BY ad
                ", $p);

                // Bugün mola (çağrı almayan elle seçilen durumlar) ve çağrı süresi, temsilci başına
                [$gks, $gkp] = $canliKapsam('g.SantralTemsilciDurumGecmisi_Kullanici_id',
                    kapsam('g.SantralTemsilciDurumGecmisi_Kullanici_id', $permissions, $kid, $benimBirim));
                $bugun = $db->fetchAll("
                    SELECT g.SantralTemsilciDurumGecmisi_Kullanici_id AS kid, g.SantralTemsilciDurumGecmisi_Durum_ID AS durum_id,
                           SUM(DATEDIFF(SECOND,
                               CASE WHEN g.SantralTemsilciDurumGecmisi_Baslangic < CAST(CAST(GETDATE() AS DATE) AS DATETIME)
                                    THEN CAST(CAST(GETDATE() AS DATE) AS DATETIME) ELSE g.SantralTemsilciDurumGecmisi_Baslangic END,
                               ISNULL(g.SantralTemsilciDurumGecmisi_Bitis, GETDATE()))) AS sn
                    FROM dbo.SantralTemsilciDurumGecmisi g
                    WHERE ISNULL(g.SantralTemsilciDurumGecmisi_Bitis, GETDATE()) >= CAST(CAST(GETDATE() AS DATE) AS DATETIME)
                      AND $gks
                    GROUP BY g.SantralTemsilciDurumGecmisi_Kullanici_id, g.SantralTemsilciDurumGecmisi_Durum_ID
                ", $gkp);
                $ozet = [];
                foreach ($bugun as $s) {
                    $t = $tanimlar[(int)$s['durum_id']] ?? null;
                    if (!$t) continue;
                    $anahtar = in_array($t['kod'], ['caliyor', 'cagrida'], true) ? 'cagri'
                             : ((!$t['sistem'] && !$t['cagri_alir']) ? 'mola' : null);
                    if ($anahtar) $ozet[(int)$s['kid']][$anahtar] = ($ozet[(int)$s['kid']][$anahtar] ?? 0) + (int)$s['sn'];
                }

                $cevrimdisi = $servis->tanim('cevrimdisi');
                $temsilciler = [];
                foreach ($satirlar as $s) {
                    $t = $s['durum_id'] !== null ? ($tanimlar[(int)$s['durum_id']] ?? null) : null;
                    $t = $t ?: $cevrimdisi;
                    $temsilciler[] = [
                        'kid' => (int)$s['kid'], 'ad' => $s['ad'], 'birim' => $s['birim'], 'dahili' => $s['dahili'],
                        'kod' => $t['kod'] ?? 'cevrimdisi', 'durum' => $t['ad'] ?? 'Çevrimdışı',
                        'renk' => $t['renk'] ?? 'secondary', 'ikon' => $t['ikon'] ?? '',
                        'cagri_alir' => (bool)($t['cagri_alir'] ?? false), 'sistem' => (bool)($t['sistem'] ?? true),
                        'azami_dk' => $t['azami_dk'] ?? null,
                        'sure_sn' => $s['durum_id'] !== null ? (int)$s['sure_sn'] : null,
                        'aciklama' => $s['aciklama'],
                        'mola_dk' => intdiv($ozet[(int)$s['kid']]['mola'] ?? 0, 60),
                        'cagri_dk' => intdiv($ozet[(int)$s['kid']]['cagri'] ?? 0, 60),
                        // Lider bu temsilcinin durumunu değiştirebilir mi (admin herkesi, onaycı departman kendi birimini)
                        'yonet' => $servis->yonetebilirMi($kid, $departman, (int)$s['kid']),
                        // Canlı dinleme (SantralDinlemeServisi::dinleyebilirMi ile aynı kural, satır başına sorgusuz)
                        'dinle' => $dinlemeYetki['modlar'] && (int)$s['kid'] !== $kid
                                   && ($dinlemeYetki['tum'] || ($s['birim_id'] !== null && (int)$s['birim_id'] === $benimBirim)),
                    ];
                }
                echo json_encode([
                    'success' => true,
                    'temsilciler' => $temsilciler,
                    'talepler' => $onayci ? $servis->bekleyenler($kid, $departman) : [],
                    'secenekler' => $servis->liderSecenekleri(),
                ], JSON_UNESCAPED_UNICODE);
                exit;

            // ── Takım lideri temsilcinin durumunu değiştirir (yetki + kurallar servis içinde)
            case 'durum_degistir':
                $r = $servis->liderDegistir($kid, $departman, (int)($_POST['temsilci'] ?? 0), (string)($_POST['kod'] ?? ''), $_POST['not'] ?? null);
                echo json_encode(['success' => true, 'message' => 'Durum "' . ($r['durum']['ad'] ?? '') . '" yapıldı, temsilciye bildirim gitti.'], JSON_UNESCAPED_UNICODE);
                exit;

            // ── Canlı dinleme: kullanıcının panel telefonu aranır, açınca temsilcinin görüşmesi dinletilir
            case 'dinle':
                if (Auth::isImpersonating()) throw new RuntimeException('Başka kullanıcı olarak girişte kullanılamaz.');
                $r = $dinleme->baslat($kid, $departman, (int)($_POST['temsilci'] ?? 0), (string)($_POST['mod'] ?? 'dinle'));
                echo json_encode(['success' => true, 'message' => $r['mesaj']], JSON_UNESCAPED_UNICODE);
                exit;

            // ── Dinleme yetkileri (departman başına)
            case 'dinleme_yetki_list':
                if (!$permissions['can_edit']) throw new RuntimeException('Düzenleme yetkiniz yok.');
                echo json_encode(['success' => true, 'data' => $dinleme->yetkiListesi()], JSON_UNESCAPED_UNICODE);
                exit;

            case 'dinleme_yetki_kaydet':
                if (!$permissions['can_edit']) throw new RuntimeException('Düzenleme yetkiniz yok.');
                $dinleme->yetkiKaydet((int)($_POST['departman_id'] ?? 0), !empty($_POST['dinle']), !empty($_POST['fisilda']),
                    !empty($_POST['katil']), !empty($_POST['tum']), $kid);
                echo json_encode(['success' => true, 'message' => 'Dinleme yetkisi kaydedildi.'], JSON_UNESCAPED_UNICODE);
                exit;

            // ── Durum geçmişi (server-side, iki aşamalı)
            case 'gecmis':
                [$bas, $bit] = tarihAraligi();
                [$ks, $kp] = kapsam('g.SantralTemsilciDurumGecmisi_Kullanici_id', $permissions, $kid, $benimBirim);

                $f = [$ks, 'g.SantralTemsilciDurumGecmisi_Baslangic < ?', 'ISNULL(g.SantralTemsilciDurumGecmisi_Bitis, GETDATE()) >= ?'];
                $fp = array_merge($kp, [$bit, $bas]);
                if (($v = (int)($_POST['kullanici_id'] ?? 0)) > 0) { $f[] = 'g.SantralTemsilciDurumGecmisi_Kullanici_id = ?'; $fp[] = $v; }
                if (($v = (int)($_POST['durum_id'] ?? 0)) > 0)     { $f[] = 'g.SantralTemsilciDurumGecmisi_Durum_ID = ?';    $fp[] = $v; }
                if (($v = (int)($_POST['birim_id'] ?? 0)) > 0) {
                    $f[] = 'g.SantralTemsilciDurumGecmisi_Kullanici_id IN (SELECT kullanici_id FROM dbo.Kullanicilar WHERE kullanici_birim_id = ?)';
                    $fp[] = $v;
                }
                $where = implode(' AND ', $f);

                $siralama = [
                    0 => 'k.kullanici_ad', 1 => 'g.SantralTemsilciDurumGecmisi_Durum_ID',
                    2 => 'g.SantralTemsilciDurumGecmisi_Baslangic', 3 => 'g.SantralTemsilciDurumGecmisi_Bitis',
                    4 => 'DATEDIFF(SECOND, g.SantralTemsilciDurumGecmisi_Baslangic, ISNULL(g.SantralTemsilciDurumGecmisi_Bitis, GETDATE()))',
                ];
                $kolon = $siralama[(int)($_POST['order'][0]['column'] ?? 2)] ?? $siralama[2];
                $yon   = strtolower($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
                $start = max(0, (int)($_POST['start'] ?? 0));
                $len   = (int)($_POST['length'] ?? 25);
                $len   = $len < 1 || $len > 500 ? 25 : $len;

                $toplam = $db->fetchOne("SELECT COUNT(*) AS n FROM dbo.SantralTemsilciDurumGecmisi g WHERE $ks", $kp)['n'] ?? 0;
                $filtre = $db->fetchOne("SELECT COUNT(*) AS n FROM dbo.SantralTemsilciDurumGecmisi g WHERE $where", $fp)['n'] ?? 0;

                $veri = $db->fetchAll("
                    WITH sayfa AS (
                        SELECT g.SantralTemsilciDurumGecmisi_id AS id
                        FROM dbo.SantralTemsilciDurumGecmisi g
                        LEFT JOIN dbo.Kullanicilar k ON k.kullanici_id = g.SantralTemsilciDurumGecmisi_Kullanici_id
                        WHERE $where
                        ORDER BY $kolon $yon, g.SantralTemsilciDurumGecmisi_id DESC
                        OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                    )
                    SELECT g.SantralTemsilciDurumGecmisi_id AS id,
                           LTRIM(RTRIM(ISNULL(k.kullanici_ad,'') + ' ' + ISNULL(k.kullanici_soyad,''))) AS temsilci,
                           t.SantralTemsilciDurumlari_Ad AS durum, t.SantralTemsilciDurumlari_Renk AS renk, t.SantralTemsilciDurumlari_Ikon AS ikon,
                           t.SantralTemsilciDurumlari_AzamiSureDk AS azami_dk,
                           CONVERT(VARCHAR(19), g.SantralTemsilciDurumGecmisi_Baslangic, 120) AS baslangic,
                           CONVERT(VARCHAR(19), g.SantralTemsilciDurumGecmisi_Bitis, 120) AS bitis,
                           DATEDIFF(SECOND, g.SantralTemsilciDurumGecmisi_Baslangic, ISNULL(g.SantralTemsilciDurumGecmisi_Bitis, GETDATE())) AS sure_sn,
                           g.SantralTemsilciDurumGecmisi_Aciklama AS aciklama,
                           LTRIM(RTRIM(ISNULL(o.kullanici_ad,'') + ' ' + ISNULL(o.kullanici_soyad,''))) AS onaylayan
                    FROM sayfa s
                    INNER JOIN dbo.SantralTemsilciDurumGecmisi g ON g.SantralTemsilciDurumGecmisi_id = s.id
                    LEFT JOIN dbo.Kullanicilar k ON k.kullanici_id = g.SantralTemsilciDurumGecmisi_Kullanici_id
                    LEFT JOIN dbo.SantralTemsilciDurumlari t ON t.SantralTemsilciDurumlari_id = g.SantralTemsilciDurumGecmisi_Durum_ID
                    LEFT JOIN dbo.SantralDurumOnayTalepleri ot ON ot.SantralDurumOnayTalepleri_id = g.SantralTemsilciDurumGecmisi_OnayTalep_ID
                    LEFT JOIN dbo.Kullanicilar o ON o.kullanici_id = ot.SantralDurumOnayTalepleri_Onaylayan_id
                    ORDER BY $kolon $yon, g.SantralTemsilciDurumGecmisi_id DESC
                ", array_merge($fp, [$start, $len]));

                echo json_encode([
                    'draw' => (int)($_POST['draw'] ?? 0), 'recordsTotal' => (int)$toplam,
                    'recordsFiltered' => (int)$filtre, 'data' => $veri,
                ], JSON_UNESCAPED_UNICODE);
                exit;

            // ── Seçilen aralıkta temsilci × durum toplam süre (aralığa kırpılmış)
            case 'ozet':
                [$bas, $bit] = tarihAraligi();
                [$ks, $kp] = kapsam('g.SantralTemsilciDurumGecmisi_Kullanici_id', $permissions, $kid, $benimBirim);
                $f = [$ks, 'g.SantralTemsilciDurumGecmisi_Baslangic < ?', 'ISNULL(g.SantralTemsilciDurumGecmisi_Bitis, GETDATE()) > ?'];
                $fp = array_merge([$bas, $bit], $kp, [$bit, $bas]);
                if (($v = (int)($_POST['kullanici_id'] ?? 0)) > 0) { $f[] = 'g.SantralTemsilciDurumGecmisi_Kullanici_id = ?'; $fp[] = $v; }
                if (($v = (int)($_POST['birim_id'] ?? 0)) > 0) {
                    $f[] = 'g.SantralTemsilciDurumGecmisi_Kullanici_id IN (SELECT kullanici_id FROM dbo.Kullanicilar WHERE kullanici_birim_id = ?)';
                    $fp[] = $v;
                }
                $satirlar = $db->fetchAll("
                    DECLARE @bas DATETIME = ?, @bit DATETIME = ?;
                    SELECT g.SantralTemsilciDurumGecmisi_Kullanici_id AS kid,
                           MAX(LTRIM(RTRIM(ISNULL(k.kullanici_ad,'') + ' ' + ISNULL(k.kullanici_soyad,'')))) AS ad,
                           g.SantralTemsilciDurumGecmisi_Durum_ID AS durum_id, COUNT(*) AS adet,
                           SUM(DATEDIFF(SECOND,
                               CASE WHEN g.SantralTemsilciDurumGecmisi_Baslangic < @bas THEN @bas ELSE g.SantralTemsilciDurumGecmisi_Baslangic END,
                               CASE WHEN ISNULL(g.SantralTemsilciDurumGecmisi_Bitis, GETDATE()) > @bit THEN @bit
                                    ELSE ISNULL(g.SantralTemsilciDurumGecmisi_Bitis, GETDATE()) END)) AS sn
                    FROM dbo.SantralTemsilciDurumGecmisi g
                    LEFT JOIN dbo.Kullanicilar k ON k.kullanici_id = g.SantralTemsilciDurumGecmisi_Kullanici_id
                    WHERE " . implode(' AND ', $f) . "
                    GROUP BY g.SantralTemsilciDurumGecmisi_Kullanici_id, g.SantralTemsilciDurumGecmisi_Durum_ID
                    ORDER BY ad
                ", $fp);
                $durumlar = array_values(array_map(fn($t) => ['id' => $t['id'], 'ad' => $t['ad'], 'renk' => $t['renk']], $servis->tanimlar()));
                echo json_encode(['success' => true, 'durumlar' => $durumlar, 'satirlar' => $satirlar], JSON_UNESCAPED_UNICODE);
                exit;

            // ── Onay talepleri (server-side, iki aşamalı)
            case 'talepler':
                [$bas, $bit] = tarihAraligi();
                [$ks, $kp] = kapsam('t.SantralDurumOnayTalepleri_Kullanici_id', $permissions, $kid, $benimBirim);
                $f = [$ks, 't.OlusturmaTarihi >= ?', 't.OlusturmaTarihi < ?'];
                $fp = array_merge($kp, [$bas, $bit]);
                if (($v = (int)($_POST['kullanici_id'] ?? 0)) > 0) { $f[] = 't.SantralDurumOnayTalepleri_Kullanici_id = ?'; $fp[] = $v; }
                if (($v = (int)($_POST['durum_id'] ?? 0)) > 0)     { $f[] = 't.SantralDurumOnayTalepleri_Durum_ID = ?';     $fp[] = $v; }
                $sonuc = (string)($_POST['sonuc'] ?? '');
                if (in_array($sonuc, ['bekliyor', 'onay', 'red', 'iptal', 'zamanasimi'], true)) { $f[] = 't.SantralDurumOnayTalepleri_Sonuc = ?'; $fp[] = $sonuc; }
                $where = implode(' AND ', $f);

                $siralama = [0 => 'k.kullanici_ad', 1 => 't.SantralDurumOnayTalepleri_Durum_ID', 3 => 't.OlusturmaTarihi',
                             4 => 't.SantralDurumOnayTalepleri_Sonuc', 6 => 't.SantralDurumOnayTalepleri_SonucTarihi'];
                $kolon = $siralama[(int)($_POST['order'][0]['column'] ?? 3)] ?? $siralama[3];
                $yon   = strtolower($_POST['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
                $start = max(0, (int)($_POST['start'] ?? 0));
                $len   = (int)($_POST['length'] ?? 25);
                $len   = $len < 1 || $len > 500 ? 25 : $len;

                $toplam = $db->fetchOne("SELECT COUNT(*) AS n FROM dbo.SantralDurumOnayTalepleri t WHERE $ks", $kp)['n'] ?? 0;
                $filtre = $db->fetchOne("SELECT COUNT(*) AS n FROM dbo.SantralDurumOnayTalepleri t WHERE $where", $fp)['n'] ?? 0;

                $veri = $db->fetchAll("
                    WITH sayfa AS (
                        SELECT t.SantralDurumOnayTalepleri_id AS id
                        FROM dbo.SantralDurumOnayTalepleri t
                        LEFT JOIN dbo.Kullanicilar k ON k.kullanici_id = t.SantralDurumOnayTalepleri_Kullanici_id
                        WHERE $where
                        ORDER BY $kolon $yon, t.SantralDurumOnayTalepleri_id DESC
                        OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                    )
                    SELECT t.SantralDurumOnayTalepleri_id AS id,
                           LTRIM(RTRIM(ISNULL(k.kullanici_ad,'') + ' ' + ISNULL(k.kullanici_soyad,''))) AS temsilci,
                           d.SantralTemsilciDurumlari_Ad AS durum, d.SantralTemsilciDurumlari_Renk AS renk,
                           t.SantralDurumOnayTalepleri_Aciklama AS aciklama,
                           CONVERT(VARCHAR(19), t.OlusturmaTarihi, 120) AS talep_tarihi,
                           t.SantralDurumOnayTalepleri_Sonuc AS sonuc,
                           LTRIM(RTRIM(ISNULL(o.kullanici_ad,'') + ' ' + ISNULL(o.kullanici_soyad,''))) AS karar_veren,
                           CONVERT(VARCHAR(19), t.SantralDurumOnayTalepleri_SonucTarihi, 120) AS karar_tarihi,
                           DATEDIFF(SECOND, t.OlusturmaTarihi, t.SantralDurumOnayTalepleri_SonucTarihi) AS karar_sn,
                           t.SantralDurumOnayTalepleri_SonucNotu AS sonuc_notu
                    FROM sayfa s
                    INNER JOIN dbo.SantralDurumOnayTalepleri t ON t.SantralDurumOnayTalepleri_id = s.id
                    LEFT JOIN dbo.Kullanicilar k ON k.kullanici_id = t.SantralDurumOnayTalepleri_Kullanici_id
                    LEFT JOIN dbo.Kullanicilar o ON o.kullanici_id = t.SantralDurumOnayTalepleri_Onaylayan_id
                    LEFT JOIN dbo.SantralTemsilciDurumlari d ON d.SantralTemsilciDurumlari_id = t.SantralDurumOnayTalepleri_Durum_ID
                    ORDER BY $kolon $yon, t.SantralDurumOnayTalepleri_id DESC
                ", array_merge($fp, [$start, $len]));

                echo json_encode([
                    'draw' => (int)($_POST['draw'] ?? 0), 'recordsTotal' => (int)$toplam,
                    'recordsFiltered' => (int)$filtre, 'data' => $veri,
                ], JSON_UNESCAPED_UNICODE);
                exit;

            // ── Onay / red (yetki servis içinde kontrol edilir)
            case 'karar':
                $servis->karar((int)($_POST['talep_id'] ?? 0), $kid, $departman, ($_POST['onay'] ?? '') === '1', $_POST['not'] ?? null);
                echo json_encode(['success' => true, 'message' => ($_POST['onay'] ?? '') === '1' ? 'Talep onaylandı.' : 'Talep reddedildi.'], JSON_UNESCAPED_UNICODE);
                exit;

            // ── Durum tanımları
            case 'tanim_list':
                $veri = $db->fetchAll("
                    SELECT d.SantralTemsilciDurumlari_id AS id, d.SantralTemsilciDurumlari_Kod AS kod, d.SantralTemsilciDurumlari_Ad AS ad,
                           d.SantralTemsilciDurumlari_Renk AS renk, d.SantralTemsilciDurumlari_Ikon AS ikon,
                           d.SantralTemsilciDurumlari_SistemDurumu AS sistem, d.SantralTemsilciDurumlari_CagriAlir AS cagri_alir,
                           d.SantralTemsilciDurumlari_KuyrukBeklet AS kuyruk_beklet,
                           d.SantralTemsilciDurumlari_AzamiSureDk AS azami_dk, d.SantralTemsilciDurumlari_GunlukLimitDk AS gunluk_dk,
                           dp.departman_adi AS onay_departman, d.SantralTemsilciDurumlari_Sira AS sira, d.Durum AS aktif,
                           " . ($otoKolon
                               ? "d.SantralTemsilciDurumlari_HareketsizDk AS hareketsiz_dk,
                                  (SELECT h.SantralTemsilciDurumlari_Ad FROM dbo.SantralTemsilciDurumlari h WHERE h.SantralTemsilciDurumlari_id = d.SantralTemsilciDurumlari_HareketsizHedef_ID) AS hareketsiz_hedef,
                                  (SELECT h.SantralTemsilciDurumlari_Ad FROM dbo.SantralTemsilciDurumlari h WHERE h.SantralTemsilciDurumlari_id = d.SantralTemsilciDurumlari_KilitHedef_ID) AS kilit_hedef,"
                               : "NULL AS hareketsiz_dk, NULL AS hareketsiz_hedef, NULL AS kilit_hedef,") . "
                           (SELECT COUNT(*) FROM dbo.SantralTemsilciDurumGecmisi g WHERE g.SantralTemsilciDurumGecmisi_Durum_ID = d.SantralTemsilciDurumlari_id) AS kullanim
                    FROM dbo.SantralTemsilciDurumlari d
                    LEFT JOIN dbo.Kullanici_Departmanlar dp ON dp.departman_id = d.SantralTemsilciDurumlari_OnaylayanDepartman_ID
                    ORDER BY d.SantralTemsilciDurumlari_Sira, d.SantralTemsilciDurumlari_id
                ");
                foreach ($veri as &$v) $v['korunan'] = in_array($v['kod'], SantralTemsilciDurum::SISTEM_KODLARI, true);
                unset($v);
                echo json_encode(['success' => true, 'data' => $veri], JSON_UNESCAPED_UNICODE);
                exit;

            case 'tanim_get':
                $r = $db->fetchOne("SELECT * FROM dbo.SantralTemsilciDurumlari WHERE SantralTemsilciDurumlari_id = ?", [(int)($_POST['id'] ?? 0)]);
                if (!$r) throw new InvalidArgumentException('Kayıt bulunamadı.');
                $r['korunan'] = in_array($r['SantralTemsilciDurumlari_Kod'], SantralTemsilciDurum::SISTEM_KODLARI, true);
                echo json_encode(['success' => true, 'data' => $r], JSON_UNESCAPED_UNICODE);
                exit;

            case 'tanim_save':
                $id = (int)($_POST['id'] ?? 0);
                if ($id > 0 && !$permissions['can_edit']) throw new RuntimeException('Düzenleme yetkiniz yok.');
                if ($id === 0 && !$permissions['can_add']) throw new RuntimeException('Ekleme yetkiniz yok.');

                $eski = $id > 0 ? $db->fetchOne("SELECT * FROM dbo.SantralTemsilciDurumlari WHERE SantralTemsilciDurumlari_id = ?", [$id]) : null;
                if ($id > 0 && !$eski) throw new InvalidArgumentException('Kayıt bulunamadı.');
                $korunan = $eski && in_array($eski['SantralTemsilciDurumlari_Kod'], SantralTemsilciDurum::SISTEM_KODLARI, true);

                $kod = $korunan ? $eski['SantralTemsilciDurumlari_Kod'] : strtolower(trim((string)($_POST['kod'] ?? '')));
                if (!preg_match('/^[a-z][a-z0-9_]{1,29}$/', $kod)) throw new InvalidArgumentException('Kod: küçük harf, rakam ve _ (2-30 karakter), harfle başlamalı.');
                $cakisan = $db->fetchOne("SELECT 1 AS var FROM dbo.SantralTemsilciDurumlari WHERE SantralTemsilciDurumlari_Kod = ? AND SantralTemsilciDurumlari_id <> ?", [$kod, $id]);
                if ($cakisan) throw new InvalidArgumentException('Bu kod başka bir durumda kullanılıyor.');

                $ad = trim((string)($_POST['ad'] ?? ''));
                if ($ad === '' || mb_strlen($ad) > 50) throw new InvalidArgumentException('Ad zorunlu (en fazla 50 karakter).');
                $renk = (string)($_POST['renk'] ?? 'secondary');
                if (!isset($RENKLER[$renk])) $renk = 'secondary';
                $ikon = trim((string)($_POST['ikon'] ?? ''));
                if ($ikon !== '' && !preg_match('/^bi-[a-z0-9-]{1,45}$/', $ikon)) throw new InvalidArgumentException('İkon "bi-..." biçiminde olmalı.');
                $sayi = function ($a) { $v = trim((string)($_POST[$a] ?? '')); return $v === '' ? null : max(1, (int)$v); };
                $onayDep = (int)($_POST['onay_departman'] ?? 0);
                if ($onayDep && !in_array($onayDep, array_map('intval', array_column($departmanlar, 'id')), true)) $onayDep = 0;

                $sistem    = $korunan ? (int)$eski['SantralTemsilciDurumlari_SistemDurumu'] : 0;
                $cagriAlir = $korunan ? (int)$eski['SantralTemsilciDurumlari_CagriAlir'] : (!empty($_POST['cagri_alir']) ? 1 : 0);
                // Sistem durumuna ve Hazır'a onay bağlanmaz (telefon penceresi doğrudan geçirir)
                if ($korunan) $onayDep = 0;

                $veri = [
                    'SantralTemsilciDurumlari_Kod'                   => $kod,
                    'SantralTemsilciDurumlari_Ad'                    => $ad,
                    'SantralTemsilciDurumlari_Renk'                  => $renk,
                    'SantralTemsilciDurumlari_Ikon'                  => $ikon !== '' ? $ikon : null,
                    'SantralTemsilciDurumlari_SistemDurumu'          => $sistem,
                    'SantralTemsilciDurumlari_CagriAlir'             => $cagriAlir,
                    'SantralTemsilciDurumlari_KuyrukBeklet'          => $cagriAlir ? 0 : (!empty($_POST['kuyruk_beklet']) ? 1 : 0),
                    'SantralTemsilciDurumlari_AzamiSureDk'           => $sayi('azami_dk'),
                    'SantralTemsilciDurumlari_GunlukLimitDk'         => $korunan ? null : $sayi('gunluk_dk'),
                    'SantralTemsilciDurumlari_OnaylayanDepartman_ID' => $onayDep ?: null,
                    'SantralTemsilciDurumlari_Sira'                  => (int)($_POST['sira'] ?? 0),
                    'Durum'                                          => $korunan ? 1 : (!empty($_POST['aktif']) ? 1 : 0),
                ];
                // Otomatik geçiş kuralı (bu durumdayken): X dk hareketsizlik → hedef, ekran kilidi → hedef.
                // Kaynak: Hazır ya da elle seçilen durum; hedef: elle seçilen aktif durum, kendisi olamaz.
                if ($otoKolon) {
                    $otoKaynak = $kod === 'hazir' || !$sistem;
                    $hedefIdler = array_map(fn($t) => (int)$t['id'], $otoHedefler);
                    $hedefAl = function (string $alan) use ($hedefIdler, $id) {
                        $v = (int)($_POST[$alan] ?? 0);
                        if (!$v) return null;
                        if (!in_array($v, $hedefIdler, true)) throw new InvalidArgumentException('Otomatik geçiş hedefi elle seçilen, aktif bir durum olmalı.');
                        if ($v === $id) throw new InvalidArgumentException('Bir durum otomatik olarak kendisine geçemez.');
                        return $v;
                    };
                    $hDk    = $otoKaynak ? $sayi('hareketsiz_dk') : null;
                    $hHedef = $otoKaynak ? $hedefAl('hareketsiz_hedef') : null;
                    $kHedef = $otoKaynak ? $hedefAl('kilit_hedef') : null;
                    if (($hDk === null) !== ($hHedef === null)) {
                        throw new InvalidArgumentException('Hareketsizlik kuralı için hem süre (dk) hem geçilecek durum seçilmeli.');
                    }
                    $veri['SantralTemsilciDurumlari_HareketsizDk']       = $hDk !== null ? min(240, $hDk) : null;
                    $veri['SantralTemsilciDurumlari_HareketsizHedef_ID'] = $hHedef;
                    $veri['SantralTemsilciDurumlari_KilitHedef_ID']      = $kHedef;
                }
                if ($id > 0) {
                    $set = []; $p = [];
                    foreach ($veri as $k => $v) { $set[] = "$k = ?"; $p[] = $v; }
                    $p[] = $kid; $p[] = $id;
                    $db->execute("UPDATE dbo.SantralTemsilciDurumlari SET " . implode(', ', $set) . ", GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE() WHERE SantralTemsilciDurumlari_id = ?", $p);
                } else {
                    $id = (int)$db->insert('dbo.SantralTemsilciDurumlari', $veri + ['OlusturanKullanici' => $kid]);
                }
                echo json_encode(['success' => true, 'message' => 'Durum kaydedildi.'], JSON_UNESCAPED_UNICODE);
                exit;

            case 'tanim_sil':
                if (!$permissions['can_delete']) throw new RuntimeException('Silme yetkiniz yok.');
                $id = (int)($_POST['id'] ?? 0);
                $r = $db->fetchOne("SELECT SantralTemsilciDurumlari_Kod AS kod FROM dbo.SantralTemsilciDurumlari WHERE SantralTemsilciDurumlari_id = ?", [$id]);
                if (!$r) throw new InvalidArgumentException('Kayıt bulunamadı.');
                if (in_array($r['kod'], SantralTemsilciDurum::SISTEM_KODLARI, true)) throw new InvalidArgumentException('Sistem durumu silinemez.');
                $kullanim = $db->fetchOne("
                    SELECT (SELECT COUNT(*) FROM dbo.SantralTemsilciDurumGecmisi WHERE SantralTemsilciDurumGecmisi_Durum_ID = ?)
                         + (SELECT COUNT(*) FROM dbo.SantralDurumOnayTalepleri WHERE SantralDurumOnayTalepleri_Durum_ID = ?) AS n
                ", [$id, $id]);
                if ((int)($kullanim['n'] ?? 0) > 0) throw new InvalidArgumentException('Kullanılmış durum silinemez; pasif yapın.');
                $db->execute("DELETE FROM dbo.SantralTemsilciDurumlari WHERE SantralTemsilciDurumlari_id = ?", [$id]);
                echo json_encode(['success' => true, 'message' => 'Durum silindi.'], JSON_UNESCAPED_UNICODE);
                exit;

            default:
                throw new InvalidArgumentException('Geçersiz işlem.');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[temsilci-durumlari] ' . $action . ': ' . $e->getMessage());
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

    <style>
        .temsilci-kart { border-left: 5px solid var(--bs-secondary); transition: box-shadow .2s; }
        .temsilci-kart.asim { box-shadow: 0 0 0 2px var(--bs-danger); }
        .temsilci-kart .sure { font-variant-numeric: tabular-nums; font-size: 1.15rem; font-weight: 700; }
        .temsilci-kart.cevrimdisi { opacity: .6; }
        .talep-kart { border-left: 5px solid var(--bs-warning); }
        .ozet-tablo td, .ozet-tablo th { white-space: nowrap; font-variant-numeric: tabular-nums; }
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

                <!-- InfoBox'lar (canlı) -->
                <div class="row mb-3">
                    <?php foreach ([
                        ['stat-cevrimici', 'text-bg-primary',   'bi-headset',          'Çevrimiçi'],
                        ['stat-hazir',     'text-bg-success',   'bi-check-circle',     'Hazır'],
                        ['stat-cagrida',   'text-bg-info',      'bi-telephone',        'Çağrıda / Çalıyor'],
                        ['stat-dispo',     'text-bg-secondary', 'bi-journal-check',    'Dispo'],
                        ['stat-mola',      'text-bg-warning',   'bi-cup-hot',          'Molada / Çağrısız'],
                        ['stat-talep',     'text-bg-danger',    'bi-person-exclamation','Bekleyen Onay'],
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

                <ul class="nav nav-tabs" id="anaTab" role="tablist">
                    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-canli" type="button"><i class="bi bi-broadcast"></i> Canlı Panel</button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-gecmis" type="button" id="tabGecmisBtn"><i class="bi bi-clock-history"></i> Durum Geçmişi</button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-talep" type="button" id="tabTalepBtn"><i class="bi bi-person-check"></i> Onay Talepleri</button></li>
                    <?php if ($permissions['can_edit'] || $permissions['can_add']): ?>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-tanim" type="button" id="tabTanimBtn"><i class="bi bi-sliders"></i> Durum Tanımları</button></li>
                    <?php endif; ?>
                    <?php if ($permissions['can_edit']): ?>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-dinleme" type="button" id="tabDinlemeBtn"><i class="bi bi-headphones"></i> Dinleme Yetkileri</button></li>
                    <?php endif; ?>
                </ul>

                <div class="tab-content bg-body p-3 border border-top-0 rounded-bottom">

                    <!-- ============ CANLI PANEL ============ -->
                    <div class="tab-pane fade show active" id="tab-canli">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                            <?php if ($birimler): ?>
                            <div style="min-width:220px">
                                <select class="form-select" id="canliBirim">
                                    <option value="">Tüm birimler</option>
                                    <?php foreach ($birimler as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['ad']) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                            <div class="form-check form-switch ms-1">
                                <input class="form-check-input" type="checkbox" role="switch" id="canliCevrimdisi" value="1">
                                <label class="form-check-label" for="canliCevrimdisi">Çevrimdışıları göster</label>
                            </div>
                            <small class="text-muted ms-auto"><i class="bi bi-arrow-repeat"></i> 10 sn'de bir yenilenir · <span id="canliSaat">—</span></small>
                        </div>

                        <?php if ($onayci): ?>
                        <div id="talepAlan" class="mb-3 d-none">
                            <h6 class="text-danger"><i class="bi bi-person-exclamation"></i> Onay bekleyen talepler</h6>
                            <div class="row g-2" id="talepKartlari"></div>
                        </div>
                        <?php endif; ?>

                        <div class="row g-2" id="temsilciKartlari"></div>
                        <div class="text-muted text-center py-4 d-none" id="temsilciYok">Gösterilecek temsilci yok.</div>
                    </div>

                    <!-- ============ DURUM GEÇMİŞİ ============ -->
                    <div class="tab-pane fade" id="tab-gecmis">
                        <div class="card card-primary card-outline mb-3">
                            <div class="card-header">
                                <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                                <div class="card-tools"><button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filtreGecmis"><i class="bi bi-chevron-down"></i></button></div>
                            </div>
                            <div class="card-body collapse show" id="filtreGecmis">
                                <form id="formGecmis" class="row g-3">
                                    <div class="col-md-2"><label class="form-label">Başlangıç</label><input type="date" class="form-control" name="tarih_bas" value="<?= date('Y-m-d') ?>"></div>
                                    <div class="col-md-2"><label class="form-label">Bitiş</label><input type="date" class="form-control" name="tarih_bit" value="<?= date('Y-m-d') ?>"></div>
                                    <div class="col-md-3"><label class="form-label">Temsilci</label>
                                        <select class="form-select" name="kullanici_id"><option value="">Tümü</option>
                                            <?php foreach ($personeller as $p): ?><option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['ad']) ?></option><?php endforeach; ?>
                                        </select></div>
                                    <div class="col-md-2"><label class="form-label">Durum</label>
                                        <select class="form-select" name="durum_id"><option value="">Tümü</option>
                                            <?php foreach ($tanimlarTum as $t): ?><option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['ad']) ?></option><?php endforeach; ?>
                                        </select></div>
                                    <?php if ($birimler): ?>
                                    <div class="col-md-3"><label class="form-label">Birim</label>
                                        <select class="form-select" name="birim_id"><option value="">Tümü</option>
                                            <?php foreach ($birimler as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['ad']) ?></option><?php endforeach; ?>
                                        </select></div>
                                    <?php endif; ?>
                                    <div class="col-12 d-flex gap-2">
                                        <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                        <button type="button" class="btn btn-secondary" id="gecmisTemizle"><i class="bi bi-x-circle"></i> Temizle</button>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <div class="card mb-3">
                            <div class="card-header"><h3 class="card-title"><i class="bi bi-table"></i> Süre özeti <small class="text-muted">(seçilen aralık, saat:dakika)</small></h3></div>
                            <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-bordered mb-0 ozet-tablo" id="ozetTablo"></table></div></div>
                        </div>

                        <div class="card">
                            <div class="card-header"><h3 class="card-title">Durum geçişleri</h3></div>
                            <div class="card-body">
                                <table id="gecmisTable" class="table table-bordered table-striped table-hover w-100">
                                    <thead><tr><th>Temsilci</th><th>Durum</th><th>Başlangıç</th><th>Bitiş</th><th>Süre</th><th>Açıklama</th><th>Onaylayan</th></tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- ============ ONAY TALEPLERİ ============ -->
                    <div class="tab-pane fade" id="tab-talep">
                        <div class="card card-warning card-outline mb-3">
                            <div class="card-header">
                                <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                                <div class="card-tools"><button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filtreTalep"><i class="bi bi-chevron-down"></i></button></div>
                            </div>
                            <div class="card-body collapse show" id="filtreTalep">
                                <form id="formTalep" class="row g-3">
                                    <div class="col-md-2"><label class="form-label">Başlangıç</label><input type="date" class="form-control" name="tarih_bas" value="<?= date('Y-m-d', strtotime('-6 days')) ?>"></div>
                                    <div class="col-md-2"><label class="form-label">Bitiş</label><input type="date" class="form-control" name="tarih_bit" value="<?= date('Y-m-d') ?>"></div>
                                    <div class="col-md-3"><label class="form-label">Temsilci</label>
                                        <select class="form-select" name="kullanici_id"><option value="">Tümü</option>
                                            <?php foreach ($personeller as $p): ?><option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['ad']) ?></option><?php endforeach; ?>
                                        </select></div>
                                    <div class="col-md-2"><label class="form-label">Durum</label>
                                        <select class="form-select" name="durum_id"><option value="">Tümü</option>
                                            <?php foreach ($tanimlarTum as $t): ?><option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['ad']) ?></option><?php endforeach; ?>
                                        </select></div>
                                    <div class="col-md-3"><label class="form-label">Sonuç</label>
                                        <select class="form-select" name="sonuc"><option value="">Tümü</option>
                                            <option value="bekliyor">Bekliyor</option><option value="onay">Onaylandı</option>
                                            <option value="red">Reddedildi</option><option value="iptal">İptal (temsilci)</option>
                                        </select></div>
                                    <div class="col-12 d-flex gap-2">
                                        <button type="submit" class="btn btn-warning"><i class="bi bi-search"></i> Filtrele</button>
                                        <button type="button" class="btn btn-secondary" id="talepTemizle"><i class="bi bi-x-circle"></i> Temizle</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                        <div class="card">
                            <div class="card-header"><h3 class="card-title">Onay talepleri</h3></div>
                            <div class="card-body">
                                <table id="talepTable" class="table table-bordered table-striped table-hover w-100">
                                    <thead><tr><th>Temsilci</th><th>İstenen Durum</th><th>Temsilci Notu</th><th>Talep</th><th>Sonuç</th><th>Karar Veren</th><th>Karar Zamanı</th><th>Gerekçe</th></tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <?php if ($permissions['can_edit'] || $permissions['can_add']): ?>
                    <!-- ============ DURUM TANIMLARI ============ -->
                    <div class="tab-pane fade" id="tab-tanim">
                        <div class="alert alert-info py-2 mb-3 small">
                            <ul class="mb-0">
                                <li><strong>Sistem durumları</strong> (Hazır, Çalıyor, Çağrıda, Dispo, Cevapsız kaldı, Çevrimdışı) telefon penceresi tarafından otomatik verilir; yalnız ad, renk, ikon, azami süre ve sıra değiştirilebilir.</li>
                                <li><strong>Onaylayan departman</strong> seçilen durumda temsilci talep açar; talebi kendi birimindeki o departmandan biri (yoksa admin) onaylar.</li>
                                <li><strong>Azami süre</strong> aşılınca telefon penceresinde ve canlı panelde uyarı çıkar; <strong>günlük limit</strong> talepte liderin önünde görünür.</li>
                                <li><strong>Kuyrukta beklet</strong> çağrı dağıtım (ACD) kuyruğu kurulunca etkinleşir: bu durumdaki temsilciye kuyruk çağrı yönlendirmez.</li>
                                <li>Kullanılmış durum silinemez; pasif yapın.</li>
                            </ul>
                        </div>
                        <div class="card">
                            <div class="card-header">
                                <h3 class="card-title">Durum tanımları</h3>
                                <div class="card-tools">
                                    <?php if ($permissions['can_add']): ?>
                                    <button type="button" class="btn btn-primary btn-sm" onclick="tanimAc(0)"><i class="bi bi-plus-circle"></i> Yeni Durum</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="card-body">
                                <table id="tanimTable" class="table table-bordered table-striped table-hover w-100">
                                    <thead><tr>
                                        <th style="width:60px">Sıra</th><th>Durum</th><th>Kod</th>
                                        <th class="text-center">Çağrı Alır</th><th class="text-center">Kuyrukta Beklet</th>
                                        <th>Azami Süre</th><th>Günlük Limit</th><th>Onaylayan</th>
                                        <th class="text-center">Aktif</th><th class="text-end">Kullanım</th><th style="width:90px">İşlemler</th>
                                    </tr></thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($permissions['can_edit']): ?>
                    <!-- ============ DİNLEME YETKİLERİ ============ -->
                    <div class="tab-pane fade" id="tab-dinleme">
                        <div class="alert alert-info py-2 mb-3 small">
                            <ul class="mb-0">
                                <li><strong>Dinle:</strong> görüşmeyi sessizce dinler; temsilci de müşteri de duymaz.</li>
                                <li><strong>Fısılda:</strong> yalnız temsilciye konuşur; müşteri duymaz. <strong>Katıl:</strong> görüşmeye üçüncü kişi olarak katılır; herkes duyar.</li>
                                <li><strong>Tüm birimler</strong> kapalıysa yalnız kendi birimindeki temsilcileri dinler. Dinleme yetkisi olan kullanıcı Canlı Panel'de bu temsilcileri görür.</li>
                                <li>Üç mod da açıksa dinleme sırasında telefon penceresinden modlar arasında anında geçilir; kısmi yetkide mod değişimi dinlemeyi 2-3 sn'de yeniden başlatır.</li>
                                <li>Admin her zaman tüm yetkilere sahiptir. Kullanıcının bu sayfayı açabilmesi için sayfa yetkisi de verilmiş olmalıdır.</li>
                            </ul>
                        </div>
                        <div class="card">
                            <div class="card-header"><h3 class="card-title">Departman bazında dinleme yetkileri <small class="text-muted">(değişiklik anında kaydedilir)</small></h3></div>
                            <div class="card-body p-0">
                                <table class="table table-bordered table-striped table-hover mb-0" id="dinlemeTable">
                                    <thead><tr>
                                        <th>Departman</th><th class="text-center">Dinle</th><th class="text-center">Fısılda</th>
                                        <th class="text-center">Katıl</th><th class="text-center">Tüm birimler</th>
                                    </tr></thead>
                                    <tbody><tr><td colspan="5" class="text-center text-muted py-3">Yükleniyor…</td></tr></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                </div>
            </div>
        </div>
    </main>

    <?php include __DIR__ . '/../includes/footer.php'; ?>
</div>

<!-- Durum tanımı modal -->
<div class="modal fade" id="tanimModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="tanimModalBaslik">Durum</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="tanimForm">
                <div class="modal-body">
                    <input type="hidden" name="id" id="t_id">
                    <div class="alert alert-secondary py-1 small d-none" id="t_korunanUyari"><i class="bi bi-lock"></i> Sistem durumu: kod, çağrı alma ve onay ayarları değiştirilemez.</div>
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="t_ad">Ad <span class="text-danger">*</span><?= $bilgi('Telefon penceresinde, canlı panelde ve raporlarda görünen ad (ör. Mola - Yemek).') ?></label><input type="text" class="form-control" id="t_ad" name="ad" maxlength="50" required></div>
                        <div class="col-md-6"><label class="form-label" for="t_kod">Kod <span class="text-danger">*</span><?= $bilgi('Sistemin durumu tanıdığı benzersiz anahtar: küçük harf, rakam ve alt çizgi (ör. mola_yemek). Geçmiş kayıtlar ve otomatik kurallar bu koda bağlıdır; kaydettikten sonra değiştirmeyin. Sistem durumlarında değiştirilemez.') ?></label><input type="text" class="form-control font-monospace" id="t_kod" name="kod" maxlength="30" pattern="[a-z][a-z0-9_]{1,29}" placeholder="mola_sigara" required></div>
                        <div class="col-md-4"><label class="form-label" for="t_renk">Renk<?= $bilgi('Durum rozetinin rengi; telefon penceresi, canlı panel ve durum geçmişinde bu renkle görünür.') ?></label>
                            <select class="form-select" id="t_renk" name="renk">
                                <?php foreach ($RENKLER as $k => $a): ?><option value="<?= $k ?>"><?= $a ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-4"><label class="form-label" for="t_ikon">İkon <small class="text-muted">(bootstrap-icons)</small><?= $bilgi('Bootstrap Icons adı (ör. bi-cup-hot-fill); icons.getbootstrap.com adresinden seçilir. Boşsa rozet ikonsuz görünür.') ?></label><input type="text" class="form-control font-monospace" id="t_ikon" name="ikon" placeholder="bi-cup-hot-fill"></div>
                        <div class="col-md-4"><label class="form-label">Önizleme</label><div><span class="badge fs-6" id="t_onizleme">—</span></div></div>
                        <div class="col-md-4"><label class="form-label" for="t_azami">Azami süre (dk)<?= $bilgi('Temsilci bu durumda tek seferde en fazla kaç dakika kalmalı. Aşılınca telefon penceresinde ve canlı panelde uyarı çıkar; durum kendiliğinden değişmez. Boş = sınırsız.') ?></label><input type="number" min="1" class="form-control" id="t_azami" name="azami_dk" placeholder="Sınırsız"></div>
                        <div class="col-md-4"><label class="form-label" for="t_gunluk">Günlük limit (dk)<?= $bilgi('Bir temsilcinin bu durumda gün içinde toplam kaç dakika kalabileceği. Onay talebinde bugünkü kullanımla birlikte liderin önünde görünür. Boş = sınırsız.') ?></label><input type="number" min="1" class="form-control" id="t_gunluk" name="gunluk_dk" placeholder="Sınırsız"></div>
                        <div class="col-md-4"><label class="form-label" for="t_sira">Sıra<?= $bilgi('Telefon penceresindeki durum listesinde ve tablolarda görünme sırası; küçük sayı üstte.') ?></label><input type="number" class="form-control" id="t_sira" name="sira" value="0"></div>
                        <div class="col-md-6"><label class="form-label" for="t_onay">Onaylayan departman<?= $bilgi('Seçilirse temsilci bu duruma doğrudan geçemez, talep açar; talebi kendi birimindeki bu departmandan biri (yoksa admin) onaylar. Onay gerekmez = temsilci hemen geçer.') ?></label>
                            <select class="form-select" id="t_onay" name="onay_departman">
                                <option value="">Onay gerekmez</option>
                                <?php foreach ($departmanlar as $dp): ?><option value="<?= (int)$dp['id'] ?>"><?= htmlspecialchars($dp['ad']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-md-6 d-flex flex-column justify-content-end gap-1">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="t_cagri" name="cagri_alir" value="1"><label class="form-check-label" for="t_cagri">Çağrı alır<?= $bilgi('Açıksa bu durumdaki temsilcinin telefonu doğrudan gelen çağrıları alır ve temsilci arama yapabilir. Kapalıysa gelen çağrı meşgul döner (Cevapsız Gelen Çağrı olarak yazılır) ve arama yapılamaz.') ?></label></div>
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="t_beklet" name="kuyruk_beklet" value="1"><label class="form-check-label" for="t_beklet">Kuyrukta beklet<?= $bilgi('Açıksa temsilci bu durumdayken gelen arama gruplarının kuyrukları ona çağrı vermez (mola, Dispo gibi). Çağrı alan bir duruma geçince otomatik açılır.') ?></label></div>
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="t_aktif" name="aktif" value="1" checked><label class="form-check-label" for="t_aktif">Aktif<?= $bilgi('Pasif durum telefon penceresindeki listede görünmez ve seçilemez; geçmiş kayıtlar korunur.') ?></label></div>
                        </div>
                        <?php if ($otoKolon): ?>
                        <!-- Otomatik geçiş kuralı: temsilci BU durumdayken bilgisayar başında değilse (Hazır ve elle seçilen durumlarda) -->
                        <div class="col-12" id="t_otoAlan">
                            <div class="border rounded p-2 bg-body-tertiary">
                                <div class="small fw-semibold mb-2"><i class="bi bi-robot"></i> Otomatik geçiş — temsilci bu durumdayken bilgisayar başında değilse</div>
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-3"><label class="form-label small mb-0" for="t_hareketsiz">Hareketsiz kalırsa (dk)<?= $bilgi('Temsilci bu durumdayken fare ve klavye bu kadar dakika kullanılmazsa seçilen duruma otomatik geçilir. Geçeceği durum ile birlikte doldurulmalı. Boş = kapalı.') ?></label>
                                        <input type="number" min="1" max="240" class="form-control form-control-sm" id="t_hareketsiz" name="hareketsiz_dk" placeholder="Kapalı"></div>
                                    <div class="col-md-4"><label class="form-label small mb-0" for="t_hareketsizHedef">→ Geçeceği durum<?= $bilgi('Hareketsizlik süresi dolunca geçilecek durum (yalnız elle seçilen, aktif durumlar). Temsilci bilgisayar başına dönünce otomatik geçişten önceki durumuna alınır.') ?></label>
                                        <select class="form-select form-select-sm" id="t_hareketsizHedef" name="hareketsiz_hedef">
                                            <option value="">— Kapalı —</option>
                                            <?php foreach ($otoHedefler as $h): ?><option value="<?= (int)$h['id'] ?>"><?= htmlspecialchars($h['ad']) ?></option><?php endforeach; ?>
                                        </select></div>
                                    <div class="col-md-5"><label class="form-label small mb-0" for="t_kilitHedef"><i class="bi bi-lock"></i> Ekran kilitlenirse hemen →<?= $bilgi('Temsilci ekranı kilitlediğinde (Win+L) beklemeden geçilecek durum. Kilit açılınca önceki duruma dönülür. Temsilcinin Telefonu Başlat sırasında tarayıcı iznini vermesi gerekir.') ?></label>
                                        <select class="form-select form-select-sm" id="t_kilitHedef" name="kilit_hedef">
                                            <option value="">— Kapalı —</option>
                                            <?php foreach ($otoHedefler as $h): ?><option value="<?= (int)$h['id'] ?>"><?= htmlspecialchars($h['ad']) ?></option><?php endforeach; ?>
                                        </select></div>
                                </div>
                                <div class="small text-muted mt-1">
                                    Görüşme / Dispo sırasında geçilmez. Geçilen durumun da kuralı varsa zincirlenir (Hazır → 5 dk → Mola - Kişisel → 30 dk → Mola - Yemek).
                                    Bilgisayar başına dönülünce otomatik geçişten önceki duruma dönülür. Bilgisayar geneli algılama için temsilci "Telefonu Başlat"ta
                                    tarayıcı iznini vermelidir; yoksa yalnız panel sekmelerindeki hareket izlenir.
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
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
    const SONUC = {
        bekliyor: ['Bekliyor', 'warning'], onay: ['Onaylandı', 'success'], red: ['Reddedildi', 'danger'],
        iptal: ['İptal', 'secondary'], zamanasimi: ['Zaman aşımı', 'secondary']
    };
    const DT_DIL = { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' };
    // Canlı dinleme: kullanıcının izinli modları (SantralDinlemeYetkileri)
    const DINLEME_IKON = { dinle: 'bi-headphones', fisilda: 'bi-chat-left-dots', katil: 'bi-people' };
    const DINLEME_AD = <?= json_encode(SantralDinlemeServisi::MOD_ADLARI, JSON_UNESCAPED_UNICODE) ?>;
    const DINLEME_MODLAR = <?= json_encode($dinlemeYetki['modlar']) ?>;

    function esc(s) { return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
    function sureMetni(sn) {
        if (sn === null || sn === undefined) return '—';
        sn = Math.max(0, parseInt(sn, 10) || 0);
        const h = Math.floor(sn / 3600), m = Math.floor(sn % 3600 / 60), s = sn % 60;
        return (h ? h + ':' : '') + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
    }
    function dkMetni(sn) { const dk = Math.round((sn || 0) / 60); return Math.floor(dk / 60) + ':' + String(dk % 60).padStart(2, '0'); }
    function tarihMetni(t) { return t ? t.replace(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2}):\d{2}$/, '$3.$2.$1 $4') : '—'; }
    function rozet(ad, renk, ikon) { return `<span class="badge text-bg-${esc(renk || 'secondary')}">${ikon ? `<i class="bi ${esc(ikon)} me-1"></i>` : ''}${esc(ad)}</span>`; }
    function formVeri(sel) { const o = {}; $(sel).serializeArray().forEach(x => { o[x.name] = x.value; }); return o; }

    // ─── Canlı panel ─────────────────────────────────────────────────────────
    let canliVeri = { temsilciler: [], talepler: [] }, canliAlindi = 0;

    function canliYukle() {
        $.post('', { action: 'canli', birim_id: $('#canliBirim').val() || '' }, function (r) {
            if (!r.success) { showToast(r.message || 'Canlı veri alınamadı', 'error'); return; }
            canliVeri = r; canliAlindi = Date.now();
            $('#canliSaat').text(new Date().toLocaleTimeString('tr-TR'));
            canliCiz();
        }, 'json');
    }

    function canliCiz() {
        const gecen = Math.floor((Date.now() - canliAlindi) / 1000);
        const t = canliVeri.temsilciler || [];
        const say = k => t.filter(k).length;
        $('#stat-cevrimici').text(say(x => x.kod !== 'cevrimdisi'));
        $('#stat-hazir').text(say(x => x.kod === 'hazir'));
        $('#stat-cagrida').text(say(x => x.kod === 'cagrida' || x.kod === 'caliyor'));
        $('#stat-dispo').text(say(x => x.kod === 'dispo'));
        $('#stat-mola').text(say(x => !x.sistem && !x.cagri_alir));
        $('#stat-talep').text((canliVeri.talepler || []).length);

        const cevrimdisiGoster = $('#canliCevrimdisi').is(':checked');
        const liste = t.filter(x => cevrimdisiGoster || x.kod !== 'cevrimdisi');
        $('#temsilciYok').toggleClass('d-none', liste.length > 0);
        $('#temsilciKartlari').html(liste.map(x => {
            const sn = x.sure_sn === null ? null : x.sure_sn + gecen;
            const asim = x.azami_dk && sn !== null && sn > x.azami_dk * 60;
            return `<div class="col-sm-6 col-lg-4 col-xxl-3">
                <div class="card temsilci-kart h-100 mb-0 ${asim ? 'asim' : ''} ${x.kod === 'cevrimdisi' ? 'cevrimdisi' : ''}" style="border-left-color:var(--bs-${esc(x.renk)})">
                    <div class="card-body py-2">
                        <div class="d-flex justify-content-between align-items-start">
                            <div><strong>${esc(x.ad)}</strong><div class="small text-muted">${esc(x.birim || '')} · ${esc(x.dahili)}</div></div>
                            <div class="sure ${asim ? 'text-danger' : ''}" title="${asim ? 'Azami süre (' + x.azami_dk + ' dk) aşıldı' : ''}">${sureMetni(sn)}</div>
                        </div>
                        <div class="mt-1">${rozet(x.durum, x.renk, x.ikon)} ${asim ? '<span class="badge text-bg-danger"><i class="bi bi-alarm"></i> süre aşıldı</span>' : ''}</div>
                        ${x.aciklama ? `<div class="small text-muted text-truncate mt-1" title="${esc(x.aciklama)}">${esc(x.aciklama)}</div>` : ''}
                        <div class="d-flex justify-content-between align-items-center mt-1">
                            <span class="small text-muted">Bugün: <i class="bi bi-telephone"></i> ${x.cagri_dk} dk · <i class="bi bi-cup-hot"></i> ${x.mola_dk} dk</span>
                            ${x.yonet && x.kod !== 'cevrimdisi' && !['caliyor', 'cagrida', 'dispo'].includes(x.kod)
                                ? `<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1" title="Durumu değiştir" onclick="durumDegistir(${x.kid})"><i class="bi bi-arrow-left-right"></i></button>` : ''}
                            ${x.dinle && x.kod === 'cagrida'
                                ? `<span class="btn-group btn-group-sm">${DINLEME_MODLAR.map(m => `<button type="button" class="btn btn-outline-primary py-0 px-1" title="${esc(DINLEME_AD[m])}" onclick="dinle(${x.kid}, '${m}')"><i class="bi ${DINLEME_IKON[m]}"></i></button>`).join('')}</span>` : ''}
                        </div>
                    </div>
                </div></div>`;
        }).join(''));

        const talepler = canliVeri.talepler || [];
        $('#talepAlan').toggleClass('d-none', talepler.length === 0);
        $('#talepKartlari').html(talepler.map(x => `<div class="col-md-6 col-xl-4">
            <div class="card talep-kart mb-0"><div class="card-body py-2">
                <div class="d-flex justify-content-between"><strong>${esc(x.ad)}</strong><small class="text-muted">${sureMetni(x.gecen_sn + gecen)} önce</small></div>
                <div class="mt-1">${rozet(x.durum_ad, x.durum_renk, x.durum_ikon)}
                    ${x.gunluk_dk ? `<small class="ms-1 ${x.bugun_dk >= x.gunluk_dk ? 'text-danger fw-bold' : 'text-muted'}">bugün ${x.bugun_dk}/${x.gunluk_dk} dk</small>` : ''}</div>
                ${x.aciklama ? `<div class="small fst-italic text-muted mt-1">“${esc(x.aciklama)}”</div>` : ''}
                <div class="d-flex gap-2 mt-2">
                    <button class="btn btn-success btn-sm flex-fill" onclick="karar(${x.id}, true)"><i class="bi bi-check-lg"></i> Onayla</button>
                    <button class="btn btn-outline-danger btn-sm flex-fill" onclick="karar(${x.id}, false)"><i class="bi bi-x-lg"></i> Reddet</button>
                </div>
            </div></div></div>`).join(''));
    }

    /** Takım lideri: temsilcinin durumunu değiştir (onaylı durumlar dahil; temsilciye bildirim gider) */
    function durumDegistir(temsilciKid) {
        const x = (canliVeri.temsilciler || []).find(t => t.kid === temsilciKid);
        if (!x) return;
        const secenek = (canliVeri.secenekler || []).filter(s => s.kod !== x.kod)
            .map(s => `<option value="${esc(s.kod)}">${esc(s.ad)}</option>`).join('');
        Swal.fire({
            title: esc(x.ad),
            html: `<div class="text-start small mb-2">Şu an: ${rozet(x.durum, x.renk, x.ikon)}</div>
                   <select id="swDurum" class="form-select mb-2">${secenek}</select>
                   <input id="swNot" class="form-control" maxlength="200" placeholder="Temsilciye not (isteğe bağlı)">`,
            showCancelButton: true, confirmButtonText: 'Değiştir', cancelButtonText: 'Vazgeç', focusConfirm: false,
            didOpen: () => {
                const $s = $('#swDurum');
                if ($s.hasClass('select2-hidden-accessible')) $s.select2('destroy');
                $s.select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $(Swal.getPopup()) });
            },
            preConfirm: () => ({ kod: $('#swDurum').val(), not: $('#swNot').val() })
        }).then(s => {
            if (!s.isConfirmed || !s.value.kod) return;
            $.post('', { action: 'durum_degistir', temsilci: temsilciKid, kod: s.value.kod, not: s.value.not || '' }, r => {
                showToast(r.message, r.success ? 'success' : 'error');
                canliYukle();
            }, 'json');
        });
    }

    /** Canlı dinleme: panel telefonu aranır, açılınca temsilcinin görüşmesi dinletilir */
    function dinle(temsilciKid, mod) {
        $.post('', { action: 'dinle', temsilci: temsilciKid, mod: mod }, r => {
            showToast(r.message, r.success ? 'success' : 'error');
        }, 'json');
    }

    // ─── Dinleme yetkileri ───────────────────────────────────────────────────
    function dinlemeYetkiYukle() {
        $.post('', { action: 'dinleme_yetki_list' }, function (r) {
            if (!r.success) { showToast(r.message, 'error'); return; }
            const anahtar = (d, k) => `<td><div class="form-check form-switch d-flex justify-content-center">
                <input class="form-check-input dinleme-yetki" type="checkbox" role="switch" id="dy_${k}_${d.departman_id}"
                       data-departman="${d.departman_id}" data-alan="${k}" value="1" ${Number(d[k]) === 1 ? 'checked' : ''}>
                <label class="form-check-label" for="dy_${k}_${d.departman_id}"></label></div></td>`;
            $('#dinlemeTable tbody').html(r.data.map(d => `<tr data-departman="${d.departman_id}"><td>${esc(d.departman)}</td>
                ${['dinle', 'fisilda', 'katil', 'tum'].map(k => anahtar(d, k)).join('')}</tr>`).join('')
                || '<tr><td colspan="5" class="text-center text-muted py-3">Departman yok.</td></tr>');
        }, 'json');
    }
    function dinlemeYetkiKaydet(departman, el) {
        const $tr = $(`#dinlemeTable tr[data-departman="${departman}"]`);
        const v = k => $tr.find(`[data-alan="${k}"]`).is(':checked');
        // Fısılda / Katıl dinlemesiz olmaz; dinleme kapanınca diğerleri de kapanır
        if (el.dataset.alan !== 'dinle' && el.dataset.alan !== 'tum' && el.checked) $tr.find('[data-alan="dinle"]').prop('checked', true);
        if (el.dataset.alan === 'dinle' && !el.checked) $tr.find('[data-alan="fisilda"], [data-alan="katil"]').prop('checked', false);
        const veri = { action: 'dinleme_yetki_kaydet', departman_id: departman };
        ['dinle', 'fisilda', 'katil', 'tum'].forEach(k => { if (v(k)) veri[k] = '1'; });
        $.post('', veri, r => {
            showToast(r.message, r.success ? 'success' : 'error');
            if (!r.success) dinlemeYetkiYukle();
        }, 'json');
    }

    function karar(id, onay) {
        const gonder = not => $.post('', { action: 'karar', talep_id: id, onay: onay ? '1' : '0', not: not || '' }, function (r) {
            showToast(r.message, r.success ? 'success' : 'error');
            canliYukle();
            if (tablolar.talep) tablolar.talep.ajax.reload(null, false);
        }, 'json');
        if (onay) { gonder(''); return; }
        Swal.fire({ title: 'Reddetme gerekçesi', input: 'text', inputPlaceholder: 'İsteğe bağlı', showCancelButton: true,
                    confirmButtonText: 'Reddet', cancelButtonText: 'Vazgeç', confirmButtonColor: '#dc3545' })
            .then(s => { if (s.isConfirmed) gonder(s.value); });
    }

    // ─── Geçmiş + özet + talepler (server-side) ──────────────────────────────
    const tablolar = {};
    let gecmisFiltre = formVeri('#formGecmis'), talepFiltre = formVeri('#formTalep');

    function ozetYukle() {
        $.post('', Object.assign({ action: 'ozet' }, gecmisFiltre), function (r) {
            if (!r.success) { $('#ozetTablo').html(''); return; }
            const kisiler = {}, kullanilan = new Set();
            r.satirlar.forEach(s => {
                (kisiler[s.kid] = kisiler[s.kid] || { ad: s.ad, d: {} }).d[s.durum_id] = { sn: +s.sn, adet: +s.adet };
                kullanilan.add(+s.durum_id);
            });
            const durumlar = r.durumlar.filter(d => kullanilan.has(+d.id));
            if (!durumlar.length) { $('#ozetTablo').html('<tbody><tr><td class="text-muted text-center p-3">Bu aralıkta kayıt yok.</td></tr></tbody>'); return; }
            let h = '<thead><tr><th>Temsilci</th>' + durumlar.map(d => `<th class="text-end">${rozet(d.ad, d.renk)}</th>`).join('') + '</tr></thead><tbody>';
            Object.values(kisiler).forEach(k => {
                h += `<tr><td>${esc(k.ad)}</td>` + durumlar.map(d => {
                    const v = k.d[d.id];
                    return `<td class="text-end">${v ? dkMetni(v.sn) + ` <small class="text-muted">(${v.adet})</small>` : '<span class="text-muted">—</span>'}</td>`;
                }).join('') + '</tr>';
            });
            $('#ozetTablo').html(h + '</tbody>');
        }, 'json');
    }

    function gecmisTablo() {
        if (tablolar.gecmis) { tablolar.gecmis.ajax.reload(); return; }
        tablolar.gecmis = $('#gecmisTable').DataTable({
            language: DT_DIL, serverSide: true, processing: true, dom: 'lrtip', order: [[2, 'desc']], pageLength: 25,
            ajax: { url: '', type: 'POST', data: d => Object.assign(d, { action: 'gecmis' }, gecmisFiltre) },
            columns: [
                { data: 'temsilci', render: esc },
                { data: 'durum', render: (v, t, r) => rozet(v, r.renk, r.ikon) },
                { data: 'baslangic', render: tarihMetni },
                { data: 'bitis', render: v => v ? tarihMetni(v) : '<span class="badge text-bg-light border">devam ediyor</span>' },
                { data: 'sure_sn', className: 'text-end', render: (v, t, r) => {
                    const asim = r.azami_dk && v > r.azami_dk * 60;
                    return `<span class="${asim ? 'text-danger fw-bold' : ''}">${sureMetni(v)}</span>`;
                } },
                { data: 'aciklama', orderable: false, render: v => esc(v || '') },
                { data: 'onaylayan', orderable: false, render: v => esc(v || '') }
            ]
        });
    }

    function talepTablo() {
        if (tablolar.talep) { tablolar.talep.ajax.reload(); return; }
        tablolar.talep = $('#talepTable').DataTable({
            language: DT_DIL, serverSide: true, processing: true, dom: 'lrtip', order: [[3, 'desc']], pageLength: 25,
            ajax: { url: '', type: 'POST', data: d => Object.assign(d, { action: 'talepler' }, talepFiltre) },
            columns: [
                { data: 'temsilci', render: esc },
                { data: 'durum', render: (v, t, r) => rozet(v, r.renk) },
                { data: 'aciklama', orderable: false, render: v => esc(v || '') },
                { data: 'talep_tarihi', render: tarihMetni },
                { data: 'sonuc', render: v => rozet((SONUC[v] || [v])[0], (SONUC[v] || [, 'secondary'])[1]) },
                { data: 'karar_veren', orderable: false, render: v => esc(v || '') },
                { data: 'karar_tarihi', render: (v, t, r) => v ? tarihMetni(v) + (r.karar_sn !== null ? ` <small class="text-muted">(${sureMetni(r.karar_sn)})</small>` : '') : '—' },
                { data: 'sonuc_notu', orderable: false, render: v => esc(v || '') }
            ]
        });
    }

    // ─── Durum tanımları ─────────────────────────────────────────────────────
    let tanimModal;
    function tanimYukle() {
        $.post('', { action: 'tanim_list' }, function (r) {
            if (!r.success) { showToast(r.message, 'error'); return; }
            const satirlar = r.data.map(d => [
                d.sira,
                rozet(d.ad, d.renk, d.ikon) + (d.korunan ? ' <i class="bi bi-lock text-muted" title="Sistem durumu"></i>' : '')
                + (d.hareketsiz_dk && d.hareketsiz_hedef
                    ? ` <span class="badge text-bg-light border" title="Bu durumdayken ${d.hareketsiz_dk} dk hareketsiz kalırsa"><i class="bi bi-robot"></i> ${d.hareketsiz_dk} dk → ${esc(d.hareketsiz_hedef)}</span>` : '')
                + (d.kilit_hedef
                    ? ` <span class="badge text-bg-light border" title="Bu durumdayken ekran kilitlenirse"><i class="bi bi-lock"></i> → ${esc(d.kilit_hedef)}</span>` : ''),
                `<code>${esc(d.kod)}</code>`,
                d.cagri_alir == 1 ? '<i class="bi bi-check-lg text-success"></i>' : '',
                d.kuyruk_beklet == 1 ? '<i class="bi bi-check-lg text-success"></i>' : '',
                d.azami_dk ? d.azami_dk + ' dk' : '—',
                d.gunluk_dk ? d.gunluk_dk + ' dk' : '—',
                d.onay_departman ? `<span class="badge text-bg-warning"><i class="bi bi-person-check"></i> ${esc(d.onay_departman)}</span>` : '<span class="text-muted">Gerekmez</span>',
                d.aktif == 1 ? '<span class="badge text-bg-success">Aktif</span>' : '<span class="badge text-bg-secondary">Pasif</span>',
                d.kullanim,
                (yetki.duzenle ? `<button class="btn btn-sm btn-outline-primary" onclick="tanimAc(${d.id})" title="Düzenle"><i class="bi bi-pencil"></i></button> ` : '')
                + (yetki.sil && !d.korunan && d.kullanim == 0 ? `<button class="btn btn-sm btn-outline-danger" onclick="tanimSil(${d.id})" title="Sil"><i class="bi bi-trash"></i></button>` : '')
            ]);
            if (!tablolar.tanim) {
                tablolar.tanim = $('#tanimTable').DataTable({
                    language: DT_DIL, data: satirlar, order: [[0, 'asc']], pageLength: 50,
                    columnDefs: [{ orderable: false, targets: [1, 3, 4, 7, 8, 10] }, { className: 'text-center', targets: [3, 4, 8] }, { className: 'text-end', targets: [9] }]
                });
            } else {
                tablolar.tanim.clear().rows.add(satirlar).draw(false);
            }
        }, 'json');
    }

    function onizle() {
        const ikon = $('#t_ikon').val().trim();
        $('#t_onizleme').attr('class', 'badge fs-6 text-bg-' + $('#t_renk').val())
            .html((ikon ? `<i class="bi ${esc(ikon)} me-1"></i>` : '') + esc($('#t_ad').val() || 'Önizleme'));
    }
    function korunanUI(korunan) {
        $('#t_kod').prop('readonly', korunan);
        $('#t_cagri, #t_aktif').prop('disabled', korunan);
        $('#t_onay').prop('disabled', korunan).trigger('change.select2');
        $('#t_gunluk').prop('disabled', korunan);
        $('#t_korunanUyari').toggleClass('d-none', !korunan);
        otoAlanUI();
    }
    /** Otomatik mola yalnız elle seçilen, çağrı almayan durumda ayarlanabilir */
    /** Otomatik geçiş kuralı kaynak olarak yalnız Hazır ve elle seçilen durumlarda tanımlanır */
    function otoAlanUI() {
        const sistem = $('#t_kod').prop('readonly') && $('#t_kod').val() !== 'hazir';
        $('#t_otoAlan').toggleClass('d-none', sistem);
        // Kendisini hedef olarak seçemez
        const id = String($('#t_id').val() || '');
        $('#t_hareketsizHedef option, #t_kilitHedef option').each(function () { $(this).prop('disabled', !!id && this.value === id); });
    }
    function tanimAc(id) {
        $('#tanimForm')[0].reset();
        $('#t_id').val(id || '');
        $('#t_onay').val('').trigger('change');
        $('#t_renk').val('warning').trigger('change');
        $('#t_hareketsizHedef, #t_kilitHedef').val('').trigger('change');
        korunanUI(false);
        $('#tanimModalBaslik').text(id ? 'Durumu düzenle' : 'Yeni durum');
        if (!id) { $('#t_aktif').prop('checked', true); $('#t_beklet').prop({ checked: true, disabled: false }); onizle(); tanimModal.show(); return; }
        $.post('', { action: 'tanim_get', id: id }, function (r) {
            if (!r.success) { showToast(r.message, 'error'); return; }
            const d = r.data;
            $('#t_ad').val(d.SantralTemsilciDurumlari_Ad);
            $('#t_kod').val(d.SantralTemsilciDurumlari_Kod);
            $('#t_renk').val(d.SantralTemsilciDurumlari_Renk).trigger('change');
            $('#t_ikon').val(d.SantralTemsilciDurumlari_Ikon || '');
            $('#t_azami').val(d.SantralTemsilciDurumlari_AzamiSureDk || '');
            $('#t_gunluk').val(d.SantralTemsilciDurumlari_GunlukLimitDk || '');
            $('#t_sira').val(d.SantralTemsilciDurumlari_Sira);
            $('#t_onay').val(d.SantralTemsilciDurumlari_OnaylayanDepartman_ID || '').trigger('change');
            $('#t_cagri').prop('checked', d.SantralTemsilciDurumlari_CagriAlir == 1);
            $('#t_beklet').prop({ checked: d.SantralTemsilciDurumlari_KuyrukBeklet == 1, disabled: d.SantralTemsilciDurumlari_CagriAlir == 1 });
            $('#t_aktif').prop('checked', d.Durum == 1);
            $('#t_hareketsiz').val(d.SantralTemsilciDurumlari_HareketsizDk || '');
            $('#t_hareketsizHedef').val(d.SantralTemsilciDurumlari_HareketsizHedef_ID || '').trigger('change');
            $('#t_kilitHedef').val(d.SantralTemsilciDurumlari_KilitHedef_ID || '').trigger('change');
            korunanUI(!!r.data.korunan);
            onizle();
            tanimModal.show();
        }, 'json');
    }
    function tanimSil(id) {
        Swal.fire({ title: 'Durum silinsin mi?', icon: 'warning', showCancelButton: true, confirmButtonText: 'Sil', cancelButtonText: 'Vazgeç', confirmButtonColor: '#dc3545' })
            .then(s => {
                if (!s.isConfirmed) return;
                $.post('', { action: 'tanim_sil', id: id }, function (r) {
                    showToast(r.message, r.success ? 'success' : 'error');
                    if (r.success) tanimYukle();
                }, 'json');
            });
    }

    $(document).ready(function () {
        tanimModal = new bootstrap.Modal(document.getElementById('tanimModal'));
        // Modal select'leri: custom.js'in otomatik init'i dropdownParent veremez → destroy + yeniden kur
        ['#t_renk', '#t_onay', '#t_hareketsizHedef', '#t_kilitHedef'].forEach(function (sec) {
            if (!$(sec).length) return;
            if ($(sec).hasClass('select2-hidden-accessible')) $(sec).select2('destroy');
            $(sec).select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#tanimModal') });
        });
        $('#t_ad, #t_ikon').on('input', onizle);
        $('#t_renk').on('change', onizle);
        $('#t_cagri').on('change', function () { $('#t_beklet').prop('disabled', this.checked).prop('checked', !this.checked && $('#t_beklet').prop('checked')); otoAlanUI(); });

        $('#tanimForm').on('submit', function (e) {
            e.preventDefault();
            // Devre dışı alanlar serialize'a girmez; sunucu korunan durumda zaten eski değeri kullanır
            $.post('', Object.assign({ action: 'tanim_save' }, formVeri(this)), function (r) {
                showToast(r.message, r.success ? 'success' : 'error');
                if (r.success) { tanimModal.hide(); tanimYukle(); }
            }, 'json');
        });

        // Canlı panel
        canliYukle();
        setInterval(function () { if (!document.hidden) canliYukle(); }, 10000);
        setInterval(function () { if (canliAlindi) canliCiz(); }, 1000); // süreler saniye saniye
        $('#canliBirim').on('change', canliYukle);
        $('#canliCevrimdisi').on('change', canliCiz);

        // Sekmeler ilk açılışta yüklenir
        $('#tabGecmisBtn').one('shown.bs.tab', function () { gecmisTablo(); ozetYukle(); });
        $('#tabTalepBtn').one('shown.bs.tab', talepTablo);
        $('#tabTanimBtn').one('shown.bs.tab', tanimYukle);
        $('#tabDinlemeBtn').one('shown.bs.tab', dinlemeYetkiYukle);
        $('#dinlemeTable').on('change', '.dinleme-yetki', function () { dinlemeYetkiKaydet(this.dataset.departman, this); });
        $('button[data-bs-toggle="tab"]').on('shown.bs.tab', function () { $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust(); });

        $('#formGecmis').on('submit', function (e) { e.preventDefault(); gecmisFiltre = formVeri(this); gecmisTablo(); ozetYukle(); showToast('Filtre uygulandı', 'info'); });
        $('#gecmisTemizle').on('click', function () {
            const f = $('#formGecmis')[0]; f.reset(); $(f).find('select').val('').trigger('change');
            gecmisFiltre = formVeri(f); gecmisTablo(); ozetYukle(); showToast('Filtreler temizlendi', 'info');
        });
        $('#formTalep').on('submit', function (e) { e.preventDefault(); talepFiltre = formVeri(this); talepTablo(); showToast('Filtre uygulandı', 'info'); });
        $('#talepTemizle').on('click', function () {
            const f = $('#formTalep')[0]; f.reset(); $(f).find('select').val('').trigger('change');
            talepFiltre = formVeri(f); talepTablo(); showToast('Filtreler temizlendi', 'info');
        });
    });
</script>
</body>
</html>
