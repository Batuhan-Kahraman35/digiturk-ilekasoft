<?php
/**
 * Santral ses kaydı dinleme: yetki + imzalı süreli bağlantı.
 *
 * Kayıt dosyaları santral sunucusunda kalır; panel yalnız santral.ornekyazilim.com/kayit.php için
 * HMAC imzalı, süreli bağlantı üretir (dosya panelden geçmez). Bkz. admin/api/santral-kayit.php.
 *
 * Yapılandırma: santral entegrasyonunun Instance = 'kayit' kanalı
 *   Host     : https://santral.ornekyazilim.com/kayit.php
 *   Sifre    : imza anahtarı (santral sunucusundaki private/santral-kayit.key ile aynı)
 *   Ayarlar  : {"dinleyen_departmanlar":[21],"gecerlilik_sn":300}
 *
 * Yetki (KVKK): admin tüm kayıtları; dinleyen_departmanlar'daki kullanıcı (Takım Lideri) yalnız kendi
 * birimindeki temsilcilerin çağrılarını (temsilcisi olmayan, kimsenin açmadığı çağrı herkese açık).
 * Temsilci kendi kaydını dinleyemez.
 */

final class SantralKayit
{
    private const ADMIN_DEPARTMAN = 1;
    private static ?array $kanal = null;
    private static array $birim = [];

    /** Kayıt kanalı; tanımlı değilse null (dinleme düğmesi gösterilmez) */
    public static function kanal(Database $db): ?array
    {
        if (self::$kanal === null) {
            self::$kanal = $db->fetchOne("
                SELECT TOP 1 k.EntegrasyonKanallari_Host AS url, k.EntegrasyonKanallari_Sifre AS anahtar,
                       k.EntegrasyonKanallari_Ayarlar AS ayarlar
                FROM EntegrasyonKanallari k
                INNER JOIN Entegrasyonlar e ON e.Entegrasyonlar_id = k.EntegrasyonKanallari_Entegrasyon_id
                WHERE e.Entegrasyonlar_Tip = N'santral' AND k.EntegrasyonKanallari_Instance = N'kayit'
                  AND k.Durum = 1 AND e.Durum = 1
                ORDER BY k.EntegrasyonKanallari_id
            ") ?: [];
            if (self::$kanal) {
                $a = json_decode((string)self::$kanal['ayarlar'], true);
                self::$kanal['ayarlar'] = is_array($a) ? $a : [];
                if (strlen((string)self::$kanal['anahtar']) < 32 || !self::$kanal['url']) self::$kanal = [];
            }
        }
        return self::$kanal ?: null;
    }

    private static function birim(Database $db, int $kid): ?int
    {
        if (!array_key_exists($kid, self::$birim)) {
            $r = $db->fetchOne("SELECT kullanici_birim_id FROM Kullanicilar WHERE kullanici_id = ?", [$kid]);
            self::$birim[$kid] = $r && $r['kullanici_birim_id'] !== null ? (int)$r['kullanici_birim_id'] : null;
        }
        return self::$birim[$kid];
    }

    /** Bu kullanıcı, $temsilciKid'in çağrı kaydını dinleyebilir mi */
    public static function dinleyebilirMi(Database $db, int $kid, int $departmanId, ?int $temsilciKid): bool
    {
        $k = self::kanal($db);
        if (!$k) return false;
        if ($departmanId === self::ADMIN_DEPARTMAN) return true;
        $izinli = array_map('intval', (array)($k['ayarlar']['dinleyen_departmanlar'] ?? [21]));
        if (!in_array($departmanId, $izinli, true)) return false;
        if (!$temsilciKid) return true;
        if ($temsilciKid === $kid) return false; // kendi kaydı da yalnız liderin/adminin kararıyla dinlenir
        $b = self::birim($db, $kid);
        return $b !== null && $b === self::birim($db, $temsilciKid);
    }

    /** Dosya için süreli imzalı bağlantı (YYYY/MM/GG/uniqueid.wav) */
    public static function imzaliUrl(Database $db, string $dosya): ?string
    {
        $k = self::kanal($db);
        // eski: YYYY/MM/GG/<uniqueid>.wav · yeni: YYYY/MM/GG/YYYYMMDD-HHMMSS_<arayan>_<aranan>_<uniqueid>.wav
        // (gece Opus'a çevrilse de DB'deki ad .wav kalır; kayit.php .opus'u bulur)
        if (!$k || !preg_match('#^\d{4}/\d{2}/\d{2}/(\d{8}-\d{6}_\d*_\d*_)?\d+\.\d+\.wav$#', $dosya)) return null;
        $e = time() + max(60, min(900, (int)($k['ayarlar']['gecerlilik_sn'] ?? 300)));
        $s = hash_hmac('sha256', $dosya . '|' . $e, (string)$k['anahtar']);
        return $k['url'] . '?' . http_build_query(['f' => $dosya, 'e' => $e, 's' => $s]);
    }
}
