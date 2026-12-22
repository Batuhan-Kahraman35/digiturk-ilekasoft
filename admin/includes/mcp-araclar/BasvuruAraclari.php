<?php
/**
 * Başvuru araçları (salt okuma) → basvuru-yonetimi.php
 *   basvuru_ara    : filtreli liste
 *   basvuru_detay  : tek kayıt + iletişim geçmişi
 *   basvuru_ozet   : durum / süreç / iletişim / gün bazında sayımlar
 *
 * Satır kapsamı DigiturkMcpYardimci::basvuruKapsami. TC, telefon ve e-posta maskelidir; adres kodu döndürülmez.
 */

abstract class McpBasvuruAraci extends McpArac
{
    protected const JOINLER = "
        LEFT JOIN APIKampanyalar          kmp ON kmp.APIKampanyalar_Id        = t.Kampanyalar_ID
        LEFT JOIN BasvuruDurum            bd  ON bd.BasvuruDurum_id           = t.BasvuruDurum_ID
        LEFT JOIN BasvuruSurecDurum       sd  ON sd.BasvuruSurecDurum_id      = t.BasvuruSurecDurum_ID
        LEFT JOIN BasvuruIletisimDurum    idr ON idr.BasvuruIletisimDurum_id  = t.Basvurular_IletisimDurum_ID
        LEFT JOIN DigiturkAltBayiPersonel p   ON p.DigiturkAltBayiPersonel_Id = t.AltBayiPersonel_ID
        LEFT JOIN kullanicilar            ak  ON ak.kullanici_id              = t.Basvurular_AtananKullanici_ID
        LEFT JOIN ReklamLeadFormlari      lf  ON lf.ReklamLeadFormlari_id     = t.ReklamLeadFormlari_ID";

    protected const KOLONLAR = "
        t.Basvurular_id AS basvuru_id,
        LTRIM(RTRIM(CONCAT(t.Isim, ' ', t.Soyisim))) AS ad_soyad,
        t.TCKimlikNo AS tc,
        CONCAT(t.phoneCountryNumber, t.phoneAreaNumber, t.phoneNumber) AS telefon,
        kmp.APIKampanyalar_Ad AS kampanya,
        bd.BasvuruDurum_Mesaj AS durum,
        sd.BasvuruSurecDurum_Mesaj AS surec_durumu,
        idr.BasvuruIletisimDurum_Mesaj AS iletisim_durumu,
        p.DigiturkAltBayiPersonel_AdSoyad AS alt_bayi_personeli,
        t.Basvurular_AtananKullanici_ID AS atanan_id,
        LTRIM(RTRIM(CONCAT(ak.kullanici_ad, ' ', ak.kullanici_soyad))) AS atanan,
        lf.ReklamLeadFormlari_FormAdi AS lead_formu,
        t.Basvurular_OtpDurum AS otp_durumu,
        t.TalepKayitNo AS talep_kayit_no,
        CONVERT(VARCHAR(19), t.OlusturmaTarihi, 120) AS olusturma_tarihi";

    protected static function filtreSemasi(): array
    {
        return [
            'baslangic'       => ['type' => 'string', 'description' => 'Basvuru tarihi baslangici: YYYY-MM-DD veya GG.AA.YYYY'],
            'bitis'           => ['type' => 'string', 'description' => 'Basvuru tarihi bitisi (dahil)'],
            'durum'           => ['type' => 'string', 'description' => 'Basvuru durumu adi veya ID'],
            'surec_durumu'    => ['type' => 'string', 'description' => 'Surec durumu adi veya ID'],
            'iletisim_durumu' => ['type' => 'string', 'description' => 'Iletisim durumu adi veya ID'],
            'atanan'          => ['type' => 'string', 'description' => '"ben", "atanmamis" veya kullanici ID'],
        ];
    }

