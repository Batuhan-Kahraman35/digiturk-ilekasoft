<?php
/**
 * Santral Dahili Servisi
 *
 * Her aktif personele otomatik santral dahilisi (WebRTC) açar ve santral (Asterisk realtime,
 * MariaDB) tablolarıyla senkron tutar.
 *
 * - Dahili no  : dahili_baz + kullanici_id (Ayarlar JSON, varsayılan 1000 → kullanici_id 45 = 1045)
 * - Şifre      : panel üretir, personel görmez; her panel girişinde yenilenir (girisSifreYenile)
 * - Bağlantı   : Entegrasyonlar_Tip = 'santral' kaydının aktif kanalı (Host/Port/Kullanici/Sifre/Instance)
 * - Panel tablo: dbo.SantralDahilileri
 * - Santral    : ps_endpoints / ps_auths / ps_aors (+ pasifte queue_members temizliği)
 *
 * Santral erişilemezse personel işlemi engellenmez; hata SantralDahilileri_SenkHata'ya yazılır.
 */

require_once __DIR__ . '/../db.php';

class SantralDahiliServisi
{
    private Database $db;
    private ?PDO $santral = null;
    private ?array $kanal = null;

    /** Santral endpoint şablonu (WebRTC dahili) */
    private const ENDPOINT_SABLON = [
        'transport'               => 'transport-wss',
        'context'                 => 'personel',
        'disallow'                => 'all',
        'allow'                   => 'alaw,ulaw',
        'direct_media'            => 'no',
        'rtp_symmetric'           => 'yes',
        'force_rport'             => 'yes',
        'rewrite_contact'         => 'yes',
        'dtmf_mode'               => 'rfc4733',
        'device_state_busy_at'    => 1,
        'language'                => 'en',
        'webrtc'                  => 'yes',
        'dtls_auto_generate_cert' => 'yes',
    ];

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    // ─── Ayarlar / bağlantı ───────────────────────────────────────────────────

    /** Santral entegrasyon kanalı (yoksa null) */
    public function kanal(): ?array
    {
        if ($this->kanal === null) {
            $this->kanal = $this->db->fetchOne("
                SELECT TOP 1 k.EntegrasyonKanallari_id, k.EntegrasyonKanallari_Host, k.EntegrasyonKanallari_Port,
                       k.EntegrasyonKanallari_Kullanici, k.EntegrasyonKanallari_Sifre,
                       k.EntegrasyonKanallari_Instance, k.EntegrasyonKanallari_Ayarlar
                FROM EntegrasyonKanallari k
                INNER JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id
                WHERE e.Entegrasyonlar_Tip = N'santral' AND k.Durum = 1 AND e.Durum = 1
                ORDER BY k.EntegrasyonKanallari_id
            ") ?: [];
        }
        return $this->kanal ?: null;
    }

    /** Kanal Ayarlar JSON'u (wss, sip_domain, dahili_baz) */
    public function ayarlar(): array
    {
        $k = $this->kanal();
        $a = $k ? json_decode((string)($k['EntegrasyonKanallari_Ayarlar'] ?? ''), true) : null;
        return is_array($a) ? $a : [];
    }

    public function dahiliNo(int $kullaniciId): string
    {
        return (string)((int)($this->ayarlar()['dahili_baz'] ?? 1000) + $kullaniciId);
    }

    /** Santral MariaDB bağlantısı (santral_kullanici: cdr / queues okuma) — CDR eşitlemesi kullanır */
    public function santralPdo(): PDO
    {
        return $this->santralBaglan();
    }

    private function santralBaglan(): PDO
    {
        if ($this->santral) return $this->santral;

        $k = $this->kanal();
        if (!$k) {
            throw new Exception('Santral entegrasyonu tanımlı değil (Entegrasyonlar_Tip = santral).');
        }
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $k['EntegrasyonKanallari_Host'],
            (int)$k['EntegrasyonKanallari_Port'],
            $k['EntegrasyonKanallari_Instance']
        );
        $this->santral = new PDO($dsn, $k['EntegrasyonKanallari_Kullanici'], $k['EntegrasyonKanallari_Sifre'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        return $this->santral;
    }

    // ─── Dahili kaydı ─────────────────────────────────────────────────────────

    public function kayit(int $kullaniciId): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM dbo.SantralDahilileri WHERE SantralDahilileri_Kullanici_id = ?",
            [$kullaniciId]
        ) ?: null;
    }

