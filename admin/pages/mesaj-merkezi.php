<?php
/**
 * Admin Panel - Mesaj Merkezi (Gelen Kutusu)
 *
 * Facebook Messenger + Instagram DM konuşmaları ve gönderi yorumları tek ekranda.
 *   Mesajlar sekmesi : konuşma listesi (server-side) + yazışma + yanıt, durum, atama, başvuru bağlama
 *   Yorumlar sekmesi : gelen yorumlar (server-side) + herkese açık yanıt / özel mesaj (DM)
 *
 * Kayıtları webhook yazar (admin/includes/MesajMerkezi.php); giden mesajlar MesajGonderim.php ile.
 * Görünürlük: birim kısıtlı kullanıcı yalnız biriminin reklam sayfalarına bağlı hesapları,
 * "kendi kayıtlarını gör" yetkili kullanıcı yalnız kendisine atanmış konuşmaları görür.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/MesajGonderim.php';

requireAuth();

$user = Auth::user();
$db   = Database::getInstance();
$benId = (int)$user['kullanici_id'];

$currentPagefile = basename($_SERVER['PHP_SELF']);
$pageinfo = $db->fetchOne("
    SELECT s.sayfalar_sayfa_adi, s.sayfalar_aciklama, m.menuler_menu_adi as menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'Mesaj Merkezi';
$pageDescription = $pageinfo['sayfalar_aciklama'] ?? '';
$menuAdi         = $pageinfo['menu_adi'] ?? null;

$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);
if (!$permissions['has_access']) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Erişim yetkiniz yok.']);
        exit;
    }
    PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok.');
}

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle    = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';

$isAdmin      = !empty($permissions['is_admin']);
$yazabilir    = $isAdmin || !empty($permissions['can_edit']);
$birimKisitli = (!$isAdmin && !empty($permissions['can_view_birim']));
$kendiKisitli = (!$isAdmin && !empty($permissions['can_view_own_records']));
// Başvuru arama/bağlama başvuru görünürlüğünü aşmasın: yalnız kısıtsız kullanıcılar
$basvuruYetki = $yazabilir && !$birimKisitli && !$kendiKisitli;

// ─── Görünür hesaplar ───────────────────────────────────────────────────────
$hesaplar = $db->fetchAll("
    SELECT h.MesajHesaplari_id AS id, h.MesajHesaplari_HesapAdi AS adi, h.MesajHesaplari_KullaniciAdi AS kadi,
           h.MesajHesaplari_ReklamSayfa_id AS sayfa, h.MesajHesaplari_Kanal_id AS kanal_id, c.tanim_MesajKanallari_Kod AS kod, c.tanim_MesajKanallari_Adi AS kanal,
           c.tanim_MesajKanallari_Simge AS simge, c.tanim_MesajKanallari_Renk AS renk
    FROM MesajHesaplari h
    JOIN tanim_MesajKanallari c ON c.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id AND c.Durum = 1
    WHERE h.Durum = 1
    ORDER BY c.tanim_MesajKanallari_Sira, h.MesajHesaplari_HesapAdi");

if ($birimKisitli) {
    $izinliSayfa = [];
    $kb = $db->fetchOne("SELECT kullanici_birim_id FROM kullanicilar WHERE kullanici_id = ?", [$benId]);
    if (!empty($kb['kullanici_birim_id'])) {
        $rows = $db->fetchAll("
            WITH BirimAgaci AS (
                SELECT KullaniciBirim_id FROM KullaniciBirim WHERE KullaniciBirim_id = ?
                UNION ALL
                SELECT b.KullaniciBirim_id FROM KullaniciBirim b
                INNER JOIN BirimAgaci a ON b.KullaniciBirim_UstBirim_id = a.KullaniciBirim_id
            )
            SELECT DISTINCT kby.KullaniciBirimYetkileri_ReklamSayfa_id AS sayfa
            FROM KullaniciBirimYetkileri kby
            WHERE kby.KullaniciBirimYetkileri_Birim_id IN (SELECT KullaniciBirim_id FROM BirimAgaci)
              AND kby.KullaniciBirimYetkileri_ReklamSayfa_id IS NOT NULL AND kby.Durum = 1
              AND (kby.KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR kby.KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
              AND (kby.KullaniciBirimYetkileri_BitisTarihi     IS NULL OR kby.KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())
        ", [$kb['kullanici_birim_id']]);
        $izinliSayfa = array_map(fn($r) => (int)$r['sayfa'], $rows);
    }
    $hesaplar = array_values(array_filter($hesaplar, fn($h) => $h['sayfa'] && in_array((int)$h['sayfa'], $izinliSayfa, true)));
}
$hesapIdler = array_map(fn($h) => (int)$h['id'], $hesaplar);
$hesapIn    = $hesapIdler ? implode(',', $hesapIdler) : '0';   // tamsayı listesi (DB'den)

/**
 * Panelde gizlenmiş konuşma (alias k): gizlendikten sonra karşı taraftan mesaj gelmediyse gizli sayılır.
 * Yeni gelen mesaj SonGelenMesajTarihi'ni ilerlettiği için konuşma kendiliğinden listeye döner (webhook'a dokunmadan).
 */
const KONUSMA_GIZLI = "(k.MesajKonusmalari_GizlemeTarihi IS NOT NULL AND (k.MesajKonusmalari_SonGelenMesajTarihi IS NULL
                        OR k.MesajKonusmalari_SonGelenMesajTarihi <= k.MesajKonusmalari_GizlemeTarihi))";

/**
 * Görünen ad yedekleri (yalnız gösterim, DB'deki kişi adına yazılmaz): profil adı yoksa bağlı başvurunun adı (alias b),
 * o da yoksa form mesajındaki ad (alias fm, istemci ayrıştırır). Başvuru adı yalnız başvuru yetkisi olana döner.
 */
define('BASVURU_ADI_SQL', $basvuruYetki ? "NULLIF(LTRIM(RTRIM(CONCAT(b.Isim, ' ', b.Soyisim))), '')" : "CAST(NULL AS NVARCHAR(10))");
const FORM_METNI_APPLY = "OUTER APPLY (
        SELECT TOP 1 m.Mesajlar_Metin AS metin FROM Mesajlar m
        WHERE ISNULL(k.MesajKonusmalari_KarsiTarafAdi, '') = '' AND k.MesajKonusmalari_FormTarihi IS NOT NULL
          AND m.Mesajlar_Konusma_id = k.MesajKonusmalari_id AND m.Mesajlar_Gelen = 1 AND m.Mesajlar_Tur = 'text'
          AND m.Mesajlar_MesajTarihi = k.MesajKonusmalari_FormTarihi
        ORDER BY m.Mesajlar_id DESC) fm";

/** Konuşma kapsam koşulu (alias k) */
function konusmaKapsam(string $hesapIn, bool $kendiKisitli, int $benId): array
{
    $w = ["k.Durum = 1", "k.MesajKonusmalari_Hesap_id IN ($hesapIn)"];
    $p = [];
    if ($kendiKisitli) { $w[] = "k.MesajKonusmalari_AtananKullanici_id = ?"; $p[] = $benId; }
    return [$w, $p];
}

/** Erişilebilir konuşma veya null */
function konusmaErisim(Database $db, int $id, string $hesapIn, bool $kendiKisitli, int $benId): ?array
{
    [$w, $p] = konusmaKapsam($hesapIn, $kendiKisitli, $benId);
    return $db->fetchOne("SELECT k.* FROM MesajKonusmalari k WHERE k.MesajKonusmalari_id = ? AND " . implode(' AND ', $w),
                         array_merge([$id], $p)) ?: null;
}

/**
 * Konuşmadaki kişinin bu hesaptaki yorumları (sohbet akışında kart olarak gösterilir).
 * IG: yorumcu kimliği = DM kimliği. FB: kimlikler farklı; yalnız özel mesajla bu konuşmaya bağlanan yorumlar gelir.
 */
function konusmaYorumlari(Database $db, array $k): array
{
    return $db->fetchAll("
        SELECT TOP 30 y.MesajYorumlari_id AS id, y.MesajYorumlari_Metin AS metin, y.MesajYorumlari_KarsiTarafAdi AS yazan,
               y.MesajYorumlari_Yanitlandi AS yanitlandi, y.MesajYorumlari_GonderiLink AS link, y.MesajYorumlari_Gizli AS gizli,
               y.MesajYorumlari_Hesap_id AS hesap_id, h.MesajHesaplari_Kanal_id AS kanal_id,
               CASE WHEN y.MesajYorumlari_OzelYanitTarihi IS NULL THEN 0 ELSE 1 END AS ozel,
               CASE WHEN DATEDIFF(HOUR, y.MesajYorumlari_YorumTarihi, GETDATE()) <= 168 THEN 1 ELSE 0 END AS ozel_suresi,
               CASE WHEN y.MesajYorumlari_UstYorumID IS NULL THEN 0 ELSE 1 END AS alt_yorum,
               CONVERT(VARCHAR(19), y.MesajYorumlari_YorumTarihi, 120) AS tarih,
               yn.metin AS yanit, yn.yanitlayan
        FROM MesajYorumlari y
        JOIN MesajHesaplari h ON h.MesajHesaplari_id = y.MesajYorumlari_Hesap_id
        OUTER APPLY (
            SELECT TOP 1 r.MesajYorumlari_Metin AS metin, LTRIM(CONCAT(u.kullanici_ad, ' ', u.kullanici_soyad)) AS yanitlayan
            FROM MesajYorumlari r LEFT JOIN kullanicilar u ON u.kullanici_id = r.MesajYorumlari_YanitlayanKullanici_id
            WHERE r.MesajYorumlari_Hesap_id = y.MesajYorumlari_Hesap_id AND r.MesajYorumlari_UstYorumID = y.MesajYorumlari_YorumID
              AND r.MesajYorumlari_Gelen = 0 AND r.Durum = 1
            ORDER BY r.MesajYorumlari_YorumTarihi DESC
        ) yn
        WHERE y.MesajYorumlari_Hesap_id = ? AND y.MesajYorumlari_Gelen = 1 AND y.Durum = 1
          AND (y.MesajYorumlari_KarsiTarafID = ? OR y.MesajYorumlari_Konusma_id = ?)
        ORDER BY y.MesajYorumlari_YorumTarihi DESC",
        [$k['MesajKonusmalari_Hesap_id'], $k['MesajKonusmalari_KarsiTarafID'], $k['MesajKonusmalari_id']]);
}

/**
 * Yazışmada / yorum yanıtında seçilebilen aktif şablonlar (elle kullanılan türler).
 * Kanal / hesap kısıtı istemcide açık konuşmanın hesabına göre uygulanır.
 */
