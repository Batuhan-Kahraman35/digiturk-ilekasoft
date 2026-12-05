<?php
/**
 * Admin Panel - VoIP Hesapları
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';

requireAuth();

$user = Auth::user();
$db   = Database::getInstance();

$currentPagefile = basename($_SERVER['PHP_SELF']);
$pageinfo = $db->fetchOne("
    SELECT s.sayfalar_sayfa_adi, s.sayfalar_aciklama, m.menuler_menu_adi as menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle       = $pageinfo['sayfalar_sayfa_adi'] ?? 'VoIP Hesapları';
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

// ─── Birim bazlı veri kısıtı (birim_gor) — KullaniciBirimYetkileri junction üzerinden ─────
// VoIPHesaplar → birim (KullaniciBirimYetkileri_VoIPHesap_id) doğrudan bağlanır.
$birimKisitli   = (!$permissions['is_admin'] && !empty($permissions['can_view_birim']));
$izinliBirimler = [];
if ($birimKisitli) {
    $kb = $db->fetchOne("SELECT kullanici_birim_id FROM kullanicilar WHERE kullanici_id = ?", [$user['kullanici_id']]);
    $kullaniciBirimId = $kb['kullanici_birim_id'] ?? null;
    if ($kullaniciBirimId) {
        $rows = $db->fetchAll("
            WITH BirimAgaci AS (
                SELECT KullaniciBirim_id FROM KullaniciBirim WHERE KullaniciBirim_id = ?
                UNION ALL
                SELECT b.KullaniciBirim_id FROM KullaniciBirim b
                INNER JOIN BirimAgaci a ON b.KullaniciBirim_UstBirim_id = a.KullaniciBirim_id
            )
            SELECT KullaniciBirim_id FROM BirimAgaci
        ", [$kullaniciBirimId]);
        $izinliBirimler = array_map(fn($r) => (int)$r['KullaniciBirim_id'], $rows);
    }
}

/**
 * Birim kısıt EXISTS parçası — VoIPHesaplar → birim junction (doğrudan VoIPHesap_id).
 * @return [sql, params]
 */
function voipBirimKisitWhere(array $izinliBirimler): array {
    $ph  = implode(',', array_fill(0, count($izinliBirimler), '?'));
    $sql = "EXISTS (
        SELECT 1 FROM KullaniciBirimYetkileri kby
        WHERE kby.KullaniciBirimYetkileri_VoIPHesap_id = v.VoIPHesaplar_id
          AND kby.KullaniciBirimYetkileri_Birim_id IN ($ph)
          AND kby.Durum = 1
          AND (kby.KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR kby.KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
          AND (kby.KullaniciBirimYetkileri_BitisTarihi     IS NULL OR kby.KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())
    )";
    return [$sql, $izinliBirimler];
}

/**
 * Teslim / iade sonrası: hattın bağlı olduğu "üyeler hattın biriminden" gelen arama gruplarını santrale yeniden yazar.
 * Santral hatası teslim / iade işlemini geri almaz; yalnız mesaja eklenir.
 */
function hatGrupSenkronMesaji($db, int $hesapId, int $kullaniciId): string {
    try {
        require_once __DIR__ . '/../includes/SantralGelenGrupServisi.php';
        $s = (new SantralGelenGrupServisi($db))->hatGruplariniSenkronEt($hesapId, $kullaniciId);
        return $s['mesaj'] ? ' ' . implode(' ', $s['mesaj']) : '';
    } catch (Throwable $e) {
        error_log('[voip-hesaplari] grup senkron: ' . $e->getMessage());
        return ' Gelen arama grubu santrale yazılamadı: ' . $e->getMessage();
    }
}

