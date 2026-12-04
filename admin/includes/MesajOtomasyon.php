<?php
/**
 * Mesaj Merkezi — otomatik gönderimler (cron: meta_islemler → islem=mesaj_otomasyon).
 *
 * Ayar: Şablonlar sekmesindeki Otomasyonlar paneli → tanim_MesajSablonTurleri (Otomatik = 1) satırları:
 *   _Sablon_id (boş = kapalı), _EkSablon_id, _GecikmeDakika, _AnahtarKelimeler; memnuniyet durumları
 *   seçilen şablonun MesajSablonBasvuruDurumlari kayıtları. Kapsam = seçilen şablonun hesap / kanalı.
 *
 *   ILK_MESAJ  → kişinin kendisi yazdığı yeni konuşma (form konuşması değil, bizden mesaj yok).
 *                Gönderim anında telefon yakalanmamış + başvuru bağlı değilse ek şablonun metni
 *                sona eklenir. Gönderimden önce temsilci yazdıysa atlanır.
 *   MEMNUNIYET → konuşmaya bağlı başvuru, otomasyon açıldıktan sonra seçilen duruma geçti
 *                (BasvuruLog'da BasvuruDurum_ID değişimi). 24 saat penceresi kapalıysa atlanır.
 *   YORUM_OZEL → son 7 günde gelen, anahtar kelime içeren yorum (anahtar boş = tüm yorumlar).
 *                Yorum başına bir kez DM.
 *
 * İki aşama: planla() kuyruğa (MesajOtomatikGonderimler, BEKLIYOR, Planlanan = tetik + gecikme) yazar,
 * gonder() vakti gelenleri gönderir. Tekrar koruması: konuşma / yorum tekil indeksi, başvuru başına tek kayıt.
 * Açılış anı = tür satırının GuncellemeTarihi: öncesine geriye dönük gönderim yapılmaz.
 *
 * Webhook bu sınıfı kullanmaz; buradaki hata gelen mesaj / lead akışını etkilemez.
 */
require_once __DIR__ . '/MesajGonderim.php';

class MesajOtomasyon
{
    private const ILK_MESAJ_PENCERE_DK = 30;   // bu kadar dakikadan eski ilk mesajlar planlanmaz (senkron geriye dönük yükleme)
    private const YORUM_GUN            = 7;    // Meta özel yanıt süresi
    private const MAKS_DENEME          = 3;
    private const TEKRAR_DK            = 5;    // hata sonrası yeniden deneme aralığı
    private const KILIT_DK             = 10;   // gönderim sırasında satır kilidi
    private const TUR_LIMIT            = 25;   // tur başına en fazla gönderim

    /** @return array ['planlanan'=>[tur=>n], 'gonderilen'=>n, 'atlanan'=>n, 'hata'=>n, 'detay'=>[]] */
    public static function calistir(Database $db, bool $dry = false, ?callable $log = null): array
    {
        $log = $log ?: static function (string $m): void {};
        $o   = ['planlanan' => ['ILK_MESAJ' => 0, 'MEMNUNIYET' => 0, 'YORUM_OZEL' => 0], 'gonderilen' => 0, 'atlanan' => 0, 'hata' => 0, 'detay' => []];

        $sablonlar = self::otomatikSablonlar($db);
        if (!$sablonlar) { $log('Aktif otomatik şablon yok.'); }

        foreach (['ILK_MESAJ' => 'planlaIlkMesaj', 'MEMNUNIYET' => 'planlaMemnuniyet', 'YORUM_OZEL' => 'planlaYorum'] as $kod => $fn) {
            $liste = array_values(array_filter($sablonlar, fn($s) => $s['tur_kod'] === $kod));
            if (!$liste) continue;
            try {
                $o['planlanan'][$kod] = self::$fn($db, $liste, $dry, $log);
            } catch (Throwable $e) {
                $o['detay'][] = "$kod planlama: " . $e->getMessage();
                $log("HATA $kod planlama: " . $e->getMessage());
            }
        }

        if (!$dry) {
            $g = self::gonder($db, $log);
            $o['gonderilen'] = $g['gonderilen']; $o['atlanan'] = $g['atlanan']; $o['hata'] = $g['hata'];
            $o['detay'] = array_merge($o['detay'], $g['detay']);
        }
        return $o;
    }

