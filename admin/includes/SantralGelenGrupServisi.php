<?php
/**
 * Gelen Arama Grupları (ACD) → santral kuyrukları
 *
 * Panel (MSSQL)                      Santral (MariaDB realtime)
 *   SantralGelenGruplari        →     queues          (name = 'grup-<id>')
 *   SantralGelenGrupUyeleri     →     queue_members   (interface = 'PJSIP/<dahili>')
 *     birim satırı: o birimdeki aktif, dahilisi olan tüm personel (yeni gelen gece eşitlemesinde eklenir)
 *     personel satırı: tek personel; ikisi birden eşleşirse düşük öncelik (penalty) geçerli
 *   SantralGelenGrupHatlari     →     (3. aşama) hat → kuyruk eşlemesi, dialplan
 *
 * Kuyrukta bekletme: temsilci durumu SantralTemsilciDurumlari_KuyrukBeklet = 1 olan bir duruma geçince
 * tüm kuyruklarda paused = 1 (kuyruk ona çağrı vermez); Hazır'a dönünce 0. Durumu hiç açılmamış / çevrimdışı
 * temsilci de duraklatılır. Santrale ulaşılamazsa durum değişikliği engellenmez (hata log'a yazılır).
 */

require_once __DIR__ . '/SantralDahiliServisi.php';

final class SantralGelenGrupServisi
{
    /** Asterisk strateji kodu → ekranda gösterilen ad */
    public const STRATEJILER = [
        'leastrecent' => 'En uzun süredir çağrı almayan',
        'fewestcalls' => 'En az çağrı alan',
        'ringall'     => 'Hepsi aynı anda çalsın',
        'rrmemory'    => 'Sırayla (dönüşümlü)',
        'random'      => 'Rastgele',
    ];
    /** Müsait üye yoksa çağrı kuyruğa girmesin / kuyruktaki çağrı çıksın (dialplan "kimse yok" akışı) */
    private const BOS_KOSUL = 'paused,unavailable,invalid';

