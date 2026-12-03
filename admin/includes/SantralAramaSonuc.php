<?php
/**
 * Santral arama sonucu kodları (cevaplanmayan aramalar)
 *
 * Kodlar panel telefonunun (admin/assets/js/santral-telefon.js → aramaSonucKodu) SIP yanıtından
 * ürettiği sistem kodlarıdır; hangi kodun hangi iletişim durumunu seçtireceği DB'den yönetilir:
 * BasvuruIletisimDurum.BasvuruIletisimDurum_AramaSonuclari (virgüllü kod listesi),
 * basvuru-durum-yonetimi > İletişim Durumları sekmesi.
 *
 * Cevaplanan aramada otomatik kayıt yok: temsilci telefon penceresinde durum + not seçer.
 */

final class SantralAramaSonuc
{
    /** kod => [etiket, SIP karşılığı] */
    public const KODLAR = [
        'mesgul'   => ['Meşgul',                         '486 / 600'],
        'cevapsiz' => ['Cevap vermedi / kapalı / kapsama dışı', '480 / 408'],
        'reddetti' => ['Reddetti',                       '603'],
        'gecersiz' => ['Numara geçersiz',                '404 / 484 / 604'],
        // Gelen çağrı açılmadı: çaldı-kapandı, temsilci Mola/Dispo'dayken reddedildi
        'gelen_cevapsiz' => ['Cevapsız gelen çağrı',     'gelen'],
    ];

    /**
     * Cevaplanan çağrı başka dahiliye aktarıldı (panel telefonu, kör aktarma). Cevaplanmayan kodlardan
     * değildir (KODLAR'da yok, iletişim durumuyla eşlenmez); Sonuc dolu olduğu için aktaranda Dispo istenmez.
     */
    public const AKTARILDI = 'aktarildi';

    public static function gecerliMi(string $kod): bool
    {
        return isset(self::KODLAR[$kod]);
    }

    public static function etiket(string $kod): string
    {
        if ($kod === self::AKTARILDI) return 'Aktarıldı';
        return self::KODLAR[$kod][0] ?? $kod;
    }

    /** Virgüllü DB değerini geçerli kod dizisine çevirir */
    public static function listeyeCevir(?string $deger): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', (string)$deger)),
            fn($k) => self::gecerliMi($k)
        ));
    }

    /** Kod için eşleşen aktif iletişim durumu (yoksa null) */
    public static function durumBul($db, string $kod): ?array
    {
        if (!self::gecerliMi($kod)) return null;
        return $db->fetchOne("
            SELECT TOP 1 BasvuruIletisimDurum_id AS id, BasvuruIletisimDurum_Mesaj AS ad
            FROM BasvuruIletisimDurum
            WHERE Durum = 1 AND ',' + REPLACE(ISNULL(BasvuruIletisimDurum_AramaSonuclari, ''), ' ', '') + ',' LIKE ?
            ORDER BY BasvuruIletisimDurum_id
        ", ['%,' . $kod . ',%']) ?: null;
    }
}
