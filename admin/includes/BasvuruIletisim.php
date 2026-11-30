<?php
/**
 * Başvuru İletişim Geçmişi (BasvuruIletisimGecmisi) — her temas ayrı kayıt, üzerine yazılmaz.
 * basvuru-form.php ve panel telefonu (SantralCagriServisi) ortak kullanır.
 */

require_once __DIR__ . '/BasvuruLogHelper.php';

/**
 * Departmanın seçebildiği aktif iletişim durumları.
 * Durum için BasvuruIletisimDurumDepartmanlari kaydı yoksa herkese açıktır; admin hepsini görür.
 * $durumId verilirse yalnız o durumu döner (sunucu tarafı yetki kontrolü için).
 */
function iletisimDurumlariSecilebilir($db, int $departmanId, bool $admin, int $durumId = 0): array {
    $params = [];
    $sql = "SELECT d.BasvuruIletisimDurum_id AS id, d.BasvuruIletisimDurum_Mesaj AS ad,
                   d.BasvuruIletisimDurum_Renk AS renk, CAST(d.BasvuruIletisimDurum_TarihSecilir AS INT) AS tarih
            FROM BasvuruIletisimDurum d
            WHERE d.Durum = 1";
    if (!$admin) {
        $sql .= " AND (NOT EXISTS (SELECT 1 FROM BasvuruIletisimDurumDepartmanlari x
                                   WHERE x.BasvuruIletisimDurumDepartmanlari_IletisimDurum_id = d.BasvuruIletisimDurum_id AND x.Durum = 1)
                    OR EXISTS (SELECT 1 FROM BasvuruIletisimDurumDepartmanlari x
                               WHERE x.BasvuruIletisimDurumDepartmanlari_IletisimDurum_id = d.BasvuruIletisimDurum_id AND x.Durum = 1
                                 AND x.BasvuruIletisimDurumDepartmanlari_Departman_id = ?))";
        $params[] = $departmanId;
    }
    if ($durumId > 0) { $sql .= " AND d.BasvuruIletisimDurum_id = ?"; $params[] = $durumId; }
    return $db->fetchAll($sql . " ORDER BY d.BasvuruIletisimDurum_Mesaj", $params);
}

/** datetime-local değeri (Y-m-d\TH:i) → 'Y-m-d H:i:s'; geçersizse null */
function iletisimRandevuTarihi(string $deger): ?string {
    $dt = DateTime::createFromFormat('Y-m-d\TH:i', trim($deger));
    return ($dt && $dt->format('Y-m-d\TH:i') === trim($deger)) ? $dt->format('Y-m-d H:i:00') : null;
}

/**
 * İletişim geçmişi satırları. 'duzenle' = bu kullanıcı kaydı düzenleyebilir mi:
 * admin her zaman; diğerleri yalnız kaydın durumunun "Değiştirebilen Departmanlar"
 * listesinde (BasvuruIletisimDurumDegistirenDepartmanlari) departmanı varsa ya da durumda "Kendisi"
 * (BasvuruIletisimDurum_KendisiDegistirir) açıksa ve kaydı bu kullanıcı yazdıysa. Liste boşsa yalnız admin.
 * $gecmisId verilirse yalnız o kayıt döner (sunucu tarafı yetki kontrolü için).
 */
