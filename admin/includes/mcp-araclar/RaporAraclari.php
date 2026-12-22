<?php
/**
 * Rapor araçları (salt okuma)
 *   cagri_raporu  → cagri-raporu.php        (kapsam: admin tümü, birim_gor kendi birimi, diğerleri kendi çağrıları)
 *   hakedis_ozet  → hakedis-hesaplama.php   (hesap: HakedisHesap.php → hakedisHesapla)
 */

require_once __DIR__ . '/../HakedisHesap.php';

class McpCagriRaporu extends McpArac
{
    public function ad(): string
    {
        return 'cagri_raporu';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'baslangic'   => ['type' => 'string', 'description' => 'YYYY-MM-DD veya GG.AA.YYYY. Verilmezse bugun'],
            'bitis'       => ['type' => 'string', 'description' => 'Bitis gunu (dahil). Verilmezse baslangic gunu'],
            'yon'         => ['type' => 'string', 'enum' => ['giden', 'gelen']],
            'temsilci_id' => ['type' => 'integer', 'description' => 'Yalniz bu temsilci (kullanici ID)'],
        ]];
    }

    /** cagri-raporu.php > cagriKapsam ile aynı kural (alt birimler dahil değil) */
    public static function kapsam(McpCagri $c): array
    {
        if ($c->yonetici()) {
            return ['1=1', []];
        }
        if (!empty($c->yetki['can_view_birim'])) {
            $birim = (int)($c->db()->fetchOne("SELECT kullanici_birim_id FROM Kullanicilar WHERE kullanici_id = ?", [$c->kullaniciId()])['kullanici_birim_id'] ?? 0);
            return ['c.SantralCagrilari_Kullanici_id IN (SELECT kullanici_id FROM Kullanicilar WHERE kullanici_birim_id = ?)', [$birim]];
        }
        return ['c.SantralCagrilari_Kullanici_id = ?', [$c->kullaniciId()]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $bas = substr(self::tarihCoz($arg['baslangic'] ?? null) ?? date('Y-m-d'), 0, 10);
        $bit = substr(self::tarihCoz($arg['bitis'] ?? null) ?? $bas, 0, 10);
        if ($bit < $bas) {
            throw new InvalidArgumentException('bitis, baslangictan once olamaz.');
        }

        [$kapsam, $p] = self::kapsam($c);
        $w = [$kapsam, 'c.Durum = 1'];
        DigiturkMcpYardimci::tarihAraligi($w, $p, 'c.SantralCagrilari_BaslangicTarihi', $bas, $bit);
        if (in_array($arg['yon'] ?? '', ['giden', 'gelen'], true)) {
            $w[] = 'c.SantralCagrilari_Yon = ?';
            $p[] = $arg['yon'];
        }
        if (!empty($arg['temsilci_id'])) {
            $w[] = 'c.SantralCagrilari_Kullanici_id = ?';
            $p[] = (int)$arg['temsilci_id'];
        }

        $satirlar = $c->db()->fetchAll(
            "SELECT x.*, ISNULL(NULLIF(LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))), ''), N'(temsilci yok)') AS temsilci,
                    kb.KullaniciBirim_Adi AS birim
             FROM (
                 SELECT c.SantralCagrilari_Kullanici_id AS temsilci_id, COUNT(*) AS toplam,
                        SUM(CASE WHEN c.SantralCagrilari_Yon = 'giden' THEN 1 ELSE 0 END) AS giden,
                        SUM(CASE WHEN c.SantralCagrilari_Yon = 'giden' AND c.SantralCagrilari_Cevaplandi = 1 THEN 1 ELSE 0 END) AS giden_cevaplanan,
                        SUM(CASE WHEN c.SantralCagrilari_Yon = 'gelen' THEN 1 ELSE 0 END) AS gelen,
                        SUM(CASE WHEN c.SantralCagrilari_Yon = 'gelen' AND c.SantralCagrilari_Cevaplandi = 1 THEN 1 ELSE 0 END) AS gelen_cevaplanan,
                        SUM(c.SantralCagrilari_KonusmaSn) AS konusma_sn,
                        SUM(CASE WHEN c.SantralCagrilari_Cevaplandi = 1 THEN c.SantralCagrilari_KonusmaSn ELSE 0 END) AS cevapli_konusma_sn
                 FROM SantralCagrilari c WHERE " . implode(' AND ', $w) . "
                 GROUP BY c.SantralCagrilari_Kullanici_id
             ) x
             LEFT JOIN Kullanicilar k ON k.kullanici_id = x.temsilci_id
             LEFT JOIN KullaniciBirim kb ON kb.KullaniciBirim_id = k.kullanici_birim_id
             ORDER BY x.toplam DESC",
            $p
        ) ?: [];

        $alanlar = ['toplam', 'giden', 'giden_cevaplanan', 'gelen', 'gelen_cevaplanan', 'konusma_sn', 'cevapli_konusma_sn'];
        $ozet = array_fill_keys($alanlar, 0);
        $bitir = static function (array $s): array {
            $cevap = $s['giden_cevaplanan'] + $s['gelen_cevaplanan'];
            $s['ort_konusma_sn'] = $cevap ? (int)round($s['cevapli_konusma_sn'] / $cevap) : 0;
            unset($s['cevapli_konusma_sn']);
            return $s;
        };
        $temsilciler = [];
        foreach ($satirlar as $s) {
            foreach ($alanlar as $a) {
                $s[$a] = (int)$s[$a];
                $ozet[$a] += $s[$a];
            }
            $temsilciler[] = $bitir($s);
        }

        return ['baslangic' => $bas, 'bitis' => $bit, 'ozet' => $bitir($ozet), 'temsilciler' => $temsilciler];
    }
}