function sablonlarSecim(Database $db, string $hesapIn): array
{
    return $db->fetchAll("
        SELECT s.MesajSablonlari_id AS id, s.MesajSablonlari_Baslik AS baslik, s.MesajSablonlari_Metin AS metin,
               s.MesajSablonlari_KisaKod AS kisa_kod, s.MesajSablonlari_Kanal_id AS kanal_id, s.MesajSablonlari_Hesap_id AS hesap_id,
               t.tanim_MesajSablonTurleri_Kod AS tur
        FROM MesajSablonlari s
        JOIN tanim_MesajSablonTurleri t ON t.tanim_MesajSablonTurleri_id = s.MesajSablonlari_Tur_id
        WHERE s.Durum = 1 AND t.Durum = 1 AND t.tanim_MesajSablonTurleri_Otomatik = 0
          AND (s.MesajSablonlari_Hesap_id IS NULL OR s.MesajSablonlari_Hesap_id IN ($hesapIn))
        ORDER BY s.MesajSablonlari_Sira, s.MesajSablonlari_Baslik");
}

// ═══ AJAX ════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = (string)$_POST['action'];
    $yaz    = ['gonder', 'guncelle', 'gizle','basvuruBagla', 'yorumYanitla', 'sablonListe', 'sablonGetir', 'sablonKaydet', 'sablonDurum', 'sablonSil', 'sablonlarSecim', 'otomatikListe', 'otomatikIptal', 'otomasyonGetir', 'otomasyonKaydet'];
    if (in_array($action, $yaz, true) && !$yazabilir) {
        echo json_encode(['success' => false, 'message' => 'Bu işlem için düzenleme yetkiniz yok.']);
        exit;
    }

    try {
        switch ($action) {

            // ─── Konuşma listesi (server-side, iki aşamalı) ───
            case 'liste': {
                [$w, $p] = konusmaKapsam($hesapIn, $kendiKisitli, $benId);
                $tw = $w; $tp = $p;                                   // recordsTotal: yalnız kapsam

                $hid = (int)($_POST['f_hesap'] ?? 0);
                if ($hid > 0) { $w[] = "k.MesajKonusmalari_Hesap_id = ?"; $p[] = $hid; }
                $did = (int)($_POST['f_durum'] ?? 0);
                if ($did > 0) { $w[] = "k.MesajKonusmalari_KonusmaDurum_id = ?"; $p[] = $did; }
                $at = (string)($_POST['f_atanan'] ?? '');
                if ($at === 'ben')      { $w[] = "k.MesajKonusmalari_AtananKullanici_id = ?"; $p[] = $benId; }
                elseif ($at === 'bos')  { $w[] = "k.MesajKonusmalari_AtananKullanici_id IS NULL"; }
                elseif ((int)$at > 0)   { $w[] = "k.MesajKonusmalari_AtananKullanici_id = ?"; $p[] = (int)$at; }
                if (($_POST['f_okunmamis'] ?? '') === '1') $w[] = "k.MesajKonusmalari_OkunmamisSayisi > 0";
                if (($_POST['f_gizli'] ?? '') !== '1') $w[] = "NOT " . KONUSMA_GIZLI;
                $bag = (string)($_POST['f_basvuru'] ?? '');
                if ($bag === '1') $w[] = "k.MesajKonusmalari_Basvurular_id IS NOT NULL";
                if ($bag === '0') $w[] = "k.MesajKonusmalari_Basvurular_id IS NULL";
                $ara = trim((string)($_POST['f_ara'] ?? ''));
                if ($ara !== '') {
                    $like  = '%' . $ara . '%';
                    $rakam = preg_replace('/\D+/', '', $ara);
                    $rakam = ltrim(strlen($rakam) > 10 ? substr($rakam, -10) : $rakam, '0');   // 0532... / 90532... → 532...
                    $w[] = "(k.MesajKonusmalari_KarsiTarafAdi LIKE ? OR k.MesajKonusmalari_KarsiTarafKullaniciAdi LIKE ?
                             OR k.MesajKonusmalari_SonMesajOzet LIKE ?" . ($rakam !== '' ? " OR k.MesajKonusmalari_Telefon LIKE ?" : '')
                         . ($basvuruYetki ? " OR EXISTS (SELECT 1 FROM Basvurular bb WHERE bb.Basvurular_id = k.MesajKonusmalari_Basvurular_id
                                                           AND CONCAT(bb.Isim, ' ', bb.Soyisim) LIKE ?)" : '') . ")";
                    array_push($p, $like, $like, $like);
                    if ($rakam !== '') $p[] = '%' . $rakam . '%';
                    if ($basvuruYetki) $p[] = $like;
                }

                $start  = max(0, (int)($_POST['start'] ?? 0));
                $length = (int)($_POST['length'] ?? 20);
                $length = ($length < 1 || $length > 100) ? 20 : $length;

                $toplam = (int)($db->fetchOne("SELECT COUNT(*) AS c FROM MesajKonusmalari k WHERE " . implode(' AND ', $tw), $tp)['c'] ?? 0);
                $filtre = (int)($db->fetchOne("SELECT COUNT(*) AS c FROM MesajKonusmalari k WHERE " . implode(' AND ', $w), $p)['c'] ?? 0);

                $rows = $db->fetchAll("
                    WITH Sayfa AS (
                        SELECT k.MesajKonusmalari_id AS id
                        FROM MesajKonusmalari k
                        WHERE " . implode(' AND ', $w) . "
                        ORDER BY k.MesajKonusmalari_SonMesajTarihi DESC, k.MesajKonusmalari_id DESC
                        OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                    )
                    SELECT k.MesajKonusmalari_id AS id, k.MesajKonusmalari_KarsiTarafAdi AS ad,
                           k.MesajKonusmalari_KarsiTarafKullaniciAdi AS kadi, k.MesajKonusmalari_Telefon AS telefon,
                           k.MesajKonusmalari_Basvurular_id AS basvuru_id, k.MesajKonusmalari_OkunmamisSayisi AS okunmamis,
                           CONVERT(VARCHAR(19), k.MesajKonusmalari_SonMesajTarihi, 120) AS son_tarih,
                           k.MesajKonusmalari_SonMesajOzet AS ozet,
                           CASE WHEN " . KONUSMA_GIZLI . " THEN 1 ELSE 0 END AS gizli,
                           c.tanim_MesajKanallari_Kod AS kanal_kod, c.tanim_MesajKanallari_Simge AS simge, c.tanim_MesajKanallari_Renk AS renk,
                           h.MesajHesaplari_HesapAdi AS hesap_adi,
                           d.tanim_MesajKonusmaDurumlari_Adi AS durum_adi, d.tanim_MesajKonusmaDurumlari_Renk AS durum_renk,
                           LTRIM(CONCAT(u.kullanici_ad, ' ', u.kullanici_soyad)) AS atanan_ad,
                           " . BASVURU_ADI_SQL . " AS basvuru_adi, fm.metin AS form
                    FROM Sayfa s
                    JOIN MesajKonusmalari k ON k.MesajKonusmalari_id = s.id
                    JOIN MesajHesaplari h ON h.MesajHesaplari_id = k.MesajKonusmalari_Hesap_id
                    JOIN tanim_MesajKanallari c ON c.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
                    LEFT JOIN tanim_MesajKonusmaDurumlari d ON d.tanim_MesajKonusmaDurumlari_id = k.MesajKonusmalari_KonusmaDurum_id
                    LEFT JOIN kullanicilar u ON u.kullanici_id = k.MesajKonusmalari_AtananKullanici_id
                    LEFT JOIN Basvurular b ON b.Basvurular_id = k.MesajKonusmalari_Basvurular_id
                    " . FORM_METNI_APPLY . "
                    ORDER BY k.MesajKonusmalari_SonMesajTarihi DESC, k.MesajKonusmalari_id DESC",
                    array_merge($p, [$start, $length]));

                echo json_encode(['draw' => (int)($_POST['draw'] ?? 0), 'recordsTotal' => $toplam,
                                  'recordsFiltered' => $filtre, 'data' => $rows], JSON_UNESCAPED_UNICODE);
                break;
            }

            // ─── Formlar: Meta lead formundan açılan konuşmalar (server-side, iki aşamalı) ───
            case 'formListe': {
                [$w, $p] = konusmaKapsam($hesapIn, $kendiKisitli, $benId);
                $w[] = "k.MesajKonusmalari_FormTarihi IS NOT NULL";
                $tw = $w; $tp = $p;
                $hid = (int)($_POST['f_hesap'] ?? 0);
                if ($hid > 0) { $w[] = "k.MesajKonusmalari_Hesap_id = ?"; $p[] = $hid; }
                $yz = (string)($_POST['f_yazisma'] ?? '');
                if ($yz === '1') $w[] = "NOT " . KONUSMA_GIZLI;
                if ($yz === '0') $w[] = KONUSMA_GIZLI;
                $ara = trim((string)($_POST['f_ara'] ?? ''));
                if ($ara !== '') {
                    $rakam = preg_replace('/\D+/', '', $ara);
                    $rakam = ltrim(strlen($rakam) > 10 ? substr($rakam, -10) : $rakam, '0');
                    $w[] = "(k.MesajKonusmalari_KarsiTarafAdi LIKE ? OR k.MesajKonusmalari_KarsiTarafKullaniciAdi LIKE ?"
                         . ($rakam !== '' ? " OR k.MesajKonusmalari_Telefon LIKE ?" : '') . ")";
                    array_push($p, "%$ara%", "%$ara%");
                    if ($rakam !== '') $p[] = "%$rakam%";
                }
                $start  = max(0, (int)($_POST['start'] ?? 0));
                $length = (int)($_POST['length'] ?? 25);
                $length = ($length < 1 || $length > 100) ? 25 : $length;

                $toplam = (int)($db->fetchOne("SELECT COUNT(*) AS c FROM MesajKonusmalari k WHERE " . implode(' AND ', $tw), $tp)['c'] ?? 0);
                $filtre = (int)($db->fetchOne("SELECT COUNT(*) AS c FROM MesajKonusmalari k WHERE " . implode(' AND ', $w), $p)['c'] ?? 0);

                $rows = $db->fetchAll("
                    WITH Sayfa AS (
                        SELECT k.MesajKonusmalari_id AS id
                        FROM MesajKonusmalari k
                        WHERE " . implode(' AND ', $w) . "
                        ORDER BY k.MesajKonusmalari_FormTarihi DESC, k.MesajKonusmalari_id DESC
                        OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                    )
                    SELECT k.MesajKonusmalari_id AS id, k.MesajKonusmalari_KarsiTarafAdi AS ad, k.MesajKonusmalari_KarsiTarafKullaniciAdi AS kadi,
                           k.MesajKonusmalari_Telefon AS telefon, k.MesajKonusmalari_Basvurular_id AS basvuru_id,
                           CONVERT(VARCHAR(19), k.MesajKonusmalari_FormTarihi, 120) AS tarih,
                           CASE WHEN " . KONUSMA_GIZLI . " THEN 0 ELSE 1 END AS yazisma,
                           CASE WHEN EXISTS (SELECT 1 FROM Mesajlar g WHERE g.Mesajlar_Konusma_id = k.MesajKonusmalari_id AND g.Mesajlar_Gelen = 0
                                             AND g.Mesajlar_MesajTarihi >= k.MesajKonusmalari_FormTarihi) THEN 1 ELSE 0 END AS yanitlandi,
                           c.tanim_MesajKanallari_Simge AS simge, c.tanim_MesajKanallari_Renk AS renk, h.MesajHesaplari_HesapAdi AS hesap_adi,
                           bd.BasvuruDurum_Mesaj AS basvuru_durum, bd.BasvuruDurum_Renk AS basvuru_renk,
                           fm.metin AS form, " . BASVURU_ADI_SQL . " AS basvuru_adi
                    FROM Sayfa s
                    JOIN MesajKonusmalari k ON k.MesajKonusmalari_id = s.id
                    JOIN MesajHesaplari h ON h.MesajHesaplari_id = k.MesajKonusmalari_Hesap_id
                    JOIN tanim_MesajKanallari c ON c.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
                    LEFT JOIN Basvurular b ON b.Basvurular_id = k.MesajKonusmalari_Basvurular_id
                    LEFT JOIN BasvuruDurum bd ON bd.BasvuruDurum_id = b.BasvuruDurum_ID
                    OUTER APPLY (
                        SELECT TOP 1 m.Mesajlar_Metin AS metin FROM Mesajlar m
                        WHERE m.Mesajlar_Konusma_id = k.MesajKonusmalari_id AND m.Mesajlar_Gelen = 1 AND m.Mesajlar_Tur = 'text'
                          AND m.Mesajlar_MesajTarihi = k.MesajKonusmalari_FormTarihi
                        ORDER BY m.Mesajlar_id DESC
                    ) fm
                    ORDER BY k.MesajKonusmalari_FormTarihi DESC, k.MesajKonusmalari_id DESC",
                    array_merge($p, [$start, $length]));
                if (!$basvuruYetki) foreach ($rows as &$r) { $r['basvuru_durum'] = null; } unset($r);

                echo json_encode(['draw' => (int)($_POST['draw'] ?? 0), 'recordsTotal' => $toplam,
                                  'recordsFiltered' => $filtre, 'data' => $rows], JSON_UNESCAPED_UNICODE);
                break;
            }

            // ─── InfoBox sayımları ───
            case 'stats': {
                [$w, $p] = konusmaKapsam($hesapIn, $kendiKisitli, $benId);
                $formBugun = $db->fetchOne("SELECT COUNT(*) AS c FROM MesajKonusmalari k WHERE " . implode(' AND ', $w)
                                           . " AND k.MesajKonusmalari_FormTarihi >= CAST(GETDATE() AS DATE)", $p);
                $w[] = "NOT " . KONUSMA_GIZLI;      // gizlenenler sayılmaz
                $kw = implode(' AND ', $w);
                $acik =$db->fetchOne("
                    SELECT COUNT(*) AS c FROM MesajKonusmalari k
                    WHERE $kw AND k.MesajKonusmalari_KonusmaDurum_id IN
                          (SELECT tanim_MesajKonusmaDurumlari_id FROM tanim_MesajKonusmaDurumlari WHERE tanim_MesajKonusmaDurumlari_Kapanis = 0)", $p);
                $okun = $db->fetchOne("SELECT COUNT(*) AS c FROM MesajKonusmalari k WHERE $kw AND k.MesajKonusmalari_OkunmamisSayisi > 0", $p);
                $bugun = $db->fetchOne("
                    SELECT COUNT(*) AS c FROM Mesajlar m
                    JOIN MesajKonusmalari k ON k.MesajKonusmalari_id = m.Mesajlar_Konusma_id
                    WHERE $kw AND m.Mesajlar_Gelen = 1 AND m.Mesajlar_MesajTarihi >= CAST(GETDATE() AS DATE)", $p);
                $yorum = $db->fetchOne("
                    SELECT COUNT(*) AS c FROM MesajYorumlari y
                    WHERE y.Durum = 1 AND y.MesajYorumlari_Gelen = 1 AND y.MesajYorumlari_Yanitlandi = 0 AND y.MesajYorumlari_Gizli = 0
                      AND y.MesajYorumlari_GizlemeTarihi IS NULL AND y.MesajYorumlari_Hesap_id IN ($hesapIn)");
                echo json_encode(['success' => true, 'data' => [
                    'acik' => (int)$acik['c'], 'okunmamis' => (int)$okun['c'], 'bugun' => (int)$bugun['c'], 'yorum' => (int)$yorum['c'],
                    'form_bugun' => (int)($formBugun['c'] ?? 0),
                ]]);
                break;
            }

            // ─── Konuşma detayı + mesajlar (son_id > 0 → yalnız yeni mesajlar) ───
            case 'konusma': {
                $id = (int)($_POST['id'] ?? 0);
                $k  = konusmaErisim($db, $id, $hesapIn, $kendiKisitli, $benId);
                if (!$k) { echo json_encode(['success' => false, 'message' => 'Konuşma bulunamadı.']); break; }

                $sonId = (int)($_POST['son_id'] ?? 0);
                $mesajlar = $db->fetchAll("
                    SELECT * FROM (
                        SELECT TOP 300 m.Mesajlar_id AS id, m.Mesajlar_Gelen AS gelen, m.Mesajlar_Tur AS tur, m.Mesajlar_Metin AS metin,
                               m.Mesajlar_EkUrl AS ek, m.Mesajlar_Otomatik AS otomatik, m.Mesajlar_MesajEtiketi AS etiket, m.Mesajlar_Hata AS hata,
                               CONVERT(VARCHAR(19), m.Mesajlar_MesajTarihi, 120) AS tarih,
                               md.tanim_MesajDurumlari_Kod AS durum_kod, md.tanim_MesajDurumlari_Adi AS durum_adi,
                               LTRIM(CONCAT(u.kullanici_ad, ' ', u.kullanici_soyad)) AS gonderen,
                               sb.MesajSablonlari_Baslik AS sablon
                        FROM Mesajlar m
                        LEFT JOIN tanim_MesajDurumlari md ON md.tanim_MesajDurumlari_id = m.Mesajlar_MesajDurum_id
                        LEFT JOIN kullanicilar u ON u.kullanici_id = m.Mesajlar_GonderenKullanici_id
                        LEFT JOIN MesajSablonlari sb ON sb.MesajSablonlari_id = m.Mesajlar_Sablon_id
                        WHERE m.Mesajlar_Konusma_id = ? AND m.Durum = 1 AND m.Mesajlar_id > ?
                        ORDER BY m.Mesajlar_MesajTarihi DESC, m.Mesajlar_id DESC
                    ) x ORDER BY x.tarih, x.id", [$id, $sonId]);

                // Giden mesajların durumu sonradan değişir (iletildi/okundu): görünen aralığın durumları ayrıca döner
                $durumlar = [];
                if ($sonId > 0) {
                    $durumlar = $db->fetchAll("
                        SELECT TOP 100 m.Mesajlar_id AS id, md.tanim_MesajDurumlari_Kod AS durum_kod, md.tanim_MesajDurumlari_Adi AS durum_adi
                        FROM Mesajlar m JOIN tanim_MesajDurumlari md ON md.tanim_MesajDurumlari_id = m.Mesajlar_MesajDurum_id
                        WHERE m.Mesajlar_Konusma_id = ? AND m.Mesajlar_Gelen = 0
                        ORDER BY m.Mesajlar_id DESC", [$id]);
                }

                if (($_POST['okundu'] ?? '') === '1' && (int)$k['MesajKonusmalari_OkunmamisSayisi'] > 0) {
                    $db->execute("UPDATE MesajKonusmalari SET MesajKonusmalari_OkunmamisSayisi = 0 WHERE MesajKonusmalari_id = ?", [$id]);
                }

                $bilgi = null;
                if ($sonId === 0) {
                    $bilgi = $db->fetchOne("
                        SELECT k.MesajKonusmalari_id AS id, k.MesajKonusmalari_KarsiTarafAdi AS ad, k.MesajKonusmalari_KarsiTarafKullaniciAdi AS kadi,
                               k.MesajKonusmalari_Telefon AS telefon, k.MesajKonusmalari_Basvurular_id AS basvuru_id,
                               k.MesajKonusmalari_KonusmaDurum_id AS durum_id, k.MesajKonusmalari_AtananKullanici_id AS atanan_id,
                               CONVERT(VARCHAR(19), k.MesajKonusmalari_SonGelenMesajTarihi, 120) AS son_gelen,
                               CONVERT(VARCHAR(19), k.MesajKonusmalari_BaglamaTarihi, 120) AS baglama_tarihi,
                               CASE WHEN k.MesajKonusmalari_BaglamaTarihi IS NOT NULL AND k.MesajKonusmalari_BaglayanKullanici IS NULL THEN 1 ELSE 0 END AS otomatik_bag,
                               k.MesajKonusmalari_Hesap_id AS hesap_id, h.MesajHesaplari_Kanal_id AS kanal_id,
                               CASE WHEN " . KONUSMA_GIZLI . " THEN 1 ELSE 0 END AS gizli,
                               c.tanim_MesajKanallari_Kod AS kanal_kod, c.tanim_MesajKanallari_Adi AS kanal, c.tanim_MesajKanallari_Simge AS simge,
                               c.tanim_MesajKanallari_Renk AS renk, h.MesajHesaplari_HesapAdi AS hesap_adi,
                               LTRIM(CONCAT(b.Isim, ' ', b.Soyisim)) AS basvuru_ad, bd.BasvuruDurum_Mesaj AS basvuru_durum, bd.BasvuruDurum_Renk AS basvuru_renk,
                               " . BASVURU_ADI_SQL . " AS basvuru_adi, fm.metin AS form
                        FROM MesajKonusmalari k
                        JOIN MesajHesaplari h ON h.MesajHesaplari_id = k.MesajKonusmalari_Hesap_id
                        JOIN tanim_MesajKanallari c ON c.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
                        LEFT JOIN Basvurular b ON b.Basvurular_id = k.MesajKonusmalari_Basvurular_id
                        LEFT JOIN BasvuruDurum bd ON bd.BasvuruDurum_id = b.BasvuruDurum_ID
                        " . FORM_METNI_APPLY . "
                        WHERE k.MesajKonusmalari_id = ?", [$id]);
                    $bilgi['pencere'] = MesajGonderim::pencere($bilgi['son_gelen'] ?? null, MesajGonderim::temsilciEtiketiOnayli($db));
                    $bilgi['yorumlar'] = konusmaYorumlari($db, $k);
                    if (!$basvuruYetki) { unset($bilgi['basvuru_ad']); }
                }

                // Yenilemede kişinin yorumları da döner (yeni yorum / yanıt durumu değişikliği)
                $yorumlar = $sonId > 0 ? konusmaYorumlari($db, $k) : [];

                echo json_encode(['success' => true, 'bilgi' => $bilgi, 'mesajlar' => $mesajlar, 'durumlar' => $durumlar, 'yorumlar' => $yorumlar], JSON_UNESCAPED_UNICODE);
                break;
            }
            // ─── DM gönder ───
            case 'gonder': {
                $id = (int)($_POST['id'] ?? 0);
                if (!konusmaErisim($db, $id, $hesapIn, $kendiKisitli, $benId)) { echo json_encode(['success' => false, 'message' => 'Konuşma bulunamadı.']); break; }
                $sablon = (int)($_POST['sablon_id'] ?? 0);
                $r = MesajGonderim::dmGonder($db, $id, (string)($_POST['metin'] ?? ''), $benId, $sablon ?: null);
                echo json_encode(['success' => $r['ok'], 'message' => $r['mesaj']], JSON_UNESCAPED_UNICODE);
                break;
            }

            // ─── Durum / atanan ───
            case 'guncelle': {
                $id   = (int)($_POST['id'] ?? 0);
                $alan = (string)($_POST['alan'] ?? '');
                $deger = (int)($_POST['deger'] ?? 0);
                if (!konusmaErisim($db, $id, $hesapIn, $kendiKisitli, $benId)) { echo json_encode(['success' => false, 'message' => 'Konuşma bulunamadı.']); break; }

                if ($alan === 'durum') {
                    if (!$db->fetchOne("SELECT 1 AS x FROM tanim_MesajKonusmaDurumlari WHERE tanim_MesajKonusmaDurumlari_id = ? AND Durum = 1", [$deger])) {
                        echo json_encode(['success' => false, 'message' => 'Geçersiz durum.']); break;
                    }
                    $kolon = 'MesajKonusmalari_KonusmaDurum_id';
                } elseif ($alan === 'atanan') {
                    if ($kendiKisitli) { echo json_encode(['success' => false, 'message' => 'Atama değiştirme yetkiniz yok.']); break; }
                    if ($deger > 0 && !$db->fetchOne("SELECT 1 AS x FROM kullanicilar WHERE kullanici_id = ? AND kullanici_durum = 1", [$deger])) {
                        echo json_encode(['success' => false, 'message' => 'Geçersiz kullanıcı.']); break;
                    }
                    $kolon = 'MesajKonusmalari_AtananKullanici_id';
                } else {
                    echo json_encode(['success' => false, 'message' => 'Geçersiz alan.']); break;
                }
                $db->update('MesajKonusmalari', [$kolon => $deger > 0 ? $deger : null, 'GuncelleyenKullanici' => $benId, 'GuncellemeTarihi' => date('Y-m-d H:i:s')],
                            ['MesajKonusmalari_id' => $id]);
                echo json_encode(['success' => true, 'message' => $alan === 'durum' ? 'Durum güncellendi.' : 'Atama güncellendi.']);
                break;
            }

            // ─── Panelde gizle / göster: tur = konusma | yorum, deger = 1 gizle, 0 göster ───
            case 'gizle': {
                $id    = (int)($_POST['id'] ?? 0);
                $gizle = ($_POST['deger'] ?? '') === '1';
                $now   = date('Y-m-d H:i:s');
                if (($_POST['tur'] ?? '') === 'konusma') {
                    if (!konusmaErisim($db, $id, $hesapIn, $kendiKisitli, $benId)) { echo json_encode(['success' => false, 'message' => 'Konuşma bulunamadı.']); break; }
                    $db->update('MesajKonusmalari', [
                        'MesajKonusmalari_GizlemeTarihi'     => $gizle ? $now : null,
                        'MesajKonusmalari_GizleyenKullanici' => $gizle ? $benId : null,
                        'GuncelleyenKullanici' => $benId, 'GuncellemeTarihi' => $now,
                    ], ['MesajKonusmalari_id' => $id]);
                    echo json_encode(['success' => true, 'message' => $gizle ? 'Konuşma gizlendi; yeni mesaj gelince tekrar görünür.' : 'Konuşma tekrar görünür.']);
                } elseif (($_POST['tur'] ?? '') === 'yorum') {
                    if (!$db->fetchOne("SELECT 1 AS x FROM MesajYorumlari WHERE MesajYorumlari_id = ? AND Durum = 1 AND MesajYorumlari_Hesap_id IN ($hesapIn)", [$id])) {
                        echo json_encode(['success' => false, 'message' => 'Yorum bulunamadı.']); break;
                    }
                    $db->update('MesajYorumlari', [
                        'MesajYorumlari_GizlemeTarihi'     => $gizle ? $now : null,
                        'MesajYorumlari_GizleyenKullanici' => $gizle ? $benId : null,
                        'GuncelleyenKullanici' => $benId, 'GuncellemeTarihi' => $now,
                    ], ['MesajYorumlari_id' => $id]);
                    echo json_encode(['success' => true, 'message' => $gizle ? 'Yorum gizlendi.' : 'Yorum tekrar görünür.']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Geçersiz işlem.']);
                }
                break;
            }

            // ─── Başvuru arama (telefon / ID / ad) ───
            case 'basvuruAra': {
                if (!$basvuruYetki) { echo json_encode(['success' => false, 'message' => 'Başvuru arama yetkiniz yok.']); break; }
                $q = trim((string)($_POST['q'] ?? ''));
                $rakam = preg_replace('/\D+/', '', $q);
                $sec = "SELECT TOP 20 b.Basvurular_id AS id, LTRIM(CONCAT(b.Isim, ' ', b.Soyisim)) AS ad,
                               CONCAT(b.phoneAreaNumber, b.phoneNumber) AS telefon, bd.BasvuruDurum_Mesaj AS durum, bd.BasvuruDurum_Renk AS renk,
                               CONVERT(VARCHAR(16), b.OlusturmaTarihi, 120) AS tarih
                        FROM Basvurular b LEFT JOIN BasvuruDurum bd ON bd.BasvuruDurum_id = b.BasvuruDurum_ID";
                if (strlen($rakam) >= 10) {
                    $tel  = substr($rakam, -10);
                    $rows = $db->fetchAll("$sec WHERE b.phoneAreaNumber = ? AND b.phoneNumber = ? ORDER BY b.Basvurular_id DESC", [substr($tel, 0, 3), substr($tel, 3)]);
                } elseif ($rakam !== '' && $rakam === $q) {
                    $rows = $db->fetchAll("$sec WHERE b.Basvurular_id = ?", [(int)$rakam]);
                } elseif (mb_strlen($q) >= 3) {
                    $rows = $db->fetchAll("$sec WHERE CONCAT(b.Isim, ' ', b.Soyisim) LIKE ? ORDER BY b.Basvurular_id DESC", ['%' . $q . '%']);
                } else {
                    $rows = [];
                }
                echo json_encode(['success' => true, 'data' => $rows], JSON_UNESCAPED_UNICODE);
                break;
            }

            // ─── Başvuru bağla / kaldır (basvuru_id = 0) ───
            case 'basvuruBagla': {
                if (!$basvuruYetki) { echo json_encode(['success' => false, 'message' => 'Başvuru bağlama yetkiniz yok.']); break; }
                $id  = (int)($_POST['id'] ?? 0);
                $bid = (int)($_POST['basvuru_id'] ?? 0);
                if (!konusmaErisim($db, $id, $hesapIn, $kendiKisitli, $benId)) { echo json_encode(['success' => false, 'message' => 'Konuşma bulunamadı.']); break; }
                if ($bid > 0 && !$db->fetchOne("SELECT 1 AS x FROM Basvurular WHERE Basvurular_id = ?", [$bid])) {
                    echo json_encode(['success' => false, 'message' => 'Başvuru bulunamadı.']); break;
                }
                $now = date('Y-m-d H:i:s');
                $db->update('MesajKonusmalari', [
                    'MesajKonusmalari_Basvurular_id'     => $bid ?: null,
                    'MesajKonusmalari_BaglamaTarihi'     => $bid ? $now : null,
                    'MesajKonusmalari_BaglayanKullanici' => $bid ? $benId : null,
                    'GuncelleyenKullanici' => $benId, 'GuncellemeTarihi' => $now,
                ], ['MesajKonusmalari_id' => $id]);
                echo json_encode(['success' => true, 'message' => $bid ? 'Başvuru bağlandı.' : 'Başvuru bağlantısı kaldırıldı.']);
                break;
            }

            // ─── Yorum listesi (server-side, iki aşamalı) ───
            case 'yorumListe': {
                $w = ["y.Durum = 1", "y.MesajYorumlari_Gelen = 1", "y.MesajYorumlari_Hesap_id IN ($hesapIn)"];
                $p = [];
                $tw = $w;
                $hid = (int)($_POST['f_hesap'] ?? 0);
                if ($hid > 0) { $w[] = "y.MesajYorumlari_Hesap_id = ?"; $p[] = $hid; }
                $yd = (string)($_POST['f_yanit'] ?? '');
                if ($yd === '0') $w[] = "y.MesajYorumlari_Yanitlandi = 0";
                if ($yd === '1') $w[] = "y.MesajYorumlari_Yanitlandi = 1";
                if (($_POST['f_gizli'] ?? '') !== '1') $w[] = "y.MesajYorumlari_GizlemeTarihi IS NULL";
                $ara = trim((string)($_POST['f_ara'] ?? ''));
                if ($ara !== '') {
                    $w[] = "(y.MesajYorumlari_Metin LIKE ? OR y.MesajYorumlari_KarsiTarafAdi LIKE ?)";
                    array_push($p, '%' . $ara . '%', '%' . $ara . '%');
                }
                $start  = max(0, (int)($_POST['start'] ?? 0));
                $length = (int)($_POST['length'] ?? 25);
                $length = ($length < 1 || $length > 100) ? 25 : $length;

                $toplam = (int)($db->fetchOne("SELECT COUNT(*) AS c FROM MesajYorumlari y WHERE " . implode(' AND ', $tw))['c'] ?? 0);
                $filtre = (int)($db->fetchOne("SELECT COUNT(*) AS c FROM MesajYorumlari y WHERE " . implode(' AND ', $w), $p)['c'] ?? 0);

                $rows = $db->fetchAll("
                    WITH Sayfa AS (
                        SELECT y.MesajYorumlari_id AS id
                        FROM MesajYorumlari y
                        WHERE " . implode(' AND ', $w) . "
                        ORDER BY y.MesajYorumlari_YorumTarihi DESC, y.MesajYorumlari_id DESC
                        OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                    )
                    SELECT y.MesajYorumlari_id AS id, y.MesajYorumlari_Metin AS metin, y.MesajYorumlari_KarsiTarafAdi AS yazan,
                           y.MesajYorumlari_GonderiID AS gonderi, y.MesajYorumlari_GonderiLink AS link, y.MesajYorumlari_Gizli AS gizli,
                           y.MesajYorumlari_Yanitlandi AS yanitlandi, ISNULL(y.MesajYorumlari_Konusma_id, yk.id) AS konusma_id,
                           y.MesajYorumlari_Hesap_id AS hesap_id, h.MesajHesaplari_Kanal_id AS kanal_id,
                           NULLIF(yk.ad, '') AS konusma_adi, " . BASVURU_ADI_SQL . " AS basvuru_adi,
                           CASE WHEN y.MesajYorumlari_GizlemeTarihi IS NULL THEN 0 ELSE 1 END AS panel_gizli,
                           CASE WHEN y.MesajYorumlari_OzelYanitTarihi IS NULL THEN 0 ELSE 1 END AS ozel,
                           CASE WHEN DATEDIFF(HOUR, y.MesajYorumlari_YorumTarihi, GETDATE()) <= 168 THEN 1 ELSE 0 END AS ozel_suresi,
                           CASE WHEN y.MesajYorumlari_UstYorumID IS NULL THEN 0 ELSE 1 END AS alt_yorum,
                           CONVERT(VARCHAR(19), y.MesajYorumlari_YorumTarihi, 120) AS tarih,
                           c.tanim_MesajKanallari_Kod AS kanal_kod, c.tanim_MesajKanallari_Simge AS simge, c.tanim_MesajKanallari_Renk AS renk,
                           h.MesajHesaplari_HesapAdi AS hesap_adi,
                           yn.metin AS yanit, yn.yanitlayan
                    FROM Sayfa s
                    JOIN MesajYorumlari y ON y.MesajYorumlari_id = s.id
                    JOIN MesajHesaplari h ON h.MesajHesaplari_id = y.MesajYorumlari_Hesap_id
                    JOIN tanim_MesajKanallari c ON c.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
                    OUTER APPLY (
                        SELECT TOP 1 r.MesajYorumlari_Metin AS metin, LTRIM(CONCAT(u.kullanici_ad, ' ', u.kullanici_soyad)) AS yanitlayan
                        FROM MesajYorumlari r LEFT JOIN kullanicilar u ON u.kullanici_id = r.MesajYorumlari_YanitlayanKullanici_id
                        WHERE r.MesajYorumlari_Hesap_id = y.MesajYorumlari_Hesap_id AND r.MesajYorumlari_UstYorumID = y.MesajYorumlari_YorumID
                          AND r.MesajYorumlari_Gelen = 0 AND r.Durum = 1
                        ORDER BY r.MesajYorumlari_YorumTarihi DESC
                    ) yn
                    -- Yorumcunun bu hesaptaki konuşması (IG: aynı kimlik, FB: özel mesajla bağlanan) → ad ve başvuru
                    OUTER APPLY (
                        SELECT TOP 1 kk.MesajKonusmalari_id AS id, kk.MesajKonusmalari_KarsiTarafAdi AS ad, kk.MesajKonusmalari_Basvurular_id AS bid
                        FROM MesajKonusmalari kk
                        WHERE kk.MesajKonusmalari_Hesap_id = y.MesajYorumlari_Hesap_id AND kk.Durum = 1
                          AND kk.MesajKonusmalari_Hesap_id IN ($hesapIn)
                          AND (kk.MesajKonusmalari_id = y.MesajYorumlari_Konusma_id OR kk.MesajKonusmalari_KarsiTarafID = y.MesajYorumlari_KarsiTarafID)
                        ORDER BY CASE WHEN kk.MesajKonusmalari_id = y.MesajYorumlari_Konusma_id THEN 0 ELSE 1 END
                    ) yk
                    LEFT JOIN Basvurular b ON b.Basvurular_id = yk.bid
                    ORDER BY y.MesajYorumlari_YorumTarihi DESC, y.MesajYorumlari_id DESC",
                    array_merge($p, [$start, $length]));

                echo json_encode(['draw' => (int)($_POST['draw'] ?? 0), 'recordsTotal' => $toplam,
                                  'recordsFiltered' => $filtre, 'data' => $rows], JSON_UNESCAPED_UNICODE);
                break;
            }

            // ─── Yorum yanıtı: tur = acik | ozel ───
            case 'yorumYanitla': {
                $yid = (int)($_POST['id'] ?? 0);
                if (!$db->fetchOne("SELECT 1 AS x FROM MesajYorumlari WHERE MesajYorumlari_id = ? AND MesajYorumlari_Hesap_id IN ($hesapIn)", [$yid])) {
                    echo json_encode(['success' => false, 'message' => 'Yorum bulunamadı.']); break;
                }
                $metin  = (string)($_POST['metin'] ?? '');
                $sablon = (int)($_POST['sablon_id'] ?? 0) ?: null;
                $r = ($_POST['tur'] ?? '') === 'ozel'
                    ? MesajGonderim::ozelYanit($db, $yid, $metin, $benId, $sablon)
                    : MesajGonderim::yorumYanitla($db, $yid, $metin, $benId, $sablon);
                echo json_encode(['success' => $r['ok'], 'message' => $r['mesaj']], JSON_UNESCAPED_UNICODE);
                break;
            }

            // ═══ ŞABLONLAR (tanım tablosu → client-side liste) ═══

            case 'sablonListe': {
                $w = ["(s.MesajSablonlari_Hesap_id IS NULL OR s.MesajSablonlari_Hesap_id IN ($hesapIn))"];
                $p = [];
                $tur = (int)($_POST['f_tur'] ?? 0);
                if ($tur > 0) { $w[] = "s.MesajSablonlari_Tur_id = ?"; $p[] = $tur; }
                $hid = (int)($_POST['f_hesap'] ?? 0);
                if ($hid > 0) { $w[] = "(s.MesajSablonlari_Hesap_id = ? OR s.MesajSablonlari_Hesap_id IS NULL)"; $p[] = $hid; }
                $ara = trim((string)($_POST['f_ara'] ?? ''));
                if ($ara !== '') {
                    $w[] = "(s.MesajSablonlari_Baslik LIKE ? OR s.MesajSablonlari_Metin LIKE ? OR s.MesajSablonlari_KisaKod LIKE ?)";
                    array_push($p, "%$ara%", "%$ara%", "%$ara%");
                }
                $rows = $db->fetchAll("
                    SELECT s.MesajSablonlari_id AS id, s.MesajSablonlari_Baslik AS baslik, s.MesajSablonlari_KisaKod AS kisa_kod,
                           s.MesajSablonlari_Metin AS metin, s.MesajSablonlari_AnahtarKelimeler AS anahtar,
                           s.MesajSablonlari_Sira AS sira, s.MesajSablonlari_KullanimSayisi AS kullanim, CAST(s.Durum AS INT) AS durum,
                           t.tanim_MesajSablonTurleri_Adi AS tur_adi, t.tanim_MesajSablonTurleri_Kod AS tur_kod,
                           c.tanim_MesajKanallari_Adi AS kanal_adi, c.tanim_MesajKanallari_Simge AS simge, c.tanim_MesajKanallari_Renk AS renk,
                           h.MesajHesaplari_HesapAdi AS hesap_adi,
                           -- Otomasyon panelinde bu şablonu kullananlar
                           (SELECT STRING_AGG(x.ad, ', ') FROM (
                                SELECT ot.tanim_MesajSablonTurleri_Adi + CASE WHEN ot.tanim_MesajSablonTurleri_Sablon_id = s.MesajSablonlari_id THEN N'' ELSE N' (telefon eki)' END AS ad
                                FROM tanim_MesajSablonTurleri ot
                                WHERE ot.tanim_MesajSablonTurleri_Otomatik = 1 AND ot.Durum = 1
                                  AND s.MesajSablonlari_id IN (ot.tanim_MesajSablonTurleri_Sablon_id, ot.tanim_MesajSablonTurleri_EkSablon_id)) x) AS otomasyon
                    FROM MesajSablonlari s
                    JOIN tanim_MesajSablonTurleri t ON t.tanim_MesajSablonTurleri_id = s.MesajSablonlari_Tur_id
                    LEFT JOIN tanim_MesajKanallari c ON c.tanim_MesajKanallari_id = s.MesajSablonlari_Kanal_id
                    LEFT JOIN MesajHesaplari h ON h.MesajHesaplari_id = s.MesajSablonlari_Hesap_id
                    WHERE " . implode(' AND ', $w) . "
                    ORDER BY t.tanim_MesajSablonTurleri_Sira, s.MesajSablonlari_Sira, s.MesajSablonlari_Baslik", $p);
                echo json_encode(['success' => true, 'data' => $rows], JSON_UNESCAPED_UNICODE);
                break;
            }

            case 'sablonGetir': {
                $id = (int)($_POST['id'] ?? 0);
                $s  = $db->fetchOne("
                    SELECT MesajSablonlari_id AS id, MesajSablonlari_Tur_id AS tur_id, MesajSablonlari_Kanal_id AS kanal_id,
                           MesajSablonlari_Hesap_id AS hesap_id, MesajSablonlari_Baslik AS baslik, MesajSablonlari_KisaKod AS kisa_kod,
                           MesajSablonlari_Metin AS metin, MesajSablonlari_AnahtarKelimeler AS anahtar,
                           MesajSablonlari_Sira AS sira, CAST(Durum AS INT) AS durum
                    FROM MesajSablonlari WHERE MesajSablonlari_id = ?
                      AND (MesajSablonlari_Hesap_id IS NULL OR MesajSablonlari_Hesap_id IN ($hesapIn))", [$id]);
                if (!$s) { echo json_encode(['success' => false, 'message' => 'Şablon bulunamadı.']); break; }
                echo json_encode(['success' => true, 'data' => $s], JSON_UNESCAPED_UNICODE);
                break;
            }

            case 'sablonKaydet': {
                $id     = (int)($_POST['id'] ?? 0);
                $turId  = (int)($_POST['tur_id'] ?? 0);
                $hesapId = (int)($_POST['hesap_id'] ?? 0);
                $kanalId = (int)($_POST['kanal_id'] ?? 0);
                $baslik = trim((string)($_POST['baslik'] ?? ''));
                $metin  = trim(str_replace("\r\n", "\n", (string)($_POST['metin'] ?? '')));
                $kisa   = mb_strtolower(ltrim(trim((string)($_POST['kisa_kod'] ?? '')), '/'), 'UTF-8');
                $anahtar = trim((string)($_POST['anahtar'] ?? ''));

                // Şablon yalnız metindir; otomatik türler Otomasyonlar panelinden seçilir
                $tur = $db->fetchOne("SELECT tanim_MesajSablonTurleri_Kod AS kod FROM tanim_MesajSablonTurleri
                                      WHERE tanim_MesajSablonTurleri_id = ? AND tanim_MesajSablonTurleri_Otomatik = 0 AND Durum = 1", [$turId]);
                $hata = null;
                if (!$tur)                                   $hata = 'Şablon türü seçin.';
                elseif ($baslik === '')                      $hata = 'Başlık zorunlu.';
                elseif (mb_strlen($baslik) > 150)            $hata = 'Başlık en fazla 150 karakter olabilir.';
                elseif ($metin === '')                       $hata = 'Mesaj metni zorunlu.';
                elseif (mb_strlen($metin) > MesajGonderim::METIN_SINIRI) $hata = 'Metin en fazla ' . MesajGonderim::METIN_SINIRI . ' karakter olabilir.';
                elseif ($kisa !== '' && !preg_match('/^[\p{L}0-9_-]{2,30}$/u', $kisa)) $hata = 'Kısa kod 2-30 karakter; harf, rakam, - ve _ içerebilir.';
                elseif (mb_strlen($anahtar) > 500)           $hata = 'Anahtar kelimeler en fazla 500 karakter olabilir.';
                elseif ($hesapId > 0 && !in_array($hesapId, $hesapIdler, true)) $hata = 'Geçersiz hesap.';
                if (!$hata && $kisa !== '' && $db->fetchOne("SELECT 1 AS x FROM MesajSablonlari WHERE MesajSablonlari_KisaKod = ? AND MesajSablonlari_id <> ? AND Durum = 1", [$kisa, $id])) {
                    $hata = "'/$kisa' kısa kodu başka bir aktif şablonda kullanılıyor.";
                }
                if ($hata) { echo json_encode(['success' => false, 'message' => $hata]); break; }

                // Hesap seçildiyse kanal hesabın kanalıdır
                if ($hesapId > 0) {
                    $kanalId = (int)$db->fetchOne("SELECT MesajHesaplari_Kanal_id AS k FROM MesajHesaplari WHERE MesajHesaplari_id = ?", [$hesapId])['k'];
                } elseif ($kanalId > 0 && !$db->fetchOne("SELECT 1 AS x FROM tanim_MesajKanallari WHERE tanim_MesajKanallari_id = ? AND Durum = 1", [$kanalId])) {
                    echo json_encode(['success' => false, 'message' => 'Geçersiz kanal.']); break;
                }
                $yorumTuru = str_starts_with((string)$tur['kod'], 'YORUM_');
                $now  = date('Y-m-d H:i:s');
                $alan = [
                    'MesajSablonlari_Tur_id'           => $turId,
                    'MesajSablonlari_Kanal_id'         => $kanalId ?: null,
                    'MesajSablonlari_Hesap_id'         => $hesapId ?: null,
                    'MesajSablonlari_Baslik'           => $baslik,
                    'MesajSablonlari_KisaKod'          => $kisa !== '' ? $kisa : null,
                    'MesajSablonlari_Metin'            => $metin,
                    'MesajSablonlari_AnahtarKelimeler' => ($yorumTuru && $anahtar !== '') ? $anahtar : null,
                    'MesajSablonlari_Sira'             => (int)($_POST['sira'] ?? 0),
                    'Durum'                            => ($_POST['durum'] ?? '1') === '1' ? 1 : 0,
                ];
                if ($id > 0) {
                    if (!$db->fetchOne("SELECT 1 AS x FROM MesajSablonlari WHERE MesajSablonlari_id = ? AND (MesajSablonlari_Hesap_id IS NULL OR MesajSablonlari_Hesap_id IN ($hesapIn))", [$id])) {
                        echo json_encode(['success' => false, 'message' => 'Şablon bulunamadı.']); break;
                    }
                    $db->update('MesajSablonlari', $alan + ['GuncelleyenKullanici' => $benId, 'GuncellemeTarihi' => $now], ['MesajSablonlari_id' => $id]);
                } else {
                    $id = (int)$db->insert('MesajSablonlari', $alan + ['OlusturanKullanici' => $benId, 'OlusturmaTarihi' => $now]);
                }

                echo json_encode(['success' => true, 'message' => 'Şablon kaydedildi.', 'id' => $id]);
                break;
            }

            // ─── Otomasyonlar paneli: tanim_MesajSablonTurleri (Otomatik = 1) satırları ───
            case 'otomasyonGetir': {
                $rows = $db->fetchAll("
                    SELECT tanim_MesajSablonTurleri_id AS id, tanim_MesajSablonTurleri_Kod AS kod, tanim_MesajSablonTurleri_Adi AS adi,
                           tanim_MesajSablonTurleri_Aciklama AS aciklama,
                           tanim_MesajSablonTurleri_Sablon_id AS sablon_id, tanim_MesajSablonTurleri_EkSablon_id AS ek_id,
                           tanim_MesajSablonTurleri_GecikmeDakika AS gecikme, tanim_MesajSablonTurleri_AnahtarKelimeler AS anahtar,
                           CONVERT(VARCHAR(16), GuncellemeTarihi, 120) AS guncelleme
                    FROM tanim_MesajSablonTurleri WHERE tanim_MesajSablonTurleri_Otomatik = 1 AND Durum = 1
                    ORDER BY tanim_MesajSablonTurleri_Sira");
                foreach ($rows as &$r) {
                    $r['durumlar'] = $r['sablon_id'] ? array_map('intval', array_column($db->fetchAll("
                        SELECT MesajSablonBasvuruDurumlari_BasvuruDurum_id AS id FROM MesajSablonBasvuruDurumlari
                        WHERE MesajSablonBasvuruDurumlari_Sablon_id = ? AND Durum = 1", [(int)$r['sablon_id']]), 'id')) : [];
                }
                unset($r);
                echo json_encode(['success' => true, 'data' => $rows], JSON_UNESCAPED_UNICODE);
                break;
            }

            case 'otomasyonKaydet': {
                $turId   = (int)($_POST['tur_id'] ?? 0);
                $sablonId = (int)($_POST['sablon_id'] ?? 0);
                $ekId    = (int)($_POST['ek_id'] ?? 0);
                $gecikme = (int)($_POST['gecikme'] ?? 0);
                $anahtar = trim((string)($_POST['anahtar'] ?? ''));
                $durumIdler = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['durumlar'] ?? [])))));

                $tur = $db->fetchOne("SELECT tanim_MesajSablonTurleri_Kod AS kod, tanim_MesajSablonTurleri_Adi AS adi FROM tanim_MesajSablonTurleri
                                      WHERE tanim_MesajSablonTurleri_id = ? AND tanim_MesajSablonTurleri_Otomatik = 1 AND Durum = 1", [$turId]);
                $sablonVar = fn(int $sid) => (bool)$db->fetchOne("SELECT 1 AS x FROM MesajSablonlari WHERE MesajSablonlari_id = ? AND Durum = 1
                                                                  AND (MesajSablonlari_Hesap_id IS NULL OR MesajSablonlari_Hesap_id IN ($hesapIn))", [$sid]);
                $hata = null;
                if (!$tur)                                         $hata = 'Otomasyon bulunamadı.';
                elseif ($sablonId > 0 && !$sablonVar($sablonId))   $hata = 'Seçilen şablon bulunamadı ya da pasif.';
                elseif ($ekId > 0 && !$sablonVar($ekId))           $hata = 'Seçilen ek şablon bulunamadı ya da pasif.';
                elseif ($ekId > 0 && $ekId === $sablonId)          $hata = 'Ek şablon, ana şablonla aynı olamaz.';
                elseif ($gecikme < 0 || $gecikme > 10080)          $hata = 'Gecikme 0 ile 10080 dakika (7 gün) arasında olmalı.';
                elseif (mb_strlen($anahtar) > 500)                 $hata = 'Anahtar kelimeler en fazla 500 karakter olabilir.';
                elseif ($sablonId > 0 && $tur['kod'] === 'MEMNUNIYET' && !$durumIdler) $hata = 'Memnuniyet için en az bir başvuru durumu seçin.';
                if (!$hata && $sablonId > 0 && $ekId > 0) {
                    $uz = $db->fetchOne("SELECT SUM(LEN(MesajSablonlari_Metin)) AS c FROM MesajSablonlari WHERE MesajSablonlari_id IN (?, ?)", [$sablonId, $ekId]);
                    if ((int)$uz['c'] + 2 > MesajGonderim::METIN_SINIRI) $hata = 'Şablon ve ek şablon birlikte ' . MesajGonderim::METIN_SINIRI . ' karakteri geçiyor.';
                }
                if ($hata) { echo json_encode(['success' => false, 'message' => $hata]); break; }

                $now = date('Y-m-d H:i:s');
                // GuncellemeTarihi = otomasyonun açılış anı (öncesine geriye dönük gönderim yapılmaz)
                $db->update('tanim_MesajSablonTurleri', [
                    'tanim_MesajSablonTurleri_Sablon_id'        => $sablonId ?: null,
                    'tanim_MesajSablonTurleri_EkSablon_id'      => ($tur['kod'] === 'ILK_MESAJ' && $sablonId && $ekId) ? $ekId : null,
                    'tanim_MesajSablonTurleri_GecikmeDakika'    => $sablonId ? $gecikme : 0,
                    'tanim_MesajSablonTurleri_AnahtarKelimeler' => ($tur['kod'] === 'YORUM_OZEL' && $anahtar !== '') ? $anahtar : null,
                    'GuncelleyenKullanici'                      => $benId,
                    'GuncellemeTarihi'                          => $now,
                ], ['tanim_MesajSablonTurleri_id' => $turId]);

                // Memnuniyet tetikleyen durumlar seçilen şablona bağlı tutulur
                if ($tur['kod'] === 'MEMNUNIYET' && $sablonId) {
                    $db->execute("DELETE FROM MesajSablonBasvuruDurumlari WHERE MesajSablonBasvuruDurumlari_Sablon_id = ?", [$sablonId]);
                    foreach ($durumIdler as $d) {
                        if (!$db->fetchOne("SELECT 1 AS x FROM BasvuruDurum WHERE BasvuruDurum_id = ?", [$d])) continue;
                        $db->insert('MesajSablonBasvuruDurumlari', [
                            'MesajSablonBasvuruDurumlari_Sablon_id' => $sablonId, 'MesajSablonBasvuruDurumlari_BasvuruDurum_id' => $d,
                            'OlusturanKullanici' => $benId, 'OlusturmaTarihi' => $now, 'Durum' => 1,
                        ]);
                    }
                }
                echo json_encode(['success' => true, 'message' => $tur['adi'] . ($sablonId ? ' kaydedildi.' : ' kapatıldı.')], JSON_UNESCAPED_UNICODE);
                break;
            }

            case 'sablonDurum': {
                $id = (int)($_POST['id'] ?? 0);
                $d  = ($_POST['durum'] ?? '') === '1' ? 1 : 0;
                $s  = $db->fetchOne("SELECT MesajSablonlari_KisaKod AS kisa FROM MesajSablonlari WHERE MesajSablonlari_id = ?
                                     AND (MesajSablonlari_Hesap_id IS NULL OR MesajSablonlari_Hesap_id IN ($hesapIn))", [$id]);
                if (!$s) { echo json_encode(['success' => false, 'message' => 'Şablon bulunamadı.']); break; }
                $oto = $db->fetchOne("SELECT STRING_AGG(tanim_MesajSablonTurleri_Adi, ', ') AS adlar FROM tanim_MesajSablonTurleri
                                      WHERE ? IN (tanim_MesajSablonTurleri_Sablon_id, tanim_MesajSablonTurleri_EkSablon_id)", [$id]);
                if (!$d && !empty($oto['adlar'])) {
                    echo json_encode(['success' => false, 'message' => "Şablon otomasyonda kullanılıyor ({$oto['adlar']}); önce Otomasyonlar panelinden değiştirin."], JSON_UNESCAPED_UNICODE); break;
                }
                if ($d && $s['kisa'] && $db->fetchOne("SELECT 1 AS x FROM MesajSablonlari WHERE MesajSablonlari_KisaKod = ? AND MesajSablonlari_id <> ? AND Durum = 1", [$s['kisa'], $id])) {
                    echo json_encode(['success' => false, 'message' => "'/{$s['kisa']}' kısa kodu başka bir aktif şablonda kullanılıyor."]); break;
                }
                $db->update('MesajSablonlari', ['Durum' => $d, 'GuncelleyenKullanici' => $benId, 'GuncellemeTarihi' => date('Y-m-d H:i:s')], ['MesajSablonlari_id' => $id]);
                echo json_encode(['success' => true, 'message' => $d ? 'Şablon aktif.' : 'Şablon pasif.']);
                break;
            }

            // ─── Otomatik gönderim kuyruğu (MesajOtomasyon) ───
            case 'otomatikListe': {
                $kapsam = "COALESCE(k.MesajKonusmalari_Hesap_id, y.MesajYorumlari_Hesap_id) IN ($hesapIn)";
                $kaynak = "FROM MesajOtomatikGonderimler o
                           JOIN MesajSablonlari s ON s.MesajSablonlari_id = o.MesajOtomatikGonderimler_Sablon_id
                           LEFT JOIN MesajKonusmalari k ON k.MesajKonusmalari_id = o.MesajOtomatikGonderimler_Konusma_id
                           LEFT JOIN MesajYorumlari y ON y.MesajYorumlari_id = o.MesajOtomatikGonderimler_Yorum_id";
                $w = ["o.Durum = 1", $kapsam]; $p = [];
                $tw = $w;
                $d = (int)($_POST['f_otodurum'] ?? 0);
                if ($d > 0) { $w[] = "o.MesajOtomatikGonderimler_MesajDurum_id = ?"; $p[] = $d; }
                $hid = (int)($_POST['f_hesap'] ?? 0);
                if ($hid > 0) { $w[] = "COALESCE(k.MesajKonusmalari_Hesap_id, y.MesajYorumlari_Hesap_id) = ?"; $p[] = $hid; }
                $start  = max(0, (int)($_POST['start'] ?? 0));
                $length = (int)($_POST['length'] ?? 25);
                $length = ($length < 1 || $length > 100) ? 25 : $length;

                $toplam = (int)($db->fetchOne("SELECT COUNT(*) AS c $kaynak WHERE " . implode(' AND ', $tw))['c'] ?? 0);
                $filtre = (int)($db->fetchOne("SELECT COUNT(*) AS c $kaynak WHERE " . implode(' AND ', $w), $p)['c'] ?? 0);

                $rows = $db->fetchAll("
                    WITH Sayfa AS (
                        SELECT o.MesajOtomatikGonderimler_id AS id
                        $kaynak
                        WHERE " . implode(' AND ', $w) . "
                        ORDER BY o.MesajOtomatikGonderimler_id DESC
                        OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
                    )
                    SELECT o.MesajOtomatikGonderimler_id AS id,
                           CONVERT(VARCHAR(19), o.MesajOtomatikGonderimler_PlanlananTarih, 120) AS plan,
                           CONVERT(VARCHAR(19), o.MesajOtomatikGonderimler_GonderimTarihi, 120) AS gonderim,
                           o.MesajOtomatikGonderimler_Hata AS hata, o.MesajOtomatikGonderimler_Deneme AS deneme,
                           o.MesajOtomatikGonderimler_Konusma_id AS konusma_id, o.MesajOtomatikGonderimler_Yorum_id AS yorum_id,
                           s.MesajSablonlari_Baslik AS sablon, t.tanim_MesajSablonTurleri_Adi AS tur_adi, -- otomasyon türü (kuyruk satırından)
                           md.tanim_MesajDurumlari_Kod AS durum_kod, md.tanim_MesajDurumlari_Adi AS durum_adi, md.tanim_MesajDurumlari_Renk AS durum_renk,
                           COALESCE(NULLIF(k.MesajKonusmalari_KarsiTarafAdi, ''), " . BASVURU_ADI_SQL . ",
                                    NULLIF(k.MesajKonusmalari_KarsiTarafKullaniciAdi, ''), y.MesajYorumlari_KarsiTarafAdi) AS kisi,
                           LEFT(y.MesajYorumlari_Metin, 200) AS yorum,
                           c.tanim_MesajKanallari_Simge AS simge, c.tanim_MesajKanallari_Renk AS renk, h.MesajHesaplari_HesapAdi AS hesap_adi
                    FROM Sayfa sy
                    JOIN MesajOtomatikGonderimler o ON o.MesajOtomatikGonderimler_id = sy.id
                    JOIN MesajSablonlari s ON s.MesajSablonlari_id = o.MesajOtomatikGonderimler_Sablon_id
                    JOIN tanim_MesajSablonTurleri t ON t.tanim_MesajSablonTurleri_Kod = CASE WHEN o.MesajOtomatikGonderimler_Yorum_id IS NOT NULL THEN 'YORUM_OZEL'
                                                     WHEN o.MesajOtomatikGonderimler_Basvurular_id IS NOT NULL THEN 'MEMNUNIYET' ELSE 'ILK_MESAJ' END
                    JOIN tanim_MesajDurumlari md ON md.tanim_MesajDurumlari_id = o.MesajOtomatikGonderimler_MesajDurum_id
                    LEFT JOIN MesajKonusmalari k ON k.MesajKonusmalari_id = o.MesajOtomatikGonderimler_Konusma_id
                    LEFT JOIN MesajYorumlari y ON y.MesajYorumlari_id = o.MesajOtomatikGonderimler_Yorum_id
                    LEFT JOIN Basvurular b ON b.Basvurular_id = COALESCE(o.MesajOtomatikGonderimler_Basvurular_id, k.MesajKonusmalari_Basvurular_id)
                    JOIN MesajHesaplari h ON h.MesajHesaplari_id = COALESCE(k.MesajKonusmalari_Hesap_id, y.MesajYorumlari_Hesap_id)
                    JOIN tanim_MesajKanallari c ON c.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
                    ORDER BY o.MesajOtomatikGonderimler_id DESC",
                    array_merge($p, [$start, $length]));

                echo json_encode(['draw' => (int)($_POST['draw'] ?? 0), 'recordsTotal' => $toplam,
                                  'recordsFiltered' => $filtre, 'data' => $rows], JSON_UNESCAPED_UNICODE);
                break;
            }

            case 'otomatikIptal': {
                $id = (int)($_POST['id'] ?? 0);
                $bekliyor = MesajGonderim::durumId($db, 'BEKLIYOR');
                $o = $db->fetchOne("
                    SELECT o.MesajOtomatikGonderimler_id AS id FROM MesajOtomatikGonderimler o
                    LEFT JOIN MesajKonusmalari k ON k.MesajKonusmalari_id = o.MesajOtomatikGonderimler_Konusma_id
                    LEFT JOIN MesajYorumlari y ON y.MesajYorumlari_id = o.MesajOtomatikGonderimler_Yorum_id
                    WHERE o.MesajOtomatikGonderimler_id = ? AND o.MesajOtomatikGonderimler_MesajDurum_id = ?
                      AND COALESCE(k.MesajKonusmalari_Hesap_id, y.MesajYorumlari_Hesap_id) IN ($hesapIn)", [$id, $bekliyor]);
                if (!$o) { echo json_encode(['success' => false, 'message' => 'Bekleyen gönderim bulunamadı (gönderilmiş olabilir).']); break; }
                $db->execute("
                    UPDATE MesajOtomatikGonderimler SET MesajOtomatikGonderimler_MesajDurum_id = ?, MesajOtomatikGonderimler_Hata = ?,
                           GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                    WHERE MesajOtomatikGonderimler_id = ? AND MesajOtomatikGonderimler_MesajDurum_id = ?",
                    [MesajGonderim::durumId($db, 'ATLANDI'), 'Elle iptal edildi.', $benId, date('Y-m-d H:i:s'), $id, $bekliyor]);
                echo json_encode(['success' => true, 'message' => 'Gönderim iptal edildi.']);
                break;
            }

            case 'sablonSil': {
                $id = (int)($_POST['id'] ?? 0);
                if (!$db->fetchOne("SELECT 1 AS x FROM MesajSablonlari WHERE MesajSablonlari_id = ? AND (MesajSablonlari_Hesap_id IS NULL OR MesajSablonlari_Hesap_id IN ($hesapIn))", [$id])) {
                    echo json_encode(['success' => false, 'message' => 'Şablon bulunamadı.']); break;
                }
                $oto = $db->fetchOne("SELECT STRING_AGG(tanim_MesajSablonTurleri_Adi, ', ') AS adlar FROM tanim_MesajSablonTurleri
                                      WHERE ? IN (tanim_MesajSablonTurleri_Sablon_id, tanim_MesajSablonTurleri_EkSablon_id)", [$id]);
                if (!empty($oto['adlar'])) {
                    echo json_encode(['success' => false, 'message' => "Şablon otomasyonda kullanılıyor ({$oto['adlar']}); önce Otomasyonlar panelinden değiştirin."], JSON_UNESCAPED_UNICODE); break;
                }
                // Gönderilmiş mesajlarda iz var → silinmez, pasife alınır (geçmiş kayıtlar şablonunu göstermeye devam eder)
                $iz = $db->fetchOne("
                    SELECT (SELECT COUNT(*) FROM Mesajlar WHERE Mesajlar_Sablon_id = ?)
                         + (SELECT COUNT(*) FROM MesajYorumlari WHERE MesajYorumlari_Sablon_id = ?)
                         + (SELECT COUNT(*) FROM MesajOtomatikGonderimler WHERE MesajOtomatikGonderimler_Sablon_id = ?) AS c", [$id, $id, $id]);
                if ((int)$iz['c'] > 0) {
                    echo json_encode(['success' => false, 'message' => 'Bu şablonla mesaj gönderilmiş; silinemez. Pasife alabilirsiniz.']); break;
                }
                $db->execute("DELETE FROM MesajSablonBasvuruDurumlari WHERE MesajSablonBasvuruDurumlari_Sablon_id = ?", [$id]);
                $db->execute("DELETE FROM MesajSablonlari WHERE MesajSablonlari_id = ?", [$id]);
                echo json_encode(['success' => true, 'message' => 'Şablon silindi.']);
                break;
            }

            // Yazışma / yorum penceresindeki "hazır yanıt" listesi (şablon kaydedilince tazelenir)
            case 'sablonlarSecim': {
                echo json_encode(['success' => true, 'data' => sablonlarSecim($db, $hesapIn)], JSON_UNESCAPED_UNICODE);
                break;
            }

            default:
                echo json_encode(['success' => false, 'message' => 'Geçersiz işlem.']);
        }
    } catch (Throwable $e) {
        error_log('[mesaj-merkezi] ' . $action . ': ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'İşlem sırasında hata oluştu.']);
    }
    exit;
}

// ═══ Sayfa verileri ══════════════════════════════════════════════════════════
$durumlar = $db->fetchAll("
    SELECT tanim_MesajKonusmaDurumlari_id AS id, tanim_MesajKonusmaDurumlari_Adi AS adi, tanim_MesajKonusmaDurumlari_Renk AS renk
    FROM tanim_MesajKonusmaDurumlari WHERE Durum = 1 ORDER BY tanim_MesajKonusmaDurumlari_Sira, tanim_MesajKonusmaDurumlari_id");
$kullanicilar = $db->fetchAll("
    SELECT kullanici_id AS id, LTRIM(CONCAT(kullanici_ad, ' ', kullanici_soyad)) AS ad
    FROM kullanicilar WHERE kullanici_durum = 1 ORDER BY kullanici_ad, kullanici_soyad");
$sablonlar = sablonlarSecim($db, $hesapIn);
$sablonTurleri = $db->fetchAll("
    SELECT tanim_MesajSablonTurleri_id AS id, tanim_MesajSablonTurleri_Adi AS adi, tanim_MesajSablonTurleri_Kod AS kod,
           CAST(tanim_MesajSablonTurleri_Otomatik AS INT) AS otomatik, tanim_MesajSablonTurleri_Aciklama AS aciklama
    FROM tanim_MesajSablonTurleri WHERE Durum = 1 ORDER BY tanim_MesajSablonTurleri_Sira");
$otomasyonlar = $db->fetchAll("
    SELECT tanim_MesajSablonTurleri_id AS id, tanim_MesajSablonTurleri_Kod AS kod, tanim_MesajSablonTurleri_Adi AS adi,
           tanim_MesajSablonTurleri_Aciklama AS aciklama
    FROM tanim_MesajSablonTurleri WHERE tanim_MesajSablonTurleri_Otomatik = 1 AND Durum = 1 ORDER BY tanim_MesajSablonTurleri_Sira");
$otoDurumlari = $db->fetchAll("
    SELECT tanim_MesajDurumlari_id AS id, tanim_MesajDurumlari_Adi AS adi FROM tanim_MesajDurumlari
    WHERE Durum = 1 AND tanim_MesajDurumlari_Kod IN ('BEKLIYOR', 'GONDERILDI', 'HATA', 'ATLANDI') ORDER BY tanim_MesajDurumlari_Sira");
$kanallar = $db->fetchAll("
    SELECT tanim_MesajKanallari_id AS id, tanim_MesajKanallari_Adi AS adi
    FROM tanim_MesajKanallari WHERE Durum = 1 ORDER BY tanim_MesajKanallari_Sira");
$basvuruDurumlari = $db->fetchAll("SELECT BasvuruDurum_id AS id, BasvuruDurum_Mesaj AS adi FROM BasvuruDurum ORDER BY BasvuruDurum_Mesaj");
// ─── Bilinen kısıtlamalar (sayfada bilgi paneli; durumlar canlı veriden) ───
$kisitlar = [];
$adsiz = (int)($db->fetchOne("SELECT COUNT(*) AS c FROM MesajKonusmalari WHERE Durum = 1 AND MesajKonusmalari_Hesap_id IN ($hesapIn)
                              AND ISNULL(MesajKonusmalari_KarsiTarafAdi, '') = ''")['c'] ?? 0);
$kisitlar[] = ['bi-hourglass-split', 'Meta uygulaması geliştirme modunda (App Review bekleniyor)',
    'Facebook kişi adları gelmiyor' . ($adsiz ? " ($adsiz konuşma \"İsimsiz kişi\" görünüyor; form konuşmalarında ad Formlar sekmesinde formdan alınır)" : '')
    . '. Instagram\'da yalnız test kullanıcılarının mesajları anında gelir.'];
if (in_array('IG', array_column($hesaplar, 'kod'), true)) {
    $senkron = $db->fetchOne("SELECT TOP 1 CONVERT(VARCHAR(16), CronZamanlamalar_SonCalisma, 120) AS son, CronZamanlamalar_Ad AS ad
                              FROM CronZamanlamalar WHERE Durum = 1 AND CronZamanlamalar_SabitParametreler LIKE '%\"islem\":\"mesaj_senkron\"%'
                              ORDER BY CronZamanlamalar_SonCalisma DESC");
    $kisitlar[] = $senkron
        ? ['bi-arrow-repeat', 'Instagram müşteri mesajları anlık değil', 'Senkron zamanlayıcısıyla gelir ("' . $senkron['ad'] . '"'
            . ($senkron['son'] ? ', son çalışma ' . date('d.m.Y H:i', strtotime($senkron['son'])) : '') . '). Meta kotası dolarsa tur erken durur, sonraki turda tamamlanır.']
        : ['bi-exclamation-triangle text-danger', 'Instagram senkronu kapalı', 'Aktif mesaj_senkron zamanlayıcısı yok; müşteri DM\'leri panele gelmiyor (Cron Yönetimi).'];
}
$kisitlar[] = ['bi-send', 'Gönderim pilot aşamada', 'Yalnız metin gönderilebilir (fotoğraf / dosya yok). Instagram\'da gerçek müşteriye gönderim App Review sonrası kesinleşecek; başarısız mesaj kırmızı "Hata" ile işaretlenir.'];
$kisitlar[] = ['bi-clock-history', 'Meta mesajlaşma kuralları', MesajGonderim::temsilciEtiketiOnayli($db)
    ? 'Son müşteri mesajından 24 saat sonra yanıt yalnız 7 güne kadar "Temsilci" etiketiyle gider, sonrası gönderilemez. Yoruma özel mesaj 7 gün içinde ve bir kez gönderilebilir.'
    : 'Son müşteri mesajından 24 saat sonra mesaj gönderilemez: "Temsilci yanıtı" (Human Agent) izni Meta onayı bekliyor. Kişi yeniden yazınca 24 saatlik pencere açılır. Yoruma özel mesaj 7 gün içinde ve bir kez gönderilebilir.'];
$otoSablon = (int)($db->fetchOne("SELECT COUNT(*) AS c FROM tanim_MesajSablonTurleri t JOIN MesajSablonlari s ON s.MesajSablonlari_id = t.tanim_MesajSablonTurleri_Sablon_id
                                  WHERE s.Durum = 1 AND t.Durum = 1 AND t.tanim_MesajSablonTurleri_Otomatik = 1")['c'] ?? 0);
$otoCron = $db->fetchOne("SELECT TOP 1 CONVERT(VARCHAR(16), CronZamanlamalar_SonCalisma, 120) AS son, CAST(Durum AS INT) AS aktif
                          FROM CronZamanlamalar WHERE CronZamanlamalar_SabitParametreler LIKE '%\"islem\":\"mesaj_otomasyon\"%'
                          ORDER BY Durum DESC, CronZamanlamalar_SonCalisma DESC");
if (!$otoCron || !(int)$otoCron['aktif']) {
    $kisitlar[] = ['bi-robot text-danger', 'Otomatik gönderim kapalı', 'mesaj_otomasyon zamanlayıcısı aktif değil (Cron Yönetimi); '
        . ($otoSablon ? "$otoSablon otomasyonda şablon seçili ama gönderilmiyor." : 'Otomasyonlar panelinde şablon da seçilmemiş.')];
} else {
    $kisitlar[] = ['bi-robot', 'Otomatik gönderim', ($otoSablon ? "$otoSablon otomasyon açık" : 'Açık otomasyon yok (Şablonlar → Otomasyonlar)')
        . '; 2 dakikada bir planlanır ve gönderilir' . ($otoCron['son'] ? ' (son çalışma ' . date('d.m.Y H:i', strtotime($otoCron['son'])) . ')' : '')
        . '. Memnuniyet mesajı 24 saat penceresi kapalıysa gönderilmez.'];
}
$kisitlar[] = ['bi-link-45deg', 'Facebook yorum – kişi eşleşmesi', 'Facebook yorum yapanın kimliği mesaj kimliğinden farklı; yorum, sohbette yalnız özel mesajla yanıtlandıysa görünür (Instagram\'da otomatik).'];
$kisitlar[] = ['bi-megaphone', 'Instagram reklam yorumları', 'Facebook reklam yorumlarının geldiği doğrulandı; Instagram reklam gönderilerine gelen yorumlar henüz doğrulanmadı.'];
$kisitlar[] = ['bi-person-badge', 'Bağlı hesaplar', $hesaplar ? implode(', ', array_map(fn($h) => $h['kanal'] . ': ' . ($h['adi'] ?: $h['kadi']), $hesaplar)) . '. Diğer sayfa / hesaplar henüz bağlı değil.' : 'Görebildiğiniz bağlı hesap yok.'];

// Şablon metninde desteklenen değişkenler (yazışmada / otomatik gönderimde doldurulur)
$sablonDegiskenleri = ['{ad}' => 'Kişinin adı', '{ad_soyad}' => 'Kişinin adı soyadı'];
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
        .mm-panel { height: calc(100vh - 330px); min-height: 480px; }
        .mm-liste { overflow-y: auto; }
        #konusmaTable > thead, #konusmaTable_wrapper .dataTables_scrollHead { display: none !important; }
        #konusmaTable { table-layout: fixed; width: 100% !important; }
        #konusmaTable td { padding: 0; border: 0; overflow: hidden; }
        #konusmaTable_wrapper .row { margin-left: 0; margin-right: 0; }
        #konusmaTable_wrapper .row > * { padding-left: .5rem; padding-right: .5rem; }
        .mm-konusma { display: flex; gap: .6rem; padding: .6rem .75rem; border-bottom: 1px solid var(--bs-border-color); cursor: pointer; }
        .mm-konusma:hover { background: var(--bs-tertiary-bg); }
        .mm-konusma.aktif { background: var(--bs-primary-bg-subtle); }
        .mm-avatar { width: 40px; height: 40px; border-radius: 50%; flex-shrink: 0; display: flex; align-items: center; justify-content: center;
                     font-weight: 600; color: #fff; position: relative; }
        .mm-avatar .mm-kanal { position: absolute; right: -3px; bottom: -3px; width: 18px; height: 18px; border-radius: 50%; font-size: .65rem;
                               display: flex; align-items: center; justify-content: center; background: #fff; border: 1px solid var(--bs-border-color); }
        .mm-yorum-kart { max-width: 75%; width: fit-content; margin: .35rem auto .35rem 0; padding: .5rem .75rem; border-radius: .75rem;
                         background: var(--bs-warning-bg-subtle); border: 1px dashed var(--bs-warning-border-subtle); }
        .mm-yorum-kart .mm-meta { font-size: .75rem; color: var(--bs-secondary-color); margin-top: .25rem; }
        .mm-ozet { color: var(--bs-secondary-color); font-size: .85rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
        .mm-okunmamis .mm-ad, .mm-okunmamis .mm-ozet { font-weight: 700; color: var(--bs-body-color); }
        .mm-sohbet { display: flex; flex-direction: column; }
        .mm-mesajlar { flex: 1; overflow-y: auto; padding: 1rem; background: var(--bs-tertiary-bg); }
        .mm-balon { width: fit-content; min-width: 120px; max-width: 75%;padding: .5rem .75rem; border-radius: .75rem; margin-bottom: .5rem; overflow-wrap: anywhere; white-space: pre-wrap; }
        .mm-gelen { background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); margin-right: auto; border-bottom-left-radius: .2rem; }
        .mm-giden { background: var(--bs-primary-bg-subtle); margin-left: auto; border-bottom-right-radius: .2rem; }
        .mm-giden.mm-hata { background: var(--bs-danger-bg-subtle); }
        .mm-meta { font-size: .72rem; color: var(--bs-secondary-color); margin-top: .2rem; white-space: normal; }
        .mm-balon img { max-width: 240px; max-height: 240px; border-radius: .5rem; display: block; }
        .mm-gun { text-align: center; font-size: .75rem; color: var(--bs-secondary-color); margin: .75rem 0; }
        .mm-yazma textarea { resize: none; }
        .mm-bos { display: flex; align-items: center; justify-content: center; height: 100%; color: var(--bs-secondary-color); flex-direction: column; }
        .mm-yan .select2-container { min-width: 160px; }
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
                    <div class="col-sm-6">
                        <h3 class="mb-0"><?= htmlspecialchars($pageTitle) ?></h3>
                        <?php if ($pageDescription): ?><small class="text-muted"><?= htmlspecialchars($pageDescription) ?></small><?php endif; ?>
                    </div>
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

                <!-- InfoBox -->
                <div class="row mb-1">
                    <div class="col-6 col-md-3">
                        <div class="info-box text-bg-primary">
                            <span class="info-box-icon"><i class="bi bi-chat-dots"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Açık Konuşma</span><span class="info-box-number" id="stat-acik">-</span></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="info-box text-bg-danger">
                            <span class="info-box-icon"><i class="bi bi-envelope-exclamation"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Okunmamış</span><span class="info-box-number" id="stat-okunmamis">-</span></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="info-box text-bg-success">
                            <span class="info-box-icon"><i class="bi bi-calendar-check"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Bugün Gelen Mesaj</span><span class="info-box-number" id="stat-bugun">-</span></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="info-box text-bg-warning">
                            <span class="info-box-icon"><i class="bi bi-chat-square-quote"></i></span>
                            <div class="info-box-content"><span class="info-box-text">Yanıt Bekleyen Yorum</span><span class="info-box-number" id="stat-yorum">-</span></div>
                        </div>
                    </div>
                </div>

                <!-- Bilinen kısıtlamalar -->
                <div class="card card-warning card-outline mb-3">
                    <div class="card-header py-2" role="button" data-bs-toggle="collapse" data-bs-target="#kisitKart" aria-expanded="false">
                        <h3 class="card-title fs-6 mb-0"><i class="bi bi-info-circle text-warning"></i> Bilinen kısıtlamalar
                            <span class="badge text-bg-warning ms-1"><?= count($kisitlar) ?></span></h3>
                        <div class="card-tools"><i class="bi bi-chevron-down"></i></div>
                    </div>
                    <div class="collapse" id="kisitKart">
                        <ul class="list-group list-group-flush small">
                            <?php foreach ($kisitlar as [$ikon, $baslik, $aciklama]): ?>
                                <li class="list-group-item d-flex gap-2">
                                    <i class="bi <?= htmlspecialchars($ikon) ?> mt-1"></i>
                                    <div><b><?= htmlspecialchars($baslik) ?></b><div class="text-muted"><?= htmlspecialchars($aciklama) ?></div></div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>

                <!-- Filtre -->
                <div class="card card-primary card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                        <div class="card-tools">
                            <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filterCard" aria-expanded="false">
                                <i class="bi bi-chevron-down"></i>
                            </button>
                        </div>
                    </div>
                    <div class="card-body collapse" id="filterCard">
                        <form id="filterForm">
                            <div class="row g-3">
                                <div class="col-md-3">
                                    <label class="form-label">Ara</label>
                                    <input type="text" class="form-control" id="f_ara" placeholder="Ad, kullanıcı adı, telefon, mesaj...">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Hesap</label>
                                    <select class="form-select" id="f_hesap">
                                        <option value="">Tümü</option>
                                        <?php foreach ($hesaplar as $h): ?>
                                            <option value="<?= (int)$h['id'] ?>"><?= htmlspecialchars($h['kanal'] . ' - ' . ($h['adi'] ?: $h['kadi'])) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2 f-mesaj">
                                    <label class="form-label">Durum</label>
                                    <select class="form-select" id="f_durum">
                                        <option value="">Tümü</option>
                                        <?php foreach ($durumlar as $d): ?><option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['adi']) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2 f-mesaj">
                                    <label class="form-label">Atanan</label>
                                    <select class="form-select" id="f_atanan">
                                        <option value="">Tümü</option>
                                        <option value="ben">Bana atananlar</option>
                                        <option value="bos">Atanmamış</option>
                                        <?php if (!$kendiKisitli): foreach ($kullanicilar as $u): ?>
                                            <option value="<?= (int)$u['id'] ?>"><?= htmlspecialchars($u['ad']) ?></option>
                                        <?php endforeach; endif; ?>
                                    </select>
                                </div>
                                <div class="col-md-2 f-mesaj">
                                    <label class="form-label">Başvuru</label>
                                    <select class="form-select" id="f_basvuru">
                                        <option value="">Tümü</option>
                                        <option value="1">Bağlı</option>
                                        <option value="0">Bağlı değil</option>
                                    </select>
                                </div>
                                <div class="col-md-2 f-yorum d-none">
                                    <label class="form-label">Yanıt</label>
                                    <select class="form-select" id="f_yanit">
                                        <option value="">Tümü</option>
                                        <option value="0" selected>Yanıt bekleyen</option>
                                        <option value="1">Yanıtlanan</option>
                                    </select>
                                </div>
                                <div class="col-md-2 f-form d-none">
                                    <label class="form-label">Yazışma</label>
                                    <select class="form-select" id="f_yazisma">
                                        <option value="">Tümü</option>
                                        <option value="1">Yazışma var</option>
                                        <option value="0">Yalnız form</option>
                                    </select>
                                </div>
                                <div class="col-md-3 f-sablon d-none">
                                    <label class="form-label">Şablon Türü</label>
                                    <select class="form-select" id="f_tur">
                                        <option value="">Tümü</option>
                                        <?php foreach (array_filter($sablonTurleri, fn($t) => !(int)$t['otomatik']) as $t): ?><option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['adi']) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3 f-sablon d-none">
                                    <label class="form-label">Otomatik Gönderim Durumu</label>
                                    <select class="form-select" id="f_otodurum">
                                        <option value="">Tümü</option>
                                        <?php foreach ($otoDurumlari as $d): ?><option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['adi']) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3 f-mesaj d-flex align-items-end">
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" role="switch" id="f_okunmamis" value="1">
                                        <label class="form-check-label" for="f_okunmamis">Yalnız okunmamışlar</label>
                                    </div>
                                </div>
                                <div class="col-md-3 f-gizli d-flex align-items-end">
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" role="switch" id="f_gizli" value="1">
                                        <label class="form-check-label" for="f_gizli">Gizlenenleri de göster</label>
                                    </div>
                                </div>
                            </div>
                            <div class="mt-3">
                                <button type="submit" class="btn btn-primary"><i class="bi bi-search me-1"></i>Filtrele</button>
                                <button type="button" class="btn btn-secondary" id="clearFilters"><i class="bi bi-x-circle me-1"></i>Temizle</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Sekmeler -->
                <ul class="nav nav-tabs mb-3" role="tablist">
                    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabMesaj" type="button" data-sekme="mesaj"><i class="bi bi-chat-dots me-1"></i>Mesajlar</button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabYorum" type="button" data-sekme="yorum"><i class="bi bi-chat-square-quote me-1"></i>Yorumlar <span class="badge text-bg-warning d-none" id="yorumRozet"></span></button></li>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabForm" type="button" data-sekme="form"><i class="bi bi-ui-checks me-1"></i>Formlar <span class="badge text-bg-info d-none" id="formRozet" title="Bugün gelen form"></span></button></li>
                    <?php if ($yazabilir): ?>
                    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabSablon" type="button" data-sekme="sablon"><i class="bi bi-file-text me-1"></i>Şablonlar</button></li>
                    <?php endif; ?>
                </ul>

                <div class="tab-content">
                    <!-- ═══ MESAJLAR ═══ -->
                    <div class="tab-pane fade show active" id="tabMesaj">
                        <div class="row g-3">
                            <div class="col-lg-4">
                                <div class="card mm-panel mb-0">
                                    <div class="card-body p-0 mm-liste">
                                        <table class="table mb-0 w-100" id="konusmaTable"><thead><tr><th>Konuşma</th></tr></thead></table>
                                    </div>
                                </div>
                            </div>
                            <div class="col-lg-8">
                                <div class="card mm-panel mm-sohbet mb-0" id="sohbetKart">
                                    <div class="mm-bos" id="sohbetBos"><i class="bi bi-chat-left-text fs-1 mb-2"></i>Soldan bir konuşma seçin.</div>

                                    <div class="d-none h-100 flex-column" id="sohbetIcerik">
                                        <div class="card-header">
                                            <div class="d-flex flex-wrap align-items-center gap-2">
                                                <div class="me-auto">
                                                    <div class="fw-bold" id="sAd"></div>
                                                    <div class="small text-muted" id="sAlt"></div>
                                                </div>
                                                <div class="mm-yan d-flex flex-wrap gap-2 align-items-center">
                                                    <select class="form-select form-select-sm" id="sDurum" <?= $yazabilir ? '' : 'disabled' ?>>
                                                        <?php foreach ($durumlar as $d): ?><option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['adi']) ?></option><?php endforeach; ?>
                                                    </select>
                                                    <select class="form-select form-select-sm" id="sAtanan" <?= ($yazabilir && !$kendiKisitli) ? '' : 'disabled' ?>>
                                                        <option value="0">Atanmamış</option>
                                                        <?php foreach ($kullanicilar as $u): ?><option value="<?= (int)$u['id'] ?>"><?= htmlspecialchars($u['ad']) ?></option><?php endforeach; ?>
                                                    </select>
                                                    <?php if ($yazabilir): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="sGizleBtn" title="Yeni mesaj gelene kadar listeden gizle"><i class="bi bi-eye-slash"></i> Gizle</button>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="d-flex flex-wrap align-items-center gap-3 mt-2 small" id="sBilgi"></div>
                                        </div>

                                        <div class="mm-mesajlar" id="mesajlar"></div>

                                        <?php if ($yazabilir): ?>
                                        <div class="card-footer mm-yazma">
                                            <div class="small mb-2 d-none" id="pencereUyari"></div>
                                            <div class="mb-2 d-none" id="sablonKutu">
                                                <select class="form-select form-select-sm" id="sablonSec"><option value="">Hazır yanıt seç...</option></select>
                                            </div>
                                            <div class="d-flex gap-2">
                                                <textarea class="form-control" id="yanitMetin" rows="2" maxlength="<?= MesajGonderim::METIN_SINIRI ?>" placeholder="Mesaj yazın... (Enter gönderir, Shift+Enter alt satır, /kısakod hazır yanıtı getirir)"></textarea>
                                                <button class="btn btn-primary px-3" id="gonderBtn" title="Gönder"><i class="bi bi-send"></i></button>
                                            </div>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ═══ YORUMLAR ═══ -->
                    <div class="tab-pane fade" id="tabYorum">
                        <div class="card">
                            <div class="card-body">
                                <table class="table table-striped table-hover w-100" id="yorumTable">
                                    <thead>
                                        <tr><th>Tarih</th><th>Hesap</th><th>Yazan</th><th>Yorum</th><th>Durum</th><th class="text-center">İşlem</th></tr>
                                    </thead>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- ═══ FORMLAR ═══ -->
                    <div class="tab-pane fade" id="tabForm">
                        <div class="card">
                            <div class="card-body">
                                <div class="small text-muted mb-2"><i class="bi bi-info-circle"></i>
                                    Meta lead formunu dolduranların otomatik gelen ilk mesajı. Bu konuşmalar Mesajlar'da görünmez;
                                    kişi sonradan yazarsa Mesajlar'a düşer ve burada <span class="badge text-bg-primary">Yazışma var</span> etiketi alır.</div>
                                <table class="table table-striped table-hover w-100" id="formTable">
                                    <thead>
                                        <tr><th>Tarih</th><th>Hesap</th><th>Kişi</th><th>Form Cevapları</th><th>Başvuru</th><th>Durum</th><th class="text-center">İşlem</th></tr>
                                    </thead>
                                </table>
                            </div>
                        </div>
                    </div>

                    <?php if ($yazabilir): ?>
                    <!-- ═══ ŞABLONLAR ═══ -->
                    <div class="tab-pane fade" id="tabSablon">
                        <div class="card mb-3" id="otomasyonPanel">
                            <div class="card-header d-flex align-items-center">
                                <h3 class="card-title mb-0"><i class="bi bi-lightning-charge me-1"></i>Otomasyonlar</h3>
                                <span class="small text-muted ms-auto">Şablon seçilmezse otomasyon kapalıdır. Kaydedildiği andan sonraki olaylara çalışır; kapsam seçilen şablonun hesabıdır.</span>
                            </div>
                            <div class="card-body p-0">
                                <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light">
                                        <tr><th style="width:22%">Otomasyon</th><th style="width:28%">Gönderilecek Şablon</th><th>Ayar</th><th style="width:110px">Gecikme (dk)</th><th style="width:90px"></th></tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($otomasyonlar as $o): $oid = (int)$o['id']; ?>
                                        <tr data-id="<?= $oid ?>" data-kod="<?= htmlspecialchars($o['kod']) ?>">
                                            <td><b><?= htmlspecialchars($o['adi']) ?></b><div class="small text-muted"><?= htmlspecialchars($o['aciklama'] ?? '') ?></div>
                                                <div class="small oto-durum"></div></td>
                                            <td><select class="form-select form-select-sm oto-sablon" id="oto_sablon_<?= $oid ?>"></select></td>
                                            <td>
                                                <?php if ($o['kod'] === 'ILK_MESAJ'): ?>
                                                    <label class="form-label small mb-1" for="oto_ek_<?= $oid ?>">Telefon yoksa sona eklenecek şablon</label>
                                                    <select class="form-select form-select-sm oto-sablon oto-ek" id="oto_ek_<?= $oid ?>"></select>
                                                    <div class="form-text">Konuşmada telefon yakalanmamış ve başvuru bağlı değilse eklenir.</div>
                                                <?php elseif ($o['kod'] === 'MEMNUNIYET'): ?>
                                                    <label class="form-label small mb-1" for="oto_durumlar_<?= $oid ?>">Tetikleyen başvuru durumları</label>
                                                    <select class="form-select form-select-sm oto-durumlar" id="oto_durumlar_<?= $oid ?>" multiple>
                                                        <?php foreach ($basvuruDurumlari as $b): ?><option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['adi']) ?></option><?php endforeach; ?>
                                                    </select>
                                                    <div class="form-text">24 saat penceresi kapalıysa gönderilmez.</div>
                                                <?php elseif ($o['kod'] === 'YORUM_OZEL'): ?>
                                                    <label class="form-label small mb-1" for="oto_anahtar_<?= $oid ?>">Anahtar kelimeler (virgülle)</label>
                                                    <input type="text" class="form-control form-control-sm oto-anahtar" id="oto_anahtar_<?= $oid ?>" maxlength="500" placeholder="fiyat, kaç tl, ücret">
                                                    <div class="form-text">Boş = tüm yorumlar. Yorum başına bir kez, 7 gün içinde.</div>
                                                <?php endif; ?>
                                            </td>
                                            <td><input type="number" class="form-control form-control-sm oto-gecikme" min="0" max="10080" value="0"></td>
                                            <td class="text-end"><?php if ($yazabilir): ?><button type="button" class="btn btn-sm btn-primary oto-kaydet" data-id="<?= $oid ?>"><i class="bi bi-check-lg"></i> Kaydet</button><?php endif; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="card">
                            <div class="card-header d-flex align-items-center">
                                <h3 class="card-title mb-0"><i class="bi bi-file-text me-1"></i>Mesaj Şablonları</h3>
                                <button class="btn btn-primary btn-sm ms-auto" id="sablonEkleBtn"><i class="bi bi-plus-lg me-1"></i>Yeni Şablon</button>
                            </div>
                            <div class="card-body">
                                <table class="table table-striped table-hover w-100" id="sablonTable">
                                    <thead>
                                        <tr><th>Başlık</th><th>Tür</th><th>Kapsam</th><th>Metin</th><th class="text-center">Kullanım</th><th class="text-center">Aktif</th><th class="text-center">İşlem</th></tr>
                                    </thead>
                                </table>
                            </div>
                        </div>
                        <div class="card mt-3">
                            <div class="card-header d-flex align-items-center">
                                <h3 class="card-title mb-0"><i class="bi bi-lightning-charge me-1"></i>Otomatik Gönderimler</h3>
                                <span class="small text-muted ms-auto">Cron her 2 dakikada planlar ve gönderir. Şablonu pasife almak otomasyonu durdurur.</span>
                            </div>
                            <div class="card-body">
                                <table class="table table-striped table-hover w-100" id="otomatikTable">
                                    <thead>
                                        <tr><th>Planlanan</th><th>Şablon</th><th>Kişi</th><th>Hesap</th><th>Durum</th><th>Açıklama</th><th class="text-center">İşlem</th></tr>
                                    </thead>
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

<!-- Başvuru bağla modalı -->
<div class="modal fade" id="basvuruModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-link-45deg me-1"></i>Başvuruya Bağla</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="input-group mb-3">
                    <input type="text" class="form-control" id="basvuruAraInput" placeholder="Telefon, başvuru no veya ad soyad">
                    <button class="btn btn-primary" id="basvuruAraBtn"><i class="bi bi-search"></i> Ara</button>
                </div>
                <div id="basvuruSonuc" class="list-group"></div>
            </div>
        </div>
    </div>
</div>

<!-- Yorum yanıt modalı -->
<div class="modal fade" id="yorumModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-reply me-1"></i>Yorumu Yanıtla</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="border rounded p-2 mb-3 bg-body-tertiary small" id="yorumOzet"></div>
                <div class="mb-2 d-none" id="yorumSablonKutu">
                    <select class="form-select" id="yorumSablon"><option value="">Hazır yanıt seç...</option></select>
                </div>
                <textarea class="form-control" id="yorumMetin" rows="4" maxlength="<?= MesajGonderim::METIN_SINIRI ?>" placeholder="Yanıtınız..."></textarea>
                <div class="form-text" id="yorumBilgi">
                    <b>Herkese açık yanıt</b> yorumun altında görünür. <b>Özel mesaj</b> kişiye DM olarak gider (yorum başına bir kez, 7 gün içinde).
                </div>
                <div class="alert alert-warning small py-2 mt-2 mb-0 d-none" id="yorumOzelNeden"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
                <button type="button" class="btn btn-outline-primary" id="yorumOzelBtn"><i class="bi bi-envelope me-1"></i>Özel Mesaj Gönder</button>
                <button type="button" class="btn btn-primary" id="yorumAcikBtn"><i class="bi bi-reply me-1"></i>Herkese Açık Yanıtla</button>
            </div>
        </div>
    </div>
</div>

<?php if ($yazabilir): ?>
<!-- Şablon modalı -->
<div class="modal fade" id="sablonModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form id="sablonForm" autocomplete="off">
                <input type="hidden" name="id" id="sb_id" value="0">
                <div class="modal-header">
                    <h5 class="modal-title" id="sablonModalBaslik"><i class="bi bi-file-text me-1"></i>Yeni Şablon</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Tür <span class="text-danger">*</span></label>
                            <select class="form-select" name="tur_id" id="sb_tur" required>
                                <?php foreach (array_filter($sablonTurleri, fn($t) => !(int)$t['otomatik']) as $t): ?>
                                    <option value="<?= (int)$t['id'] ?>" data-kod="<?= htmlspecialchars($t['kod']) ?>" data-otomatik="<?= (int)$t['otomatik'] ?>" data-aciklama="<?= htmlspecialchars($t['aciklama'] ?? '') ?>"><?= htmlspecialchars($t['adi']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text" id="sb_turAciklama"></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Başlık <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="baslik" id="sb_baslik" maxlength="150" required placeholder="Örn. Fiyat bilgisi">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Kanal</label>
                            <select class="form-select" name="kanal_id" id="sb_kanal">
                                <option value="0">Tüm kanallar</option>
                                <?php foreach ($kanallar as $c): ?><option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['adi']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label">Hesap</label>
                            <select class="form-select" name="hesap_id" id="sb_hesap">
                                <option value="0">Tüm hesaplar</option>
                                <?php foreach ($hesaplar as $h): ?>
                                    <option value="<?= (int)$h['id'] ?>" data-kanal="<?= (int)$h['kanal_id'] ?>"><?= htmlspecialchars($h['kanal'] . ' - ' . ($h['adi'] ?: $h['kadi'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Kısa Kod</label>
                            <div class="input-group">
                                <span class="input-group-text">/</span>
                                <input type="text" class="form-control" name="kisa_kod" id="sb_kisa" maxlength="30" placeholder="fiyat">
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="d-flex justify-content-between align-items-end mb-1">
                                <label class="form-label mb-0">Mesaj Metni <span class="text-danger">*</span></label>
                                <div class="d-flex gap-1 flex-wrap">
                                    <?php foreach ($sablonDegiskenleri as $deg => $acik): ?>
                                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 sb-degisken" data-deger="<?= htmlspecialchars($deg) ?>" title="<?= htmlspecialchars($acik) ?>"><?= htmlspecialchars($deg) ?></button>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <textarea class="form-control" name="metin" id="sb_metin" rows="6" maxlength="<?= MesajGonderim::METIN_SINIRI ?>" required></textarea>
                            <div class="form-text d-flex justify-content-between">
                                <span>Değişkenler gönderimde kişinin bilgisiyle doldurulur; bilgi yoksa boş kalır.</span>
                                <span id="sb_sayac">0 / <?= MesajGonderim::METIN_SINIRI ?></span>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Sıra</label>
                            <input type="number" class="form-control" name="sira" id="sb_sira" value="0">
                        </div>
                        <div class="col-md-3 d-flex align-items-end">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="sb_durum" name="durum" value="1" checked>
                                <label class="form-check-label" for="sb_durum">Aktif</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Vazgeç</button>
                    <button type="submit" class="btn btn-primary" id="sablonKaydetBtn"><i class="bi bi-check-lg me-1"></i>Kaydet</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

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
    const YAZABILIR     = <?= $yazabilir ? 'true' : 'false' ?>;
    const BASVURU_YETKI = <?= $basvuruYetki ? 'true' : 'false' ?>;
    let   SABLONLAR     = <?= json_encode(array_column($sablonlar, null, 'id'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    // Platformun mesaj türü → ekranda gösterilecek etiket
    const TUR_ETIKET = { image: 'Fotoğraf', video: 'Video', audio: 'Ses kaydı', file: 'Dosya', sticker: 'Çıkartma', template: 'Kart',
                         story_reply: 'Hikaye yanıtı', story_mention: 'Hikayede bahsetme', postback: 'Buton', share: 'Paylaşım',
                         ig_reel: 'Reels', reel: 'Reels', fallback: 'Bağlantı', location: 'Konum' };

    let konusmaTable, yorumTable, formTable, sablonTable = null, otomatikTable = null, aktifId = 0, sonMesajId = 0, aktifBilgi = null, sekme = 'mesaj', guncelleniyor = false, aktifYorum = null;

    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const linkle = s => esc(s).replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
    const harf = s => (String(s || '?').replace(/^@/, '').trim()[0] || '?').toLocaleUpperCase('tr-TR');

    function zaman(t, kisa) {
        if (!t) return '';
        const d = new Date(t.replace(' ', 'T')), n = new Date();
        const saat = d.toLocaleTimeString('tr-TR', { hour: '2-digit', minute: '2-digit' });
        if (kisa && d.toDateString() === n.toDateString()) return saat;
        return d.toLocaleDateString('tr-TR', { day: '2-digit', month: '2-digit', year: kisa ? '2-digit' : 'numeric' }) + (kisa ? '' : ' ' + saat);
    }
    // Webhook metinsiz mesajda özeti "[tür]" yazar → Türkçe etiket
    function ozetMetni(o) { const m = /^\[(\w+)\]$/.exec(o || ''); return m ? '[' + (TUR_ETIKET[m[1]] || m[1]) + ']' : (o || ''); }
    const kisalt = (s, n) => { s = String(s || ''); return s.length > n ? s.slice(0, n).trimEnd() + '…' : s; };
    function telefonFmt(t) { return t && t.length === 10 ? `0${t.slice(0,3)} ${t.slice(3,6)} ${t.slice(6,8)} ${t.slice(8)}` : (t || ''); }
    function post(data) { return $.post('', data).fail(() => showToast('Sunucuya ulaşılamadı', 'error')); }

    // ─── Konuşma listesi ───
    function konusmaSatir(r) {
        const kisi = kisiAdi(r), ad = kisi.ad;
        const ok = +r.okunmamis > 0;
        return `<div class="mm-konusma ${ok ? 'mm-okunmamis' : ''} ${+r.id === aktifId ? 'aktif' : ''} ${+r.gizli ? 'opacity-50' : ''}" data-id="${+r.id}">
            <div class="mm-avatar" style="background:${esc(r.renk || '#6c757d')}">${esc(harf(ad))}
                <span class="mm-kanal" style="color:${esc(r.renk || '#6c757d')}"><i class="${esc(r.simge || 'bi bi-chat')}"></i></span></div>
            <div class="flex-grow-1 overflow-hidden">
                <div class="d-flex justify-content-between gap-2">
                    <span class="mm-ad text-truncate">${adHtml(kisi)}</span>
                    <small class="text-muted flex-shrink-0">${esc(zaman(r.son_tarih, true))}</small>
                </div>
                <div class="d-flex justify-content-between gap-2 align-items-center">
                    <span class="mm-ozet" title="${esc(ozetMetni(r.ozet))}">${esc(kisalt(ozetMetni(r.ozet), 60))}</span>
                    ${ok ? `<span class="badge rounded-pill text-bg-danger">${+r.okunmamis}</span>` : ''}
                </div>
                <div class="d-flex flex-wrap gap-1 mt-1">
                    <span class="badge text-bg-${esc(r.durum_renk || 'secondary')}">${esc(r.durum_adi || '')}</span>
                    ${+r.gizli ? '<span class="badge text-bg-dark"><i class="bi bi-eye-slash"></i> Gizli</span>' : ''}
                    ${r.basvuru_id ? `<span class="badge text-bg-light border"><i class="bi bi-link-45deg"></i> #${+r.basvuru_id}</span>` : ''}
                    ${r.telefon ? `<span class="badge text-bg-light border"><i class="bi bi-telephone"></i></span>` : ''}
                    ${r.atanan_ad ? `<span class="badge text-bg-light border text-truncate" style="max-width:120px"><i class="bi bi-person"></i> ${esc(r.atanan_ad)}</span>` : ''}
                </div>
            </div>
        </div>`;
    }

    // ─── Sohbet ───
    function mesajHtml(m) {
        const gelen = +m.gelen === 1;
        let icerik = '';
        if (m.ek && (m.tur === 'image' || m.tur === 'sticker')) icerik += `<a href="${esc(m.ek)}" target="_blank" rel="noopener"><img src="${esc(m.ek)}" alt="" loading="lazy"></a>`;
        else if (m.ek) icerik += `<a href="${esc(m.ek)}" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i> ${esc(TUR_ETIKET[m.tur] || m.tur)}</a>`;
        if (m.metin) icerik += (icerik ? '<br>' : '') + linkle(m.metin);
        if (!icerik) icerik = `<i class="text-muted">[${esc(TUR_ETIKET[m.tur] || m.tur)}]</i>`;
        else if (m.tur && m.tur !== 'text' && !m.ek) icerik = `<span class="badge text-bg-light border me-1">${esc(TUR_ETIKET[m.tur] || m.tur)}</span>` + icerik;

        let meta = esc(zaman(m.tarih));
        if (!gelen) {
            if (m.gonderen) meta = esc(m.gonderen) + ' · ' + meta;
            if (+m.otomatik) meta += ' · <span class="badge text-bg-secondary">Otomatik</span>';
            if (m.sablon) meta += ` · <i class="bi bi-file-text" title="${esc(m.sablon)}"></i>`;
            if (m.etiket) meta += ' · <span class="badge text-bg-warning" title="24 saat sonrası temsilci etiketiyle gönderildi">Temsilci</span>';
            meta += ' <span class="mm-durum" data-id="' + (+m.id) + '">' + durumIkon(m.durum_kod, m.durum_adi) + '</span>';
            if (m.hata) meta += `<div class="text-danger">${esc(m.hata)}</div>`;
        }
        return `<div class="mm-balon ${gelen ? 'mm-gelen' : 'mm-giden'} ${m.durum_kod === 'HATA' ? 'mm-hata' : ''}" data-id="${+m.id}" data-gun="${esc((m.tarih || '').slice(0, 10))}">${icerik}<div class="mm-meta">${meta}</div></div>`;
    }
    // Kartın değişip değişmediğini anlamak için (yanıt / özel mesaj / gizlenme)
    const yorumImza = y => [+y.yanitlandi, +y.ozel, +y.gizli, y.yanit || ''].join('|');
    // Yenilemede gelen yorum listesi: yeni olanı akışın sonuna ekler, değişeni yerinde günceller
    function yorumlariGuncelle(liste) {
        if (!aktifBilgi) return;
        const yeni = [];
        liste.slice().reverse().forEach(y => {                       // eskiden yeniye
            const $k = $(`#mesajlar .mm-yorum-kart[data-yorum="${+y.id}"]`);
            if (!$k.length) yeni.push(Object.assign({ _yorum: true }, y));
            else if ($k.attr('data-imza') !== yorumImza(y)) $k.replaceWith(yorumKartHtml(y));
        });
        aktifBilgi.yorumlar = liste;
        if (yeni.length) mesajlariEkle(yeni);
    }
    // Kişinin gönderiye yaptığı yorum: sohbet akışında gelen tarafta, farklı görünümlü kart
    function yorumKartHtml(y) {
        let h = `<div class="mm-yorum-kart" data-yorum="${+y.id}" data-imza="${esc(yorumImza(y))}" data-gun="${esc((y.tarih || '').slice(0, 10))}">
            <div class="small text-muted mb-1"><i class="bi bi-chat-square-quote"></i> Gönderiye yorum
                ${y.link ? ` · <a href="${esc(y.link)}" target="_blank" rel="noopener">Gönderiyi aç</a>` : ''}</div>
            <div style="white-space:pre-wrap">${linkle(y.metin || '')}</div>`;
        if (y.yanit) h += `<div class="small text-muted mt-1 ps-2 border-start"><i class="bi bi-reply"></i> ${esc(y.yanit)}${y.yanitlayan ? ' — ' + esc(y.yanitlayan) : ''}</div>`;
        h += `<div class="mm-meta d-flex flex-wrap align-items-center gap-1">${esc(zaman(y.tarih))}
                ${+y.yanitlandi ? '<span class="badge text-bg-success">Yanıtlandı</span>' : '<span class="badge text-bg-warning">Bekliyor</span>'}
                ${+y.ozel ? '<span class="badge text-bg-info">Özel mesaj</span>' : ''}
                ${+y.gizli ? '<span class="badge text-bg-secondary">Platformda gizli</span>' : ''}
                ${YAZABILIR ? `<button type="button" class="btn btn-sm btn-outline-primary py-0 ms-auto mm-yorum-yanitla" data-id="${+y.id}"><i class="bi bi-reply"></i> Yanıtla</button>` : ''}
              </div></div>`;
        return h;
    }
    function durumIkon(kod, ad) {
        const t = { GONDERILDI: 'bi-check', ILETILDI: 'bi-check-all', OKUNDU: 'bi-check-all text-primary', HATA: 'bi-exclamation-circle text-danger', BEKLIYOR: 'bi-clock' }[kod];
        return t ? `<i class="bi ${t}" title="${esc(ad || '')}"></i>` : '';
    }
    function mesajlariEkle(liste) {
        const $m = $('#mesajlar');
        const altta = $m[0].scrollHeight - $m.scrollTop() - $m.innerHeight() < 80;
        let sonGun = $m.find('.mm-balon, .mm-yorum-kart').last().data('gun') || '';
        liste.forEach(m => {
            if (!m._yorum && $m.find(`.mm-balon[data-id="${+m.id}"]`).length) return;   // eşzamanlı çekimde aynı mesaj iki kez eklenmesin
            const gun = (m.tarih || '').slice(0, 10);
            if (gun && gun !== sonGun) { $m.append(`<div class="mm-gun">${esc(new Date(gun).toLocaleDateString('tr-TR', { day: 'numeric', month: 'long', year: 'numeric' }))}</div>`); sonGun = gun; }
            if (m._yorum) { $m.append(yorumKartHtml(m)); return; }      // yorum kartı: sonMesajId'yi etkilemez
            $m.append(mesajHtml(m));
            sonMesajId = Math.max(sonMesajId, +m.id);
        });
        if (liste.length && (altta || liste.some(m => +m.gelen === 0))) $m.scrollTop($m[0].scrollHeight);
    }

    function konusmaAc(id) {
        aktifId = id; sonMesajId = 0; aktifBilgi = null;
        $('.mm-konusma').removeClass('aktif').filter(`[data-id="${id}"]`).addClass('aktif').removeClass('mm-okunmamis').find('.badge.text-bg-danger').remove();
        $('#sohbetBos').addClass('d-none'); $('#sohbetIcerik').removeClass('d-none').addClass('d-flex');
        $('#mesajlar').html('<div class="text-center text-muted py-5"><span class="spinner-border spinner-border-sm"></span> Yükleniyor...</div>');
        post({ action: 'konusma', id: id, okundu: 1 }).done(r => {
            if (!r.success) { showToast(r.message, 'error'); return; }
            if (id !== aktifId) return;
            aktifBilgi = r.bilgi;
            bilgiGoster(r.bilgi);
            $('#mesajlar').empty();
            // Mesajlar + kişinin yorumları tarih sırasıyla tek akış (aynı tarihte mesaj önce)
            const akis = r.mesajlar.concat((r.bilgi.yorumlar || []).map(y => Object.assign({ _yorum: true }, y)))
                .sort((a, b) => (a.tarih || '').localeCompare(b.tarih || '') || (a._yorum ? 1 : 0) - (b._yorum ? 1 : 0));
            mesajlariEkle(akis);
            if (!akis.length) $('#mesajlar').html('<div class="text-center text-muted py-5">Mesaj yok.</div>');
            $('#mesajlar').scrollTop($('#mesajlar')[0].scrollHeight);
            loadStats();
        });
    }

    function bilgiGoster(b) {
        $('#sAd').html(`<i class="${esc(b.simge)}" style="color:${esc(b.renk)}"></i> ${adHtml(kisiAdi(b))}`);
        $('#sAlt').html([b.kadi ? '@' + esc(b.kadi) : '', esc(b.hesap_adi)].filter(Boolean).join(' · '));

        guncelleniyor = true;
        $('#sDurum').val(String(b.durum_id)).trigger('change.select2');
        $('#sAtanan').val(String(b.atanan_id || 0)).trigger('change.select2');
        guncelleniyor = false;

        let h = '';
        h += b.telefon ? `<span><i class="bi bi-telephone"></i> ${esc(telefonFmt(b.telefon))}</span>` : '<span class="text-muted"><i class="bi bi-telephone"></i> Telefon yok</span>';
        if (b.basvuru_id) {
            h += `<span><i class="bi bi-link-45deg"></i> <a href="/admin/basvuru-form?id=${+b.basvuru_id}" target="_blank">Başvuru #${+b.basvuru_id}</a>`
               + (b.basvuru_ad ? ' ' + esc(b.basvuru_ad) : '')
               + (b.basvuru_durum ? ` <span class="badge" style="background:${esc(b.basvuru_renk || '#6c757d')}">${esc(b.basvuru_durum)}</span>` : '')
               + (+b.otomatik_bag ? ' <span class="badge text-bg-light border" title="Telefon numarasından otomatik bağlandı">otomatik</span>' : '') + '</span>';
            if (BASVURU_YETKI) h += `<a href="#" class="text-danger" id="basvuruKaldir"><i class="bi bi-x-circle"></i> Bağlantıyı kaldır</a>`;
        } else if (BASVURU_YETKI) {
            h += `<a href="#" id="basvuruBaglaBtn"><i class="bi bi-link-45deg"></i> Başvuruya bağla</a>`;
        }
        if (b.yorumlar && b.yorumlar.length) {
            const bekleyen = b.yorumlar.filter(y => !+y.yanitlandi).length;
            h += `<span class="text-muted"><i class="bi bi-chat-square-quote"></i> ${b.yorumlar.length} yorum${bekleyen ? ` <span class="badge text-bg-warning">${bekleyen} bekliyor</span>` : ''}</span>`;
        }
        $('#sBilgi').html(h);

        const p = b.pencere || {};
        const $u = $('#pencereUyari');
        if (!p.izin) { $u.removeClass('d-none text-warning').addClass('text-danger').html(`<i class="bi bi-lock"></i> ${esc(p.aciklama)}`); }
        else if (p.etiket) { $u.removeClass('d-none text-danger').addClass('text-warning').html(`<i class="bi bi-exclamation-triangle"></i> ${esc(p.aciklama)}`); }
        else { $u.addClass('d-none'); }
        $('#yanitMetin, #gonderBtn').prop('disabled', !p.izin);
        sohbetSablonlari();
        gizleDugmesi(+b.gizli);
    }
    function gizleDugmesi(gizli) {
        $('#sGizleBtn').data('gizli', gizli)
            .html(gizli ? '<i class="bi bi-eye"></i> Göster' : '<i class="bi bi-eye-slash"></i> Gizle')
            .attr('title', gizli ? 'Konuşmayı listeye geri al' : 'Yeni mesaj gelene kadar listeden gizle');
    }
    function sohbetKapat() {
        aktifId = 0; aktifBilgi = null;
        $('#sohbetIcerik').addClass('d-none').removeClass('d-flex'); $('#sohbetBos').removeClass('d-none');
    }
    function gizle(tur, id, deger, sonra) {
        post({ action: 'gizle', tur: tur, id: id, deger: deger ? '1' : '0' }).done(r => {
            showToast(r.message, r.success ? 'success' : 'error');
            if (r.success) { sonra && sonra(); loadStats(); }
        });
    }

    function yeniMesajlariCek() {
        if (!aktifId || !sonMesajId || sekme !== 'mesaj') return;
        const id = aktifId;
        post({ action: 'konusma', id: id, son_id: sonMesajId, okundu: 1 }).done(r => {
            if (!r.success || id !== aktifId) return;
            mesajlariEkle(r.mesajlar);
            yorumlariGuncelle(r.yorumlar || []);
            (r.durumlar || []).forEach(d => $(`.mm-durum[data-id="${+d.id}"]`).html(durumIkon(d.durum_kod, d.durum_adi)));
        });
    }

    function gonder() {
        const metin = $('#yanitMetin').val().trim();
        if (!metin || !aktifId) return;
        const $b = $('#gonderBtn').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');
        post({ action: 'gonder', id: aktifId, metin: metin, sablon_id: $('#sablonSec').val() || '' }).done(r => {
            if (r.success) { $('#yanitMetin').val(''); $('#sablonSec').val('').trigger('change.select2'); }
            else showToast(r.message, 'error');
            yeniMesajlariCek();
            konusmaTable.ajax.reload(null, false);
        }).always(() => $b.prop('disabled', false).html('<i class="bi bi-send"></i>'));
    }

    // Form mesajı: ilk satır Meta'nın sabit cümlesi, sonrası "Soru: Cevap" satırları
    function formCevaplari(metin) {
        const satirlar = String(metin || '').split(/\r?\n/).slice(1).map(s => s.trim()).filter(Boolean);
        if (!satirlar.length) return '<span class="text-muted">-</span>';
        return '<div class="small">' + satirlar.map(s => {
            const i = s.indexOf(':');
            return i > 0 ? `<div><span class="text-muted">${esc(s.slice(0, i))}:</span> ${esc(s.slice(i + 1).trim())}</div>` : `<div>${esc(s)}</div>`;
        }).join('') + '</div>';
    }

    // Görünen ad: profil adı → bağlı başvurunun adı → formdaki ad → @kullanıcıadı → "İsimsiz kişi" (yalnız gösterim)
    function kisiAdi(r) {
        if (r.ad) return { ad: r.ad, kaynak: '' };
        if (r.basvuru_adi) return { ad: r.basvuru_adi, kaynak: 'basvuru' };
        const f = formAdi(r.form);
        if (f) return { ad: f, kaynak: 'form' };
        if (r.kadi) return { ad: '@' + r.kadi, kaynak: 'kadi' };
        return { ad: 'İsimsiz kişi', kaynak: 'yok' };
    }
    const AD_KAYNAK = { basvuru: ['bi-person-vcard', 'Ad başvurudan alındı'], form: ['bi-ui-checks', 'Ad formdan alındı'] };
    function adHtml(k) {
        const i = AD_KAYNAK[k.kaynak];
        return esc(k.ad) + (i ? ` <i class="bi ${i[0]} text-muted small" title="${i[1]}"></i>` : '');
    }
    // Profil adı gelmeyen (geliştirme modu) form konuşmalarında ad, formdaki ad-soyad sorusundan alınır
    function formAdi(metin) {
        const m = /^(?:full name|ad[ıi]? ?soyad[ıi]?|isim soyisim)\s*:\s*(.+)$/imu.exec(String(metin || ''));
        return m ? m[1].trim() : '';
    }

    // ─── Şablonlar (hazır yanıt) ───
    // {ad_soyad} = tam ad, {ad} = ilk ad; ad yoksa boş kalır ve "Merhaba ," gibi boşluklar toplanır
    function sablonMetni(id, kisiAd) {
        const s = SABLONLAR[id];
        if (!s) return '';
        const tam = String(kisiAd || '').replace(/^@/, '').trim();
        return String(s.metin)
            .replace(/\{ad_soyad\}/g, tam)
            .replace(/\{ad\}/g, tam.split(/\s+/)[0] || '')
            .replace(/[ \t]+([,.!?])/g, '$1').replace(/[ \t]{2,}/g, ' ');
    }
    // Şablon {ad} için gerçek ad (kullanıcı adı / "İsimsiz kişi" değil)
    const konusmaKisiAd = () => { if (!aktifBilgi) return ''; const k = kisiAdi(aktifBilgi); return ['', 'basvuru', 'form'].includes(k.kaynak) ? k.ad : ''; };
    // IG'de yorumcu alanı kullanıcı adıdır; gerçek ad için önce konuşmadaki ad, sonra başvuru adı
    const yorumKisiAd = y => (y && (y.konusma_adi || y.basvuru_adi || y.yazan)) || '';

    // Açık konuşmanın / yorumun hesabına ve kanalına uyan şablonlar
    function sablonListesi(hesapId, kanalId, turler) {
        return Object.values(SABLONLAR).filter(s => turler.includes(s.tur)
            && (!+s.hesap_id || +s.hesap_id === +hesapId) && (!+s.kanal_id || +s.kanal_id === +kanalId));
    }
    // Select2 yeniden kurulum sırası: close + destroy → html → init
    function sablonSecDoldur($s, $kutu, hesapId, kanalId, turler, $parent) {
        if (!$s.length) return;
        const liste = sablonListesi(hesapId, kanalId, turler);
        if ($s.hasClass('select2-hidden-accessible')) { $s.select2('close'); $s.select2('destroy'); }
        $s.html('<option value="">Hazır yanıt seç...</option>' + liste.map(s =>
            `<option value="${+s.id}">${esc(s.baslik)}${s.kisa_kod ? ' (/' + esc(s.kisa_kod) + ')' : ''}</option>`).join(''));
        const opt = { theme: 'bootstrap-5', width: '100%' };
        if ($parent) opt.dropdownParent = $parent;
        $s.select2(opt);
        $kutu.toggleClass('d-none', !liste.length);
    }
    function sohbetSablonlari() {
        if (aktifBilgi) sablonSecDoldur($('#sablonSec'), $('#sablonKutu'), aktifBilgi.hesap_id, aktifBilgi.kanal_id, ['HAZIR']);
    }
    function yorumSablonlari() {
        if (aktifYorum) sablonSecDoldur($('#yorumSablon'), $('#yorumSablonKutu'), aktifYorum.hesap_id, aktifYorum.kanal_id,
            ['HAZIR', 'YORUM_ACIK', 'YORUM_OZEL'], $('#yorumModal'));
    }
    // "/kod" yazılıp boşluk/Tab/Enter'a basılınca eşleşen şablonu metne yerleştirir (yalnız listedeki şablonlar)
    function kisaKodUygula($ta, $sel, kisiAd) {
        const m = /^\/(\S{2,30})$/u.exec($ta.val().trim());
        if (!m) return false;
        const kod = m[1].toLocaleLowerCase('tr-TR');
        const s = Object.values(SABLONLAR).find(x => (x.kisa_kod || '') === kod && $sel.find(`option[value="${+x.id}"]`).length);
        if (!s) return false;
        $ta.val(sablonMetni(s.id, kisiAd));
        $sel.val(String(s.id)).trigger('change.select2');
        return true;
    }
    function sablonlariTazele() {
        post({ action: 'sablonlarSecim' }).done(r => {
            if (!r.success) return;
            SABLONLAR = {};
            r.data.forEach(s => { SABLONLAR[s.id] = s; });
            sohbetSablonlari();
            otomasyonYukle();
        });
    }

    // ─── Otomasyonlar paneli ───
    // Şablon seçenekleri SABLONLAR'dan; Select2 yeniden kurulum sırası: close+destroy → html → init
    function otomasyonSecenekleri($s, secili) {
        if ($s.hasClass('select2-hidden-accessible')) { $s.select2('close'); $s.select2('destroy'); }
        const bos = $s.hasClass('oto-ek') ? '— Ekleme —' : '— Kapalı —';
        const ops = Object.values(SABLONLAR).sort((a, b) => String(a.baslik).localeCompare(String(b.baslik), 'tr'))
            .map(s => `<option value="${+s.id}" title="${esc(s.metin)}">${esc(s.baslik)}</option>`).join('');
        $s.html(`<option value="">${bos}</option>` + ops).val(secili ? String(secili) : '');
        $s.select2({ theme: 'bootstrap-5', width: '100%' });
    }
    function otomasyonYukle() {
        if (!$('#otomasyonPanel').length) return;
        post({ action: 'otomasyonGetir' }).done(r => {
            if (!r.success) { showToast(r.message, 'error'); return; }
            r.data.forEach(o => {
                const $tr = $(`#otomasyonPanel tr[data-id="${+o.id}"]`);
                otomasyonSecenekleri($tr.find('.oto-sablon').not('.oto-ek'), o.sablon_id);
                if ($tr.find('.oto-ek').length) otomasyonSecenekleri($tr.find('.oto-ek'), o.ek_id);
                $tr.find('.oto-durumlar').val((o.durumlar || []).map(String)).trigger('change');
                $tr.find('.oto-anahtar').val(o.anahtar || '');
                $tr.find('.oto-gecikme').val(+o.gecikme || 0);
                $tr.find('.oto-durum').html(o.sablon_id
                    ? `<span class="badge text-bg-success mt-1">Açık</span>${o.guncelleme ? ` <span class="text-muted">açılış: ${esc(zaman(o.guncelleme))}</span>` : ''}`
                    : '<span class="badge text-bg-secondary mt-1">Kapalı</span>');
            });
        });
    }
    function otomasyonKaydet(id) {
        const $tr = $(`#otomasyonPanel tr[data-id="${id}"]`);
        const veri = {
            action: 'otomasyonKaydet', tur_id: id,
            sablon_id: $tr.find('.oto-sablon').not('.oto-ek').val() || 0,
            ek_id: $tr.find('.oto-ek').val() || 0,
            gecikme: $tr.find('.oto-gecikme').val() || 0,
            anahtar: $tr.find('.oto-anahtar').val() || '',
            durumlar: $tr.find('.oto-durumlar').val() || []
        };
        const $b = $tr.find('.oto-kaydet').prop('disabled', true);
        post(veri).done(r => {
            showToast(r.message, r.success ? 'success' : 'error');
            if (!r.success) return;
            otomasyonYukle();
            sablonTable && sablonTable.ajax.reload(null, false);
        }).always(() => $b.prop('disabled', false));
    }

    // Şablon modalı: türe göre alanlar
    function sablonTurAlanlari() {
        const $o = $('#sb_tur option:selected');
        $('#sb_turAciklama').text($o.data('aciklama') || '');
    }
    function sablonHesapKanal() {
        const k = +$('#sb_hesap option:selected').data('kanal') || 0;
        if (k) $('#sb_kanal').val(String(k)).trigger('change.select2');
        $('#sb_kanal').prop('disabled', !!k);
    }
    function sablonSayac() { $('#sb_sayac').text($('#sb_metin').val().length + ' / <?= MesajGonderim::METIN_SINIRI ?>'); }
    function sablonModalAc(s) {
        s = s || {};
        $('#sablonForm')[0].reset();
        $('#sb_id').val(s.id || 0);
        $('#sablonModalBaslik').html(`<i class="bi bi-file-text me-1"></i>${s.id ? 'Şablonu Düzenle' : 'Yeni Şablon'}`);
        $('#sb_tur').val(String(s.tur_id || $('#sb_tur option:first').val())).trigger('change.select2');
        $('#sb_hesap').val(String(s.hesap_id || 0)).trigger('change.select2');
        $('#sb_kanal').val(String(s.kanal_id || 0)).trigger('change.select2');
        $('#sb_baslik').val(s.baslik || ''); $('#sb_kisa').val(s.kisa_kod || ''); $('#sb_metin').val(s.metin || '');
        $('#sb_sira').val(s.sira || 0);
        $('#sb_durum').prop('checked', s.id ? !!+s.durum : true);
        sablonTurAlanlari(); sablonHesapKanal(); sablonSayac();
        bootstrap.Modal.getOrCreateInstance('#sablonModal').show();
    }
    function sablonKaydet() {
        const veri = $('#sablonForm').serializeArray().filter(x => x.name !== 'durum');
        veri.push({ name: 'action', value: 'sablonKaydet' },
                  { name: 'kanal_id', value: $('#sb_kanal').val() || '0' },   // hesap seçiliyken disabled → serialize etmez
                  { name: 'durum', value: $('#sb_durum').is(':checked') ? '1' : '0' });
        const $b = $('#sablonKaydetBtn').prop('disabled', true);
        post($.param(veri)).done(r => {
            showToast(r.message, r.success ? 'success' : 'error');
            if (!r.success) return;
            bootstrap.Modal.getOrCreateInstance('#sablonModal').hide();
            sablonTable && sablonTable.ajax.reload(null, false);
            sablonlariTazele();
        }).always(() => $b.prop('disabled', false));
    }
    function otomatikTabloKur() {
        if (otomatikTable) { otomatikTable.ajax.reload(null, false); return; }
        otomatikTable = $('#otomatikTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            serverSide: true, processing: true, dom: 'lrtip', pageLength: 25, ordering: false, autoWidth: false,
            ajax: {
                url: '', type: 'POST',
                data: d => Object.assign(d, { action: 'otomatikListe', f_otodurum: $('#f_otodurum').val(), f_tur: $('#f_tur').val(), f_hesap: $('#f_hesap').val() }),
                error: () => showToast('Otomatik gönderimler yüklenemedi', 'error')
            },
            columns: [
                { data: 'plan', render: (d, t, r) => `${esc(zaman(d))}${r.gonderim ? `<div class="small text-muted">Gönderim: ${esc(zaman(r.gonderim))}</div>` : ''}` },
                { data: 'sablon', render: (d, t, r) => `<b>${esc(d)}</b><div class="small text-muted">${esc(r.tur_adi)}</div>` },
                { data: 'kisi', render: (d, t, r) => `${esc(d || 'İsimsiz kişi')}${r.yorum ? `<div class="small text-muted" title="${esc(r.yorum)}"><i class="bi bi-chat-square-text"></i> ${esc(kisalt(r.yorum, 60))}</div>` : ''}` },
                { data: 'hesap_adi', render: (d, t, r) => `<i class="${esc(r.simge)}" style="color:${esc(r.renk)}"></i> ${esc(d)}` },
                { data: 'durum_adi', render: (d, t, r) => `<span class="badge text-bg-${esc(r.durum_renk || 'secondary')}">${esc(d)}</span>`
                    + (+r.deneme > 1 ? `<div class="small text-muted">${+r.deneme}. deneme</div>` : '') },
                { data: 'hata', render: d => d ? `<span class="small" title="${esc(d)}">${esc(kisalt(d, 90))}</span>` : '' },
                { data: null, className: 'text-center text-nowrap', render: (d, t, r) =>
                    (r.konusma_id ? `<button class="btn btn-sm btn-outline-primary oto-konusma" data-id="${+r.konusma_id}" title="Konuşmayı aç"><i class="bi bi-chat-dots"></i></button> ` : '')
                    + (r.durum_kod === 'BEKLIYOR' ? `<button class="btn btn-sm btn-outline-danger oto-iptal" data-id="${+r.id}" title="Gönderimi iptal et"><i class="bi bi-x-lg"></i></button>` : '') }
            ]
        });
    }

    function sablonTabloKur() {
        otomatikTabloKur();
        otomasyonYukle();
        if (sablonTable) { sablonTable.ajax.reload(null, false); return; }
        sablonTable = $('#sablonTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            dom: 'lrtip', pageLength: 25, order: [], autoWidth: false,
            ajax: {
                url: '', type: 'POST',
                data: () => ({ action: 'sablonListe', f_tur: $('#f_tur').val(), f_hesap: $('#f_hesap').val(), f_ara: $('#f_ara').val() }),
                dataSrc: r => { if (!r.success) { showToast(r.message, 'error'); return []; } return r.data; },
                error: () => showToast('Şablonlar yüklenemedi', 'error')
            },
            columns: [
                { data: 'baslik', render: (d, t, r) => t !== 'display' ? d
                    : `<b>${esc(d)}</b>${r.kisa_kod ? `<div class="small text-muted">/${esc(r.kisa_kod)}</div>` : ''}` },
                { data: 'tur_adi', render: (d, t, r) => t !== 'display' ? d
                    : `<span class="badge text-bg-secondary">${esc(d)}</span>`
                      + (r.otomasyon ? `<div class="small text-info mt-1"><i class="bi bi-lightning-charge"></i> ${esc(r.otomasyon)}</div>` : '') },
                { data: null, render: (d, t, r) => r.hesap_adi ? `<i class="${esc(r.simge)}" style="color:${esc(r.renk)}"></i> ${esc(r.hesap_adi)}`
                    : (r.kanal_adi ? `<i class="${esc(r.simge)}" style="color:${esc(r.renk)}"></i> Tüm ${esc(r.kanal_adi)} hesapları` : '<span class="text-muted">Tümü</span>') },
                { data: 'metin', render: (d, t) => t !== 'display' ? d
                    : `<span title="${esc(d)}">${esc(d.length > 120 ? d.slice(0, 120) + '…' : d)}</span>` },
                { data: 'kullanim', className: 'text-center' },
                { data: 'durum', className: 'text-center', orderable: false, render: (d, t, r) => t !== 'display' ? d
                    : `<div class="form-check form-switch d-flex justify-content-center"><input class="form-check-input sablon-durum" type="checkbox" role="switch" data-id="${+r.id}" ${+d ? 'checked' : ''}><label class="form-check-label"></label></div>` },
                { data: null, className: 'text-center text-nowrap', orderable: false, render: (d, t, r) =>
                    `<button class="btn btn-sm btn-outline-primary sablon-duzenle" data-id="${+r.id}" title="Düzenle"><i class="bi bi-pencil"></i></button>
                     <button class="btn btn-sm btn-outline-danger sablon-sil" data-id="${+r.id}" title="Sil"><i class="bi bi-trash"></i></button>` }
            ]
        });
    }

    function loadStats() {
        post({ action: 'stats' }).done(r => {
            if (!r.success) return;
            $('#stat-acik').text(r.data.acik); $('#stat-okunmamis').text(r.data.okunmamis);
            $('#stat-bugun').text(r.data.bugun); $('#stat-yorum').text(r.data.yorum);
            $('#yorumRozet').text(r.data.yorum).toggleClass('d-none', !r.data.yorum);
            $('#formRozet').text(r.data.form_bugun).toggleClass('d-none', !r.data.form_bugun);
        });
    }

    // ─── Başvuru bağlama ───
    function basvuruAra() {
        const q = $('#basvuruAraInput').val().trim();
        if (q.length < 3) { showToast('En az 3 karakter girin', 'warning'); return; }
        $('#basvuruSonuc').html('<div class="text-muted"><span class="spinner-border spinner-border-sm"></span> Aranıyor...</div>');
        post({ action: 'basvuruAra', q: q }).done(r => {
            if (!r.success) { showToast(r.message, 'error'); return; }
            if (!r.data.length) { $('#basvuruSonuc').html('<div class="text-muted">Sonuç bulunamadı.</div>'); return; }
            $('#basvuruSonuc').html(r.data.map(b => `
                <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center basvuru-sec" data-id="${+b.id}">
                    <span><b>#${+b.id}</b> ${esc(b.ad)} <small class="text-muted ms-2">${esc(telefonFmt(b.telefon))} · ${esc(b.tarih)}</small></span>
                    <span class="badge" style="background:${esc(b.renk || '#6c757d')}">${esc(b.durum || '-')}</span>
                </button>`).join(''));
        });
    }
    function basvuruBagla(bid) {
        post({ action: 'basvuruBagla', id: aktifId, basvuru_id: bid }).done(r => {
            showToast(r.message, r.success ? 'success' : 'error');
            if (!r.success) return;
            bootstrap.Modal.getOrCreateInstance('#basvuruModal').hide();
            konusmaAc(aktifId);
            konusmaTable.ajax.reload(null, false);
        });
    }

    // ─── Yorumlar ───
    function yorumYanitla(tur) {
        const metin = $('#yorumMetin').val().trim();
        if (!metin) { showToast('Yanıt boş olamaz', 'warning'); return; }
        const $b = $(tur === 'ozel' ? '#yorumOzelBtn' : '#yorumAcikBtn').prop('disabled', true);
        post({ action: 'yorumYanitla', id: aktifYorum.id, tur: tur, metin: metin, sablon_id: $('#yorumSablon').val() || '' }).done(r => {
            showToast(r.message, r.success ? 'success' : 'error');
            if (!r.success) return;
            bootstrap.Modal.getOrCreateInstance('#yorumModal').hide();
            if (sekme === 'mesaj' && aktifId) konusmaAc(aktifId); else yorumTable.ajax.reload(null, false);
            loadStats();
        }).always(() => $b.prop('disabled', false));
    }

    $(function () {
        // Durum / atanan boş bırakılamaz: custom.js'in temizlenebilir Select2'si yerine temizlemesiz kurulum
        $('#sDurum, #sAtanan').each(function () {
            if ($(this).hasClass('select2-hidden-accessible')) $(this).select2('destroy');
            $(this).select2({ theme: 'bootstrap-5', width: '200px', allowClear: false });
        });

        konusmaTable =$('#konusmaTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            processing: true, serverSide: true, ordering: false, lengthChange: false, info: false,
            scrollX: false,   // footer.php varsayılanı; tek kolonlu listede yatay kaydırma istenmiyor
            dom: 'rtip', pageLength: 20, pagingType: 'simple',
            ajax: {
                url: '', type: 'POST',
                data: d => Object.assign(d, {
                    action: 'liste', f_ara: $('#f_ara').val(), f_hesap: $('#f_hesap').val(), f_durum: $('#f_durum').val(),
                    f_atanan: $('#f_atanan').val(), f_basvuru: $('#f_basvuru').val(), f_okunmamis: $('#f_okunmamis').is(':checked') ? '1' : '',
                    f_gizli: $('#f_gizli').is(':checked') ? '1' : ''
                }),
                error: () => showToast('Konuşmalar yüklenemedi', 'error')
            },
            columns: [{ data: null, render: (d, t, r) => konusmaSatir(r) }]
        });

        yorumTable = $('#yorumTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            processing: true, serverSide: true, ordering: false, dom: 'lrtip', pageLength: 25, deferLoading: 0,
            ajax: {
                url: '', type: 'POST',
                data: d => Object.assign(d, { action: 'yorumListe', f_ara: $('#f_ara').val(), f_hesap: $('#f_hesap').val(), f_yanit: $('#f_yanit').val(),
                                     f_gizli: $('#f_gizli').is(':checked') ? '1' : '' }),
                error: () => showToast('Yorumlar yüklenemedi', 'error')
            },
            columns: [
                { data: 'tarih', render: d => `<span class="text-nowrap">${esc(zaman(d))}</span>` },
                { data: 'hesap_adi', render: (d, t, r) => `<i class="${esc(r.simge)}" style="color:${esc(r.renk)}"></i> ${esc(d)}` },
                { data: 'yazan', render: (d, t, r) => d ? esc(d)
                    : (r.konusma_adi ? esc(r.konusma_adi)
                    : (r.basvuru_adi ? adHtml({ ad: r.basvuru_adi, kaynak: 'basvuru' }) : '<span class="text-muted">-</span>')) },
                { data: 'metin', render: (d, t, r) => `<div style="white-space:pre-wrap">${linkle(d || '')}</div>`
                    + (r.yanit ? `<div class="small text-muted mt-1 ps-2 border-start"><i class="bi bi-reply"></i> ${esc(r.yanit)}${r.yanitlayan ? ' — ' + esc(r.yanitlayan) : ''}</div>` : '')
                    + (r.link ? `<a class="small" href="${esc(r.link)}" target="_blank" rel="noopener">Gönderiyi aç</a>` : '') },
                { data: null, render: (d, t, r) => (+r.yanitlandi ? '<span class="badge text-bg-success">Yanıtlandı</span>' : '<span class="badge text-bg-warning">Bekliyor</span>')
                    + (+r.ozel ? ' <span class="badge text-bg-info">Özel mesaj</span>' : '')
                    + (+r.gizli ? ' <span class="badge text-bg-secondary" title="Facebook / Instagram üzerinde gizlenmiş">Platformda gizli</span>' : '')
                    + (+r.panel_gizli ? ' <span class="badge text-bg-dark"><i class="bi bi-eye-slash"></i> Gizlendi</span>' : '') },
                { data: null, className: 'text-center text-nowrap', render: (d, t, r) =>
                    (YAZABILIR ? `<button class="btn btn-sm btn-primary yorum-yanitla" title="Yanıtla"><i class="bi bi-reply"></i></button>`
                        + ` <button class="btn btn-sm btn-outline-secondary yorum-gizle" data-id="${+r.id}" data-gizli="${+r.panel_gizli}" title="${+r.panel_gizli ? 'Listeye geri al' : 'Listeden gizle'}"><i class="bi ${+r.panel_gizli ? 'bi-eye' : 'bi-eye-slash'}"></i></button>` : '')
                    + (r.konusma_id ? ` <button class="btn btn-sm btn-outline-secondary yorum-konusma" data-id="${+r.konusma_id}" title="Konuşmayı aç"><i class="bi bi-chat-dots"></i></button>` : '') }
            ]
        });

        formTable = $('#formTable').DataTable({
            language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            processing: true, serverSide: true, ordering: false, dom: 'lrtip', pageLength: 25, deferLoading: 0,
            ajax: {
                url: '', type: 'POST',
                data: d => Object.assign(d, { action: 'formListe', f_ara: $('#f_ara').val(), f_hesap: $('#f_hesap').val(), f_yazisma: $('#f_yazisma').val() }),
                error: () => showToast('Formlar yüklenemedi', 'error')
            },
            columns: [
                { data: 'tarih', render: d => `<span class="text-nowrap">${esc(zaman(d))}</span>` },
                { data: 'hesap_adi', render: (d, t, r) => `<i class="${esc(r.simge)}" style="color:${esc(r.renk)}"></i> ${esc(d)}` },
                { data: null, render: (d, t, r) => `<div>${adHtml(kisiAdi(r))}</div>`
                    + (r.telefon ? `<div class="small text-muted text-nowrap"><i class="bi bi-telephone"></i> ${esc(telefonFmt(r.telefon))}</div>` : '') },
                { data: 'form', render: d => formCevaplari(d) },
                { data: null, render: (d, t, r) => r.basvuru_id
                    ? `<a href="/admin/basvuru-form?id=${+r.basvuru_id}" target="_blank">#${+r.basvuru_id}</a>`
                      + (r.basvuru_durum ? `<div><span class="badge" style="background:${esc(r.basvuru_renk || '#6c757d')}">${esc(r.basvuru_durum)}</span></div>` : '')
                    : '<span class="text-muted">-</span>' },
                { data: null, render: (d, t, r) => (+r.yazisma ? '<span class="badge text-bg-primary">Yazışma var</span>' : '<span class="badge text-bg-light border">Yalnız form</span>')
                    + (+r.yanitlandi ? ' <span class="badge text-bg-success">Yanıtlandı</span>' : '') },
                { data: null, className: 'text-center', render: (d, t, r) =>
                    `<button class="btn btn-sm btn-outline-secondary form-konusma" data-id="${+r.id}" title="Konuşmayı aç"><i class="bi bi-chat-dots"></i></button>` }
            ]
        });
        $('#formTable').on('click', '.form-konusma', function () {
            const id = +$(this).data('id');
            bootstrap.Tab.getOrCreateInstance(document.querySelector('[data-sekme="mesaj"]')).show();
            konusmaAc(id);
        });

        loadStats();

        $('#konusmaTable').on('click', '.mm-konusma', function () { konusmaAc(+$(this).data('id')); });
        $('#gonderBtn').on('click', gonder);
        $('#yanitMetin').on('keydown', e => {
            if ((e.key === ' ' || e.key === 'Tab' || (e.key === 'Enter' && !e.shiftKey)) && kisaKodUygula($('#yanitMetin'), $('#sablonSec'), konusmaKisiAd())) { e.preventDefault(); return; }
            if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); gonder(); }
        });
        $('#sablonSec').on('change', function () { if (this.value) $('#yanitMetin').val(sablonMetni(this.value, konusmaKisiAd())).trigger('focus'); });

        $('#sDurum, #sAtanan').on('change', function () {
            if (guncelleniyor || !aktifId) return;
            post({ action: 'guncelle', id: aktifId, alan: this.id === 'sDurum' ? 'durum' : 'atanan', deger: $(this).val() }).done(r => {
                showToast(r.message, r.success ? 'success' : 'error');
                konusmaTable.ajax.reload(null, false); loadStats();
            });
        });

        $('#sBilgi').on('click', '#basvuruBaglaBtn', e => {
            e.preventDefault();
            $('#basvuruAraInput').val(aktifBilgi && aktifBilgi.telefon ? aktifBilgi.telefon : (aktifBilgi && aktifBilgi.ad ? aktifBilgi.ad : ''));
            $('#basvuruSonuc').empty();
            bootstrap.Modal.getOrCreateInstance('#basvuruModal').show();
            if ($('#basvuruAraInput').val().length >= 3) basvuruAra();
        });
        $('#sBilgi').on('click', '#basvuruKaldir', e => {
            e.preventDefault();
            confirmAction('Bağlantı kaldırılsın mı?', 'Konuşmanın başvuru bağlantısı kaldırılacak.', () => basvuruBagla(0));
        });
        $('#basvuruAraBtn').on('click', basvuruAra);
        $('#basvuruAraInput').on('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); basvuruAra(); } });
        $('#basvuruSonuc').on('click', '.basvuru-sec', function () { basvuruBagla(+$(this).data('id')); });

        // Yorum modalı
        $('#yorumTable').on('click', '.yorum-yanitla', function () { yorumModalAc(yorumTable.row($(this).closest('tr')).data()); });
        $('#mesajlar').on('click', '.mm-yorum-yanitla', function () {
            const y = ((aktifBilgi && aktifBilgi.yorumlar) || []).find(x => +x.id === +$(this).data('id'));
            if (y) yorumModalAc(Object.assign({}, y, { konusma_adi: konusmaKisiAd() }));   // sohbetten: ad konuşmadan
        });
        function yorumModalAc(y) {
            aktifYorum = y;
            $('#yorumOzet').html(`<b>${esc(yorumKisiAd(aktifYorum))}</b>: ${esc(aktifYorum.metin || '')}`);
            $('#yorumMetin').val('');
            yorumSablonlari();
            // Meta alt yoruma (başka yoruma verilen cevaba) özel mesaj izni vermiyor: (#100) alt kod 2534025
            const ozelOlur = !+aktifYorum.ozel && +aktifYorum.ozel_suresi && !+aktifYorum.alt_yorum;
            const ozelNeden = +aktifYorum.alt_yorum ? 'Bu yorum başka bir yoruma verilmiş cevap; Meta bu tür yorumlara özel mesaj izni vermiyor. Herkese açık yanıtla kişiyi DM\'e davet edebilirsiniz.'
                : (+aktifYorum.ozel ? 'Bu yoruma özel mesaj gönderildi' : '7 gün geçti');
            $('#yorumOzelBtn').prop('disabled', !ozelOlur).attr('title', ozelOlur ? '' : ozelNeden);
            $('#yorumOzelNeden').text(+aktifYorum.alt_yorum ? ozelNeden : '').toggleClass('d-none', !+aktifYorum.alt_yorum);
            bootstrap.Modal.getOrCreateInstance('#yorumModal').show();
        }
        $('#yorumAcikBtn').on('click', () => yorumYanitla('acik'));
        $('#yorumOzelBtn').on('click', () => yorumYanitla('ozel'));
        $('#yorumSablon').on('change', function () { if (this.value) $('#yorumMetin').val(sablonMetni(this.value, yorumKisiAd(aktifYorum))); });
        $('#yorumMetin').on('keydown', e => {
            if ((e.key === ' ' || e.key === 'Tab' || e.key === 'Enter') && kisaKodUygula($('#yorumMetin'), $('#yorumSablon'), yorumKisiAd(aktifYorum))) e.preventDefault();
        });

        // Şablonlar sekmesi
        if (YAZABILIR) {
            ['#sb_tur', '#sb_kanal', '#sb_hesap'].forEach(sel => {
                const $s = $(sel);
                if ($s.hasClass('select2-hidden-accessible')) $s.select2('destroy');
                $s.select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#sablonModal') });
            });
            $('#otomasyonPanel').on('click', '.oto-kaydet', function () { otomasyonKaydet(+$(this).data('id')); });
            $('#sb_tur').on('change', sablonTurAlanlari);
            $('#sb_hesap').on('change', sablonHesapKanal);
            $('#sb_metin').on('input', sablonSayac);
            $('.sb-degisken').on('click', function () {
                const ta = $('#sb_metin')[0], d = $(this).data('deger'), b = ta.selectionStart ?? ta.value.length, s = ta.selectionEnd ?? b;
                ta.value = ta.value.slice(0, b) + d + ta.value.slice(s);
                ta.focus(); ta.selectionStart = ta.selectionEnd = b + d.length;
                sablonSayac();
            });
            $('#sablonEkleBtn').on('click', () => sablonModalAc());
            $('#sablonForm').on('submit', e => { e.preventDefault(); sablonKaydet(); });
            $('#sablonTable').on('click', '.sablon-duzenle', function () {
                post({ action: 'sablonGetir', id: $(this).data('id') }).done(r => r.success ? sablonModalAc(r.data) : showToast(r.message, 'error'));
            });
            $('#sablonTable').on('change', '.sablon-durum', function () {
                const $c = $(this), acik = $c.is(':checked');
                post({ action: 'sablonDurum', id: $c.data('id'), durum: acik ? '1' : '0' }).done(r => {
                    showToast(r.message, r.success ? 'success' : 'error');
                    if (!r.success) $c.prop('checked', !acik); else sablonlariTazele();
                });
            });
            $('#sablonTable').on('click', '.sablon-sil', function () {
                const id = $(this).data('id');
                confirmAction('Şablon silinsin mi?', 'Bu işlem geri alınamaz.', () => post({ action: 'sablonSil', id: id }).done(r => {
                    showToast(r.message, r.success ? 'success' : 'error');
                    if (r.success) { sablonTable.ajax.reload(null, false); sablonlariTazele(); }
                }));
            });
        }
        // Gizle / göster
        $('#yorumTable').on('click', '.yorum-gizle', function () {
            gizle('yorum', $(this).data('id'), !+$(this).data('gizli'), () => yorumTable.ajax.reload(null, false));
        });
        $('#sGizleBtn').on('click', function () {
            const gizlenecek = !+$(this).data('gizli'), id = aktifId;
            gizle('konusma', id, gizlenecek, () => {
                if (gizlenecek && !$('#f_gizli').is(':checked')) sohbetKapat(); else gizleDugmesi(gizlenecek ? 1 : 0);
                konusmaTable.ajax.reload(null, false);
            });
        });
        $('#otomatikTable').on('click', '.oto-konusma', function () {
            const id = +$(this).data('id');
            bootstrap.Tab.getOrCreateInstance(document.querySelector('[data-sekme="mesaj"]')).show();
            konusmaAc(id);
        });
        $('#otomatikTable').on('click', '.oto-iptal', function () {
            if (!confirm('Bu otomatik gönderim iptal edilsin mi?')) return;
            post({ action: 'otomatikIptal', id: +$(this).data('id') }).done(r => {
                showToast(r.message, r.success ? 'success' : 'error');
                otomatikTable && otomatikTable.ajax.reload(null, false);
            });
        });
        $('#yorumTable').on('click', '.yorum-konusma', function () {
            const id = +$(this).data('id');
            bootstrap.Tab.getOrCreateInstance(document.querySelector('[data-sekme="mesaj"]')).show();
            konusmaAc(id);
        });

        // Sekme: filtre alanları ve tablo yenileme
        $('[data-bs-toggle="tab"]').on('shown.bs.tab', function () {
            sekme = $(this).data('sekme');
            $('.f-mesaj').toggleClass('d-none', sekme !== 'mesaj');
            $('.f-yorum').toggleClass('d-none', sekme !== 'yorum');
            $('.f-sablon').toggleClass('d-none', sekme !== 'sablon');
            $('.f-form').toggleClass('d-none', sekme !== 'form');
            $('.f-gizli').toggleClass('d-none', sekme === 'sablon' || sekme === 'form');
            if (sekme === 'yorum') yorumTable.ajax.reload();
            else if (sekme === 'form') formTable.ajax.reload();
            // footer.php'deki genel hizala() aynı olayda çalışır; yarı kurulmuş tabloyu hizalamaya çalışıp hata vermesin
            else if (sekme === 'sablon') setTimeout(sablonTabloKur, 0);
            else konusmaTable.columns.adjust();
        });

        const aktifTablo = () => ({ yorum: yorumTable, form: formTable, sablon: sablonTable }[sekme] || konusmaTable);
        $('#filterForm').on('submit', e => {
            e.preventDefault();
            aktifTablo() && aktifTablo().ajax.reload();
            if (sekme === 'sablon' && otomatikTable) otomatikTable.ajax.reload();
            showToast('Filtre uygulandı', 'info');
        });
        $('#clearFilters').on('click', () => {
            $('#filterForm')[0].reset();
            $('#f_hesap, #f_durum, #f_atanan, #f_basvuru, #f_tur, #f_yazisma, #f_otodurum').val('').trigger('change');
            $('#f_yanit').val('0').trigger('change');
            aktifTablo() && aktifTablo().ajax.reload();
            if (sekme === 'sablon' && otomatikTable) otomatikTable.ajax.reload();
        });

        // Canlı yenileme: açık sohbet 10 sn, liste 20 sn, sayımlar 60 sn (sekme gizliyken durur)
        setInterval(() => { if (!document.hidden) yeniMesajlariCek(); }, 10000);
        setInterval(() => { if (!document.hidden && sekme === 'mesaj') konusmaTable.ajax.reload(null, false); }, 20000);
        setInterval(() => { if (!document.hidden) loadStats(); }, 60000);

        // ?konusma=ID ile doğrudan açılış
        const qId = +new URLSearchParams(location.search).get('konusma');
        if (qId) konusmaAc(qId);
    });
</script>
</body>
</html>