    private Database $db;
    private SantralDahiliServisi $dahili;
    private ?PDO $pdo = null;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->dahili = new SantralDahiliServisi($this->db);
    }

    public static function kuyrukAdi(int $grupId): string
    {
        return 'grup-' . $grupId;
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= $this->dahili->santralPdo();
    }

    /**
     * Grubun çözülmüş üyeleri: aktif, dahilisi olan personel.
     * @return array<int, array{kid:int, dahili:string, ad:string, oncelik:int, kaynak:string, birim:?string}>
     */
    public function uyeler(int $grupId): array
    {
        $satirlar = $this->db->fetchAll("
            SELECT k.kullanici_id AS kid, d.SantralDahilileri_DahiliNo AS dahili,
                   LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS ad,
                   u.SantralGelenGrupUyeleri_Oncelik AS oncelik,
                   CASE WHEN u.SantralGelenGrupUyeleri_Kullanici_id IS NOT NULL THEN 'personel' ELSE 'birim' END AS kaynak,
                   b.KullaniciBirim_Adi AS birim
            FROM SantralGelenGrupUyeleri u
            INNER JOIN Kullanicilar k
                    ON k.kullanici_id = u.SantralGelenGrupUyeleri_Kullanici_id
                    OR (u.SantralGelenGrupUyeleri_Birim_id IS NOT NULL AND k.kullanici_birim_id = u.SantralGelenGrupUyeleri_Birim_id)
            INNER JOIN SantralDahilileri d ON d.SantralDahilileri_Kullanici_id = k.kullanici_id AND d.Durum = 1
            LEFT JOIN KullaniciBirim b ON b.KullaniciBirim_id = k.kullanici_birim_id
            WHERE u.SantralGelenGrupUyeleri_Grup_id = ? AND u.Durum = 1 AND k.kullanici_durum = 1
            ORDER BY ad
        ", [$grupId]);
        $uyeler = [];
        foreach ($satirlar as $s) {
            $kid = (int)$s['kid'];
            if (!isset($uyeler[$kid]) || (int)$s['oncelik'] < $uyeler[$kid]['oncelik']) {
                $uyeler[$kid] = ['kid' => $kid, 'dahili' => (string)$s['dahili'], 'ad' => $s['ad'],
                                 'oncelik' => (int)$s['oncelik'], 'kaynak' => $s['kaynak'], 'birim' => $s['birim']];
            }
        }
        return $uyeler;
    }

    /** Temsilci şu an kuyrukta bekletilmeli mi (durumu yok / kuyrukta beklet açık durum) */
    private function bekletilmeli(int $kid): bool
    {
        $r = $this->db->fetchOne("
            SELECT t.SantralTemsilciDurumlari_KuyrukBeklet AS beklet
            FROM SantralTemsilciDurumGecmisi g
            INNER JOIN SantralTemsilciDurumlari t ON t.SantralTemsilciDurumlari_id = g.SantralTemsilciDurumGecmisi_Durum_ID
            WHERE g.SantralTemsilciDurumGecmisi_Kullanici_id = ? AND g.SantralTemsilciDurumGecmisi_Bitis IS NULL
        ", [$kid]);
        return !$r || (int)$r['beklet'] === 1;
    }

    /**
     * Grubu santrale yazar: queues satırı + queue_members (fazlalar silinir). Pasif grup santralden kaldırılır.
     * @return array success, message, uye
     */
    public function senkron(int $grupId, int $islemYapan = 1): array
    {
        $g = $this->db->fetchOne("SELECT * FROM SantralGelenGruplari WHERE SantralGelenGruplari_id = ?", [$grupId]);
        if (!$g) return ['success' => false, 'message' => 'Grup bulunamadı.', 'uye' => 0];
        $ad = self::kuyrukAdi($grupId);
        $uyeler = (int)$g['Durum'] === 1 ? $this->uyeler($grupId) : [];

        try {
            $pdo = $this->pdo();
            $pdo->beginTransaction();
            if ((int)$g['Durum'] !== 1) {
                $pdo->prepare("DELETE FROM queue_members WHERE queue_name = ?")->execute([$ad]);
                $pdo->prepare("DELETE FROM queues WHERE name = ?")->execute([$ad]);
            } else {
                $pdo->prepare("
                    INSERT INTO queues (name, strategy, timeout, retry, wrapuptime, maxlen, joinempty, leavewhenempty,
                                        ringinuse, announce_holdtime, musiconhold, setinterfacevar, setqueuevar)
                    VALUES (?, ?, ?, ?, ?, 0, ?, ?, 'no', 'no', ?, 'yes', 'yes')
                    ON DUPLICATE KEY UPDATE strategy = VALUES(strategy), timeout = VALUES(timeout), retry = VALUES(retry),
                        wrapuptime = VALUES(wrapuptime), joinempty = VALUES(joinempty), leavewhenempty = VALUES(leavewhenempty),
                        ringinuse = 'no', musiconhold = VALUES(musiconhold), setinterfacevar = 'yes', setqueuevar = 'yes'
                ")->execute([
                    $ad, $g['SantralGelenGruplari_Strateji'], (int)$g['SantralGelenGruplari_CalmaSn'],
                    (int)$g['SantralGelenGruplari_TekrarSn'], (int)$g['SantralGelenGruplari_ToparlanmaSn'],
                    self::BOS_KOSUL, self::BOS_KOSUL, $g['SantralGelenGruplari_BeklemeMuzigi'] ?: 'default',
                ]);

                $arayuzler = [];
                $ekle = $pdo->prepare("
                    INSERT INTO queue_members (queue_name, interface, membername, state_interface, penalty, paused, reason_paused, ringinuse)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'no')
                    ON DUPLICATE KEY UPDATE membername = VALUES(membername), state_interface = VALUES(state_interface),
                        penalty = VALUES(penalty), paused = VALUES(paused), reason_paused = VALUES(reason_paused)
                ");
                foreach ($uyeler as $u) {
                    $arayuz = 'PJSIP/' . $u['dahili'];
                    $arayuzler[] = $arayuz;
                    $beklet = $this->bekletilmeli($u['kid']);
                    $uyeAd = trim(preg_replace('/["<>]/u', '', $u['ad'])) ?: $u['dahili'];
                    $ekle->execute([$ad, $arayuz, $uyeAd, $arayuz, $u['oncelik'], $beklet ? 1 : 0, $beklet ? 'panel' : null]);
                }
                if ($arayuzler) {
                    $yer = implode(',', array_fill(0, count($arayuzler), '?'));
                    $pdo->prepare("DELETE FROM queue_members WHERE queue_name = ? AND interface NOT IN ($yer)")->execute(array_merge([$ad], $arayuzler));
                } else {
                    $pdo->prepare("DELETE FROM queue_members WHERE queue_name = ?")->execute([$ad]);
                }
            }
            $pdo->commit();
            $this->durumYaz($grupId, null, $islemYapan);
            return ['success' => true, 'message' => (int)$g['Durum'] === 1 ? count($uyeler) . ' üye santrale yazıldı.' : 'Pasif grup santralden kaldırıldı.', 'uye' => count($uyeler)];
        } catch (Throwable $e) {
            if ($this->pdo && $this->pdo->inTransaction()) $this->pdo->rollBack();
            $hata = mb_substr('Santral: ' . $e->getMessage(), 0, 500);
            error_log("[SantralGelenGrup] grup={$grupId} {$hata}");
            $this->durumYaz($grupId, $hata, $islemYapan);
            return ['success' => false, 'message' => $hata, 'uye' => count($uyeler)];
        }
    }

    private function durumYaz(int $grupId, ?string $hata, int $islemYapan): void
    {
        $this->db->execute("
            UPDATE SantralGelenGruplari SET SantralGelenGruplari_SonSenkTarihi = GETDATE(), SantralGelenGruplari_SenkHata = ?
            WHERE SantralGelenGruplari_id = ?
        ", [$hata, $grupId]);
    }

    /** Tüm gruplar + santralde panelde karşılığı kalmamış grup-* kuyruklarının silinmesi (gece eşitlemesi) */
    public function tumunuSenkronEt(int $islemYapan = 1): array
    {
        $s = ['grup' => 0, 'uye' => 0, 'silinen' => 0, 'hatalar' => []];
        $gruplar = $this->db->fetchAll("SELECT SantralGelenGruplari_id AS id, Durum FROM SantralGelenGruplari");
        $aktif = [];
        foreach ($gruplar as $g) {
            $r = $this->senkron((int)$g['id'], $islemYapan);
            if (!$r['success']) { $s['hatalar'][] = "grup {$g['id']}: {$r['message']}"; continue; }
            if ((int)$g['Durum'] === 1) { $s['grup']++; $s['uye'] += $r['uye']; $aktif[] = self::kuyrukAdi((int)$g['id']); }
        }
        try {
            $santralde = $this->pdo()->query("SELECT name FROM queues WHERE name LIKE 'grup-%'")->fetchAll(PDO::FETCH_COLUMN);
            foreach (array_diff($santralde, $aktif) as $yetim) {
                $this->pdo()->prepare("DELETE FROM queue_members WHERE queue_name = ?")->execute([$yetim]);
                $this->pdo()->prepare("DELETE FROM queues WHERE name = ?")->execute([$yetim]);
                $s['silinen']++;
            }
        } catch (Throwable $e) {
            $s['hatalar'][] = 'yetim kuyruk: ' . $e->getMessage();
        }
        return $s;
    }

    /**
     * Temsilci durumu değişince tüm kuyruklarda duraklat / aç (SantralTemsilciDurum::gec çağırır).
     * Santral hatası durum değişikliğini engellemez.
     */
    public function duraklat(int $kid, bool $bekle, string $neden = 'panel'): void
    {
        try {
            $d = $this->db->fetchOne("SELECT SantralDahilileri_DahiliNo AS no FROM SantralDahilileri WHERE SantralDahilileri_Kullanici_id = ? AND Durum = 1", [$kid]);
            if (!$d) return;
            $this->pdo()->prepare("UPDATE queue_members SET paused = ?, reason_paused = ? WHERE interface = ?")
                ->execute([$bekle ? 1 : 0, $bekle ? mb_substr($neden, 0, 80) : null, 'PJSIP/' . $d['no']]);
        } catch (Throwable $e) {
            error_log("[SantralGelenGrup] duraklat kid={$kid}: " . $e->getMessage());
        }
    }

    /** Santraldeki kuyruk üyeliklerinin anlık durumu: interface => paused (sayfadaki üye listesi için) */
    public function santralUyeDurumu(int $grupId): array
    {
        try {
            $st = $this->pdo()->prepare("SELECT interface, paused FROM queue_members WHERE queue_name = ?");
            $st->execute([self::kuyrukAdi($grupId)]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['interface']] = (int)$r['paused'];
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}
