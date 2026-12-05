<?php
/**
 * Gelen Arama Grupları (ACD) → santral kuyrukları
 *
 * Panel (MSSQL)                      Santral (MariaDB realtime)
 *   SantralGelenGruplari        →     queues          (name = 'grup-<id>')
 *   SantralGelenGrupUyeleri     →     queue_members   (interface = 'PJSIP/<dahili>')
 *     birim satırı: o birimdeki aktif, dahilisi olan tüm personel (yeni gelen gece eşitlemesinde eklenir);
 *       SantralGelenGrupDepartmanlari doluysa yalnız o departmanlardakiler (boşsa tüm departmanlar)
 *     personel satırı: tek personel; ikisi birden eşleşirse düşük öncelik (penalty) geçerli
 *     SantralGelenGruplari_HatBirimi = 1: birim satırları yok sayılır, birim kaynağı grubun hatlarının
 *       o an geçerli teslim birimidir (KullaniciBirimYetkileri_VoIPHesap_id). voip-hesaplari'nda teslim / iade
 *       grubu anında yeniden yazar (hatGruplariniSenkronEt), ileri tarihli teslimi gece eşitlemesi yakalar.
 *   SantralGelenGrupHatlari     →     gelen_yonlendirme (did = '90XXXXXXXXXX' → kuyruk, maks_bekleme)
 *     dialplan [gelen-yonlendir] REALTIME_FIELD ile okur; eşleme yoksa çağrı 'pilot' kuyruğuna düşer.
 *     kimse_yok_anons kolonuna panel dokunmaz (4. aşama: ses dosyaları).
 *   Test: dahiliden 8 + iki haneli grup no (grup 1 → 801) doğrudan kuyruğa girer.
 *
 * Kuyrukta bekletme: temsilci durumu SantralTemsilciDurumlari_KuyrukBeklet = 1 olan bir duruma geçince
 * tüm kuyruklarda paused = 1 (kuyruk ona çağrı vermez); Hazır'a dönünce 0. Durumu hiç açılmamış / çevrimdışı
 * temsilci de duraklatılır. Santrale ulaşılamazsa durum değişikliği engellenmez (hata log'a yazılır).
 */