    private static function sifreUret(int $uzunluk = 24): string
    {
        $harf = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $s = '';
        for ($i = 0; $i < $uzunluk; $i++) {
            $s .= $harf[random_int(0, strlen($harf) - 1)];
        }
        return $s;
    }

    /**
     * Personelin dahilisini santralle eşitler.
     * Aktif personel → dahili açılır/güncellenir; pasif → santralden kaldırılır.
     *
     * @param bool $sifreYenile Şifreyi yeniden üret (giriş / "Şifreyi yenile")
     * @return array ['success'=>bool, 'dahili'=>string|null, 'message'=>string]
     */
    public function senkron(int $kullaniciId, int $islemYapan = 1, bool $sifreYenile = false): array
    {
        // Panel tarafı hatası da (tablo/bağlantı) çağıranı (personel kaydı, giriş) bozmamalı
        try {
            return $this->senkronIc($kullaniciId, $islemYapan, $sifreYenile);
        } catch (Throwable $e) {
            error_log("[SantralDahili] kullanici={$kullaniciId} " . $e->getMessage());
            return ['success' => false, 'dahili' => null, 'message' => 'Santral senkronu: ' . $e->getMessage()];
        }
    }

    private function senkronIc(int $kullaniciId, int $islemYapan, bool $sifreYenile): array
    {
        $personel = $this->db->fetchOne(
            "SELECT kullanici_id, kullanici_ad, kullanici_soyad, kullanici_durum FROM kullanicilar WHERE kullanici_id = ?",
            [$kullaniciId]
        );
        if (!$personel) {
            return ['success' => false, 'dahili' => null, 'message' => 'Personel bulunamadı.'];
        }

        $aktif  = (int)($personel['kullanici_durum'] ?? 0) === 1;
        $dahili = $this->dahiliNo($kullaniciId);
        $kayit  = $this->kayit($kullaniciId);

        // Pasif ve hiç dahilisi olmamış personel: yapılacak bir şey yok
        if (!$aktif && !$kayit) {
            return ['success' => true, 'dahili' => null, 'message' => 'Pasif personel, dahili yok.'];
        }

        // Panel kaydı: yoksa aç, gerekirse şifre yenile
        if (!$kayit) {
            $this->db->insert('dbo.SantralDahilileri', [
                'SantralDahilileri_Kullanici_id' => $kullaniciId,
                'SantralDahilileri_DahiliNo'     => $dahili,
                'SantralDahilileri_Sifre'        => self::sifreUret(),
                'OlusturanKullanici'             => $islemYapan,
                'OlusturmaTarihi'                => date('Y-m-d H:i:s'),
                'Durum'                          => 1,
            ]);
        } elseif ($sifreYenile || ($aktif && (int)$kayit['Durum'] !== 1)) {
            $this->db->update('dbo.SantralDahilileri', [
                'SantralDahilileri_Sifre' => self::sifreUret(),
                'GuncelleyenKullanici'    => $islemYapan,
                'GuncellemeTarihi'        => date('Y-m-d H:i:s'),
            ], ['SantralDahilileri_Kullanici_id' => $kullaniciId]);
        }
        $kayit = $this->kayit($kullaniciId);

        try {
            if ($aktif) {
                $this->santralYaz($dahili, $kayit['SantralDahilileri_Sifre'], trim($personel['kullanici_ad'] . ' ' . $personel['kullanici_soyad']));
                $mesaj = "Dahili {$dahili} santrale işlendi.";
            } else {
                $this->santralSil($dahili);
                $mesaj = "Dahili {$dahili} santralden kaldırıldı.";
            }
            $this->durumYaz($kullaniciId, $aktif ? 1 : 0, null, $islemYapan);
            return ['success' => true, 'dahili' => $dahili, 'message' => $mesaj];
        } catch (Throwable $e) {
            $hata = mb_substr('Santral: ' . $e->getMessage(), 0, 500);
            error_log("[SantralDahili] kullanici={$kullaniciId} {$hata}");
            $this->durumYaz($kullaniciId, $aktif ? 1 : 0, $hata, $islemYapan, false);
            return ['success' => false, 'dahili' => $dahili, 'message' => $hata];
        }
    }