    // ─── Planlama ──────────────────────────────────────────────────────────────

    /**
     * Açık otomasyonlar: tanim_MesajSablonTurleri (Otomatik = 1) satırında seçilen şablon.
     * Kapsam seçilen şablonun hesap / kanal ayarıdır; ayar (gecikme, anahtar) tür satırındadır.
     * Açılış anı = tür satırının GuncellemeTarihi (panelden kaydedildiği an).
     */
    private static function otomatikSablonlar(Database $db): array
    {
        return $db->fetchAll("
            SELECT s.MesajSablonlari_id AS id, t.tanim_MesajSablonTurleri_Kod AS tur_kod,
                   s.MesajSablonlari_Kanal_id AS kanal_id, s.MesajSablonlari_Hesap_id AS hesap_id,
                   t.tanim_MesajSablonTurleri_AnahtarKelimeler AS anahtar, t.tanim_MesajSablonTurleri_GecikmeDakika AS gecikme,
                   CONVERT(VARCHAR(19), COALESCE(t.GuncellemeTarihi, t.OlusturmaTarihi), 120) AS aktif_tarih
            FROM tanim_MesajSablonTurleri t
            JOIN MesajSablonlari s ON s.MesajSablonlari_id = t.tanim_MesajSablonTurleri_Sablon_id AND s.Durum = 1
            WHERE t.Durum = 1 AND t.tanim_MesajSablonTurleri_Otomatik = 1");
    }

    /** Otomasyon türünün şu an seçili ayarı (gönderim anı kontrolü için) */
    private static function otomasyon(Database $db, string $kod): ?array
    {
        return $db->fetchOne("
            SELECT tanim_MesajSablonTurleri_Sablon_id AS sablon_id, tanim_MesajSablonTurleri_EkSablon_id AS ek_id
            FROM tanim_MesajSablonTurleri
            WHERE tanim_MesajSablonTurleri_Kod = ? AND tanim_MesajSablonTurleri_Otomatik = 1 AND Durum = 1", [$kod]) ?: null;
    }

    /** Hesaba / kanala uyan ilk şablon */
    private static function uyanSablon(array $liste, int $hesapId, int $kanalId, ?callable $ek = null): ?array
    {
        foreach ($liste as $s) {
            if ($s['hesap_id'] !== null && (int)$s['hesap_id'] !== $hesapId) continue;
            if ($s['kanal_id'] !== null && (int)$s['kanal_id'] !== $kanalId) continue;
            if ($ek && !$ek($s)) continue;
            return $s;
        }
        return null;
    }

    private static function planlaIlkMesaj(Database $db, array $liste, bool $dry, callable $log): int
    {
        $sinir = date('Y-m-d H:i:s', time() - self::ILK_MESAJ_PENCERE_DK * 60);
        $adaylar = $db->fetchAll("
            SELECT k.MesajKonusmalari_id AS id, k.MesajKonusmalari_Hesap_id AS hesap_id, h.MesajHesaplari_Kanal_id AS kanal_id, ilk.t AS ilk_tarih
            FROM MesajKonusmalari k
            JOIN MesajHesaplari h ON h.MesajHesaplari_id = k.MesajKonusmalari_Hesap_id AND h.Durum = 1
            CROSS APPLY (SELECT MIN(m.Mesajlar_MesajTarihi) AS t FROM Mesajlar m
                         WHERE m.Mesajlar_Konusma_id = k.MesajKonusmalari_id AND m.Mesajlar_Gelen = 1 AND m.Durum = 1) ilk
            WHERE k.Durum = 1
              AND k.MesajKonusmalari_FormTarihi IS NULL
              AND k.OlusturmaTarihi >= ?
              AND ilk.t >= ?
              AND NOT EXISTS (SELECT 1 FROM Mesajlar m WHERE m.Mesajlar_Konusma_id = k.MesajKonusmalari_id AND m.Mesajlar_Gelen = 0)
              AND NOT EXISTS (SELECT 1 FROM MesajOtomatikGonderimler o
                              WHERE o.MesajOtomatikGonderimler_Konusma_id = k.MesajKonusmalari_id
                                AND o.MesajOtomatikGonderimler_Basvurular_id IS NULL AND o.MesajOtomatikGonderimler_Yorum_id IS NULL)",
            [$sinir, $sinir]);

        $n = 0;
        foreach ($adaylar as $a) {
            $s = self::uyanSablon($liste, (int)$a['hesap_id'], (int)$a['kanal_id'], fn($s) => $a['ilk_tarih'] >= $s['aktif_tarih']);
            if (!$s) continue;
            if (self::kuyrugaEkle($db, $dry, $log, (int)$s['id'], (string)$a['ilk_tarih'], (int)$s['gecikme'], (int)$a['id'], null, null)) $n++;
        }
        return $n;
    }

    private static function planlaMemnuniyet(Database $db, array $liste, bool $dry, callable $log): int
    {
        $n = 0;
        foreach ($liste as $s) {
            $adaylar = $db->fetchAll("
                SELECT k.MesajKonusmalari_id AS konusma_id, b.Basvurular_id AS basvuru_id, k.MesajKonusmalari_Hesap_id AS hesap_id,
                       h.MesajHesaplari_Kanal_id AS kanal_id, l.t AS degisim
                FROM MesajSablonBasvuruDurumlari sd
                JOIN Basvurular b ON b.BasvuruDurum_ID = sd.MesajSablonBasvuruDurumlari_BasvuruDurum_id
                JOIN MesajKonusmalari k ON k.MesajKonusmalari_Basvurular_id = b.Basvurular_id AND k.Durum = 1
                JOIN MesajHesaplari h ON h.MesajHesaplari_id = k.MesajKonusmalari_Hesap_id AND h.Durum = 1
                CROSS APPLY (SELECT MAX(x.OlusturmaTarihi) AS t FROM BasvuruLog x
                             WHERE x.BasvuruLog_Basvuru_id = b.Basvurular_id AND x.OlusturmaTarihi >= ?
                               AND x.BasvuruLog_DegisenAlanlar LIKE '%\"BasvuruDurum_ID\"%') l
                WHERE sd.MesajSablonBasvuruDurumlari_Sablon_id = ? AND sd.Durum = 1
                  AND l.t IS NOT NULL
                  -- başvuru başına tek memnuniyet (şablon sonradan değiştirilse de)
                  AND NOT EXISTS (SELECT 1 FROM MesajOtomatikGonderimler o WHERE o.MesajOtomatikGonderimler_Basvurular_id = b.Basvurular_id)
                ORDER BY k.MesajKonusmalari_SonGelenMesajTarihi DESC",
                [$s['aktif_tarih'], $s['id']]);

            $islenen = [];
            foreach ($adaylar as $a) {
                if (isset($islenen[$a['basvuru_id']])) continue;   // başvurunun birden çok konuşması: en güncel olanı
                if ($s['hesap_id'] !== null && (int)$s['hesap_id'] !== (int)$a['hesap_id']) continue;
                if ($s['kanal_id'] !== null && (int)$s['kanal_id'] !== (int)$a['kanal_id']) continue;
                $islenen[$a['basvuru_id']] = true;
                if (self::kuyrugaEkle($db, $dry, $log, (int)$s['id'], date('Y-m-d H:i:s'), (int)$s['gecikme'], (int)$a['konusma_id'], (int)$a['basvuru_id'], null)) $n++;
            }
        }
        return $n;
    }

    private static function planlaYorum(Database $db, array $liste, bool $dry, callable $log): int
    {
        $enEski = min(array_map(fn($s) => (string)$s['aktif_tarih'], $liste));
        $sinir  = max($enEski, date('Y-m-d H:i:s', time() - self::YORUM_GUN * 86400));
        $adaylar = $db->fetchAll("
            SELECT TOP 200 y.MesajYorumlari_id AS id, y.MesajYorumlari_Hesap_id AS hesap_id, h.MesajHesaplari_Kanal_id AS kanal_id,
                   y.MesajYorumlari_Metin AS metin, y.MesajYorumlari_YorumTarihi AS tarih
            FROM MesajYorumlari y
            JOIN MesajHesaplari h ON h.MesajHesaplari_id = y.MesajYorumlari_Hesap_id AND h.Durum = 1
            WHERE y.Durum = 1 AND y.MesajYorumlari_Gelen = 1
              AND y.MesajYorumlari_OzelYanitTarihi IS NULL
              AND y.MesajYorumlari_YorumTarihi >= ?
              AND NOT EXISTS (SELECT 1 FROM MesajOtomatikGonderimler o WHERE o.MesajOtomatikGonderimler_Yorum_id = y.MesajYorumlari_id)
            ORDER BY y.MesajYorumlari_YorumTarihi", [$sinir]);

        $n = 0;
        foreach ($adaylar as $a) {
            $metin = self::kucuk((string)$a['metin']);
            $s = self::uyanSablon($liste, (int)$a['hesap_id'], (int)$a['kanal_id'], function ($s) use ($a, $metin) {
                if ($a['tarih'] < $s['aktif_tarih']) return false;
                $kelimeler = array_filter(array_map(fn($k) => self::kucuk(trim($k)), explode(',', (string)$s['anahtar'])), 'strlen');
                if (!$kelimeler) return true;
                foreach ($kelimeler as $k) if (str_contains($metin, $k)) return true;
                return false;
            });
            if (!$s) continue;
            if (self::kuyrugaEkle($db, $dry, $log, (int)$s['id'], (string)$a['tarih'], (int)$s['gecikme'], null, null, (int)$a['id'])) $n++;
        }
        return $n;
    }

    private static function kuyrugaEkle(Database $db, bool $dry, callable $log, int $sablonId, string $tetik, int $gecikme,
                                        ?int $konusmaId, ?int $basvuruId, ?int $yorumId): bool
    {
        $plan = date('Y-m-d H:i:s', max(time(), strtotime($tetik) + $gecikme * 60));
        $ne   = $yorumId ? "yorum=$yorumId" : ($basvuruId ? "başvuru=$basvuruId konuşma=$konusmaId" : "konuşma=$konusmaId");
        if ($dry) { $log("Planlanacak: şablon=$sablonId $ne → $plan"); return true; }
        try {
            $db->insert('MesajOtomatikGonderimler', [
                'MesajOtomatikGonderimler_Sablon_id'      => $sablonId,
                'MesajOtomatikGonderimler_Konusma_id'     => $konusmaId,
                'MesajOtomatikGonderimler_Basvurular_id'  => $basvuruId,
                'MesajOtomatikGonderimler_Yorum_id'       => $yorumId,
                'MesajOtomatikGonderimler_PlanlananTarih' => $plan,
                'MesajOtomatikGonderimler_MesajDurum_id'  => MesajGonderim::durumId($db, 'BEKLIYOR'),
                'MesajOtomatikGonderimler_Deneme'         => 0,
                'OlusturanKullanici'                      => 1,
                'OlusturmaTarihi'                         => date('Y-m-d H:i:s'),
                'Durum'                                   => 1,
            ]);
            $log("Planlandı: şablon=$sablonId $ne → $plan");
            return true;
        } catch (Throwable $e) {
            return false;   // tekil indeks: eşzamanlı tur zaten planladı
        }
    }

    // ─── Gönderim ──────────────────────────────────────────────────────────────

    private static function gonder(Database $db, callable $log): array
    {
        $o = ['gonderilen' => 0, 'atlanan' => 0, 'hata' => 0, 'detay' => []];
        $bekliyor = MesajGonderim::durumId($db, 'BEKLIYOR');
        $simdi    = date('Y-m-d H:i:s');
        $satirlar = $db->fetchAll("
            SELECT TOP " . self::TUR_LIMIT . " MesajOtomatikGonderimler_id AS id
            FROM MesajOtomatikGonderimler
            WHERE MesajOtomatikGonderimler_MesajDurum_id = ? AND Durum = 1 AND MesajOtomatikGonderimler_PlanlananTarih <= ?
            ORDER BY MesajOtomatikGonderimler_PlanlananTarih", [$bekliyor, $simdi]);

        foreach ($satirlar as $r) {
            $id = (int)$r['id'];
            // Kilit: başka tur aynı satırı almasın
            $kilit = $db->fetchOne("
                UPDATE MesajOtomatikGonderimler
                SET MesajOtomatikGonderimler_PlanlananTarih = ?, MesajOtomatikGonderimler_Deneme = MesajOtomatikGonderimler_Deneme + 1,
                    GuncelleyenKullanici = 1, GuncellemeTarihi = ?
                OUTPUT inserted.MesajOtomatikGonderimler_Deneme AS deneme
                WHERE MesajOtomatikGonderimler_id = ? AND MesajOtomatikGonderimler_MesajDurum_id = ?
                  AND MesajOtomatikGonderimler_PlanlananTarih <= ?",
                [date('Y-m-d H:i:s', time() + self::KILIT_DK * 60), $simdi, $id, $bekliyor, $simdi]);
            if (!$kilit) continue;

            try {
                $s = self::tekGonder($db, $id);
            } catch (Throwable $e) {
                $s = ['durum' => 'HATA', 'mesaj' => $e->getMessage()];
            }

            if ($s['durum'] === 'HATA' && (int)$kilit['deneme'] < self::MAKS_DENEME) {
                self::sonuclandir($db, $id, 'BEKLIYOR', $s['mesaj'], null, date('Y-m-d H:i:s', time() + self::TEKRAR_DK * 60));
                $log("Tekrar denenecek #$id ({$kilit['deneme']}/" . self::MAKS_DENEME . "): {$s['mesaj']}");
                continue;
            }
            self::sonuclandir($db, $id, $s['durum'], $s['mesaj'] ?? null, $s['mesaj_id'] ?? null);
            if ($s['durum'] === 'GONDERILDI')   { $o['gonderilen']++; $log("Gönderildi #$id"); }
            elseif ($s['durum'] === 'ATLANDI')  { $o['atlanan']++;    $log("Atlandı #$id: {$s['mesaj']}"); }
            else                                { $o['hata']++;       $o['detay'][] = "#$id: {$s['mesaj']}"; $log("HATA #$id: {$s['mesaj']}"); }
        }
        return $o;
    }

    /** @return array ['durum'=>GONDERILDI|ATLANDI|HATA, 'mesaj'=>?string, 'mesaj_id'=>?int] */
    private static function tekGonder(Database $db, int $id): array
    {
        $g = $db->fetchOne("
            SELECT o.MesajOtomatikGonderimler_Konusma_id AS konusma_id, o.MesajOtomatikGonderimler_Basvurular_id AS basvuru_id,
                   o.MesajOtomatikGonderimler_Yorum_id AS yorum_id,
                   s.MesajSablonlari_id AS sablon_id, s.MesajSablonlari_Metin AS metin, CAST(s.Durum AS INT) AS sablon_durum
            FROM MesajOtomatikGonderimler o
            JOIN MesajSablonlari s ON s.MesajSablonlari_id = o.MesajOtomatikGonderimler_Sablon_id
            WHERE o.MesajOtomatikGonderimler_id = ?", [$id]);
        if (!$g) return ['durum' => 'HATA', 'mesaj' => 'Kayıt bulunamadı.'];
        // Otomasyon türü kuyruk satırından: yorum → yorum özel yanıtı, başvuru → memnuniyet, diğer → ilk mesaj
        $g['tur_kod'] = $g['yorum_id'] ? 'YORUM_OZEL' : ($g['basvuru_id'] ? 'MEMNUNIYET' : 'ILK_MESAJ');
        $ot = self::otomasyon($db, $g['tur_kod']);
        if (!$ot || empty($ot['sablon_id'])) return ['durum' => 'ATLANDI', 'mesaj' => 'Otomasyon kapatıldı.'];
        if (!(int)$g['sablon_durum']) return ['durum' => 'ATLANDI', 'mesaj' => 'Şablon pasife alındı.'];
        $g['telefon_ek'] = '';
        if ($g['tur_kod'] === 'ILK_MESAJ' && !empty($ot['ek_id'])) {
            $ek = $db->fetchOne("SELECT MesajSablonlari_Metin AS metin FROM MesajSablonlari WHERE MesajSablonlari_id = ? AND Durum = 1", [(int)$ot['ek_id']]);
            $g['telefon_ek'] = (string)($ek['metin'] ?? '');
        }

        // ── Yorum özel yanıtı
        if ($g['tur_kod'] === 'YORUM_OZEL') {
            $y = $db->fetchOne("SELECT y.MesajYorumlari_OzelYanitTarihi AS ozel, y.MesajYorumlari_YorumTarihi AS tarih,
                                       y.MesajYorumlari_KarsiTarafAdi AS yazan, y.MesajYorumlari_KarsiTarafID AS karsi,
                                       y.MesajYorumlari_Hesap_id AS hesap_id, c.tanim_MesajKanallari_Kod AS kanal
                                FROM MesajYorumlari y
                                JOIN MesajHesaplari h ON h.MesajHesaplari_id = y.MesajYorumlari_Hesap_id
                                JOIN tanim_MesajKanallari c ON c.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
                                WHERE y.MesajYorumlari_id = ? AND y.Durum = 1", [(int)$g['yorum_id']]);
            if (!$y) return ['durum' => 'ATLANDI', 'mesaj' => 'Yorum silinmiş.'];
            if ($y['ozel']) return ['durum' => 'ATLANDI', 'mesaj' => 'Yoruma daha önce özel mesaj gönderilmiş.'];
            if (time() - strtotime((string)$y['tarih']) > self::YORUM_GUN * 86400) return ['durum' => 'ATLANDI', 'mesaj' => 'Yorumun üzerinden 7 gün geçti.'];

            // Ad: yorumcunun konuşmasındaki ad → bağlı başvuru → (FB) yorumdaki ad; IG'de yorum adı kullanıcı adıdır
            $k  = $db->fetchOne("SELECT TOP 1 MesajKonusmalari_KarsiTarafAdi AS ad, MesajKonusmalari_Basvurular_id AS bid FROM MesajKonusmalari
                                 WHERE MesajKonusmalari_Hesap_id = ? AND MesajKonusmalari_KarsiTarafID = ?", [(int)$y['hesap_id'], (string)$y['karsi']]);
            $ad = self::kisiAdi($db, $k['ad'] ?? null, isset($k['bid']) ? (int)$k['bid'] : 0, $y['kanal'] === 'FB' ? $y['yazan'] : null);
            $r  = MesajGonderim::ozelYanit($db, (int)$g['yorum_id'], self::doldur((string)$g['metin'], $ad), 0, (int)$g['sablon_id'], true);
            return $r['ok'] ? ['durum' => 'GONDERILDI', 'mesaj_id' => $r['mesaj_id'] ?? null] : ['durum' => 'HATA', 'mesaj' => $r['mesaj']];
        }

        // ── DM (ilk mesaj / memnuniyet)
        $k = $db->fetchOne("
            SELECT MesajKonusmalari_KarsiTarafAdi AS ad, MesajKonusmalari_Basvurular_id AS bid, MesajKonusmalari_Telefon AS tel,
                   MesajKonusmalari_FormTarihi AS form, MesajKonusmalari_SonGelenMesajTarihi AS son_gelen
            FROM MesajKonusmalari WHERE MesajKonusmalari_id = ? AND Durum = 1", [(int)$g['konusma_id']]);
        if (!$k) return ['durum' => 'ATLANDI', 'mesaj' => 'Konuşma bulunamadı.'];

        $metin = (string)$g['metin'];
        if ($g['tur_kod'] === 'ILK_MESAJ') {
            if ($k['form']) return ['durum' => 'ATLANDI', 'mesaj' => 'Form konuşması.'];
            // Bizim otomatik denemelerimizin hata satırları hariç (tekrar denemede kendini engellemesin)
            if ($db->fetchOne("SELECT TOP 1 1 AS x FROM Mesajlar WHERE Mesajlar_Konusma_id = ? AND Mesajlar_Gelen = 0
                               AND NOT (Mesajlar_Otomatik = 1 AND ISNULL(Mesajlar_Sablon_id, 0) = ?)", [(int)$g['konusma_id'], (int)$g['sablon_id']])) {
                return ['durum' => 'ATLANDI', 'mesaj' => 'Konuşmaya bizden mesaj yazılmış.'];
            }
            $ek = trim((string)($g['telefon_ek'] ?? ''));
            if ($ek !== '' && empty($k['tel']) && empty($k['bid'])) $metin = rtrim($metin) . "\n\n" . $ek;
        }

        $p = MesajGonderim::pencere($k['son_gelen'] ?? null, MesajGonderim::temsilciEtiketiOnayli($db));
        if (!$p['izin']) return ['durum' => 'ATLANDI', 'mesaj' => $p['aciklama']];

        $ad = self::kisiAdi($db, $k['ad'] ?? null, (int)($k['bid'] ?? 0), null);
        $r  = MesajGonderim::dmGonder($db, (int)$g['konusma_id'], self::doldur($metin, $ad), 0, (int)$g['sablon_id'], true);
        return $r['ok'] ? ['durum' => 'GONDERILDI', 'mesaj_id' => $r['mesaj_id'] ?? null] : ['durum' => 'HATA', 'mesaj' => $r['mesaj']];
    }

    private static function sonuclandir(Database $db, int $id, string $durumKod, ?string $mesaj, ?int $mesajId, ?string $yeniPlan = null): void
    {
        $simdi = date('Y-m-d H:i:s');
        $db->execute("
            UPDATE MesajOtomatikGonderimler SET
                MesajOtomatikGonderimler_MesajDurum_id  = ?,
                MesajOtomatikGonderimler_Hata           = ?,
                MesajOtomatikGonderimler_Mesaj_id       = COALESCE(?, MesajOtomatikGonderimler_Mesaj_id),
                MesajOtomatikGonderimler_GonderimKanali = CASE WHEN ? = 'GONDERILDI' THEN 'DM' ELSE MesajOtomatikGonderimler_GonderimKanali END,
                MesajOtomatikGonderimler_GonderimTarihi = CASE WHEN ? = 'GONDERILDI' THEN ? ELSE MesajOtomatikGonderimler_GonderimTarihi END,
                MesajOtomatikGonderimler_PlanlananTarih = COALESCE(?, MesajOtomatikGonderimler_PlanlananTarih),
                GuncelleyenKullanici = 1, GuncellemeTarihi = ?
            WHERE MesajOtomatikGonderimler_id = ?",
            [MesajGonderim::durumId($db, $durumKod), $mesaj !== null ? mb_substr($mesaj, 0, 500) : null, $mesajId,
             $durumKod, $durumKod, $simdi, $yeniPlan, $simdi, $id]);
    }

    // ─── Yardımcılar ───────────────────────────────────────────────────────────

    /** Gerçek ad: konuşmadaki profil adı → başvuru ad soyad → yedek (kullanıcı adı / "İsimsiz" değil) */
    private static function kisiAdi(Database $db, ?string $profil, int $basvuruId, ?string $yedek): string
    {
        $ad = trim((string)$profil);
        if ($ad === '' && $basvuruId > 0) {
            $b  = $db->fetchOne("SELECT LTRIM(RTRIM(CONCAT(Isim, ' ', Soyisim))) AS ad FROM Basvurular WHERE Basvurular_id = ?", [$basvuruId]);
            $ad = trim((string)($b['ad'] ?? ''));
        }
        if ($ad === '') $ad = trim((string)$yedek);
        return $ad;
    }

    /** {ad} {ad_soyad} — sayfadaki sablonMetni() ile aynı kural; ad yoksa boşluk/noktalama toparlanır */
    public static function doldur(string $metin, string $adSoyad): string
    {
        $adSoyad = trim(ltrim($adSoyad, '@'));
        $ad = $adSoyad !== '' ? preg_split('/\s+/u', $adSoyad)[0] : '';
        $m  = str_replace(['{ad_soyad}', '{ad}'], [$adSoyad, $ad], $metin);
        $m  = preg_replace('/[ \t]+([,.!?])/u', '$1', $m);
        return preg_replace('/[ \t]{2,}/u', ' ', $m);
    }

    /** Türkçe küçük harf (İ→i, I→ı) */
    private static function kucuk(string $s): string
    {
        return mb_strtolower(str_replace(['İ', 'I'], ['i', 'ı'], $s), 'UTF-8');
    }
}