    /** Kapsam + ortak filtreler → [where dizisi, params] */
    protected static function filtre(array $arg, McpCagri $c): array
    {
        [$kapsam, $p] = DigiturkMcpYardimci::basvuruKapsami($c);
        $w = [$kapsam];
        DigiturkMcpYardimci::tarihAraligi($w, $p, 't.OlusturmaTarihi', self::tarihCoz($arg['baslangic'] ?? null), self::tarihCoz($arg['bitis'] ?? null));

        foreach (['durum' => ['BasvuruDurum', 't.BasvuruDurum_ID'], 'surec_durumu' => ['BasvuruSurecDurum', 't.BasvuruSurecDurum_ID'],
                  'iletisim_durumu' => ['BasvuruIletisimDurum', 't.Basvurular_IletisimDurum_ID']] as $ad => [$tablo, $kolon]) {
            if (trim((string)($arg[$ad] ?? '')) !== '') {
                $w[] = $kolon . ' IN (' . implode(',', DigiturkMcpYardimci::durumIdleri($c, $tablo, (string)$arg[$ad])) . ')';
            }
        }

        $atanan = mb_strtolower(trim((string)($arg['atanan'] ?? '')), 'UTF-8');
        if ($atanan === 'atanmamis' || $atanan === 'atanmamış') {
            $w[] = 't.Basvurular_AtananKullanici_ID IS NULL';
        } elseif ($atanan === 'ben' || ctype_digit($atanan)) {
            $w[] = 't.Basvurular_AtananKullanici_ID = ?';
            $p[] = $atanan === 'ben' ? $c->kullaniciId() : (int)$atanan;
        } elseif ($atanan !== '') {
            throw new InvalidArgumentException('atanan: "ben", "atanmamis" veya kullanici ID olmali.');
        }
        return [$w, $p];
    }

    protected static function maskele(array $s): array
    {
        $s['tc'] = self::tcMaskele($s['tc']);
        $s['telefon'] = DigiturkMcpYardimci::telMaskele($s['telefon']);
        return $s;
    }
}

class McpBasvuruAra extends McpBasvuruAraci
{
    public function ad(): string
    {
        return 'basvuru_ara';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'ifade' => ['type' => 'string', 'description' => 'Ad/soyad, telefon (en az 7 hane) veya tam TC kimlik no'],
        ] + self::filtreSemasi() + [
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Varsayilan 25'],
            'sayfa' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Varsayilan 1'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        [$w, $p] = self::filtre($arg, $c);

        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $rakam = preg_replace('/\D/', '', $ifade);
            if ($rakam !== '' && !preg_match('/\p{L}/u', $ifade)) {
                // Kısa parçayla arama maskeli numarayı hane hane açığa çıkarırdı
                if (strlen($rakam) < 7) {
                    throw new InvalidArgumentException('Numara ile aramada en az 7 hane gerekli.');
                }
                $w[] = "(REPLACE(REPLACE(CONCAT(t.phoneCountryNumber, t.phoneAreaNumber, t.phoneNumber), ' ', ''), '-', '') LIKE ? OR t.TCKimlikNo = ?)";
                array_push($p, '%' . (strlen($rakam) === 11 && $rakam[0] === '0' ? substr($rakam, 1) : $rakam) . '%', $rakam);
            } else {
                $w[] = "CONCAT(t.Isim, ' ', t.Soyisim) LIKE ?";
                $p[] = "%{$ifade}%";
            }
        }

        $where = implode(' AND ', $w);
        $limit = self::limit($arg, 25, 200);
        $sayfa = max(1, (int)($arg['sayfa'] ?? 1));
        $atla  = ($sayfa - 1) * $limit;

