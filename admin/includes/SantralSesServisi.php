<?php
/**
 * Santral ses dosyaları (anons / bekleme müziği)
 *
 * Panel: SantralSesDosyalari + orijinal dosya storage/santral-ses/<id>.<uzantı> (web'den erişilemez,
 *        dinleme sayfa aksiyonu üzerinden yetkiyle).
 * Santral: santral.ornekyazilim.com/ses.php (HMAC imzalı; anahtar = santral 'kayit' kanalının Sifre'si,
 *        adres = kanal Ayarlar.ses_url, yoksa kayit.php'nin yanındaki ses.php).
 *   yukle : dosya gelen kutusuna düşer → root görevi (ses-isle) sox ile 8 kHz mono wav'a çevirir:
 *           /etc/asterisk/sesler/ses-<id>.wav (anons) + /etc/asterisk/sesler/moh/ses-<id>/ (müzik sınıfı ses-<id>)
 *   durum : işlenme sonucu (hazir / hata / bekliyor / yok) + süre
 *   sil   : santraldeki kopyayı kaldırır
 * İmza: hmac_sha256("<islem>|<id veya id listesi>|<sha256 veya ->|<ts>", anahtar), ts ±300 sn.
 */

require_once __DIR__ . '/SantralKayit.php';

final class SantralSesServisi
{
    public const UZANTILAR = ['mp3', 'wav'];
    public const MAKS_BOYUT = 20 * 1024 * 1024;
    /** Asterisk container içindeki yol (santral /opt/santral/asterisk/conf/sesler) */
    private const SANTRAL_DIZIN = '/etc/asterisk/sesler';

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /** Playback / periodic_announce için dosya yolu (uzantısız) */
    public static function anonsYolu(int $id): string
    {
        return self::SANTRAL_DIZIN . '/ses-' . $id;
    }

    /** Bekleme müziği sınıfı (musiconhold) */
    public static function mohSinifi(int $id): string
    {
        return 'ses-' . $id;
    }

    public static function depoDizin(): string
    {
        $d = dirname(__DIR__, 2) . '/storage/santral-ses';
        if (!is_dir($d)) @mkdir($d, 0775, true);
        return $d;
    }

    public static function yerelYol(int $id, string $uzanti): string
    {
        return self::depoDizin() . '/' . $id . '.' . $uzanti;
    }

    /** Santral bağlantısı: [url, anahtar] ya da null */
    private function baglanti(): ?array
    {
        $k = SantralKayit::kanal($this->db);
        if (!$k) return null;
        $url = (string)($k['ayarlar']['ses_url'] ?? preg_replace('#/[^/]*$#', '/ses.php', (string)$k['url']));
        return [$url, (string)$k['anahtar']];
    }