function iletisimGecmisiGetir($db, int $basvuruId, int $departmanId = 0, bool $admin = false, int $kullaniciId = 0, int $gecmisId = 0): array {
    if ($basvuruId <= 0) return [];
    $params = [$admin ? 1 : 0, $kullaniciId, $departmanId, $basvuruId];
    $ek = '';
    if ($gecmisId > 0) { $ek = ' AND g.BasvuruIletisimGecmisi_id = ?'; $params[] = $gecmisId; }
    return $db->fetchAll("
        SELECT g.BasvuruIletisimGecmisi_id AS id,
               g.BasvuruIletisimGecmisi_IletisimDurum_ID AS durum_id,
               g.BasvuruIletisimGecmisi_Not AS notu,
               d.BasvuruIletisimDurum_Mesaj AS durum,
               d.BasvuruIletisimDurum_Renk AS renk,
               CAST(ISNULL(d.BasvuruIletisimDurum_TarihSecilir, 0) AS INT) AS durum_tarih,
               CASE WHEN g.BasvuruIletisimGecmisi_RandevuTarihi IS NULL THEN NULL ELSE
                    CONVERT(VARCHAR(10), g.BasvuruIletisimGecmisi_RandevuTarihi, 104) + ' ' + CONVERT(VARCHAR(5), g.BasvuruIletisimGecmisi_RandevuTarihi, 108) END AS randevu,
               LEFT(CONVERT(VARCHAR(19), g.BasvuruIletisimGecmisi_RandevuTarihi, 126), 16) AS randevu_ham,
               CONVERT(VARCHAR(10), g.OlusturmaTarihi, 104) + ' ' + CONVERT(VARCHAR(5), g.OlusturmaTarihi, 108) AS tarih,
               CONVERT(VARCHAR(19), g.OlusturmaTarihi, 120) AS sira,
               LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS kullanici,
               CASE WHEN g.GuncellemeTarihi IS NULL THEN NULL ELSE
                    CONVERT(VARCHAR(10), g.GuncellemeTarihi, 104) + ' ' + CONVERT(VARCHAR(5), g.GuncellemeTarihi, 108) END AS duzenleme_tarih,
               LTRIM(RTRIM(CONCAT(gk.kullanici_ad, ' ', gk.kullanici_soyad))) AS duzenleyen,
               CASE WHEN ? = 1 THEN 1
                    WHEN d.BasvuruIletisimDurum_KendisiDegistirir = 1 AND g.OlusturanKullanici = ? THEN 1
                    WHEN EXISTS (SELECT 1 FROM BasvuruIletisimDurumDegistirenDepartmanlari x
                                 WHERE x.BasvuruIletisimDurumDegistirenDepartmanlari_IletisimDurum_id = g.BasvuruIletisimGecmisi_IletisimDurum_ID
                                   AND x.BasvuruIletisimDurumDegistirenDepartmanlari_Departman_id = ? AND x.Durum = 1) THEN 1
                    ELSE 0 END AS duzenle
        FROM BasvuruIletisimGecmisi g
        LEFT JOIN BasvuruIletisimDurum d ON d.BasvuruIletisimDurum_id = g.BasvuruIletisimGecmisi_IletisimDurum_ID
        LEFT JOIN kullanicilar k         ON k.kullanici_id = g.OlusturanKullanici
        LEFT JOIN kullanicilar gk        ON gk.kullanici_id = g.GuncelleyenKullanici
        WHERE g.BasvuruIletisimGecmisi_Basvuru_id = ? AND g.Durum = 1$ek
        ORDER BY g.OlusturmaTarihi DESC, g.BasvuruIletisimGecmisi_id DESC
    ", $params);
}

/**
 * Başvurunun santral çağrıları (SantralCagrilari): başvuruya yazılanlar + aynı telefon numarasının
 * diğer çağrıları (başvuru açılmadan önceki ya da aynı numaralı başka başvuruya yazılanlar).
 * Tablo/kolon yoksa boş döner (Database::fetchAll hata durumunda []).
 */
function santralCagrilariGetir($db, int $basvuruId): array {
    if ($basvuruId <= 0) return [];
    $b = $db->fetchOne("SELECT ISNULL(phoneAreaNumber,'') + ISNULL(phoneNumber,'') AS son10 FROM Basvurular WHERE Basvurular_id = ?", [$basvuruId]);
    $son10 = ($b && strlen((string)$b['son10']) === 10) ? (string)$b['son10'] : null;
    return $db->fetchAll("
        SELECT c.SantralCagrilari_id AS id, c.SantralCagrilari_Yon AS yon, c.SantralCagrilari_Numara AS numara,
               c.SantralCagrilari_Basvuru_id AS basvuru_id, c.SantralCagrilari_Cevaplandi AS cevaplandi,
               c.SantralCagrilari_Sonuc AS sonuc, c.SantralCagrilari_CalmaSn AS calma_sn, c.SantralCagrilari_KonusmaSn AS konusma_sn,
               c.SantralCagrilari_IletisimGecmisi_id AS gecmis_id, c.SantralCagrilari_Aciklama AS aciklama,
               c.SantralCagrilari_BasvuruOlusturuldu AS olusturuldu,
               c.SantralCagrilari_KayitDosyasi AS kayit, c.SantralCagrilari_Kullanici_id AS temsilci_id,
               d.BasvuruIletisimDurum_Mesaj AS durum, d.BasvuruIletisimDurum_Renk AS renk,
               LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS kullanici,
               CONVERT(VARCHAR(10), c.SantralCagrilari_BaslangicTarihi, 104) + ' ' + CONVERT(VARCHAR(5), c.SantralCagrilari_BaslangicTarihi, 108) AS tarih,
               CONVERT(VARCHAR(19), c.SantralCagrilari_BaslangicTarihi, 120) AS sira
        FROM SantralCagrilari c
        LEFT JOIN BasvuruIletisimDurum d ON d.BasvuruIletisimDurum_id = c.SantralCagrilari_IletisimDurum_ID
        LEFT JOIN kullanicilar k         ON k.kullanici_id = c.SantralCagrilari_Kullanici_id
        WHERE c.Durum = 1 AND (c.SantralCagrilari_Basvuru_id = ? OR c.SantralCagrilari_Son10 = ?)
        ORDER BY c.SantralCagrilari_BaslangicTarihi DESC
    ", [$basvuruId, $son10]);
}

/** Başvuru formundaki İletişim Geçmişi: kayıtlar + çağrılar tek zaman çizelgesinde */
function iletisimCizelgeHtml($db, int $basvuruId, int $departmanId, bool $admin, int $kullaniciId): string {
    require_once __DIR__ . '/SantralKayit.php';
    $cagrilar = santralCagrilariGetir($db, $basvuruId);
    // Ses kaydı ▶: kayıt dosyası var, çağrıda ses oldu (çaldı ya da konuşuldu) ve kullanıcı dinleyebilir
    foreach ($cagrilar as &$c) {
        $c['dinle'] = !empty($c['kayit']) && ((int)$c['calma_sn'] + (int)$c['konusma_sn']) > 0
            && SantralKayit::dinleyebilirMi($db, $kullaniciId, $admin ? 1 : $departmanId,
                                            $c['temsilci_id'] !== null ? (int)$c['temsilci_id'] : null);
    }
    unset($c);
    return iletisimGecmisiHtml(
        iletisimGecmisiGetir($db, $basvuruId, $departmanId, $admin, $kullaniciId),
        $cagrilar,
        $basvuruId
    );
}

/** Rozet: #RRGGBB renk veya varsayılan */
function iletisimRozet(?string $ad, ?string $renk): string {
    if ($ad === null || $ad === '') return '';
    $e = htmlspecialchars($ad, ENT_QUOTES, 'UTF-8');
    return preg_match('/^#[0-9A-Fa-f]{6}$/', (string)$renk)
        ? '<span class="badge" style="background:' . $renk . '">' . $e . '</span>'
        : '<span class="badge bg-primary">' . $e . '</span>';
}

/** Çağrının tek satırlık özeti: yön, süre/sonuç, numara */
function santralCagriSatiri(array $c, int $basvuruId): string {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $gelen = $c['yon'] === 'gelen';
    $cev   = (int)$c['cevaplandi'] === 1;
    $sure  = fn(int $sn) => sprintf('%d:%02d', intdiv($sn, 60), $sn % 60);
    $ikon  = $gelen ? ($cev ? 'bi-telephone-inbound-fill' : 'bi-telephone-x-fill') : ($cev ? 'bi-telephone-outbound-fill' : 'bi-telephone-x');
    $renk  = $cev ? 'text-success' : 'text-danger';
    $h = '<span class="' . $renk . '"><i class="bi ' . $ikon . '"></i></span> <strong>' . ($gelen ? 'Gelen çağrı' : 'Giden arama') . '</strong>'
       . ($cev ? ' · ' . $sure((int)$c['konusma_sn']) . ' görüşme'
               : ' · cevaplanmadı' . ((int)$c['calma_sn'] > 0 ? ' (' . (int)$c['calma_sn'] . ' sn çaldı)' : ''))
       . ' · <span class="font-monospace">' . $e($c['numara']) . '</span>';
    if (!empty($c['dinle'])) {
        $h .= ' <button type="button" class="btn btn-link btn-sm p-0 align-baseline santral-kayit-oynat" data-cagri="' . (int)$c['id'] . '"'
            . ' title="Ses kaydını dinle"><i class="bi bi-play-circle-fill"></i> Kayıt</button>';
    }
    if (!empty($c['aciklama'])) $h .= ' <span class="text-muted">· ' . $e($c['aciklama']) . '</span>';
    if ((int)$c['olusturuldu'] === 1 && (int)$c['basvuru_id'] === $basvuruId) $h .= ' <span class="badge bg-light text-dark border">başvuru bu çağrıyla açıldı</span>';
    if ($c['basvuru_id'] !== null && (int)$c['basvuru_id'] !== $basvuruId) {
        $h .= ' <span class="badge bg-light text-dark border">başvuru #' . (int)$c['basvuru_id'] . '</span>';
    }
    return '<div class="small">' . $h . '</div>';
}

/**
 * İletişim Geçmişi HTML'i. $cagrilar verilirse zaman sırasıyla birleştirilir:
 * Dispo'ya bağlı çağrı, Dispo kaydının üstünde tek satırda; bağsız çağrı (cevaplanmayan) kendi satırında.
 */
function iletisimGecmisiHtml(array $rows, array $cagrilar = [], int $basvuruId = 0): string {
    $kayitIdleri = array_map(fn($r) => (int)$r['id'], $rows);
    $bagli = []; $ogeler = [];
    foreach ($cagrilar as $c) {
        if ($c['gecmis_id'] !== null && in_array((int)$c['gecmis_id'], $kayitIdleri, true)) $bagli[(int)$c['gecmis_id']] = $c;
        else $ogeler[] = ['sira' => $c['sira'], 'cagri' => $c];
    }
    foreach ($rows as $r) $ogeler[] = ['sira' => $r['sira'] ?? '', 'kayit' => $r];
    if (!$ogeler) return '<div class="text-muted small py-2">Henüz iletişim kaydı yok.</div>';
    usort($ogeler, fn($a, $b) => strcmp($b['sira'], $a['sira']));

    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $h = '<ul class="list-group list-group-flush">';
    foreach ($ogeler as $o) {
        if (isset($o['cagri'])) {
            $c = $o['cagri'];
            $h .= '<li class="list-group-item px-0 py-2">'
                . '<div class="d-flex justify-content-between align-items-start gap-2">'
                . '<div>' . iletisimRozet($c['durum'], $c['renk']) . '</div>'
                . '<small class="text-muted text-nowrap"><i class="bi bi-person"></i> ' . $e($c['kullanici'] ?: '—')
                . ' · <i class="bi bi-clock"></i> ' . $e($c['tarih']) . '</small>'
                . '</div>'
                . '<div class="mt-1">' . santralCagriSatiri($c, $basvuruId) . '</div>'
                . '</li>';
            continue;
        }
        $r = $o['kayit'];
        $duzenleBtn = (int)$r['duzenle'] === 1
            ? ' <button type="button" class="btn btn-link btn-sm p-0 ms-1 ig-duzenle" title="Düzenle"'
              . ' data-id="' . (int)$r['id'] . '" data-durum="' . (int)$r['durum_id'] . '"'
              . ' data-durum-ad="' . $e($r['durum']) . '" data-durum-tarih="' . (int)$r['durum_tarih'] . '"'
              . ' data-randevu="' . $e($r['randevu_ham']) . '"'
              . ' data-not="' . $e($r['notu']) . '"><i class="bi bi-pencil-square"></i></button>'
            : '';
        $h .= '<li class="list-group-item px-0 py-2">'
            . '<div class="d-flex justify-content-between align-items-start gap-2">'
            . '<div>'
            . ($r['durum'] ? (preg_match('/^#[0-9A-Fa-f]{6}$/', (string)($r['renk'] ?? ''))
                    ? '<span class="badge" style="background:' . $r['renk'] . '">' . $e($r['durum']) . '</span>'
                    : '<span class="badge bg-primary">' . $e($r['durum']) . '</span>') : '')
            . (!empty($r['randevu']) ? ' <span class="badge bg-warning text-dark"><i class="bi bi-calendar-event"></i> ' . $e($r['randevu']) . '</span>' : '')
            . '</div>'
            . '<small class="text-muted text-nowrap"><i class="bi bi-person"></i> ' . $e($r['kullanici'] ?: '—')
            . ' · <i class="bi bi-clock"></i> ' . $e($r['tarih']) . $duzenleBtn . '</small>'
            . '</div>'
            . (isset($bagli[(int)$r['id']]) ? '<div class="mt-1">' . santralCagriSatiri($bagli[(int)$r['id']], $basvuruId) . '</div>' : '')
            . ($r['notu'] !== null && $r['notu'] !== '' ? '<div class="mt-1" style="white-space:pre-line">' . $e($r['notu']) . '</div>' : '')
            . (!empty($r['duzenleme_tarih'])
                ? '<div class="small text-muted fst-italic mt-1"><i class="bi bi-pencil"></i> Düzenlendi: ' . $e($r['duzenleyen'] ?: '—') . ' · ' . $e($r['duzenleme_tarih']) . '</div>'
                : '')
            . '</li>';
    }
    return $h . '</ul>';
}

/**
 * İletişim geçmişine yeni kayıt yazar; durum varsa başvurunun son iletişim durumu da güncellenir (+ BasvuruLog).
 * Yetki kontrolleri çağıran tarafta yapılır (basvuru-form iletisim_ekle, SantralCagriServisi).
 * @return int Oluşan BasvuruIletisimGecmisi_id
 */
function iletisimKaydiYaz($db, int $basvuruId, ?int $durumId, ?string $notu, ?string $randevu, int $kullaniciId, string $logAciklama): int {
    $simdi = date('Y-m-d H:i:s');
    $gecmisId = (int)$db->insert('BasvuruIletisimGecmisi', [
        'BasvuruIletisimGecmisi_Basvuru_id'       => $basvuruId,
        'BasvuruIletisimGecmisi_IletisimDurum_ID' => $durumId ?: null,
        'BasvuruIletisimGecmisi_Not'              => ($notu !== null && $notu !== '') ? $notu : null,
        'BasvuruIletisimGecmisi_RandevuTarihi'    => $randevu,
        'OlusturanKullanici'                      => $kullaniciId,
        'OlusturmaTarihi'                         => $simdi,
        'Durum'                                   => 1,
    ]);
    if ($durumId) basvuruIletisimDurumuYaz($db, $basvuruId, $durumId, $kullaniciId, $logAciklama);
    return $gecmisId;
}

/** Başvurunun son iletişim durumunu yazar (+ BasvuruLog). İletişim kaydı ve cevaplanmayan çağrı ortak kullanır. */
function basvuruIletisimDurumuYaz($db, int $basvuruId, int $durumId, int $kullaniciId, string $logAciklama): void {
    $logOncesi = $db->fetchOne("SELECT * FROM Basvurular WHERE Basvurular_id = ?", [$basvuruId]);
    $db->update('Basvurular', [
        'Basvurular_IletisimDurum_ID' => $durumId,
        'GuncelleyenKullanici'        => $kullaniciId,
        'GuncellemeTarihi'            => date('Y-m-d H:i:s'),
    ], ['Basvurular_id' => $basvuruId]);
    $logSonrasi = $db->fetchOne("SELECT * FROM Basvurular WHERE Basvurular_id = ?", [$basvuruId]);
    basvuruLogKaydet($db, $basvuruId, 'GUNCELLE', $logOncesi, $logSonrasi, $kullaniciId, $logAciklama);
}

/**
 * Başvurunun son iletişim durumunu en yeni durumlu kayda eşitler (düzenleme sonrası).
 * Kaynaklar: İletişim Geçmişi + başvuruya yazılmış cevaplanmayan çağrılar (SantralCagrilari).
 * Değişiklik varsa Basvurular güncellenir ve BasvuruLog'a yazılır.
 */
function iletisimSonDurumEsitle($db, int $basvuruId, int $kullaniciId, string $logAciklama = 'İletişim geçmişi kaydı düzenlendi'): void {
    $son = $db->fetchOne("
        SELECT TOP 1 x.durum_id FROM (
            SELECT BasvuruIletisimGecmisi_IletisimDurum_ID AS durum_id, OlusturmaTarihi AS t, 1 AS k, CAST(BasvuruIletisimGecmisi_id AS BIGINT) AS id
            FROM BasvuruIletisimGecmisi
            WHERE BasvuruIletisimGecmisi_Basvuru_id = ? AND Durum = 1 AND BasvuruIletisimGecmisi_IletisimDurum_ID IS NOT NULL
            UNION ALL
            SELECT SantralCagrilari_IletisimDurum_ID, SantralCagrilari_BitisTarihi, 0, SantralCagrilari_id
            FROM SantralCagrilari
            WHERE SantralCagrilari_Basvuru_id = ? AND Durum = 1 AND SantralCagrilari_IletisimDurum_ID IS NOT NULL
        ) x
        ORDER BY x.t DESC, x.k DESC, x.id DESC
    ", [$basvuruId, $basvuruId]);
    $yeni = $son ? (int)$son['durum_id'] : null;
    $oncesi = $db->fetchOne("SELECT * FROM Basvurular WHERE Basvurular_id = ?", [$basvuruId]);
    if (!$oncesi || (isset($oncesi['Basvurular_IletisimDurum_ID']) ? (int)$oncesi['Basvurular_IletisimDurum_ID'] : null) === $yeni) return;
    $db->update('Basvurular', [
        'Basvurular_IletisimDurum_ID' => $yeni,
        'GuncelleyenKullanici'        => $kullaniciId,
        'GuncellemeTarihi'            => date('Y-m-d H:i:s'),
    ], ['Basvurular_id' => $basvuruId]);
    $sonrasi = $db->fetchOne("SELECT * FROM Basvurular WHERE Basvurular_id = ?", [$basvuruId]);
    basvuruLogKaydet($db, $basvuruId, 'GUNCELLE', $oncesi, $sonrasi, $kullaniciId, $logAciklama);
}
