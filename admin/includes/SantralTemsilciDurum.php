<?php
/**
 * Santral temsilci durumları (Hazır, Çağrıda, Dispo, Mola...) + takım lideri onayı
 *
 * Tablolar:
 *   SantralTemsilciDurumlari    : tanımlar (SistemDurumu=1 olanlara yalnız telefon penceresi geçirir)
 *   SantralTemsilciDurumGecmisi : her geçiş bir satır; Bitis IS NULL olan satır anlık durumdur.
 *                                 Açık satırın GuncellemeTarihi nabız olarak kullanılır (telefon her dakika yeniler).
 *   SantralDurumOnayTalepleri   : OnaylayanDepartman_ID dolu durumlara geçiş talebi
 *
 * Onaycı: talep edenle aynı birimdeki, durumda seçili departmanın aktif kullanıcıları.
 * Birimde yoksa admin departmanı (1) onaylar.
 */

require_once __DIR__ . '/Bildirim.php';

final class SantralTemsilciDurum
{
    /** Bu kadar süre nabız gelmeyen temsilci çevrimdışı sayılır */
    public const NABIZ_ZAMAN_ASIMI_SN = 180;
    /** Telefon penceresinin koddan kullandığı durumlar: kodu değiştirilemez, silinemez, pasif yapılamaz */
    public const SISTEM_KODLARI = ['hazir', 'caliyor', 'cagrida', 'dispo', 'cevapsiz', 'cevrimdisi'];
    private const ADMIN_DEPARTMAN = 1;

    private Database $db;
    private ?array $tanimOnbellek = null;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    // ─── Tanımlar ───────────────────────────────────────────────────────────