// ─── AJAX ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');

    $action = $_POST['action'] ?? '';
    require_once __DIR__ . '/../includes/SipBaglantiTesti.php';
    $ipDogrulamaSql = SipBaglantiTesti::IP_DOGRULAMA_SQL;   // kanal ayarı sip_dogrulama = ip

    try {
        switch ($action) {

            case 'hesap_listele':
                $search   = $_POST['search']   ?? '';
                $kanalId  = $_POST['kanal_id'] ?? '';
                $durum    = $_POST['durum']    ?? '';
                $birimId  = $_POST['birim_id'] ?? '';

                $where  = ['1=1'];
                $params = [];

                if ($search) {
                    $where[]  = "(v.VoIPHesaplar_TelefonNo LIKE ? OR v.VoIPHesaplar_Aciklama LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                if ($kanalId !== '') {
                    $where[]  = "v.VoIPHesaplar_Kanal_id = ?";
                    $params[] = (int)$kanalId;
                }
                if ($durum !== '') {
                    $where[]  = "v.VoIPHesaplar_HesapDurum = ?";
                    $params[] = $durum;
                }
                $baglanti = $_POST['baglanti'] ?? '';
                if ($baglanti === 'test_edilmedi') {
                    $where[] = "v.VoIPHesaplar_BaglantiDurum IS NULL";
                } elseif (in_array($baglanti, ['kuruldu', 'erisildi', 'sifre_hatali', 'hesap_bloke', 'ulasilamadi', 'sunucu_yok', 'sifre_yok', 'hata'], true)) {
                    $where[]  = "v.VoIPHesaplar_BaglantiDurum = ?";
                    $params[] = $baglanti;
                }
                if ($birimId !== '') {
                    $where[]  = "EXISTS (SELECT 1 FROM KullaniciBirimYetkileri kbf
                                         WHERE kbf.KullaniciBirimYetkileri_VoIPHesap_id = v.VoIPHesaplar_id
                                           AND kbf.KullaniciBirimYetkileri_Birim_id = ? AND kbf.Durum = 1
                                           AND (kbf.KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR kbf.KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
                                           AND (kbf.KullaniciBirimYetkileri_BitisTarihi     IS NULL OR kbf.KullaniciBirimYetkileri_BitisTarihi     >= GETDATE()))";
                    $params[] = (int)$birimId;
                }

                // Birim bazlı veri kısıtı (yalnız izinli birimlerin VoIP hesapları)
                if ($birimKisitli) {
                    if (empty($izinliBirimler)) { echo json_encode(['success' => true, 'data' => []]); break; }
                    [$wK, $pK] = voipBirimKisitWhere($izinliBirimler);
                    $where[] = $wK;
                    $params  = array_merge($params, $pK);
                }

                $liste = $db->fetchAll("
                    SELECT
                        v.VoIPHesaplar_id,
                        v.VoIPHesaplar_TelefonNo,
                        v.VoIPHesaplar_Aciklama,
                        v.VoIPHesaplar_HesapDurum,
                        v.Durum,
                        CASE WHEN ISNULL(v.VoIPHesaplar_SipSifre, '') <> '' THEN 1 ELSE 0 END AS SifreVar,
                        $ipDogrulamaSql AS IpDogrulama,
                        CONVERT(VARCHAR(19), v.GuncellemeTarihi, 120) as GuncellemeTarihi,
                        v.VoIPHesaplar_BaglantiDurum,
                        v.VoIPHesaplar_BaglantiMesaj,
                        CONVERT(VARCHAR(19), v.VoIPHesaplar_BaglantiTarihi, 120) as BaglantiTarihi,
                        k.EntegrasyonKanallari_KanalAdi,
                        e.Entegrasyonlar_Adi as OperatorAdi,
                        (SELECT STRING_AGG(kb.KullaniciBirim_Adi, ', ')
                         FROM KullaniciBirimYetkileri kby
                         JOIN KullaniciBirim kb ON kby.KullaniciBirimYetkileri_Birim_id = kb.KullaniciBirim_id
                         WHERE kby.KullaniciBirimYetkileri_VoIPHesap_id = v.VoIPHesaplar_id AND kby.Durum = 1
                           AND (kby.KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR kby.KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
                           AND (kby.KullaniciBirimYetkileri_BitisTarihi     IS NULL OR kby.KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())) AS Birimler
                    FROM VoIPHesaplar v
                    INNER JOIN EntegrasyonKanallari k ON v.VoIPHesaplar_Kanal_id = k.EntegrasyonKanallari_id
                    INNER JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY e.Entegrasyonlar_Adi, v.VoIPHesaplar_TelefonNo
                ", $params);

                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            case 'stats': {
                $bk = ''; $bp = [];
                if ($birimKisitli) {
                    if (empty($izinliBirimler)) {
                        echo json_encode(['success' => true, 'data' => ['toplam'=>0,'aktif'=>0,'bloke'=>0,'pasif'=>0]]);
                        break;
                    }
                    [$wK, $pK] = voipBirimKisitWhere($izinliBirimler);
                    $bk = ' AND ' . $wK;
                    $bp = $pK;
                }
                $stats = [
                    'toplam' => $db->fetchOne("SELECT COUNT(*) as c FROM VoIPHesaplar v WHERE v.Durum = 1$bk", $bp)['c'] ?? 0,
                    'aktif'  => $db->fetchOne("SELECT COUNT(*) as c FROM VoIPHesaplar v WHERE v.VoIPHesaplar_HesapDurum = 'aktif' AND v.Durum = 1$bk", $bp)['c'] ?? 0,
                    'bloke'  => $db->fetchOne("SELECT COUNT(*) as c FROM VoIPHesaplar v WHERE v.VoIPHesaplar_HesapDurum = 'bloke' AND v.Durum = 1$bk", $bp)['c'] ?? 0,
                    'pasif'  => $db->fetchOne("SELECT COUNT(*) as c FROM VoIPHesaplar v WHERE v.VoIPHesaplar_HesapDurum NOT IN ('aktif','bloke') AND v.Durum = 1$bk", $bp)['c'] ?? 0,
                ];
                echo json_encode(['success' => true, 'data' => $stats]);
                break;
            }

            // VoIP kanalları (modal) — hesabı olmayan kanallar da gelir
            case 'kanal_tum':
                $liste = $db->fetchAll("
                    SELECT k.EntegrasyonKanallari_id, k.EntegrasyonKanallari_KanalAdi, e.Entegrasyonlar_Adi,
                           $ipDogrulamaSql AS IpDogrulama
                    FROM EntegrasyonKanallari k
                    INNER JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    WHERE e.Entegrasyonlar_Tip = 'voip' AND k.Durum = 1 AND e.Durum = 1
                    ORDER BY e.Entegrasyonlar_Adi, k.EntegrasyonKanallari_KanalAdi
                ");
                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            // SIP bağlantı testi (Expires: 0 REGISTER — mevcut kayıtları etkilemez). Şifre istemciye dönmez.
            case 'baglanti_test': {
                if (!$permissions['can_edit']) { echo json_encode(['success' => false, 'message' => 'Yetkiniz yok.']); break; }
                $id = (int)($_POST['id'] ?? 0);
                $s  = (new SipBaglantiTesti($db))->test($id);
                echo json_encode(['success' => true, 'data' => $s]);
                break;
            }

            // Şifre hiçbir zaman istemciye gönderilmez; yalnız kayıtlı olup olmadığı döner
            case 'hesap_get': {
                if (!$permissions['can_edit']) { echo json_encode(['success' => false, 'message' => 'Yetkiniz yok.']); break; }
                $id  = (int)($_POST['id'] ?? 0);
                $row = $db->fetchOne("
                    SELECT VoIPHesaplar_id, VoIPHesaplar_Kanal_id, VoIPHesaplar_TelefonNo, VoIPHesaplar_Aciklama,
                           VoIPHesaplar_HesapDurum,
                           CASE WHEN ISNULL(VoIPHesaplar_SipSifre, '') <> '' THEN 1 ELSE 0 END AS SifreVar
                    FROM VoIPHesaplar WHERE VoIPHesaplar_id = ?", [$id]);
                echo json_encode($row ? ['success' => true, 'data' => $row] : ['success' => false, 'message' => 'Hesap bulunamadı.']);
                break;
            }

            case 'hesap_kaydet': {
                if (!$permissions['can_edit']) { echo json_encode(['success' => false, 'message' => 'Yetkiniz yok.']); break; }
                $id       = (int)($_POST['id'] ?? 0);
                $kanalId  = (int)($_POST['kanal_id'] ?? 0);
                $telefon  = preg_replace('/\D/', '', (string)($_POST['telefon'] ?? ''));
                $aciklama = trim((string)($_POST['aciklama'] ?? ''));
                $durum    = (string)($_POST['hesap_durum'] ?? 'aktif');
                $sifre    = (string)($_POST['sip_sifre'] ?? '');
                $sifreSil = ($_POST['sifre_sil'] ?? '') === '1';

                if (!in_array($durum, ['aktif', 'bloke', 'pasif'], true)) $durum = 'aktif';
                if (strlen($telefon) === 10) $telefon = '90' . $telefon;
                if (strlen($telefon) === 11 && $telefon[0] === '0') $telefon = '9' . $telefon;
                if (!$kanalId || strlen($telefon) !== 12) {
                    echo json_encode(['success' => false, 'message' => 'Kanal ve 12 haneli numara (90XXXXXXXXXX) zorunludur.']); break;
                }
                $kanalOk = $db->fetchOne("
                    SELECT k.EntegrasyonKanallari_id, $ipDogrulamaSql AS IpDogrulama FROM EntegrasyonKanallari k
                    INNER JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    WHERE k.EntegrasyonKanallari_id = ? AND e.Entegrasyonlar_Tip = 'voip'", [$kanalId]);
                if (!$kanalOk) { echo json_encode(['success' => false, 'message' => 'Geçersiz VoIP kanalı.']); break; }

                $cift = $db->fetchOne("SELECT VoIPHesaplar_id FROM VoIPHesaplar WHERE VoIPHesaplar_TelefonNo = ? AND VoIPHesaplar_id <> ?", [$telefon, $id]);
                if ($cift) { echo json_encode(['success' => false, 'message' => 'Bu numara zaten kayıtlı.']); break; }

                $now  = date('Y-m-d H:i:s');
                $veri = [
                    'VoIPHesaplar_Kanal_id'   => $kanalId,
                    'VoIPHesaplar_TelefonNo'  => $telefon,
                    'VoIPHesaplar_Aciklama'   => $aciklama !== '' ? mb_substr($aciklama, 0, 255) : null,
                    'VoIPHesaplar_HesapDurum' => $durum,
                    'GuncelleyenKullanici'    => $user['kullanici_id'],
                    'GuncellemeTarihi'        => $now,
                ];
                // Şifre: boş gelirse dokunulmaz, "sil" işaretliyse temizlenir. IP doğrulamalı kanalda şifre yazılmaz.
                if ((int)$kanalOk['IpDogrulama'] === 1 && !$sifreSil) $sifre = '';
                if ($sifreSil)        $veri['VoIPHesaplar_SipSifre'] = null;
                elseif ($sifre !== '') $veri['VoIPHesaplar_SipSifre'] = mb_substr($sifre, 0, 255);

                if ($id) {
                    $db->update('VoIPHesaplar', $veri, ['VoIPHesaplar_id' => $id]);
                    $mesaj = 'Hesap güncellendi.';
                } else {
                    $veri += ['OlusturanKullanici' => $user['kullanici_id'], 'OlusturmaTarihi' => $now, 'Durum' => 1];
                    $db->insert('VoIPHesaplar', $veri);
                    $mesaj = 'Hesap eklendi.';
                }
                echo json_encode(['success' => true, 'message' => $mesaj]);
                break;
            }

            case 'kanal_select':
                $liste = $db->fetchAll("
                    SELECT DISTINCT k.EntegrasyonKanallari_id, k.EntegrasyonKanallari_KanalAdi, e.Entegrasyonlar_Adi
                    FROM VoIPHesaplar v
                    INNER JOIN EntegrasyonKanallari k ON v.VoIPHesaplar_Kanal_id = k.EntegrasyonKanallari_id
                    INNER JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                    ORDER BY e.Entegrasyonlar_Adi, k.EntegrasyonKanallari_KanalAdi
                ");
                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            case 'birim_select':
                if ($birimKisitli) {
                    if (empty($izinliBirimler)) { echo json_encode(['success' => true, 'data' => []]); break; }
                    $ph    = implode(',', array_fill(0, count($izinliBirimler), '?'));
                    $liste = $db->fetchAll("SELECT KullaniciBirim_id, KullaniciBirim_Adi FROM KullaniciBirim WHERE Durum=1 AND KullaniciBirim_id IN ($ph) ORDER BY KullaniciBirim_Adi", $izinliBirimler);
                } else {
                    $liste = $db->fetchAll("SELECT KullaniciBirim_id, KullaniciBirim_Adi FROM KullaniciBirim WHERE Durum=1 ORDER BY KullaniciBirim_Adi");
                }
                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            case 'teslim_et':
                if (!$permissions['can_edit']) { echo json_encode(['success' => false, 'message' => 'Yetkiniz yok.']); break; }
                $hesapId = (int)($_POST['hesap_id'] ?? 0);
                $birimId = (int)($_POST['birim_id'] ?? 0);
                $tarih   = $_POST['tarih'] ?? '';
                if (!$hesapId || !$birimId || $tarih === '') {
                    echo json_encode(['success' => false, 'message' => 'Hesap, birim ve teslim tarihi zorunludur.']); break;
                }
                // Bloke hesaba işlem yapılamaz
                $hd = $db->fetchOne("SELECT VoIPHesaplar_HesapDurum FROM VoIPHesaplar WHERE VoIPHesaplar_id = ?", [$hesapId]);
                if (strtolower((string)($hd['VoIPHesaplar_HesapDurum'] ?? '')) === 'bloke') {
                    echo json_encode(['success' => false, 'message' => 'Bloke hesaba işlem yapılamaz.']); break;
                }
                // Çift teslim engeli: hesabın geçerli (aktif) bir teslim kaydı varsa önce iade edilmelidir
                $aktif = $db->fetchOne("
                    SELECT COUNT(*) AS c FROM KullaniciBirimYetkileri
                    WHERE KullaniciBirimYetkileri_VoIPHesap_id = ? AND Durum = 1
                      AND (KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
                      AND (KullaniciBirimYetkileri_BitisTarihi     IS NULL OR KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())
                ", [$hesapId]);
                if ((int)($aktif['c'] ?? 0) > 0) {
                    echo json_encode(['success' => false, 'message' => 'Bu hesap zaten bir birime teslim edilmiş. Önce iade alın.']); break;
                }
                $now = date('Y-m-d H:i:s');
                $ok = $db->insert('KullaniciBirimYetkileri', [
                    'KullaniciBirimYetkileri_Birim_id'        => $birimId,
                    'KullaniciBirimYetkileri_VoIPHesap_id'    => $hesapId,
                    'KullaniciBirimYetkileri_BaslangicTarihi' => $tarih,
                    'KullaniciBirimYetkileri_BitisTarihi'     => null,
                    'Durum'                                   => 1,
                    'OlusturanKullanici'                      => $user['kullanici_id'],
                    'OlusturmaTarihi'                         => $now,
                    'GuncelleyenKullanici'                    => $user['kullanici_id'],
                    'GuncellemeTarihi'                        => $now,
                ]);
                $mesaj = $ok ? 'Hesap birime teslim edildi.' : 'Teslim kaydı oluşturulamadı.';
                if ($ok) $mesaj .= hatGrupSenkronMesaji($db, $hesapId, (int)$user['kullanici_id']);
                echo json_encode(['success' => (bool)$ok, 'message' => $mesaj]);
                break;

            case 'iade_al':
                if (!$permissions['can_edit']) { echo json_encode(['success' => false, 'message' => 'Yetkiniz yok.']); break; }
                $hesapId = (int)($_POST['hesap_id'] ?? 0);
                $tarih   = $_POST['tarih'] ?? '';
                if (!$hesapId || $tarih === '') {
                    echo json_encode(['success' => false, 'message' => 'Hesap ve iade tarihi zorunludur.']); break;
                }
                // Bloke hesaba işlem yapılamaz
                $hd = $db->fetchOne("SELECT VoIPHesaplar_HesapDurum FROM VoIPHesaplar WHERE VoIPHesaplar_id = ?", [$hesapId]);
                if (strtolower((string)($hd['VoIPHesaplar_HesapDurum'] ?? '')) === 'bloke') {
                    echo json_encode(['success' => false, 'message' => 'Bloke hesaba işlem yapılamaz.']); break;
                }
                // Hesabın geçerli (aktif) teslim kayıtlarını bul
                $kayitlar = $db->fetchAll("
                    SELECT KullaniciBirimYetkileri_id FROM KullaniciBirimYetkileri
                    WHERE KullaniciBirimYetkileri_VoIPHesap_id = ? AND Durum = 1
                      AND (KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
                      AND (KullaniciBirimYetkileri_BitisTarihi     IS NULL OR KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())
                ", [$hesapId]);
                if (!$kayitlar) {
                    echo json_encode(['success' => false, 'message' => 'Bu hesabın aktif teslim kaydı bulunamadı.']); break;
                }
                $now   = date('Y-m-d H:i:s');
                $durum = ($tarih <= date('Y-m-d')) ? 0 : 1; // iade tarihi bugün/geçmişse pasif, ileri tarihliyse o güne dek aktif
                foreach ($kayitlar as $k) {
                    $db->update('KullaniciBirimYetkileri', [
                        'KullaniciBirimYetkileri_BitisTarihi' => $tarih,
                        'Durum'                               => $durum,
                        'GuncelleyenKullanici'                => $user['kullanici_id'],
                        'GuncellemeTarihi'                    => $now,
                    ], ['KullaniciBirimYetkileri_id' => $k['KullaniciBirimYetkileri_id']]);
                }
                echo json_encode(['success' => true, 'message' => 'Hesap iade alındı.' . hatGrupSenkronMesaji($db, $hesapId, (int)$user['kullanici_id'])]);
                break;

            default:
                echo json_encode(['success' => false, 'message' => 'Geçersiz işlem.']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Hata: ' . $e->getMessage()]);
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
        .badge-aktif { background-color: #d4edda; color: #155724; }
        .badge-bloke { background-color: #f8d7da; color: #721c24; }
        .badge-pasif { background-color: #fff3cd; color: #856404; }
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
                    </div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-end">
                            <?php if ($menuAdi): ?>
                            <li class="breadcrumb-item"><?= htmlspecialchars($menuAdi) ?></li>
                            <?php endif; ?>
                            <li class="breadcrumb-item active"><?= htmlspecialchars($pageTitle) ?></li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <div class="app-content">
            <div class="container-fluid">

                <!-- Info Boxes -->
                <div class="row mb-3">
                    <div class="col-md-3">
                        <div class="info-box text-bg-primary">
                            <span class="info-box-icon"><i class="bi bi-telephone"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Toplam Hesap</span>
                                <span class="info-box-number" id="stat-toplam">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-success">
                            <span class="info-box-icon"><i class="bi bi-check-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Aktif</span>
                                <span class="info-box-number" id="stat-aktif">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-danger">
                            <span class="info-box-icon"><i class="bi bi-slash-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Bloke</span>
                                <span class="info-box-number" id="stat-bloke">0</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-box text-bg-warning">
                            <span class="info-box-icon"><i class="bi bi-pause-circle"></i></span>
                            <div class="info-box-content">
                                <span class="info-box-text">Pasif / Diğer</span>
                                <span class="info-box-number" id="stat-pasif">0</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Filtre -->
                <div class="card card-primary card-outline mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                        <div class="card-tools">
                            <button class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filterPanel">
                                <i class="bi bi-chevron-down"></i>
                            </button>
                        </div>
                    </div>
                    <div class="card-body collapse" id="filterPanel">
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label">Ara</label>
                                <input type="text" class="form-control" id="f_search" placeholder="Telefon no veya açıklama...">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Operatör / Kanal</label>
                                <select class="form-select select2-basic" id="f_kanal">
                                    <option value="">Tümü</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Hesap Durumu</label>
                                <select class="form-select select2-basic" id="f_durum">
                                    <option value="">Tümü</option>
                                    <option value="aktif">Aktif</option>
                                    <option value="bloke">Bloke</option>
                                    <option value="pasif">Pasif</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Birim</label>
                                <select class="form-select select2-basic" id="f_birim">
                                    <option value="">Tümü</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Bağlantı Durumu</label>
                                <select class="form-select select2-basic" id="f_baglanti">
                                    <option value="">Tümü</option>
                                </select>
                            </div>
                            <div class="col-md-12">
                                <button class="btn btn-primary" onclick="hesapListele()"><i class="bi bi-search"></i> Filtrele</button>
                                <button class="btn btn-secondary" onclick="filtreTemizle()"><i class="bi bi-x-circle"></i> Temizle</button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tablo -->
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title">Hesap Listesi</h3>
                        <div class="card-tools">
                            <?php if ($permissions['can_edit']): ?>
                            <button class="btn btn-primary btn-sm" onclick="hesapAc(0)"><i class="bi bi-plus-circle"></i> Yeni Hat</button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="tblHesaplar" class="table table-bordered table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Operatör</th>
                                    <th>Kanal</th>
                                    <th>Telefon No</th>
                                    <th>Açıklama</th>
                                    <th>Birim</th>
                                    <th>Hesap Durumu</th>
                                    <th>SIP Şifre</th>
                                    <th>Bağlantı Durumu</th>
                                    <th>Son Güncelleme</th>
                                    <th class="text-end" style="width:220px">İşlemler</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </main>

    <?php include __DIR__ . '/../includes/footer.php'; ?>
</div>

<!-- Hat Ekle / Düzenle Modal -->
<div class="modal fade" id="hesapModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="hesapModalBaslik"><i class="bi bi-telephone-plus"></i> Yeni Hat</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="h_id" value="0">
                <div class="mb-3">
                    <label class="form-label">Operatör / Kanal <span class="text-danger">*</span></label>
                    <select class="form-select" id="h_kanal"><option value="">— Kanal seçin —</option></select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Telefon No <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="h_telefon" placeholder="90XXXXXXXXXX" maxlength="20">
                    <div class="form-text">0 ile veya 10 hane girilirse 90 önekine çevrilir.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Açıklama</label>
                    <input type="text" class="form-control" id="h_aciklama" maxlength="255">
                    <div class="form-text text-danger"><i class="bi bi-exclamation-triangle"></i> Bu alan listelerde herkese görünür; şifre yazmayın.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Hesap Durumu</label>
                    <select class="form-select" id="h_durum">
                        <option value="aktif">Aktif</option>
                        <option value="bloke">Bloke</option>
                        <option value="pasif">Pasif</option>
                    </select>
                </div>
                <div class="alert alert-info py-2 small mb-2 d-none" id="h_ip_not">
                    <i class="bi bi-hdd-network"></i> Bu kanal <strong>IP ile doğrulanır</strong>: operatör santrali IP adresinden tanır, SIP şifresi gerekmez.
                </div>
                <div class="mb-2" id="h_sifre_kutu">
                    <label class="form-label">SIP Şifre <span class="badge text-bg-success d-none" id="h_sifre_var"><i class="bi bi-lock"></i> kayıtlı</span></label>
                    <input type="password" class="form-control" id="h_sifre" autocomplete="new-password" placeholder="Değiştirmek için yazın">
                    <div class="form-text">Kayıtlı şifre gösterilmez. Boş bırakılırsa değişmez.</div>
                </div>
                <div class="form-check form-switch d-none" id="h_sifre_sil_kutu">
                    <input class="form-check-input" type="checkbox" role="switch" id="h_sifre_sil" name="h_sifre_sil" value="1">
                    <label class="form-check-label" for="h_sifre_sil">Kayıtlı şifreyi sil</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> Vazgeç</button>
                <button type="button" class="btn btn-primary" id="btnHesapKaydet"><i class="bi bi-check-circle"></i> Kaydet</button>
            </div>
        </div>
    </div>
</div>

<!-- Teslim Et Modal -->
<div class="modal fade" id="teslimModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title"><i class="bi bi-box-arrow-in-down"></i> Hesabı Birime Teslim Et</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="teslim_hesap_id">
                <p class="text-muted small mb-3" id="teslim_hesap_bilgi"></p>
                <div class="mb-3">
                    <label class="form-label">Birim <span class="text-danger">*</span></label>
                    <select class="form-select" id="teslim_birim">
                        <option value="">— Birim seçin —</option>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label">Teslim Tarihi <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" id="teslim_tarih">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> Vazgeç</button>
                <button type="button" class="btn btn-success" id="btnTeslimKaydet"><i class="bi bi-check-circle"></i> Teslim Et</button>
            </div>
        </div>
    </div>
</div>

<!-- İade Al Modal -->
<div class="modal fade" id="iadeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-warning">
                <h5 class="modal-title"><i class="bi bi-box-arrow-up"></i> Hesabı İade Al</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="iade_hesap_id">
                <p class="text-muted small mb-3" id="iade_hesap_bilgi"></p>
                <div class="mb-2">
                    <label class="form-label">İade Tarihi <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" id="iade_tarih">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> Vazgeç</button>
                <button type="button" class="btn btn-warning" id="btnIadeKaydet"><i class="bi bi-check-circle"></i> İade Al</button>
            </div>
        </div>
    </div>
</div>

<!-- Scripts -->
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="/Admin/assets/js/adminlte.min.js"></script>
<script>
// Sidebar kapalı durumunu hatırla (bu sayfa custom.js yüklemiyor)
(function () {
    var KEY = 'sidebarCollapsed', BP = 992;
    function uygula() {
        if (window.innerWidth > BP && localStorage.getItem(KEY) === '1') {
            document.body.classList.add('sidebar-collapse');
            document.body.classList.remove('sidebar-open');
        }
    }
    function init() {
        try { uygula(); } catch (e) {}
        var rzt;
        window.addEventListener('resize', function () {
            clearTimeout(rzt);
            rzt = setTimeout(function () { try { uygula(); } catch (e) {} }, 60);
        });
        document.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('[data-lte-toggle="sidebar"]')) {
                try { localStorage.setItem(KEY, document.body.classList.contains('sidebar-collapse') ? '1' : '0'); } catch (er) {}
            }
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
</script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
const pageUrl = '<?= $_SERVER['PHP_SELF'] ?>';
const canEdit = <?= $permissions['can_edit'] ? 'true' : 'false' ?>;
let dtHesaplar;
let birimListesi = [];
let teslimModal, iadeModal, hesapModal;
let kanalTum = null;

$(document).ready(function () {
    $('.select2-basic').select2({ theme: 'bootstrap-5', width: '100%' });
    teslimModal = new bootstrap.Modal(document.getElementById('teslimModal'));
    iadeModal   = new bootstrap.Modal(document.getElementById('iadeModal'));
    hesapModal  = new bootstrap.Modal(document.getElementById('hesapModal'));
    $('#btnTeslimKaydet').on('click', teslimKaydet);
    $('#btnIadeKaydet').on('click', iadeKaydet);
    $('#btnHesapKaydet').on('click', hesapKaydet);
    $('#h_durum').select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#hesapModal') });

    const $fb = $('#f_baglanti');
    Object.keys(BAGLANTI_DURUM).forEach(function (k) {
        $fb.append(`<option value="${k}">${BAGLANTI_DURUM[k].etiket}${k === 'hata' ? ' (diğer)' : ''}</option>`);
    });
    $fb.append('<option value="test_edilmedi">Test Edilmedi</option>');

    statsYukle();
    kanalSelectDoldur();
    birimSelectDoldur();
    hesapListele();
});

function statsYukle() {
    $.post(pageUrl, { action: 'stats' }, function (r) {
        if (!r.success) return;
        $('#stat-toplam').text(r.data.toplam);
        $('#stat-aktif').text(r.data.aktif);
        $('#stat-bloke').text(r.data.bloke);
        $('#stat-pasif').text(r.data.pasif);
    });
}

function kanalSelectDoldur() {
    $.post(pageUrl, { action: 'kanal_select' }, function (r) {
        if (!r.success) return;
        const $sel = $('#f_kanal');
        $sel.find('option:not(:first)').remove();
        r.data.forEach(function (k) {
            $sel.append(`<option value="${k.EntegrasyonKanallari_id}">${htmlEncode(k.Entegrasyonlar_Adi)} — ${htmlEncode(k.EntegrasyonKanallari_KanalAdi)}</option>`);
        });
        $sel.trigger('change');
    });
}

function birimSelectDoldur() {
    $.post(pageUrl, { action: 'birim_select' }, function (r) {
        if (!r.success) return;
        birimListesi = r.data || [];
        const $sel = $('#f_birim');
        $sel.find('option:not(:first)').remove();
        birimListesi.forEach(function (b) {
            $sel.append(`<option value="${b.KullaniciBirim_id}">${htmlEncode(b.KullaniciBirim_Adi)}</option>`);
        });
        $sel.trigger('change');
    });
}

function birimBadges(str) {
    if (!str) return '<span class="text-muted">-</span>';
    return String(str).split(', ').map(b => `<span class="badge text-bg-light border me-1">${htmlEncode(b)}</span>`).join('');
}

function hesapListele() {
    const data = {
        action   : 'hesap_listele',
        search   : $('#f_search').val(),
        kanal_id : $('#f_kanal').val(),
        durum    : $('#f_durum').val(),
        birim_id : $('#f_birim').val(),
        baglanti : $('#f_baglanti').val(),
    };

    $.post(pageUrl, data, function (r) {
        if (!r.success) { Swal.fire('Hata', r.message, 'error'); return; }

        if (dtHesaplar) dtHesaplar.destroy();
        const $tbody = $('#tblHesaplar tbody').empty();

        r.data.forEach(function (v, idx) {
            $tbody.append(`<tr>
                <td>${idx + 1}</td>
                <td><small>${htmlEncode(v.OperatorAdi)}</small></td>
                <td><small>${htmlEncode(v.EntegrasyonKanallari_KanalAdi)}</small></td>
                <td><strong>${htmlEncode(v.VoIPHesaplar_TelefonNo)}</strong></td>
                <td><small>${htmlEncode(v.VoIPHesaplar_Aciklama || '-')}</small></td>
                <td>${birimBadges(v.Birimler)}</td>
                <td>${durumBadge(v.VoIPHesaplar_HesapDurum)}</td>
                <td>${parseInt(v.IpDogrulama) ? '<span class="badge text-bg-info" title="IP ile doğrulanır, şifre gerekmez"><i class="bi bi-hdd-network"></i> IP</span>'
                     : (parseInt(v.SifreVar) ? '<span class="text-success" title="Kayıtlı"><i class="bi bi-lock-fill"></i></span>' : '<span class="text-muted">-</span>')}</td>
                <td id="bag-${parseInt(v.VoIPHesaplar_id)}" data-order="${htmlEncode(v.VoIPHesaplar_BaglantiDurum || 'zz')}">${baglantiCell(v.VoIPHesaplar_id, v.VoIPHesaplar_BaglantiDurum, v.VoIPHesaplar_BaglantiMesaj, v.BaglantiTarihi, parseInt(v.SifreVar) === 1 || parseInt(v.IpDogrulama) === 1)}</td>
                <td><small>${v.GuncellemeTarihi || '-'}</small></td>
                <td class="text-end">${islemlerCell(v)}</td>
            </tr>`);
        });

        dtHesaplar = $('#tblHesaplar').DataTable({
            language : { url: 'https://cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
            order    : [[3, 'asc']],
            pageLength: 25,
            destroy  : true,
            columnDefs: [{ targets: -1, orderable: false }],
        });
    });
}

function islemlerCell(v) {
    if (!canEdit) return '<span class="text-muted">-</span>';
    const id  = parseInt(v.VoIPHesaplar_id);
    const tel = htmlEncode(v.VoIPHesaplar_TelefonNo);
    const duzenle = `<button class="btn btn-sm btn-outline-primary me-1" title="Düzenle" onclick="hesapAc(${id})"><i class="bi bi-pencil"></i></button>`;
    // Bloke hesaplarda teslim/iade yapılamaz (düzenleme serbest)
    if (String(v.VoIPHesaplar_HesapDurum).toLowerCase() === 'bloke') {
        return duzenle + '<span class="text-muted small"><i class="bi bi-slash-circle"></i> Bloke</span>';
    }
    if (v.Birimler) {
        return duzenle + `<button class="btn btn-sm btn-warning" onclick="iadeAc(${id}, '${tel}')"><i class="bi bi-box-arrow-up"></i> İade Al</button>`;
    }
    return duzenle + `<button class="btn btn-sm btn-success" onclick="teslimAc(${id}, '${tel}')"><i class="bi bi-box-arrow-in-down"></i> Teslim Et</button>`;
}

// ===== Hat Ekle / Düzenle =====
// Bağlantı durumu rozetleri (durum kodu → görünüm)
const BAGLANTI_DURUM = {
    kuruldu      : { etiket: 'Bağlantı Kuruldu',     renk: 'success',   ikon: 'bi-check-circle' },
    erisildi     : { etiket: 'Sunucuya Erişildi (IP)', renk: 'success', ikon: 'bi-hdd-network' },
    sifre_hatali : { etiket: 'Şifre Hatalı',         renk: 'danger',    ikon: 'bi-key' },
    hesap_bloke  : { etiket: 'Sağlayıcıda Bloke',    renk: 'danger',    ikon: 'bi-slash-circle' },
    ulasilamadi  : { etiket: 'Bağlantı Kurulamadı',  renk: 'warning',   ikon: 'bi-wifi-off' },
    sunucu_yok   : { etiket: 'SIP Sunucusu Yok',     renk: 'secondary', ikon: 'bi-hdd-network' },
    sifre_yok    : { etiket: 'Şifre Kayıtlı Değil',  renk: 'secondary', ikon: 'bi-lock' },
    hata         : { etiket: 'Bağlantı Kurulamadı',  renk: 'warning',   ikon: 'bi-exclamation-triangle' },
};

function baglantiCell(id, durum, mesaj, tarih, sifreVar) {
    const d = BAGLANTI_DURUM[durum];
    const ipucu = htmlEncode((mesaj || '') + (tarih ? ' · ' + tarih : ''));
    const rozet = d
        ? `<span class="badge border border-${d.renk} text-${d.renk} bg-${d.renk}-subtle" title="${ipucu}"><i class="bi ${d.ikon}"></i> ${d.etiket}</span>`
        : '<span class="badge border text-muted" title="Henüz test edilmedi">Test Edilmedi</span>';
    const zaman = tarih ? `<div class="text-muted" style="font-size:.75rem">${htmlEncode(tarih)}</div>` : '';
    const btn = (canEdit && sifreVar)
        ? ` <button class="btn btn-sm btn-link p-0 ms-1 align-baseline" title="Şimdi test et" onclick="baglantiTest(${parseInt(id)}, this)"><i class="bi bi-arrow-repeat"></i></button>`
        : '';
    return rozet + btn + zaman;
}

function baglantiTest(id, btn) {
    const $td = $('#bag-' + id);
    $(btn).prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');
    $.post(pageUrl, { action: 'baglanti_test', id: id }, function (r) {
        if (!r.success) { Swal.fire('Hata', r.message, 'error'); return; }
        const s = r.data;
        $td.html(baglantiCell(id, s.durum, s.mesaj, s.tarih, true)).attr('data-order', s.durum);
        const d = BAGLANTI_DURUM[s.durum] || { etiket: s.durum, renk: 'warning' };
        Swal.fire({ toast: true, position: 'top-end', timer: 3500, showConfirmButton: false,
                    icon: ['kuruldu', 'erisildi'].includes(s.durum) ? 'success' : (['sifre_hatali', 'hesap_bloke'].includes(s.durum) ? 'error' : 'warning'),
                    title: d.etiket, text: s.mesaj });
    }).fail(function () {
        Swal.fire('Hata', 'Test isteği başarısız.', 'error');
        $(btn).prop('disabled', false).html('<i class="bi bi-arrow-repeat"></i>');
    });
}

function kanalModalKur(seciliId, sonra) {
    const kur = function () {
        const $sel = $('#h_kanal');
        if ($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
        $sel.find('option:not(:first)').remove();
        kanalTum.forEach(function (k) {
            $sel.append(`<option value="${k.EntegrasyonKanallari_id}">${htmlEncode(k.Entegrasyonlar_Adi)} — ${htmlEncode(k.EntegrasyonKanallari_KanalAdi)}</option>`);
        });
        $sel.val(seciliId ? String(seciliId) : (kanalTum.length === 1 ? String(kanalTum[0].EntegrasyonKanallari_id) : ''));
        $sel.select2({ theme: 'bootstrap-5', width: '100%', placeholder: '— Kanal seçin —', dropdownParent: $('#hesapModal') });
        $sel.off('change.ip').on('change.ip', sifreAlaniGuncelle);
        sifreAlaniGuncelle();
        sonra();
    };
    if (kanalTum) return kur();
    $.post(pageUrl, { action: 'kanal_tum' }, function (r) {
        kanalTum = (r && r.success) ? r.data : [];
        kur();
    });
}

// IP doğrulamalı kanalda şifre alanı gizlenir (kayıtlı şifre varsa "sil" seçeneği görünür kalır)
function sifreAlaniGuncelle() {
    const k  = (kanalTum || []).find(x => String(x.EntegrasyonKanallari_id) === String($('#h_kanal').val()));
    const ip = !!k && parseInt(k.IpDogrulama) === 1;
    $('#h_ip_not').toggleClass('d-none', !ip);
    $('#h_sifre_kutu').toggleClass('d-none', ip);
    if (ip) $('#h_sifre').val('');
}

function hesapAc(id) {
    $('#h_id').val(id);
    $('#h_sifre').val('');
    $('#h_sifre_sil').prop('checked', false);
    if (!id) {
        $('#hesapModalBaslik').html('<i class="bi bi-telephone-plus"></i> Yeni Hat');
        $('#h_telefon, #h_aciklama').val('');
        $('#h_durum').val('aktif').trigger('change');
        $('#h_sifre_var, #h_sifre_sil_kutu').addClass('d-none');
        kanalModalKur(0, () => hesapModal.show());
        return;
    }
    $.post(pageUrl, { action: 'hesap_get', id: id }, function (r) {
        if (!r.success) { Swal.fire('Hata', r.message, 'error'); return; }
        const d = r.data;
        $('#hesapModalBaslik').html('<i class="bi bi-pencil"></i> Hat Düzenle');
        $('#h_telefon').val(d.VoIPHesaplar_TelefonNo);
        $('#h_aciklama').val(d.VoIPHesaplar_Aciklama || '');
        $('#h_durum').val(d.VoIPHesaplar_HesapDurum || 'aktif').trigger('change');
        const sifreVar = parseInt(d.SifreVar) === 1;
        $('#h_sifre_var, #h_sifre_sil_kutu').toggleClass('d-none', !sifreVar);
        kanalModalKur(d.VoIPHesaplar_Kanal_id, () => hesapModal.show());
    });
}

function hesapKaydet() {
    const veri = {
        action     : 'hesap_kaydet',
        id         : $('#h_id').val(),
        kanal_id   : $('#h_kanal').val(),
        telefon    : $('#h_telefon').val(),
        aciklama   : $('#h_aciklama').val(),
        hesap_durum: $('#h_durum').val(),
        sip_sifre  : $('#h_sifre').val(),
        sifre_sil  : $('#h_sifre_sil').is(':checked') ? '1' : '0',
    };
    if (!veri.kanal_id) { Swal.fire('Uyarı', 'Lütfen kanal seçin.', 'warning'); return; }
    if (!veri.telefon)  { Swal.fire('Uyarı', 'Lütfen telefon numarası girin.', 'warning'); return; }

    const $btn = $('#btnHesapKaydet').prop('disabled', true);
    $.post(pageUrl, veri, function (r) {
        if (!r.success) { Swal.fire('Hata', r.message, 'error'); return; }
        $('#h_sifre').val('');
        hesapModal.hide();
        Swal.fire('Başarılı', r.message, 'success');
        statsYukle();
        kanalSelectDoldur();
        hesapListele();
    }).fail(function () {
        Swal.fire('Hata', 'Sunucuya bağlanılamadı.', 'error');
    }).always(function () {
        $btn.prop('disabled', false);
    });
}

function bugunStr() {
    const d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}

// ===== Teslim Et =====
function teslimAc(id, tel) {
    $('#teslim_hesap_id').val(id);
    $('#teslim_hesap_bilgi').html('<i class="bi bi-telephone"></i> <strong>' + tel + '</strong> numaralı hesap birime teslim edilecek.');
    $('#teslim_tarih').val(bugunStr());

    const $sel = $('#teslim_birim');
    if ($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
    $sel.find('option:not(:first)').remove();
    birimListesi.forEach(function (b) {
        $sel.append(`<option value="${b.KullaniciBirim_id}">${htmlEncode(b.KullaniciBirim_Adi)}</option>`);
    });
    $sel.val('');
    $sel.select2({ theme: 'bootstrap-5', width: '100%', placeholder: '— Birim seçin —', dropdownParent: $('#teslimModal') });

    teslimModal.show();
}

function teslimKaydet() {
    const hesapId = $('#teslim_hesap_id').val();
    const birimId = $('#teslim_birim').val();
    const tarih   = $('#teslim_tarih').val();
    if (!birimId) { Swal.fire('Uyarı', 'Lütfen bir birim seçin.', 'warning'); return; }
    if (!tarih)   { Swal.fire('Uyarı', 'Lütfen teslim tarihi seçin.', 'warning'); return; }

    const $btn = $('#btnTeslimKaydet').prop('disabled', true);
    $.post(pageUrl, { action: 'teslim_et', hesap_id: hesapId, birim_id: birimId, tarih: tarih }, function (r) {
        if (!r.success) { Swal.fire('Hata', r.message, 'error'); return; }
        teslimModal.hide();
        Swal.fire('Başarılı', r.message, 'success');
        statsYukle();
        hesapListele();
    }).fail(function () {
        Swal.fire('Hata', 'Sunucuya bağlanılamadı.', 'error');
    }).always(function () {
        $btn.prop('disabled', false);
    });
}

// ===== İade Al =====
function iadeAc(id, tel) {
    $('#iade_hesap_id').val(id);
    $('#iade_hesap_bilgi').html('<i class="bi bi-telephone"></i> <strong>' + tel + '</strong> numaralı hesap birimden iade alınacak.');
    $('#iade_tarih').val(bugunStr());
    iadeModal.show();
}

function iadeKaydet() {
    const hesapId = $('#iade_hesap_id').val();
    const tarih   = $('#iade_tarih').val();
    if (!tarih) { Swal.fire('Uyarı', 'Lütfen iade tarihi seçin.', 'warning'); return; }

    const $btn = $('#btnIadeKaydet').prop('disabled', true);
    $.post(pageUrl, { action: 'iade_al', hesap_id: hesapId, tarih: tarih }, function (r) {
        if (!r.success) { Swal.fire('Hata', r.message, 'error'); return; }
        iadeModal.hide();
        Swal.fire('Başarılı', r.message, 'success');
        statsYukle();
        hesapListele();
    }).fail(function () {
        Swal.fire('Hata', 'Sunucuya bağlanılamadı.', 'error');
    }).always(function () {
        $btn.prop('disabled', false);
    });
}

function filtreTemizle() {
    $('#f_search').val('');
    $('#f_kanal, #f_durum, #f_birim, #f_baglanti').val('').trigger('change');
    hesapListele();
}

function durumBadge(durum) {
    const cls = { aktif: 'badge-aktif', bloke: 'badge-bloke', pasif: 'badge-pasif' };
    const lbl = { aktif: 'Aktif', bloke: 'Bloke', pasif: 'Pasif' };
    const c = cls[durum] || 'badge-pasif';
    const l = lbl[durum] || durum;
    return `<span class="badge ${c}">${htmlEncode(l)}</span>`;
}


function htmlEncode(str) {
    if (!str) return '';
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
</script>

</body>
</html>