    /** Panel girişinde çağrılır: şifreyi yeniler (önceki cihazın kaydı düşer). */
    public function girisSifreYenile(int $kullaniciId): array
    {
        return $this->senkron($kullaniciId, $kullaniciId, true);
    }

    private function durumYaz(int $kullaniciId, int $durum, ?string $hata, int $islemYapan, bool $senkOldu = true): void
    {
        $veri = [
            'SantralDahilileri_SenkHata' => $hata,
            'Durum'                      => $durum,
            'GuncelleyenKullanici'       => $islemYapan,
            'GuncellemeTarihi'           => date('Y-m-d H:i:s'),
        ];
        if ($senkOldu) {
            $veri['SantralDahilileri_SonSenkTarihi'] = date('Y-m-d H:i:s');
        }
        $this->db->update('dbo.SantralDahilileri', $veri, ['SantralDahilileri_Kullanici_id' => $kullaniciId]);
    }

    // ─── Santral (MariaDB) yazımı ─────────────────────────────────────────────

    private function santralYaz(string $dahili, string $sifre, string $adSoyad): void
    {
        $pdo = $this->santralBaglan();
        // Caller ID içinde tırnak/köşeli parantez kullanılamaz
        $ad = trim(preg_replace('/["<>]/u', '', $adSoyad)) ?: $dahili;

        $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO ps_aors (id, max_contacts, remove_existing, qualify_frequency)
                VALUES (?, 1, 'yes', 30)
                ON DUPLICATE KEY UPDATE max_contacts = 1, remove_existing = 'yes', qualify_frequency = 30
            ")->execute([$dahili]);

            $pdo->prepare("
                INSERT INTO ps_auths (id, auth_type, username, password)
                VALUES (?, 'userpass', ?, ?)
                ON DUPLICATE KEY UPDATE auth_type = 'userpass', username = VALUES(username), password = VALUES(password)
            ")->execute([$dahili, $dahili, $sifre]);

            $e = self::ENDPOINT_SABLON + ['id' => $dahili, 'aors' => $dahili, 'auth' => $dahili, 'callerid' => "{$ad} <{$dahili}>"];
            $kolonlar = array_keys($e);
            $guncelle = implode(', ', array_map(fn($k) => "{$k} = VALUES({$k})", array_diff($kolonlar, ['id'])));
            $pdo->prepare(
                'INSERT INTO ps_endpoints (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', array_fill(0, count($e), '?')) . ")
                 ON DUPLICATE KEY UPDATE {$guncelle}"
            )->execute(array_values($e));

            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
    }

    private function santralSil(string $dahili): void
    {
        $pdo = $this->santralBaglan();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM queue_members WHERE interface = ?")->execute(["PJSIP/{$dahili}"]);
            $pdo->prepare("DELETE FROM ps_endpoints WHERE id = ?")->execute([$dahili]);
            $pdo->prepare("DELETE FROM ps_auths WHERE id = ?")->execute([$dahili]);
            $pdo->prepare("DELETE FROM ps_aors WHERE id = ?")->execute([$dahili]);
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
    }
}