    /** Aktif durum tanımları, koda göre */
    public function tanimlar(): array
    {
        if ($this->tanimOnbellek !== null) return $this->tanimOnbellek;
        // SELECT *: sonradan eklenen kolonlar (otomatik mola) yoksa özellik kapalı sayılır, sorgu bozulmaz
        $satirlar = $this->db->fetchAll("
            SELECT * FROM dbo.SantralTemsilciDurumlari
            WHERE Durum = 1
            ORDER BY SantralTemsilciDurumlari_Sira, SantralTemsilciDurumlari_id
        ");
        $this->tanimOnbellek = [];
        $int = fn($v) => $v === null ? null : (int)$v;
        foreach ($satirlar as $r) {
            $p = 'SantralTemsilciDurumlari_';
            $s = [
                'id' => (int)$r[$p . 'id'], 'kod' => $r[$p . 'Kod'], 'ad' => $r[$p . 'Ad'],
                'renk' => $r[$p . 'Renk'], 'ikon' => $r[$p . 'Ikon'],
                'sistem' => (bool)$r[$p . 'SistemDurumu'], 'cagri_alir' => (bool)$r[$p . 'CagriAlir'],
                'kuyruk_beklet' => (bool)$r[$p . 'KuyrukBeklet'],
                'azami_dk' => $int($r[$p . 'AzamiSureDk']), 'gunluk_dk' => $int($r[$p . 'GunlukLimitDk']),
                'onay_departman' => $int($r[$p . 'OnaylayanDepartman_ID']),
                // Otomatik geçiş kuralı (bu durumdayken): X dk hareketsizlikte → HareketsizHedef, ekran kilidinde → KilitHedef
                'hareketsiz_dk'     => $int($r[$p . 'HareketsizDk'] ?? null),
                'hareketsiz_hedef'  => $int($r[$p . 'HareketsizHedef_ID'] ?? null),
                'kilit_hedef'       => $int($r[$p . 'KilitHedef_ID'] ?? null),
            ];
            $this->tanimOnbellek[$s['kod']] = $s;
        }
        return $this->tanimOnbellek;
    }

    public function tanim(string $kod): ?array
    {
        return $this->tanimlar()[$kod] ?? null;
    }

    private function tanimId(int $id): ?array
    {
        foreach ($this->tanimlar() as $t) if ($t['id'] === $id) return $t;
        return null;
    }

    /**
     * Kör aktarma hedefleri: dahilisi olan aktif personel (kendisi hariç) ve anlık durumu.
     * musait = açık durum satırı çağrı alan bir durum (Hazır vb.); diğerleri listede görünür ama seçilemez
     * (meşgul / molada hedefe aktarılan çağrı santralde düşer).
     */
    public function aktarmaHedefleri(int $kid): array
    {
        $this->zamanAsimiTemizle();
        $satirlar = $this->db->fetchAll("
            SELECT k.kullanici_id AS kid, d.SantralDahilileri_DahiliNo AS dahili,
                   LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS ad,
                   b.KullaniciBirim_Adi AS birim, g.durum_id
            FROM dbo.SantralDahilileri d
            INNER JOIN dbo.Kullanicilar k ON k.kullanici_id = d.SantralDahilileri_Kullanici_id AND k.kullanici_durum = 1
            LEFT JOIN dbo.KullaniciBirim b ON b.KullaniciBirim_id = k.kullanici_birim_id
            OUTER APPLY (
                SELECT TOP 1 x.SantralTemsilciDurumGecmisi_Durum_ID AS durum_id
                FROM dbo.SantralTemsilciDurumGecmisi x
                WHERE x.SantralTemsilciDurumGecmisi_Kullanici_id = k.kullanici_id AND x.SantralTemsilciDurumGecmisi_Bitis IS NULL
                ORDER BY x.SantralTemsilciDurumGecmisi_id DESC
            ) g
            WHERE d.Durum = 1 AND k.kullanici_id <> ?
        ", [$kid]);
        $liste = [];
        foreach ($satirlar as $r) {
            $t = $r['durum_id'] !== null ? $this->tanimId((int)$r['durum_id']) : null;
            $liste[] = [
                'dahili' => (string)$r['dahili'],
                'ad'     => $r['ad'],
                'birim'  => $r['birim'],
                'durum'  => $t ? ['kod' => $t['kod'], 'ad' => $t['ad'], 'renk' => $t['renk']] : null,
                'musait' => $t !== null && $t['cagri_alir'],
            ];
        }
        // Müsaitler önce, sonra ada göre
        usort($liste, fn($a, $b) => [$b['musait'], $a['ad']] <=> [$a['musait'], $b['ad']]);
        return $liste;
    }

    /** Temsilcinin elle seçebileceği durumlar (+ bugünkü kullanım dakikası) */
    public function secilebilirler(int $kid): array
    {
        $kullanim = $this->gunlukKullanim($kid);
        $liste = [];
        foreach ($this->tanimlar() as $t) {
            if ($t['sistem']) continue;
            $t['onay_gerekli']  = $t['onay_departman'] !== null;
            $t['bugun_dk']      = $kullanim[$t['id']] ?? 0;
            $liste[] = $t;
        }
        return $liste;
    }

    /** Bugün durum başına geçen dakika (açık satır dahil) */
    public function gunlukKullanim(int $kid): array
    {
        $satirlar = $this->db->fetchAll("
            SELECT SantralTemsilciDurumGecmisi_Durum_ID AS durum_id,
                   SUM(DATEDIFF(SECOND,
                        CASE WHEN SantralTemsilciDurumGecmisi_Baslangic < CAST(CAST(GETDATE() AS DATE) AS DATETIME)
                             THEN CAST(CAST(GETDATE() AS DATE) AS DATETIME) ELSE SantralTemsilciDurumGecmisi_Baslangic END,
                        ISNULL(SantralTemsilciDurumGecmisi_Bitis, GETDATE()))) / 60 AS dk
            FROM dbo.SantralTemsilciDurumGecmisi
            WHERE SantralTemsilciDurumGecmisi_Kullanici_id = ?
              AND ISNULL(SantralTemsilciDurumGecmisi_Bitis, GETDATE()) >= CAST(CAST(GETDATE() AS DATE) AS DATETIME)
            GROUP BY SantralTemsilciDurumGecmisi_Durum_ID
        ", [$kid]);
        $sonuc = [];
        foreach ($satirlar as $s) $sonuc[(int)$s['durum_id']] = (int)$s['dk'];
        return $sonuc;
    }

    // ─── Anlık durum ve geçiş ───────────────────────────────────────────────

    /** Anlık durum + bekleyen/sonuçlanmış son talep */
    public function anlik(int $kid): array
    {
        $acik = $this->db->fetchOne("
            SELECT g.SantralTemsilciDurumGecmisi_id AS gecmis_id, g.SantralTemsilciDurumGecmisi_Durum_ID AS durum_id,
                   DATEDIFF(SECOND, g.SantralTemsilciDurumGecmisi_Baslangic, GETDATE()) AS sure_sn,
                   g.SantralTemsilciDurumGecmisi_Aciklama AS aciklama,
                   -- liderDegistir açıklaması 'Takım lideri ...' ile başlar (sistem geçişleri de 1 ile yazıldığı için id yetmez)
                   CASE WHEN g.OlusturanKullanici <> g.SantralTemsilciDurumGecmisi_Kullanici_id
                             AND g.SantralTemsilciDurumGecmisi_Aciklama LIKE N'Takım lideri %'
                        THEN LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) END AS degistiren
            FROM dbo.SantralTemsilciDurumGecmisi g
            LEFT JOIN dbo.Kullanicilar k ON k.kullanici_id = g.OlusturanKullanici
            WHERE g.SantralTemsilciDurumGecmisi_Kullanici_id = ? AND g.SantralTemsilciDurumGecmisi_Bitis IS NULL
        ", [$kid]);

        $t = $acik ? $this->tanimId((int)$acik['durum_id']) : null;
        $durum = $t ? $this->durumOzeti($t, (int)$acik['sure_sn']) : null;
        if ($durum) {
            // Durumu başkası (takım lideri) değiştirdiyse telefon penceresi bir kez bildirir (gecmis_id ile)
            $durum['gecmis_id']  = (int)$acik['gecmis_id'];
            $durum['degistiren'] = $acik['degistiren'] ?: null;
            $durum['aciklama']   = $acik['degistiren'] ? $acik['aciklama'] : null;
            // Otomatik geçişle gelinen durum mu (bilgisayar başına dönünce önceki duruma dönülür)
            $durum['otomatik']   = self::otomatikAciklamaMi($acik['aciklama']);
        }
        return [
            'durum' => $durum,
            'talep' => $this->sonTalep($kid),
        ];
    }

    private function durumOzeti(array $t, int $sureSn): array
    {
        return [
            'kod' => $t['kod'], 'ad' => $t['ad'], 'renk' => $t['renk'], 'ikon' => $t['ikon'],
            'cagri_alir' => $t['cagri_alir'], 'sistem' => $t['sistem'],
            'azami_dk' => $t['azami_dk'], 'sure_sn' => $sureSn,
        ];
    }

    // ─── Otomatik mola (bilgisayar başında değil) ──────────────────────────

    /** Otomatik geçişle açılmış satır mı ("Otomatik: ..." — dönüş satırı "Otomatik: geri ..." hariç) */
    public static function otomatikAciklamaMi(?string $aciklama): bool
    {
        $a = (string)$aciklama;
        return str_starts_with($a, 'Otomatik:') && !str_starts_with($a, 'Otomatik: geri');
    }

    /** Kaynak olabilir mi: Hazır ve elle seçilen durumlar (Çalıyor, Çağrıda, Dispo, Cevapsız, Çevrimdışı olamaz) */
    public static function otomatikKaynakMi(array $t): bool
    {
        return $t['kod'] === 'hazir' || !$t['sistem'];
    }

    /**
     * Otomatik geçiş kuralları, kaynak durum koduna göre:
     *   kod => {dk, hedef: {kod, ad}|null, kilit: {kod, ad}|null}
     * Kural tanımlı durum yoksa boş dizi (özellik kapalı; yeni kolonlar yokken de).
     */
    public function otomatikKurallar(): array
    {
        $idye = [];
        foreach ($this->tanimlar() as $t) $idye[$t['id']] = $t;
        $hedef = fn(?int $id) => ($id && isset($idye[$id]) && !$idye[$id]['sistem']) ? ['kod' => $idye[$id]['kod'], 'ad' => $idye[$id]['ad']] : null;
        $kurallar = [];
        foreach ($this->tanimlar() as $t) {
            if (!self::otomatikKaynakMi($t)) continue;
            $h = $t['hareketsiz_dk'] ? $hedef($t['hareketsiz_hedef']) : null;
            $k = $hedef($t['kilit_hedef']);
            if ($h && $h['kod'] === $t['kod']) $h = null;
            if ($k && $k['kod'] === $t['kod']) $k = null;
            if ($h || $k) $kurallar[$t['kod']] = ['dk' => $h ? $t['hareketsiz_dk'] : null, 'hedef' => $h, 'kilit' => $k];
        }
        return $kurallar;
    }

    /**
     * Telefon penceresi temsilcinin hareketsiz / ekranı kilitli olduğunu bildirdi: bulunduğu durumun kuralına göre
     * hedef duruma geçirilir. Sistem geçişidir, takım lideri onayı aranmaz (ACD'de de bekletilir).
     * $kaynak: pencerenin gördüğü durum; o arada durum değiştiyse (ör. çağrı geldi) hiçbir şey yapılmaz.
     */
    public function otomatikMola(int $kid, string $sebep, string $kaynak = ''): array
    {
        $simdiki = $this->anlik($kid)['durum'];
        if (!$simdiki || ($kaynak !== '' && $simdiki['kod'] !== $kaynak)) return $this->anlik($kid);
        $kural = $this->otomatikKurallar()[$simdiki['kod']] ?? null;
        $hedef = $kural ? ($sebep === 'kilit' ? $kural['kilit'] : $kural['hedef']) : null;
        if (!$hedef) return $this->anlik($kid);
        $aciklama = 'Otomatik: ' . ($sebep === 'kilit' ? 'ekran kilitlendi' : $kural['dk'] . ' dk hareketsiz') . ' (' . $simdiki['ad'] . ')';
        return $this->gec($kid, $hedef['kod'], $kid, $aciklama);
    }

    /**
     * Temsilci döndü: durum otomatik geçişle açıldıysa, otomatik zincirden ÖNCEKİ duruma dönülür
     * (Ofis işi → 15 dk → Mola → döndü → Ofis işi). Önceki durum sistem durumuysa Hazır. Elle seçilen /
     * liderin verdiği molaya dokunulmaz.
     */
    public function otomatikDonus(int $kid): array
    {
        $satirlar = $this->db->fetchAll("
            SELECT TOP 20 SantralTemsilciDurumGecmisi_Durum_ID AS durum_id, SantralTemsilciDurumGecmisi_Aciklama AS aciklama,
                   SantralTemsilciDurumGecmisi_Bitis AS bitis
            FROM dbo.SantralTemsilciDurumGecmisi
            WHERE SantralTemsilciDurumGecmisi_Kullanici_id = ?
            ORDER BY SantralTemsilciDurumGecmisi_id DESC
        ", [$kid]);
        if (!$satirlar || $satirlar[0]['bitis'] !== null || !self::otomatikAciklamaMi($satirlar[0]['aciklama'])) {
            return $this->anlik($kid) + ['dondu' => false];
        }
        $donus = 'hazir';
        foreach (array_slice($satirlar, 1) as $s) {
            if (self::otomatikAciklamaMi($s['aciklama'])) continue; // zincirin önceki halkası
            $t = $this->tanimId((int)$s['durum_id']);
            if ($t && self::otomatikKaynakMi($t)) $donus = $t['kod'];
            break;
        }
        $o = $this->gec($kid, $donus, $kid, 'Otomatik: geri döndü');
        $o['dondu'] = true;
        return $o;
    }

    // ─── Takım liderinin temsilci durumunu değiştirmesi ─────────────────────

    /** Lider bu temsilcinin durumunu değiştirebilir mi: admin herkesi, onaycı departman kendi birimini */
    public function yonetebilirMi(int $liderId, int $liderDepartman, int $temsilciKid): bool
    {
        if ($liderId === $temsilciKid) return false;
        if ($liderDepartman === self::ADMIN_DEPARTMAN) return true;
        if (!$this->onayciDepartmanMi($liderDepartman)) return false;
        $b = $this->birim($liderId);
        return $b !== null && $b === $this->birim($temsilciKid);
    }

    /** Liderin seçebileceği durumlar: Hazır + elle seçilen (sistem durumları hariç) */
    public function liderSecenekleri(): array
    {
        $liste = [];
        foreach ($this->tanimlar() as $t) {
            if ($t['kod'] === 'hazir' || !$t['sistem']) {
                $liste[] = ['kod' => $t['kod'], 'ad' => $t['ad'], 'renk' => $t['renk'], 'ikon' => $t['ikon']];
            }
        }
        return $liste;
    }

    /**
     * Takım lideri temsilcinin durumunu değiştirir (onay gerektiren durumlar dahil; lider onaylamış sayılır).
     * Görüşmede / Dispo'da / çevrimdışı temsilciye uygulanmaz. Temsilcinin bekleyen talebi iptal edilir.
     * Temsilciye çan + PWA bildirimi gider; telefon penceresi de bir sonraki nabızda uyarı gösterir.
     */
    public function liderDegistir(int $liderId, int $liderDepartman, int $kid, string $kod, ?string $not): array
    {
        if (!$this->yonetebilirMi($liderId, $liderDepartman, $kid)) {
            throw new RuntimeException('Bu temsilcinin durumunu değiştirme yetkiniz yok.');
        }
        $t = $this->tanim($kod);
        if (!$t || ($t['sistem'] && $kod !== 'hazir')) throw new InvalidArgumentException('Bu duruma geçirilemez.');

        $simdiki = $this->anlik($kid)['durum'];
        if (!$simdiki || $simdiki['kod'] === 'cevrimdisi') throw new InvalidArgumentException('Temsilcinin telefonu kapalı (çevrimdışı).');
        if (in_array($simdiki['kod'], ['caliyor', 'cagrida', 'dispo'], true)) {
            throw new InvalidArgumentException('Temsilci şu an görüşmede ya da görüşme sonucu giriyor; bitince tekrar deneyin.');
        }
        if ($simdiki['kod'] === $kod) throw new InvalidArgumentException('Temsilci zaten bu durumda.');

        $not = $not !== null && trim($not) !== '' ? mb_substr(trim($not), 0, 200) : null;
        $lider = $this->adSoyad($liderId);
        $this->talepIptal($kid); // bekleyen mola talebi anlamını yitirdi
        $sonuc = $this->gec($kid, $kod, $liderId, 'Takım lideri ' . $lider . ($not ? ': ' . $not : ''));

        try {
            Bildirim::olustur($this->db, [
                'kullanici_id' => $kid,
                'baslik'       => 'Durumunuz değişti: ' . $t['ad'],
                'govde'        => $lider . ' durumunuzu "' . $t['ad'] . '" yaptı.' . ($not ? ' Not: ' . $not : ''),
                'url'          => '/admin/telefon',
                'tip'          => 'uyari',
                'olusturan'    => $liderId,
            ]);
        } catch (Throwable $e) {
            error_log('[SantralDurum] lider bildirim: ' . $e->getMessage());
        }
        return $sonuc;
    }

    /**
     * Duruma geçer: açık satırı kapatır, yenisini açar (tek batch, tek transaction).
     * Aynı durumdaysa yalnız nabız yenilenir.
     */
    public function gec(int $kid, string $kod, int $islemYapan, ?string $aciklama = null, ?int $talepId = null): array
    {
        $t = $this->tanim($kod);
        if (!$t) throw new InvalidArgumentException('Tanımsız durum: ' . $kod);

        $aciklama = $aciklama !== null && trim($aciklama) !== '' ? mb_substr(trim($aciklama), 0, 250) : null;
        $onceki = $this->db->fetchOne("
            SELECT SantralTemsilciDurumGecmisi_Durum_ID AS id FROM dbo.SantralTemsilciDurumGecmisi
            WHERE SantralTemsilciDurumGecmisi_Kullanici_id = ? AND SantralTemsilciDurumGecmisi_Bitis IS NULL
        ", [$kid]);
        $this->db->query("
            SET XACT_ABORT ON;
            BEGIN TRAN;
            DECLARE @mevcut INT = (SELECT SantralTemsilciDurumGecmisi_Durum_ID FROM dbo.SantralTemsilciDurumGecmisi WITH (UPDLOCK, HOLDLOCK)
                                   WHERE SantralTemsilciDurumGecmisi_Kullanici_id = ? AND SantralTemsilciDurumGecmisi_Bitis IS NULL);
            IF @mevcut = ? AND ? IS NULL
                UPDATE dbo.SantralTemsilciDurumGecmisi SET GuncellemeTarihi = GETDATE(), GuncelleyenKullanici = ?
                WHERE SantralTemsilciDurumGecmisi_Kullanici_id = ? AND SantralTemsilciDurumGecmisi_Bitis IS NULL;
            ELSE
            BEGIN
                UPDATE dbo.SantralTemsilciDurumGecmisi
                SET SantralTemsilciDurumGecmisi_Bitis = GETDATE(), GuncellemeTarihi = GETDATE(), GuncelleyenKullanici = ?
                WHERE SantralTemsilciDurumGecmisi_Kullanici_id = ? AND SantralTemsilciDurumGecmisi_Bitis IS NULL;
                INSERT INTO dbo.SantralTemsilciDurumGecmisi
                    (SantralTemsilciDurumGecmisi_Kullanici_id, SantralTemsilciDurumGecmisi_Durum_ID, SantralTemsilciDurumGecmisi_Baslangic,
                     SantralTemsilciDurumGecmisi_Aciklama, SantralTemsilciDurumGecmisi_OnayTalep_ID,
                     OlusturanKullanici, OlusturmaTarihi, GuncellemeTarihi, Durum)
                VALUES (?, ?, GETDATE(), ?, ?, ?, GETDATE(), GETDATE(), 1);
            END
            COMMIT;
        ", [$kid, $t['id'], $talepId, $islemYapan, $kid, $islemYapan, $kid, $kid, $t['id'], $aciklama, $talepId, $islemYapan]);

        // ACD: "kuyrukta beklet" değeri değiştiyse santral kuyruklarında duraklat / aç
        // (durumu hiç açılmamış temsilci bekletilmiş sayılır)
        $oncekiT = $onceki ? $this->tanimId((int)$onceki['id']) : null;
        $oncekiBeklet = $oncekiT ? $oncekiT['kuyruk_beklet'] : true;
        if ($oncekiBeklet !== $t['kuyruk_beklet']) {
            require_once __DIR__ . '/SantralGelenGrupServisi.php';
            (new SantralGelenGrupServisi($this->db))->duraklat($kid, $t['kuyruk_beklet'], $t['kod']);
        }

        return $this->anlik($kid);
    }

    /** Nabız: açık satırın GuncellemeTarihi yenilenir */
    public function nabiz(int $kid): void
    {
        $this->db->execute("
            UPDATE dbo.SantralTemsilciDurumGecmisi SET GuncellemeTarihi = GETDATE()
            WHERE SantralTemsilciDurumGecmisi_Kullanici_id = ? AND SantralTemsilciDurumGecmisi_Bitis IS NULL
        ", [$kid]);
    }

    /**
     * Nabzı kesilenleri çevrimdışına alır (pencere kapanırken çıkış bildirimi gidemediyse).
     * Canlı panel / bekleyen listesi okunmadan önce çağrılır; ayrı cron gerekmez.
     */
    public function zamanAsimiTemizle(): void
    {
        $t = $this->tanim('cevrimdisi');
        if (!$t) return;
        $eskiler = $this->db->fetchAll("
            SELECT SantralTemsilciDurumGecmisi_Kullanici_id AS kid
            FROM dbo.SantralTemsilciDurumGecmisi
            WHERE SantralTemsilciDurumGecmisi_Bitis IS NULL
              AND SantralTemsilciDurumGecmisi_Durum_ID <> ?
              AND ISNULL(GuncellemeTarihi, SantralTemsilciDurumGecmisi_Baslangic) < DATEADD(SECOND, -?, GETDATE())
        ", [$t['id'], self::NABIZ_ZAMAN_ASIMI_SN]);
        foreach ($eskiler as $e) {
            $this->gec((int)$e['kid'], 'cevrimdisi', 1, 'Bağlantı sinyali kesildi');
        }
    }

    // ─── Onay talepleri ─────────────────────────────────────────────────────

    /** Son talep: bekleyen ya da son 10 dakikada sonuçlanmış ve henüz uygulanmamış */
    public function sonTalep(int $kid): ?array
    {
        $r = $this->db->fetchOne("
            SELECT TOP 1 t.SantralDurumOnayTalepleri_id AS id, t.SantralDurumOnayTalepleri_Durum_ID AS durum_id,
                   t.SantralDurumOnayTalepleri_Sonuc AS sonuc, t.SantralDurumOnayTalepleri_SonucNotu AS sonuc_notu,
                   DATEDIFF(SECOND, t.OlusturmaTarihi, GETDATE()) AS gecen_sn,
                   LTRIM(RTRIM(ISNULL(k.kullanici_ad,'') + ' ' + ISNULL(k.kullanici_soyad,''))) AS onaylayan
            FROM dbo.SantralDurumOnayTalepleri t
            LEFT JOIN dbo.Kullanicilar k ON k.kullanici_id = t.SantralDurumOnayTalepleri_Onaylayan_id
            WHERE t.SantralDurumOnayTalepleri_Kullanici_id = ? AND t.Durum = 1
              AND (t.SantralDurumOnayTalepleri_Sonuc = 'bekliyor'
                   OR (t.SantralDurumOnayTalepleri_Sonuc IN ('onay','red')
                       AND t.SantralDurumOnayTalepleri_SonucTarihi >= DATEADD(MINUTE, -10, GETDATE())
                       AND NOT EXISTS (SELECT 1 FROM dbo.SantralTemsilciDurumGecmisi g
                                       WHERE g.SantralTemsilciDurumGecmisi_OnayTalep_ID = t.SantralDurumOnayTalepleri_id)
                       AND ISNULL(t.GuncelleyenKullanici, 0) <> t.SantralDurumOnayTalepleri_Kullanici_id))
            ORDER BY t.SantralDurumOnayTalepleri_id DESC
        ", [$kid]);
        if (!$r) return null;
        $t = $this->tanimId((int)$r['durum_id']);
        return [
            'id' => (int)$r['id'], 'sonuc' => $r['sonuc'], 'sonuc_notu' => $r['sonuc_notu'],
            'onaylayan' => $r['onaylayan'] ?: null, 'gecen_sn' => (int)$r['gecen_sn'],
            'durum_kod' => $t['kod'] ?? null, 'durum_ad' => $t['ad'] ?? '',
        ];
    }

    /** Kullanıcının birimi */
    private function birim(int $kid): ?int
    {
        $r = $this->db->fetchOne("SELECT kullanici_birim_id FROM dbo.Kullanicilar WHERE kullanici_id = ?", [$kid]);
        return $r && $r['kullanici_birim_id'] !== null ? (int)$r['kullanici_birim_id'] : null;
    }

    /** Talebi onaylayabilecek kullanıcı id'leri */
    public function onaycilar(int $kid, int $departmanId): array
    {
        $birim = $this->birim($kid);
        $idler = [];
        if ($birim !== null) {
            $idler = array_map(fn($r) => (int)$r['kullanici_id'], $this->db->fetchAll("
                SELECT kullanici_id FROM dbo.Kullanicilar
                WHERE kullanici_durum = 1 AND kullanici_departman_id = ? AND kullanici_birim_id = ? AND kullanici_id <> ?
            ", [$departmanId, $birim, $kid]));
        }
        if (!$idler) {
            $idler = array_map(fn($r) => (int)$r['kullanici_id'], $this->db->fetchAll("
                SELECT kullanici_id FROM dbo.Kullanicilar
                WHERE kullanici_durum = 1 AND kullanici_departman_id = ? AND kullanici_id <> ?
            ", [self::ADMIN_DEPARTMAN, $kid]));
        }
        return $idler;
    }

    /** Onaycı mı? (admin her talebi onaylayabilir) */
    public function onaylayabilirMi(int $liderId, int $liderDepartman, int $talepEden, int $durumId): bool
    {
        if ($liderId === $talepEden) return false;
        if ($liderDepartman === self::ADMIN_DEPARTMAN) return true;
        $t = $this->tanimId($durumId);
        if (!$t || $t['onay_departman'] === null) return false;
        return in_array($liderId, $this->onaycilar($talepEden, $t['onay_departman']), true);
    }

    /** Kullanıcı herhangi bir durumun onaycısı olabilir mi (header rozeti için) */
    public function onayciDepartmanMi(int $departmanId): bool
    {
        if ($departmanId === self::ADMIN_DEPARTMAN) return true;
        foreach ($this->tanimlar() as $t) if ($t['onay_departman'] === $departmanId) return true;
        return false;
    }

    /** Onay talebi açar ve onaycılara bildirim gönderir */
    public function talepOlustur(int $kid, string $kod, ?string $aciklama): array
    {
        $t = $this->tanim($kod);
        if (!$t || $t['sistem']) throw new InvalidArgumentException('Bu duruma geçilemez.');
        if ($t['onay_departman'] === null) throw new InvalidArgumentException('Bu durum onay gerektirmiyor.');

        $bekleyen = $this->db->fetchOne("
            SELECT 1 AS var FROM dbo.SantralDurumOnayTalepleri
            WHERE SantralDurumOnayTalepleri_Kullanici_id = ? AND SantralDurumOnayTalepleri_Sonuc = 'bekliyor'
        ", [$kid]);
        if ($bekleyen) throw new InvalidArgumentException('Bekleyen bir talebiniz var.');

        $onaycilar = $this->onaycilar($kid, $t['onay_departman']);
        if (!$onaycilar) throw new RuntimeException('Talebi onaylayacak kullanıcı bulunamadı.');

        $aciklama = $aciklama !== null && trim($aciklama) !== '' ? mb_substr(trim($aciklama), 0, 250) : null;
        $this->db->insert('dbo.SantralDurumOnayTalepleri', [
            'SantralDurumOnayTalepleri_Kullanici_id' => $kid,
            'SantralDurumOnayTalepleri_Durum_ID'     => $t['id'],
            'SantralDurumOnayTalepleri_Aciklama'     => $aciklama,
            'SantralDurumOnayTalepleri_Sonuc'        => 'bekliyor',
            'OlusturanKullanici'                     => $kid,
            'Durum'                                  => 1,
        ]);

        $ad = $this->adSoyad($kid);
        try {
            Bildirim::olusturCoklu($this->db, $onaycilar, [
                'baslik'    => 'Durum onayı: ' . $ad,
                'govde'     => $ad . ' "' . $t['ad'] . '" durumuna geçmek istiyor.' . ($aciklama ? ' Not: ' . $aciklama : ''),
                'url'       => '/admin/temsilci-durumlari',
                'tip'       => 'uyari',
                'olusturan' => $kid,
            ]);
        } catch (Throwable $e) {
            error_log('[SantralDurum] bildirim: ' . $e->getMessage());
        }
        return $this->anlik($kid);
    }

    /** Temsilci kendi bekleyen talebini iptal eder */
    public function talepIptal(int $kid): void
    {
        $this->db->execute("
            UPDATE dbo.SantralDurumOnayTalepleri
            SET SantralDurumOnayTalepleri_Sonuc = 'iptal', SantralDurumOnayTalepleri_SonucTarihi = GETDATE(),
                GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
            WHERE SantralDurumOnayTalepleri_Kullanici_id = ? AND SantralDurumOnayTalepleri_Sonuc = 'bekliyor'
        ", [$kid, $kid]);
    }

    /** Temsilci sonuçlanmış (reddedilen) talebi gördü: bir daha gösterilmez */
    public function talepGoruldu(int $kid, int $talepId): void
    {
        $this->db->execute("
            UPDATE dbo.SantralDurumOnayTalepleri SET GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
            WHERE SantralDurumOnayTalepleri_id = ? AND SantralDurumOnayTalepleri_Kullanici_id = ?
              AND SantralDurumOnayTalepleri_Sonuc IN ('red','onay')
        ", [$kid, $talepId, $kid]);
    }

    /**
     * Onaylanmış talebi uygular (telefon penceresi temsilci boşa çıkınca çağırır).
     * Talep bu kullanıcıya ait, onaylı ve daha önce uygulanmamış olmalı.
     */
    public function onayliGec(int $kid, int $talepId): array
    {
        $r = $this->db->fetchOne("
            SELECT t.SantralDurumOnayTalepleri_Durum_ID AS durum_id, t.SantralDurumOnayTalepleri_Aciklama AS aciklama
            FROM dbo.SantralDurumOnayTalepleri t
            WHERE t.SantralDurumOnayTalepleri_id = ? AND t.SantralDurumOnayTalepleri_Kullanici_id = ?
              AND t.SantralDurumOnayTalepleri_Sonuc = 'onay'
              AND NOT EXISTS (SELECT 1 FROM dbo.SantralTemsilciDurumGecmisi g WHERE g.SantralTemsilciDurumGecmisi_OnayTalep_ID = t.SantralDurumOnayTalepleri_id)
        ", [$talepId, $kid]);
        if (!$r) throw new InvalidArgumentException('Onaylı talep bulunamadı.');
        $t = $this->tanimId((int)$r['durum_id']);
        if (!$t) throw new InvalidArgumentException('Durum pasif.');
        return $this->gec($kid, $t['kod'], $kid, $r['aciklama'], $talepId);
    }

    /** Liderin onaylayabileceği bekleyen talepler */
    public function bekleyenler(int $liderId, int $liderDepartman): array
    {
        $satirlar = $this->db->fetchAll("
            SELECT t.SantralDurumOnayTalepleri_id AS id, t.SantralDurumOnayTalepleri_Kullanici_id AS kid,
                   t.SantralDurumOnayTalepleri_Durum_ID AS durum_id, t.SantralDurumOnayTalepleri_Aciklama AS aciklama,
                   DATEDIFF(SECOND, t.OlusturmaTarihi, GETDATE()) AS gecen_sn,
                   LTRIM(RTRIM(ISNULL(k.kullanici_ad,'') + ' ' + ISNULL(k.kullanici_soyad,''))) AS ad
            FROM dbo.SantralDurumOnayTalepleri t
            INNER JOIN dbo.Kullanicilar k ON k.kullanici_id = t.SantralDurumOnayTalepleri_Kullanici_id
            WHERE t.SantralDurumOnayTalepleri_Sonuc = 'bekliyor' AND t.Durum = 1
            ORDER BY t.SantralDurumOnayTalepleri_id
        ");
        $liste = [];
        foreach ($satirlar as $s) {
            if (!$this->onaylayabilirMi($liderId, $liderDepartman, (int)$s['kid'], (int)$s['durum_id'])) continue;
            $t = $this->tanimId((int)$s['durum_id']);
            $kullanim = $this->gunlukKullanim((int)$s['kid']);
            $liste[] = [
                'id' => (int)$s['id'], 'ad' => $s['ad'], 'aciklama' => $s['aciklama'], 'gecen_sn' => (int)$s['gecen_sn'],
                'durum_ad' => $t['ad'] ?? '', 'durum_renk' => $t['renk'] ?? 'secondary', 'durum_ikon' => $t['ikon'] ?? '',
                'bugun_dk' => $t ? ($kullanim[$t['id']] ?? 0) : 0, 'gunluk_dk' => $t['gunluk_dk'] ?? null,
            ];
        }
        return $liste;
    }

    /** Lider kararı: onay / red */
    public function karar(int $talepId, int $liderId, int $liderDepartman, bool $onay, ?string $not): void
    {
        $r = $this->db->fetchOne("
            SELECT SantralDurumOnayTalepleri_Kullanici_id AS kid, SantralDurumOnayTalepleri_Durum_ID AS durum_id,
                   SantralDurumOnayTalepleri_Sonuc AS sonuc
            FROM dbo.SantralDurumOnayTalepleri WHERE SantralDurumOnayTalepleri_id = ?
        ", [$talepId]);
        if (!$r) throw new InvalidArgumentException('Talep bulunamadı.');
        if ($r['sonuc'] !== 'bekliyor') throw new InvalidArgumentException('Talep zaten sonuçlanmış.');
        if (!$this->onaylayabilirMi($liderId, $liderDepartman, (int)$r['kid'], (int)$r['durum_id'])) {
            throw new RuntimeException('Bu talebi onaylama yetkiniz yok.');
        }

        $not = $not !== null && trim($not) !== '' ? mb_substr(trim($not), 0, 250) : null;
        $this->db->execute("
            UPDATE dbo.SantralDurumOnayTalepleri
            SET SantralDurumOnayTalepleri_Sonuc = ?, SantralDurumOnayTalepleri_Onaylayan_id = ?,
                SantralDurumOnayTalepleri_SonucTarihi = GETDATE(), SantralDurumOnayTalepleri_SonucNotu = ?,
                GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
            WHERE SantralDurumOnayTalepleri_id = ? AND SantralDurumOnayTalepleri_Sonuc = 'bekliyor'
        ", [$onay ? 'onay' : 'red', $liderId, $not, $liderId, $talepId]);

        $t = $this->tanimId((int)$r['durum_id']);
        try {
            Bildirim::olustur($this->db, [
                'kullanici_id' => (int)$r['kid'],
                'baslik'       => ($onay ? 'Onaylandı: ' : 'Reddedildi: ') . ($t['ad'] ?? ''),
                'govde'        => $this->adSoyad($liderId) . ($onay ? ' talebinizi onayladı.' : ' talebinizi reddetti.') . ($not ? ' Not: ' . $not : ''),
                'url'          => '/admin/telefon',
                'tip'          => $onay ? 'basari' : 'hata',
                'push'         => false, // telefon penceresi zaten anında gösteriyor
                'olusturan'    => $liderId,
            ]);
        } catch (Throwable $e) {
            error_log('[SantralDurum] bildirim: ' . $e->getMessage());
        }
    }

    private function adSoyad(int $kid): string
    {
        $r = $this->db->fetchOne("SELECT kullanici_ad, kullanici_soyad FROM dbo.Kullanicilar WHERE kullanici_id = ?", [$kid]);
        return $r ? trim($r['kullanici_ad'] . ' ' . $r['kullanici_soyad']) : ('#' . $kid);
    }
}