require_once __DIR__ . '/SantralDahiliServisi.php';
require_once __DIR__ . '/SantralSesServisi.php';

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
    private SantralSesServisi $ses;
    /** @var array<string, string[]> santral tablo → kolonlar (4. aşama kolonları yokken eski davranış) */
    private array $kolonlar = [];

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->dahili = new SantralDahiliServisi($this->db);
        $this->ses = new SantralSesServisi($this->db);
    }

    private function kolonVar(string $tablo, string $kolon): bool
    {
        if (!isset($this->kolonlar[$tablo])) {
            try {
                $this->kolonlar[$tablo] = $this->pdo()->query("SHOW COLUMNS FROM `$tablo`")->fetchAll(PDO::FETCH_COLUMN);
            } catch (Throwable $e) {
                $this->kolonlar[$tablo] = [];
            }
        }
        return in_array($kolon, $this->kolonlar[$tablo], true);
    }

    /** SantralGelenGruplari_HatBirimi kolonu var mı (şema değişikliği uygulanmadan kod çalışsın) */
    public function hatBirimiDestekli(): bool
    {
        static $var = null;
        if ($var === null) {
            $r = $this->db->fetchOne("SELECT COL_LENGTH('dbo.SantralGelenGruplari', 'SantralGelenGruplari_HatBirimi') AS n");
            $var = !empty($r['n']);
        }
        return $var;
    }

    /** Grup "üyeler hattın teslim birimi" modunda mı */
    public function hatBirimiAcik(int $grupId): bool
    {
        if (!$this->hatBirimiDestekli()) return false;
        $r = $this->db->fetchOne("SELECT SantralGelenGruplari_HatBirimi AS h FROM SantralGelenGruplari WHERE SantralGelenGruplari_id = ?", [$grupId]);
        return !empty($r['h']);
    }

    /**
     * Grubun hatlarının o an geçerli teslim birimleri.
     * @return array<int, string> birim_id => birim adı
     */
    public function hatBirimleri(int $grupId): array
    {
        $r = [];
        foreach ($this->db->fetchAll("
            SELECT DISTINCT b.KullaniciBirim_id AS id, b.KullaniciBirim_Adi AS ad
            FROM SantralGelenGrupHatlari h
            INNER JOIN KullaniciBirimYetkileri kby ON kby.KullaniciBirimYetkileri_VoIPHesap_id = h.SantralGelenGrupHatlari_VoIPHesaplar_id
                   AND kby.Durum = 1
                   AND (kby.KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR kby.KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
                   AND (kby.KullaniciBirimYetkileri_BitisTarihi     IS NULL OR kby.KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())
                   AND kby.KullaniciBirimYetkileri_Kullanici_id IS NULL   -- personel teslimi birim kaynağı değildir
            INNER JOIN KullaniciBirim b ON b.KullaniciBirim_id = kby.KullaniciBirimYetkileri_Birim_id
            WHERE h.SantralGelenGrupHatlari_Grup_id = ? AND h.Durum = 1
        ", [$grupId]) as $s) $r[(int)$s['id']] = $s['ad'];
        return $r;
    }

    /**
     * Hat başka birime teslim edildi / iade alındı: hattın bağlı olduğu "hat birimi" modundaki grupları santrale yeniden yazar.
     * @return array{grup:int, mesaj:string[]}
     */
    public function hatGruplariniSenkronEt(int $voipHesapId, int $islemYapan = 1): array
    {
        if (!$this->hatBirimiDestekli()) return ['grup' => 0, 'mesaj' => []];
        $gruplar = $this->db->fetchAll("
            SELECT g.SantralGelenGruplari_id AS id, g.SantralGelenGruplari_Ad AS ad
            FROM SantralGelenGrupHatlari h
            INNER JOIN SantralGelenGruplari g ON g.SantralGelenGruplari_id = h.SantralGelenGrupHatlari_Grup_id
            WHERE h.SantralGelenGrupHatlari_VoIPHesaplar_id = ? AND h.Durum = 1 AND g.SantralGelenGruplari_HatBirimi = 1
        ", [$voipHesapId]);
        $mesaj = [];
        foreach ($gruplar as $g) {
            $s = $this->senkron((int)$g['id'], $islemYapan);
            $mesaj[] = "\"{$g['ad']}\" grubu: " . ($s['success'] ? $s['message'] : 'santrale yazılamadı (' . $s['message'] . ')');
        }
        return ['grup' => count($gruplar), 'mesaj' => $mesaj];
    }

    /** Grubun santralde kullanılacak ses ayarları (yalnız santralde hazır olan sesler) */
    private function sesAyarlari(array $g): array
    {
        $id = fn(string $k) => isset($g[$k]) && $g[$k] !== null ? (int)$g[$k] : null;
        $karsilama = $id('SantralGelenGruplari_KarsilamaSes_ID');
        $bekleme   = $id('SantralGelenGruplari_BeklemeSes_ID');
        $periyodik = $id('SantralGelenGruplari_PeriyodikSes_ID');
        $kimseYok  = $id('SantralGelenGruplari_KimseYokSes_ID');
        $hazir = fn(?int $s) => $s && $this->ses->hazirMi($s);
        return [
            'karsilama' => $hazir($karsilama) ? SantralSesServisi::anonsYolu($karsilama) : null,
            'moh'       => $hazir($bekleme) ? SantralSesServisi::mohSinifi($bekleme) : (($g['SantralGelenGruplari_BeklemeMuzigi'] ?? '') ?: 'default'),
            'periyodik' => $hazir($periyodik) ? SantralSesServisi::anonsYolu($periyodik) : null,
            'periyodik_sn' => $hazir($periyodik) ? max(15, min(600, (int)($g['SantralGelenGruplari_PeriyodikSn'] ?? 0) ?: 30)) : 0,
            'kimse_yok' => $hazir($kimseYok) ? SantralSesServisi::anonsYolu($kimseYok) : null,
        ];
    }

    public static function kuyrukAdi(int $grupId): string
    {
        return 'grup-' . $grupId;
    }

    /** Dahiliden kuyruğu doğrudan deneme numarası (dialplan personel: _8XX) */
    public static function testNo(int $grupId): ?string
    {
        return $grupId > 0 && $grupId < 100 ? '8' . str_pad((string)$grupId, 2, '0', STR_PAD_LEFT) : null;
    }

    /** Hat numarasını santral DID biçimine çevirir: 90XXXXXXXXXX */
    public static function did(?string $no): ?string
    {
        $d = preg_replace('/\D/', '', (string)$no);
        if (strlen($d) === 11 && $d[0] === '0') $d = '9' . $d;
        elseif (strlen($d) === 10) $d = '90' . $d;
        return preg_match('/^90\d{10}$/', $d) ? $d : null;
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= $this->dahili->santralPdo();
    }

    /**
     * Grubun çözülmüş üyeleri: aktif, dahilisi olan personel.
     * @return array<int, array{kid:int, dahili:string, ad:string, oncelik:int, kaynak:string, birim:?string, departman:?string}>
     */
    public function uyeler(int $grupId): array
    {
        // Üye kaynakları: tanımlı personel + (hat birimi modunda) hatların teslim birimi, değilse tanımlı birimler
        $hatBirimi = $this->hatBirimiAcik($grupId) ? 1 : 0;
        $satirlar = $this->db->fetchAll("
            WITH Kaynak AS (
                SELECT u.SantralGelenGrupUyeleri_Kullanici_id AS KullaniciId, u.SantralGelenGrupUyeleri_Birim_id AS BirimId,
                       ISNULL(u.SantralGelenGrupUyeleri_Oncelik, 0) AS Oncelik,
                       CASE WHEN u.SantralGelenGrupUyeleri_Kullanici_id IS NOT NULL THEN 'personel' ELSE 'birim' END AS Tur
                FROM SantralGelenGrupUyeleri u
                WHERE u.SantralGelenGrupUyeleri_Grup_id = ? AND u.Durum = 1
                  AND (u.SantralGelenGrupUyeleri_Kullanici_id IS NOT NULL OR ? = 0)
                UNION
                -- Personele teslim edilen hat yalnız o personeli, birime teslim edilen hat birimi ekler
                SELECT kby.KullaniciBirimYetkileri_Kullanici_id,
                       CASE WHEN kby.KullaniciBirimYetkileri_Kullanici_id IS NULL THEN kby.KullaniciBirimYetkileri_Birim_id END, 0, 'hat'
                FROM SantralGelenGrupHatlari h
                INNER JOIN KullaniciBirimYetkileri kby ON kby.KullaniciBirimYetkileri_VoIPHesap_id = h.SantralGelenGrupHatlari_VoIPHesaplar_id
                       AND kby.Durum = 1
                       AND (kby.KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR kby.KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
                       AND (kby.KullaniciBirimYetkileri_BitisTarihi     IS NULL OR kby.KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())
                WHERE h.SantralGelenGrupHatlari_Grup_id = ? AND h.Durum = 1 AND ? = 1
            )
            SELECT k.kullanici_id AS kid, d.SantralDahilileri_DahiliNo AS dahili,
                   LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS ad,
                   u.Oncelik AS oncelik, u.Tur AS kaynak,
                   b.KullaniciBirim_Adi AS birim, dp.departman_adi AS departman
            FROM Kaynak u
            INNER JOIN Kullanicilar k
                    ON k.kullanici_id = u.KullaniciId
                    OR (u.BirimId IS NOT NULL AND k.kullanici_birim_id = u.BirimId)
            INNER JOIN SantralDahilileri d ON d.SantralDahilileri_Kullanici_id = k.kullanici_id AND d.Durum = 1
            LEFT JOIN KullaniciBirim b ON b.KullaniciBirim_id = k.kullanici_birim_id
            LEFT JOIN Kullanici_Departmanlar dp ON dp.departman_id = k.kullanici_departman_id
            WHERE k.kullanici_durum = 1
              -- departman filtresi yalnız birimden gelenlere: tek tek eklenen personel her zaman girer, filtre boşsa tüm departmanlar
              AND (u.KullaniciId IS NOT NULL
                   OR NOT EXISTS (SELECT 1 FROM SantralGelenGrupDepartmanlari gd WHERE gd.SantralGelenGrupDepartmanlari_Grup_id = ? AND gd.Durum = 1)
                   OR k.kullanici_departman_id IN (SELECT gd.SantralGelenGrupDepartmanlari_Departman_id FROM SantralGelenGrupDepartmanlari gd
                                                   WHERE gd.SantralGelenGrupDepartmanlari_Grup_id = ? AND gd.Durum = 1))
            ORDER BY ad
        ", [$grupId, $hatBirimi, $grupId, $hatBirimi, $grupId, $grupId]);
        $uyeler = [];
        foreach ($satirlar as $s) {
            $kid = (int)$s['kid'];
            if (!isset($uyeler[$kid]) || (int)$s['oncelik'] < $uyeler[$kid]['oncelik']) {
                $uyeler[$kid] = ['kid' => $kid, 'dahili' => (string)$s['dahili'], 'ad' => $s['ad'],
                                 'oncelik' => (int)$s['oncelik'], 'kaynak' => $s['kaynak'], 'birim' => $s['birim'], 'departman' => $s['departman']];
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
        $ses = $this->sesAyarlari($g);

        try {
            $pdo = $this->pdo();
            $pdo->beginTransaction();
            if ((int)$g['Durum'] !== 1) {
                $pdo->prepare("DELETE FROM queue_members WHERE queue_name = ?")->execute([$ad]);
                $pdo->prepare("DELETE FROM queues WHERE name = ?")->execute([$ad]);
            } else {
                $kolon = ['name', 'strategy', 'timeout', 'retry', 'wrapuptime', 'maxlen', 'joinempty', 'leavewhenempty',
                          'ringinuse', 'announce_holdtime', 'musiconhold', 'setinterfacevar', 'setqueuevar'];
                $deger = [$ad, $g['SantralGelenGruplari_Strateji'], (int)$g['SantralGelenGruplari_CalmaSn'],
                          (int)$g['SantralGelenGruplari_TekrarSn'], (int)$g['SantralGelenGruplari_ToparlanmaSn'], 0,
                          self::BOS_KOSUL, self::BOS_KOSUL, 'no', 'no', $ses['moh'], 'yes', 'yes'];
                if ($this->kolonVar('queues', 'periodic_announce')) {
                    $kolon[] = 'periodic_announce';           $deger[] = $ses['periyodik'];
                    $kolon[] = 'periodic_announce_frequency'; $deger[] = $ses['periyodik_sn'];
                }
                $guncelle = implode(', ', array_map(fn($k) => "$k = VALUES($k)", array_slice($kolon, 1)));
                $pdo->prepare("INSERT INTO queues (" . implode(', ', $kolon) . ") VALUES (" . implode(',', array_fill(0, count($kolon), '?')) . ")
                               ON DUPLICATE KEY UPDATE $guncelle")->execute($deger);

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
            $hat = $this->hatEsle($grupId, (int)$g['Durum'] === 1, (int)$g['SantralGelenGruplari_MaksBeklemeSn'], $ses);
            $this->durumYaz($grupId, $hat['hata'], $islemYapan);
            $mesaj = (int)$g['Durum'] === 1 ? count($uyeler) . ' üye, ' . $hat['n'] . ' hat santrale yazıldı.' : 'Pasif grup santralden kaldırıldı.';
            if ($hat['hata']) $mesaj .= ' ' . $hat['hata'];
            return ['success' => true, 'message' => $mesaj, 'uye' => count($uyeler)];
        } catch (Throwable $e) {
            if ($this->pdo && $this->pdo->inTransaction()) $this->pdo->rollBack();
            $hata = mb_substr('Santral: ' . $e->getMessage(), 0, 500);
            error_log("[SantralGelenGrup] grup={$grupId} {$hata}");
            $this->durumYaz($grupId, $hata, $islemYapan);
            return ['success' => false, 'message' => $hata, 'uye' => count($uyeler)];
        }
    }

    /**
     * Grubun hatlarını santral gelen_yonlendirme tablosuna yazar (kuyruk yazımından ayrı: hata kuyruğu bozmaz).
     * Test numarası (8XX) da aynı tabloya yazılır: test çağrısı gerçek hatla aynı akıştan geçer.
     * @return array{n:int, hata:?string}  n = gerçek hat sayısı
     */
    private function hatEsle(int $grupId, bool $aktif, int $maksBekleme, array $ses = []): array
    {
        $ad = self::kuyrukAdi($grupId);
        $didler = [];
        if ($aktif) {
            foreach ($this->db->fetchAll("
                SELECT v.VoIPHesaplar_TelefonNo AS no
                FROM SantralGelenGrupHatlari h
                INNER JOIN VoIPHesaplar v ON v.VoIPHesaplar_id = h.SantralGelenGrupHatlari_VoIPHesaplar_id AND v.Durum = 1
                WHERE h.SantralGelenGrupHatlari_Grup_id = ? AND h.Durum = 1
            ", [$grupId]) as $r) {
                if ($d = self::did($r['no'])) $didler[$d] = true;
            }
        }
        $hatSayisi = count($didler);
        if ($aktif && ($t = self::testNo($grupId))) $didler[$t] = true;
        $didler = array_map('strval', array_keys($didler));
        try {
            $pdo = $this->pdo();
            $pdo->beginTransaction();
            if ($didler) {
                $yer = implode(',', array_fill(0, count($didler), '?'));
                $pdo->prepare("DELETE FROM gelen_yonlendirme WHERE kuyruk = ? AND did NOT IN ($yer)")->execute(array_merge([$ad], $didler));
                $kolon = ['did', 'kuyruk', 'maks_bekleme', 'kimse_yok_anons'];
                if ($this->kolonVar('gelen_yonlendirme', 'karsilama_anons')) $kolon[] = 'karsilama_anons';
                $guncelle = implode(', ', array_map(fn($k) => "$k = VALUES($k)", array_slice($kolon, 1)));
                $yaz = $pdo->prepare("INSERT INTO gelen_yonlendirme (" . implode(', ', $kolon) . ") VALUES (" . implode(',', array_fill(0, count($kolon), '?')) . ")
                                      ON DUPLICATE KEY UPDATE $guncelle");
                foreach ($didler as $d) {
                    $v = [$d, $ad, max(10, $maksBekleme), $ses['kimse_yok'] ?? null];
                    if (count($kolon) === 5) $v[] = $ses['karsilama'] ?? null;
                    $yaz->execute($v);
                }
            } else {
                $pdo->prepare("DELETE FROM gelen_yonlendirme WHERE kuyruk = ?")->execute([$ad]);
            }
            $pdo->commit();
            return ['n' => $hatSayisi, 'hata' => null];
        } catch (Throwable $e) {
            if ($this->pdo && $this->pdo->inTransaction()) $this->pdo->rollBack();
            $hata = mb_substr('Hat eşlemesi yazılamadı: ' . $e->getMessage(), 0, 500);
            error_log("[SantralGelenGrup] grup={$grupId} {$hata}");
            return ['n' => 0, 'hata' => $hata];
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
        try {
            if ($aktif) {
                $yer = implode(',', array_fill(0, count($aktif), '?'));
                $st = $this->pdo()->prepare("DELETE FROM gelen_yonlendirme WHERE kuyruk LIKE 'grup-%' AND kuyruk NOT IN ($yer)");
                $st->execute($aktif);
            } else {
                $st = $this->pdo()->prepare("DELETE FROM gelen_yonlendirme WHERE kuyruk LIKE 'grup-%'");
                $st->execute();
            }
            $s['silinen'] += $st->rowCount();
        } catch (Throwable $e) {
            $s['hatalar'][] = 'yetim hat eşlemesi: ' . $e->getMessage();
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

    /**
     * Canlı kuyruk özeti (santral queue_log, bugün): grup kuyruğu => bekleyen, en uzun bekleme, görüşmede,
     * müsait üye, bugün gelen / cevaplanan / kaçan, ortalama bekleme. queue_log yoksa null.
     */
    public function canli(): ?array
    {
        try {
            $st = $this->pdo()->prepare("
                SELECT time, callid, queuename, event, data1, data3 FROM queue_log
                WHERE time >= ? AND queuename LIKE 'grup-%' ORDER BY time, id
            ");
            $st->execute([date('Y-m-d 00:00:00')]);
            $olaylar = $st->fetchAll(PDO::FETCH_ASSOC);
            $uyeler = $this->pdo()->query("
                SELECT queue_name, SUM(paused = 0) AS acik, COUNT(*) AS toplam FROM queue_members
                WHERE queue_name LIKE 'grup-%' GROUP BY queue_name
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
        $kacan = ['ABANDON', 'EXITWITHTIMEOUT', 'EXITEMPTY', 'EXITWITHKEY'];
        $q = [];
        $bos = fn() => ['bekleyen' => 0, 'en_uzun_sn' => 0, 'gorusmede' => 0, 'musait' => 0, 'uye' => 0,
                        'gelen' => 0, 'cevaplanan' => 0, 'kacan' => 0, 'ort_bekleme_sn' => 0, '_bekleme' => [], '_cagri' => []];
        foreach ($olaylar as $o) {
            $k = $o['queuename'];
            $q[$k] ??= $bos();
            $c = &$q[$k]['_cagri'][$o['callid']];
            $c ??= ['giris' => null, 'durum' => null];
            switch ($o['event']) {
                case 'ENTERQUEUE': $q[$k]['gelen']++; $c['giris'] = strtotime($o['time']); $c['durum'] = 'bekliyor'; break;
                case 'CONNECT':    $q[$k]['cevaplanan']++; $q[$k]['_bekleme'][] = (int)$o['data1']; $c['durum'] = 'gorusmede'; break;
                case 'COMPLETECALLER': case 'COMPLETEAGENT': case 'TRANSFER': case 'BLINDTRANSFER': case 'ATTENDEDTRANSFER':
                    $c['durum'] = 'bitti'; break;
                default:
                    if (in_array($o['event'], $kacan, true)) { $q[$k]['kacan']++; $c['durum'] = 'bitti'; }
            }
            unset($c);
        }
        $simdi = time();
        foreach ($q as &$s) {
            foreach ($s['_cagri'] as $c) {
                // gün içinde kapanış olayı yazılmamış çok eski kayıt: 2 saatten eskiyse sayılmaz
                if ($c['durum'] === 'bekliyor' && $c['giris'] && $simdi - $c['giris'] < 7200) {
                    $s['bekleyen']++; $s['en_uzun_sn'] = max($s['en_uzun_sn'], $simdi - $c['giris']);
                } elseif ($c['durum'] === 'gorusmede' && $c['giris'] && $simdi - $c['giris'] < 14400) {
                    $s['gorusmede']++;
                }
            }
            $s['ort_bekleme_sn'] = $s['_bekleme'] ? (int)round(array_sum($s['_bekleme']) / count($s['_bekleme'])) : 0;
            unset($s['_bekleme'], $s['_cagri']);
        }
        unset($s);
        foreach ($uyeler as $u) {
            $q[$u['queue_name']] ??= $bos();
            unset($q[$u['queue_name']]['_bekleme'], $q[$u['queue_name']]['_cagri']);
            $q[$u['queue_name']]['musait'] = (int)$u['acik'];
            $q[$u['queue_name']]['uye'] = (int)$u['toplam'];
        }
        return $q;
    }

    /**
     * Kuyruk raporu (santral queue_log, [bas, bit) aralığı). Dahiliden test çağrıları (8XX: arayan 1-4 hane) sayılmaz.
     * gruplar: kuyruk => gelen, cevaplanan, kapatti (arayan kapattı), sure_doldu, kimse_yok, sl20 (20 sn içinde cevap),
     *          ort_bekleme / en_uzun (sn), ort_kapatma (kapatanın beklediği)
     * temsilciler: [ad (queue_log: PJSIP/<dahili>), baglanan, acmadi (çaldı açmadı), ort_konusma (sn)
     * JOINEMPTY: Asterisk kendisi yazmaz (müsait üye yokken çağrı kuyruğa hiç girmez); dialplan gelen-yonlendir QueueLog() ile yazar.
 * queue_log okunamazsa null.
     */
    public function kuyrukRaporu(string $bas, string $bit): ?array
    {
        $testHaric = "callid NOT IN (SELECT callid FROM queue_log WHERE event IN ('ENTERQUEUE', 'JOINEMPTY') AND time >= ? AND time < ? AND data2 REGEXP '^[0-9]{1,4}$')";
        try {
            $st = $this->pdo()->prepare("
                SELECT queuename AS kuyruk,
                       SUM(event IN ('ENTERQUEUE', 'JOINEMPTY')) AS gelen,
                       SUM(event = 'CONNECT') AS cevaplanan,
                       SUM(event = 'ABANDON') AS kapatti,
                       SUM(event = 'EXITWITHTIMEOUT') AS sure_doldu,
                       SUM(event IN ('EXITEMPTY', 'EXITWITHKEY', 'JOINEMPTY')) AS kimse_yok,
                       SUM(event = 'CONNECT' AND CAST(data1 AS UNSIGNED) <= 20) AS sl20,
                       ROUND(AVG(CASE WHEN event = 'CONNECT' THEN CAST(data1 AS UNSIGNED) END)) AS ort_bekleme,
                       MAX(CASE WHEN event = 'CONNECT' THEN CAST(data1 AS UNSIGNED)
                                WHEN event IN ('ABANDON', 'EXITWITHTIMEOUT', 'EXITEMPTY', 'EXITWITHKEY') THEN CAST(data3 AS UNSIGNED) END) AS en_uzun,
                       ROUND(AVG(CASE WHEN event = 'ABANDON' THEN CAST(data3 AS UNSIGNED) END)) AS ort_kapatma
                FROM queue_log
                WHERE time >= ? AND time < ? AND queuename LIKE 'grup-%' AND $testHaric
                GROUP BY queuename
            ");
            $st->execute([$bas, $bit, $bas, $bit]);
            $gruplar = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = $r['kuyruk']; unset($r['kuyruk']);
                $gruplar[$k] = ['kuyruk' => $k] + array_map(fn($v) => $v === null ? null : (int)$v, $r);
            }

            $st = $this->pdo()->prepare("
                SELECT agent AS ad,
                       SUM(event = 'CONNECT') AS baglanan,
                       SUM(event = 'RINGNOANSWER') AS acmadi,
                       ROUND(AVG(CASE WHEN event IN ('COMPLETECALLER', 'COMPLETEAGENT') THEN CAST(data2 AS UNSIGNED) END)) AS ort_konusma
                FROM queue_log
                WHERE time >= ? AND time < ? AND queuename LIKE 'grup-%' AND agent NOT IN ('', 'NONE') AND $testHaric
                GROUP BY agent
                HAVING baglanan > 0 OR acmadi > 0
                ORDER BY baglanan DESC, acmadi DESC
            ");
            $st->execute([$bas, $bit, $bas, $bit]);
            $temsilciler = array_map(fn($r) => ['ad' => $r['ad'], 'baglanan' => (int)$r['baglanan'], 'acmadi' => (int)$r['acmadi'],
                                                 'ort_konusma' => $r['ort_konusma'] === null ? null : (int)$r['ort_konusma']], $st->fetchAll(PDO::FETCH_ASSOC));
            return ['gruplar' => $gruplar, 'temsilciler' => $temsilciler];
        } catch (Throwable $e) {
            error_log('[SantralGelenGrup] kuyrukRaporu: ' . $e->getMessage());
            return null;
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
