<?php
/**
 * Digiturk MCP araçları için ortak yardımcılar (satır kapsamı, maskeleme, filtre)
 */

require_once __DIR__ . '/../GorunurlukYetki.php';

final class DigiturkMcpYardimci
{
    /** Sayfa yetkisine göre kapsam: birimKisitli, kendiKisitli, izinliBirimler, kullaniciId */
    public static function kapsam(McpCagri $c): array
    {
        return gorunurlukKisitiHesapla($c->db(), $c->yetki, $c->kullaniciId());
    }

    /**
     * Başvuru (alias t) görünürlük koşulu → [sql, params]
     * Kural basvuru-yonetimi.php ile aynıdır (basvuruBirimKisitWhere + kendiKisitli); orada değişirse burada da değişmeli.
     */
    public static function basvuruKapsami(McpCagri $c): array
    {
        $k = self::kapsam($c);
        $w = ['1=1'];
        $p = [];

        if ($k['birimKisitli']) {
            if (!$k['izinliBirimler']) {
                return ['1=0', []];
            }
            // Sayfadaki EXISTS'lerin küme bazlı (IN) karşılığı: alt sorgular satır başına değil bir kez çalışır
            $birimler = implode(',', array_map('intval', $k['izinliBirimler']));
            $yetki = static fn(string $kolon) => "SELECT kby.KullaniciBirimYetkileri_{$kolon} FROM KullaniciBirimYetkileri kby
                WHERE kby.KullaniciBirimYetkileri_Birim_id IN ($birimler) AND kby.Durum = 1
                  AND kby.KullaniciBirimYetkileri_{$kolon} IS NOT NULL
                  AND (kby.KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR kby.KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
                  AND (kby.KullaniciBirimYetkileri_BitisTarihi     IS NULL OR kby.KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())";
            $w[] = "(
                t.CallCenterApiLead_ID IN ({$yetki('ApiLead_id')})
                OR t.AltBayiPersonel_ID IN ({$yetki('Personel_id')})
                OR t.AltBayiPersonel_ID IN (SELECT pp.DigiturkAltBayiPersonel_Id FROM DigiturkAltBayiPersonel pp
                                            WHERE pp.DigiturkAltBayiPersonel_AltBayiId IN ({$yetki('AltBayi_id')}))
                OR t.ReklamLeadFormlari_ID IN (SELECT f.ReklamLeadFormlari_id FROM ReklamLeadFormlari f
                                               WHERE f.ReklamLeadFormlari_Sayfa_id IN ({$yetki('ReklamSayfa_id')}))
                OR (t.AltBayiPersonel_ID IS NULL AND t.CallCenterApiLead_ID IS NULL AND t.ReklamLeadFormlari_ID IS NULL
                    AND t.OlusturanKullanici IN (SELECT kuc.kullanici_id FROM kullanicilar kuc WHERE kuc.kullanici_birim_id IN ($birimler)))
            )";
        }
        if ($k['kendiKisitli']) {
            $w[] = '(t.OlusturanKullanici = ? OR t.Basvurular_AtananKullanici_ID = ?)';
            array_push($p, $k['kullaniciId'], $k['kullaniciId']);
        }
        return [implode(' AND ', $w), $p];
    }

    /** Tarih aralığı: bitiş yalnız günse gün dahil. $w ve $p'ye ekler. */
    public static function tarihAraligi(array &$w, array &$p, string $kolon, ?string $bas, ?string $bit): void
    {
        if ($bas !== null) {
            $w[] = "$kolon >= CONVERT(DATETIME, ?, 120)";
            $p[] = strlen($bas) === 10 ? $bas . ' 00:00:00' : $bas;
        }
        if ($bit !== null) {
            if (strlen($bit) === 10) {
                $w[] = "$kolon < DATEADD(DAY, 1, CONVERT(DATETIME, ?, 120))";
                $p[] = $bit . ' 00:00:00';
            } else {
                $w[] = "$kolon <= CONVERT(DATETIME, ?, 120)";
                $p[] = $bit;
            }
        }
    }

    /** Durum adı veya ID → eşleşen ID listesi; eşleşme yoksa geçerli adlarla hata */
    public static function durumIdleri(McpCagri $c, string $tablo, string $deger): array
    {
        if (!in_array($tablo, ['BasvuruDurum', 'BasvuruSurecDurum', 'BasvuruIletisimDurum'], true)) {
            throw new LogicException('Gecersiz durum tablosu');
        }
        $tum = $c->db()->fetchAll("SELECT {$tablo}_id AS id, {$tablo}_Mesaj AS ad FROM {$tablo} ORDER BY {$tablo}_id") ?: [];
        $sade = static fn(string $s) => strtr(mb_strtolower(strtr($s, ['İ' => 'i', 'I' => 'i']), 'UTF-8'),
            ['ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c']);
        $aranan = $sade(trim($deger));

        $tam = array_filter($tum, static fn($r) => ctype_digit($aranan) ? (int)$r['id'] === (int)$aranan : $sade(trim((string)$r['ad'])) === $aranan);
        $bulunan = $tam ?: (ctype_digit($aranan) ? [] : array_filter($tum, static fn($r) => str_contains($sade((string)$r['ad']), $aranan)));
        if (!$bulunan) {
            throw new InvalidArgumentException("Durum bulunamadi: {$deger}. Gecerli durumlar: "
                . implode(', ', array_unique(array_map(static fn($r) => trim((string)$r['ad']), $tum))));
        }
        return array_values(array_map(static fn($r) => (int)$r['id'], $bulunan));
    }

    /** Son 4 hane açık: ********2667 */
    public static function telMaskele(?string $tel): ?string
    {
        $t = preg_replace('/\D/', '', (string)$tel);
        return $t === '' ? null : str_repeat('*', max(0, strlen($t) - 4)) . substr($t, -4);
    }

    /** a***@alan.com */
    public static function epostaMaskele(?string $eposta): ?string
    {
        $e = trim((string)$eposta);
        return $e === '' ? null : preg_replace('/^(.).*@/u', '$1***@', $e);
    }

    /** Serbest metindeki telefon / TC / IBAN gibi uzun numaraları ve e-postaları maskeler */
    public static function metinMaskele(?string $metin): ?string
    {
        $m = trim((string)$metin);
        if ($m === '') {
            return null;
        }
        $m = preg_replace('/([^\s@:])[^\s@:]*@([^\s@]+\.[^\s@]+)/u', '$1***@$2', $m);
        return preg_replace_callback('/\d(?:[\s().-]?\d){8,}/', static fn($x) => self::telMaskele($x[0]), $m);
    }

    public static function panelLinki(McpCagri $c, string $yol): string
    {
        return $c->baglam->tabanUrl() . '/admin/' . ltrim($yol, '/');
    }
}