class McpHakedisOzet extends McpArac
{
    public function ad(): string
    {
        return 'hakedis_ozet';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'yil'         => ['type' => 'integer', 'description' => 'Donem yili. Verilmezse icinde bulunulan donem'],
            'ay'          => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'description' => 'Donem ayi (varsayilan aralik: ayin 4u - sonraki ayin 3u)'],
            'birim_id'    => ['type' => 'integer', 'description' => 'Birim (alt birimleriyle)'],
            'alt_bayi_id' => ['type' => 'integer'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        if (empty($arg['yil']) !== empty($arg['ay'])) {
            throw new InvalidArgumentException('yil ve ay birlikte verilmeli.');
        }
        $donem = strtotime('-3 days');
        $k = DigiturkMcpYardimci::kapsam($c);

        // Sayfanın açılış filtresi: outlet AKTIF, süreç Tamamlandı
        $h = hakedisHesapla([
            'yil'     => (int)($arg['yil'] ?? date('Y', $donem)),
            'ay'      => [(int)($arg['ay'] ?? date('n', $donem))],
            'birim'   => (int)($arg['birim_id'] ?? 0),
            'altbayi' => (int)($arg['alt_bayi_id'] ?? 0),
            'outlet'  => 'AKTIF',
            'satis'   => 'Tamamlandı',
        ], $c->db(), $k['birimKisitli'], $k['izinliBirimler']);
        if (!$h['success']) {
            throw new InvalidArgumentException((string)$h['message']);
        }

        $bayiler = [];
        $adet = 0;
        $tutar = 0.0;
        foreach ($h['data'] as $s) {
            $adet += $s['toplam'];
            $tutar += $s['hakedis'];
            $kampanyalar = [];
            foreach ($s['kampanyalar'] as $ad => $kmp) {
                $kampanyalar[] = ['kampanya' => $ad, 'adet' => $kmp['adet'], 'birim_tutar' => $kmp['birimTutar'], 'hakedis' => round($kmp['hakedis'], 2)];
            }
            $bayiler[] = [
                'birim'               => $s['birim'],
                'alt_bayi_id'         => $s['id'],
                'bayi'                => $s['bayiEtiket'],
                'adet'                => $s['toplam'],
                'kademe'              => $s['kademeAd'],
                'hakedis'             => round($s['hakedis'], 2),
                'ucret_tanimi_eksik'  => $s['eksik'],
                'kampanyasi_tanimsiz' => $s['tanimsizAdet'],
                'kampanyalar'         => $kampanyalar,
            ];
        }

        return [
            'donem'          => $h['donemler'][0] ?? null,
            'toplam_adet'    => $adet,
            'toplam_hakedis' => round($tutar, 2),
            'para_birimi'    => 'TRY',
            'not'            => 'Ucret tanimi eksik veya kampanyasi tanimsiz kayitlar tutara dahil degildir.',
            'bayiler'        => $bayiler,
        ];
    }
}