    private function istek(string $islem, string $anahtarAlan, string $sha, array $alanlar): array
    {
        $b = $this->baglanti();
        if (!$b) return ['success' => false, 'message' => 'Santral kayıt kanalı tanımlı değil.'];
        [$url, $anahtar] = $b;
        $ts = time();
        $alanlar += ['islem' => $islem, 'ts' => $ts,
                     'imza' => hash_hmac('sha256', "{$islem}|{$anahtarAlan}|{$sha}|{$ts}", $anahtar)];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $alanlar, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120,
        ]);
        $govde = curl_exec($ch);
        $kod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hata = curl_error($ch);
        curl_close($ch);
        if ($govde === false) return ['success' => false, 'message' => 'Santrale ulaşılamadı: ' . $hata];
        $j = json_decode((string)$govde, true);
        if (!is_array($j)) return ['success' => false, 'message' => "Santral yanıtı okunamadı (HTTP $kod)."];
        return $j;
    }

    private function durumYaz(int $id, string $durum, ?string $hata, ?float $sure = null): void
    {
        $this->db->execute("
            UPDATE SantralSesDosyalari SET SantralSesDosyalari_SenkDurum = ?, SantralSesDosyalari_SenkHata = ?,
                   SantralSesDosyalari_SureSn = COALESCE(?, SantralSesDosyalari_SureSn), SantralSesDosyalari_SonSenkTarihi = GETDATE()
            WHERE SantralSesDosyalari_id = ?
        ", [$durum, $hata !== null ? mb_substr($hata, 0, 500) : null, $sure, $id]);
    }

    /** Dosyayı santrale gönderir; dönüştürme santralde arka planda yapılır (durum 'bekliyor') */
    public function gonder(int $id): array
    {
        $s = $this->db->fetchOne("SELECT * FROM SantralSesDosyalari WHERE SantralSesDosyalari_id = ?", [$id]);
        if (!$s) return ['success' => false, 'message' => 'Ses bulunamadı.'];
        $yol = self::yerelYol($id, $s['SantralSesDosyalari_Uzanti']);
        if (!is_file($yol)) { $this->durumYaz($id, 'hata', 'Panelde dosya yok.'); return ['success' => false, 'message' => 'Panelde dosya yok.']; }
        $sha = (string)$s['SantralSesDosyalari_Sha256'];
        $r = $this->istek('yukle', (string)$id, $sha, [
            'id' => $id, 'sha' => $sha,
            'dosya' => new CURLFile($yol, 'application/octet-stream', 'ses-' . $id . '.' . $s['SantralSesDosyalari_Uzanti']),
        ]);
        if (!empty($r['success'])) {
            $this->durumYaz($id, 'bekliyor', null);
            return ['success' => true, 'message' => 'Santrale gönderildi, dönüştürülüyor.'];
        }
        $this->durumYaz($id, 'hata', (string)($r['message'] ?? 'Gönderilemedi.'));
        return ['success' => false, 'message' => (string)($r['message'] ?? 'Gönderilemedi.')];
    }

    /**
     * Santraldeki işlenme sonucunu sorar ve DB'ye yazar. Hazır olan sesi kullanan grupların id'lerini döner
     * (çağıran grupları yeniden senkronlar: ses hazır olmadan gruba yazılmaz).
     * @return int[] yeniden senkronlanacak grup id'leri
     */
    public function durumGuncelle(?array $idler = null): array
    {
        if ($idler === null) {
            $idler = array_map('intval', array_column($this->db->fetchAll(
                "SELECT SantralSesDosyalari_id AS id FROM SantralSesDosyalari WHERE Durum = 1 AND SantralSesDosyalari_SenkDurum = 'bekliyor'"), 'id'));
        }
        $idler = array_values(array_unique(array_filter(array_map('intval', $idler))));
        if (!$idler) return [];
        $liste = implode(',', $idler);
        $r = $this->istek('durum', $liste, '-', ['ids' => $liste]);
        if (empty($r['success']) || !is_array($r['sonuc'] ?? null)) return [];

        $hazirOlan = [];
        foreach ($idler as $id) {
            $s = $r['sonuc'][(string)$id] ?? null;
            if (!$s) continue;
            $durum = (string)($s['durum'] ?? '');
            if ($durum === 'hazir') {
                $this->durumYaz($id, 'hazir', null, isset($s['sure']) ? (float)$s['sure'] : null);
                $hazirOlan[] = $id;
            } elseif ($durum === 'hata') {
                $this->durumYaz($id, 'hata', (string)($s['hata'] ?? 'Dönüştürülemedi.'));
            } elseif ($durum === 'yok') {
                $this->durumYaz($id, 'hata', 'Santralde bulunamadı, yeniden gönderin.');
            }
        }
        if (!$hazirOlan) return [];
        $yer = implode(',', array_fill(0, count($hazirOlan), '?'));
        return array_map('intval', array_column($this->db->fetchAll("
            SELECT SantralGelenGruplari_id AS id FROM SantralGelenGruplari
            WHERE SantralGelenGruplari_KarsilamaSes_ID IN ($yer) OR SantralGelenGruplari_BeklemeSes_ID IN ($yer)
               OR SantralGelenGruplari_PeriyodikSes_ID IN ($yer) OR SantralGelenGruplari_KimseYokSes_ID IN ($yer)
        ", array_merge($hazirOlan, $hazirOlan, $hazirOlan, $hazirOlan)), 'id'));
    }

    /** Santraldeki kopyayı kaldırır */
    public function santraldenSil(int $id): array
    {
        return $this->istek('sil', (string)$id, '-', ['id' => $id]);
    }

    /** Grupta kullanılabilir mi: yalnız santralde hazır olan ses (aksi halde Asterisk dosyayı bulamaz) */
    public function hazirMi(?int $id): bool
    {
        if (!$id) return false;
        $r = $this->db->fetchOne("SELECT 1 AS v FROM SantralSesDosyalari WHERE SantralSesDosyalari_id = ? AND Durum = 1 AND SantralSesDosyalari_SenkDurum = 'hazir'", [$id]);
        return (bool)$r;
    }
}