        $toplam = (int)($c->db()->fetchOne("SELECT COUNT(*) AS n FROM Basvurular t WHERE $where", $p)['n'] ?? 0);
        $satirlar = $toplam > $atla ? $c->db()->fetchAll(
            "WITH Sayfa AS (
                SELECT t.Basvurular_id FROM Basvurular t WHERE $where
                ORDER BY t.OlusturmaTarihi DESC, t.Basvurular_id DESC
                OFFSET $atla ROWS FETCH NEXT $limit ROWS ONLY
             )
             SELECT " . self::KOLONLAR . "
             FROM Sayfa s INNER JOIN Basvurular t ON t.Basvurular_id = s.Basvurular_id" . self::JOINLER . "
             ORDER BY t.OlusturmaTarihi DESC, t.Basvurular_id DESC",
            $p
        ) : [];

        return [
            'toplam'     => $toplam,
            'sayfa'      => $sayfa,
            'donen'      => count($satirlar),
            'basvurular' => array_map([self::class, 'maskele'], $satirlar),
            'panel'      => DigiturkMcpYardimci::panelLinki($c, 'basvuru-yonetimi'),
        ];
    }
}

class McpBasvuruDetay extends McpBasvuruAraci
{
    public function ad(): string
    {
        return 'basvuru_detay';
    }

    public function sema(): array
    {
        return ['ozellik' => ['basvuru_id' => ['type' => 'integer', 'description' => 'basvuru_ara > basvuru_id']], 'zorunlu' => ['basvuru_id']];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $id = (int)($arg['basvuru_id'] ?? 0);
        [$kapsam, $p] = DigiturkMcpYardimci::basvuruKapsami($c);

        $s = $c->db()->fetchOne(
            "SELECT " . self::KOLONLAR . ",
                    t.email AS eposta, t.BasvuruDurumMesaj AS durum_mesaji, t.Basvuru_Aciklama AS aciklama,
                    t.MusteriNo AS musteri_no, t.MemoID AS memo_id,
                    CONVERT(VARCHAR(19), t.Basvurular_AtamaTarihi, 120) AS atama_tarihi,
                    CONVERT(VARCHAR(19), t.Basvurular_OtpOnayTarihi, 120) AS otp_onay_tarihi,
                    CONVERT(VARCHAR(19), t.GuncellemeTarihi, 120) AS guncelleme_tarihi
             FROM Basvurular t" . self::JOINLER . "
             WHERE t.Basvurular_id = ? AND $kapsam",
            array_merge([$id], $p)
        );
        if (!$s) {
            // Kapsam dışı kaydın varlığı belli edilmez
            throw new InvalidArgumentException("Basvuru bulunamadi veya goruntuleme yetkiniz yok: {$id}");
        }

        $s = self::maskele($s);
        $s['eposta'] = DigiturkMcpYardimci::epostaMaskele($s['eposta']);
        $s['aciklama'] = DigiturkMcpYardimci::metinMaskele($s['aciklama']);
        $s['durum_mesaji'] = DigiturkMcpYardimci::metinMaskele($s['durum_mesaji']);

        $gecmis = $c->db()->fetchAll(
            "SELECT TOP 50 CONVERT(VARCHAR(19), g.OlusturmaTarihi, 120) AS tarih, d.BasvuruIletisimDurum_Mesaj AS iletisim_durumu,
                    g.BasvuruIletisimGecmisi_Not AS not_metni,
                    CONVERT(VARCHAR(19), g.BasvuruIletisimGecmisi_RandevuTarihi, 120) AS randevu_tarihi,
                    LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS personel
             FROM BasvuruIletisimGecmisi g
             LEFT JOIN BasvuruIletisimDurum d ON d.BasvuruIletisimDurum_id = g.BasvuruIletisimGecmisi_IletisimDurum_ID
             LEFT JOIN kullanicilar k ON k.kullanici_id = g.OlusturanKullanici
             WHERE g.BasvuruIletisimGecmisi_Basvuru_id = ? AND g.Durum = 1
             ORDER BY g.OlusturmaTarihi DESC, g.BasvuruIletisimGecmisi_id DESC",
            [$id]
        ) ?: [];
        foreach ($gecmis as &$g) {
            $g['not_metni'] = DigiturkMcpYardimci::metinMaskele($g['not_metni']);
        }
        unset($g);

        return ['basvuru' => $s, 'iletisim_gecmisi' => $gecmis];
    }

    public function kayitRef(array $arg, array $sonuc): ?string
    {
        return 'basvuru:' . (int)$arg['basvuru_id'];
    }
}

class McpBasvuruOzet extends McpBasvuruAraci
{
    public function ad(): string
    {
        return 'basvuru_ozet';
    }

    public function sema(): array
    {
        $o = self::filtreSemasi();
        $o['baslangic']['description'] .= '. Verilmezse son 30 gun';
        return ['ozellik' => $o];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        if (trim((string)($arg['baslangic'] ?? '')) === '') {
            $bitis = self::tarihCoz($arg['bitis'] ?? null);
            $arg['baslangic'] = date('Y-m-d', strtotime(($bitis ? substr($bitis, 0, 10) : date('Y-m-d')) . ' -29 days'));
        }
        [$w, $p] = self::filtre($arg, $c);
        $where = implode(' AND ', $w);

        // Tek taramada üç durum kırılımı + gün + genel toplam
        $satirlar = $c->db()->fetchAll(
            "SELECT GROUPING_ID(x.durum, x.surec, x.iletisim, x.gun) AS g, x.durum, x.surec, x.iletisim, x.gun, COUNT(*) AS adet
             FROM (
                 SELECT ISNULL(t.BasvuruDurum_ID, 0) AS durum, ISNULL(t.BasvuruSurecDurum_ID, 0) AS surec,
                        ISNULL(t.Basvurular_IletisimDurum_ID, 0) AS iletisim, CONVERT(VARCHAR(10), t.OlusturmaTarihi, 120) AS gun
                 FROM Basvurular t WHERE $where
             ) x
             GROUP BY GROUPING SETS ((x.durum), (x.surec), (x.iletisim), (x.gun), ())
             ORDER BY COUNT(*) DESC",
            $p
        ) ?: [];

        $adlar = [];
        foreach (['durum' => 'BasvuruDurum', 'surec' => 'BasvuruSurecDurum', 'iletisim' => 'BasvuruIletisimDurum'] as $k => $tablo) {
            $adlar[$k] = array_column($c->db()->fetchAll("SELECT {$tablo}_id AS id, {$tablo}_Mesaj AS ad FROM {$tablo}") ?: [], 'ad', 'id');
        }

        $sonuc = ['durum' => [], 'surec' => [], 'iletisim' => [], 'gun' => []];
        $toplam = 0;
        // GROUPING_ID: kırılımda olmayan kolonun biti 1 (durum=8, surec=4, iletisim=2, gun=1)
        $kirilim = [7 => 'durum', 11 => 'surec', 13 => 'iletisim', 14 => 'gun'];
        foreach ($satirlar as $s) {
            $k = $kirilim[(int)$s['g']] ?? null;
            if ($k === null) {
                $toplam = (int)$s['adet'];
            } elseif ($k === 'gun') {
                $sonuc['gun'][] = ['gun' => $s['gun'], 'adet' => (int)$s['adet']];
            } else {
                $id = (int)$s[$k];
                $sonuc[$k][] = ['id' => $id ?: null, 'ad' => $id ? ($adlar[$k][$id] ?? "#{$id}") : '(bos)', 'adet' => (int)$s['adet']];
            }
        }
        usort($sonuc['gun'], static fn($a, $b) => $a['gun'] <=> $b['gun']);

        return [
            'baslangic'       => self::tarihCoz($arg['baslangic']),
            'bitis'           => self::tarihCoz($arg['bitis'] ?? null) ?? date('Y-m-d'),
            'toplam'          => $toplam,
            'durum'           => $sonuc['durum'],
            'surec_durumu'    => $sonuc['surec'],
            'iletisim_durumu' => $sonuc['iletisim'],
            'gunluk'          => $sonuc['gun'],
        ];
    }
}
