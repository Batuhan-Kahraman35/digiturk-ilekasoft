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
                $this->santralYaz($dahili, $kayit['SantralDahilileri_Sifre'], trim($personel['kullanici_ad'] . ' ' . $personel['kullanici_soyad']),
                                  $this->cikisAyari($kullaniciId));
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

    /**
     * Gece eşitlemesi (cron voip_islemler / islem=dahili):
     *   1) Aktif her personelin dahilisi açılır/santrale yeniden yazılır (şifre değişmez);
     *      pasifleşen personelin dahilisi santralden kaldırılır. Hatalı kayıtlar da yeniden denenir.
     *   2) Santralde olup panelde aktif karşılığı olmayan personel dahilileri (context=personel) silinir
     *      (elle eklenmiş / silinmiş personelden kalan yetim endpoint). Hat endpoint'lerine dokunulmaz.
     * @param bool $kuru true: hiçbir şey yazılmaz, yapılacaklar "plan" listesinde döner
     * @return array aktif, acilan, kaldirilan, yetim, hatalar[], plan[]
     */
    public function mutabakat(int $islemYapan = 1, bool $kuru = false): array
    {
        $s = ['aktif' => 0, 'acilan' => 0, 'kaldirilan' => 0, 'yetim' => 0, 'hatalar' => [], 'plan' => []];

        $kisiler = $this->db->fetchAll("
            SELECT k.kullanici_id AS kid, LTRIM(RTRIM(CONCAT(k.kullanici_ad, ' ', k.kullanici_soyad))) AS ad,
                   CASE WHEN k.kullanici_durum = 1 THEN 1 ELSE 0 END AS aktif,
                   d.SantralDahilileri_DahiliNo AS dahili, d.Durum AS dahili_durum, d.SantralDahilileri_SenkHata AS hata
            FROM kullanicilar k
            LEFT JOIN SantralDahilileri d ON d.SantralDahilileri_Kullanici_id = k.kullanici_id
            WHERE k.kullanici_durum = 1 OR d.Durum = 1
            ORDER BY k.kullanici_id
        ");
        foreach ($kisiler as $p) {
            $kid = (int)$p['kid'];
            $aktif = (int)$p['aktif'] === 1;
            if ($aktif) $s['aktif']++;
            $ne = !$aktif ? 'KALDIR' : ($p['dahili'] === null ? 'AC' : 'YAZ');
            if ($kuru) {
                $s['plan'][] = "{$ne} {$kid} " . ($p['dahili'] ?? $this->dahiliNo($kid)) . " {$p['ad']}" . ($p['hata'] ? ' (hata: ' . mb_substr($p['hata'], 0, 60) . ')' : '');
                if ($ne === 'AC') $s['acilan']++;
                if ($ne === 'KALDIR') $s['kaldirilan']++;
                continue;
            }
            $r = $this->senkron($kid, $islemYapan);
            if (!$r['success']) { $s['hatalar'][] = "{$kid} {$p['ad']}: {$r['message']}"; continue; }
            if ($ne === 'AC') $s['acilan']++;
            if ($ne === 'KALDIR') $s['kaldirilan']++;
        }

        // Yetim personel endpoint'leri
        $panelde = array_map(fn($r) => (string)$r['no'], $this->db->fetchAll(
            "SELECT SantralDahilileri_DahiliNo AS no FROM SantralDahilileri WHERE Durum = 1"
        ));
        if ($kuru) { // kuru çalıştırmada açılacaklar da panelde sayılır
            foreach ($kisiler as $p) if ((int)$p['aktif'] === 1) $panelde[] = $p['dahili'] ?? $this->dahiliNo((int)$p['kid']);
        }
        $santralde = $this->santralBaglan()->query("SELECT id FROM ps_endpoints WHERE context = 'personel'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_diff(array_map('strval', $santralde), $panelde) as $yetim) {
            $s['yetim']++;
            if ($kuru) { $s['plan'][] = "YETIM_SIL {$yetim}"; continue; }
            try { $this->santralSil($yetim); }
            catch (Throwable $e) { $s['hatalar'][] = "yetim {$yetim}: " . $e->getMessage(); }
        }
        return $s;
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

    // ─── Giden arama çıkış hattı ──────────────────────────────────────────────

    /**
     * Personelin giden arama çıkışı (ps_endpoints.set_var). Sıra: personele teslim edilen hat →
     * personelin birimine teslim edilen hat (en eski teslim önce). Yalnız "giden aramaya açık", aktif ve
     * santralde kullanılabilen hatlar: santralde hat-<no> endpoint'i (register) veya IP doğrulamalı kanalın
     * trunk'ı (ps_aors contact = kanal host). Uygun hat yoksa null → dialplan varsayılan CIKIS_NO'yu kullanır.
     * Dialplan [dis-arama]: CIKIS_HAT boşsa hat-${CIKIS_NO}.
     */
    public function cikisAyari(int $kullaniciId): ?string
    {
        $adaylar = $this->db->fetchAll("
            SELECT v.VoIPHesaplar_TelefonNo AS no, k.EntegrasyonKanallari_Host AS host,
                   CASE WHEN ISJSON(k.EntegrasyonKanallari_Ayarlar) = 1
                         AND JSON_VALUE(k.EntegrasyonKanallari_Ayarlar, '$.sip_dogrulama') = 'ip' THEN 1 ELSE 0 END AS ip
            FROM KullaniciBirimYetkileri kby
            INNER JOIN VoIPHesaplar v ON v.VoIPHesaplar_id = kby.KullaniciBirimYetkileri_VoIPHesap_id
            INNER JOIN EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = v.VoIPHesaplar_Kanal_id AND k.Durum = 1
            INNER JOIN Kullanicilar u ON u.kullanici_id = ?
            WHERE kby.Durum = 1
              AND (kby.KullaniciBirimYetkileri_BaslangicTarihi IS NULL OR kby.KullaniciBirimYetkileri_BaslangicTarihi <= GETDATE())
              AND (kby.KullaniciBirimYetkileri_BitisTarihi     IS NULL OR kby.KullaniciBirimYetkileri_BitisTarihi     >= GETDATE())
              AND v.VoIPHesaplar_GidenArama = 1 AND v.VoIPHesaplar_HesapDurum = 'aktif' AND v.Durum = 1
              AND (kby.KullaniciBirimYetkileri_Kullanici_id = u.kullanici_id
                   OR (kby.KullaniciBirimYetkileri_Kullanici_id IS NULL AND kby.KullaniciBirimYetkileri_Birim_id = u.kullanici_birim_id))
            ORDER BY CASE WHEN kby.KullaniciBirimYetkileri_Kullanici_id IS NOT NULL THEN 0 ELSE 1 END,
                     kby.KullaniciBirimYetkileri_BaslangicTarihi, kby.KullaniciBirimYetkileri_id
        ", [$kullaniciId]);

        foreach ($adaylar as $a) {
            $no = preg_replace('/\D/', '', (string)$a['no']);
            if (!preg_match('/^90\d{10}$/', $no)) continue;
            if ($this->santralEndpointVar("hat-{$no}")) return "CIKIS_NO={$no}";
            if ((int)$a['ip'] === 1 && ($trunk = $this->ipTrunk((string)$a['host']))) return "CIKIS_NO={$no};CIKIS_HAT={$trunk}";
        }
        return null;
    }

    private array $endpointOnbellek = [];

    private function santralEndpointVar(string $id): bool
    {
        if (!array_key_exists($id, $this->endpointOnbellek)) {
            $st = $this->santralBaglan()->prepare("SELECT COUNT(*) FROM ps_endpoints WHERE id = ?");
            $st->execute([$id]);
            $this->endpointOnbellek[$id] = (int)$st->fetchColumn() > 0;
        }
        return $this->endpointOnbellek[$id];
    }

    /** IP doğrulamalı operatörün santral trunk'ı: contact'ı kanal host'una giden aor ile aynı adlı endpoint */
    private function ipTrunk(string $host): ?string
    {
        $host = trim($host);
        if ($host === '') return null;
        $anahtar = "trunk:{$host}";
        if (!array_key_exists($anahtar, $this->endpointOnbellek)) {
            $st = $this->santralBaglan()->prepare("
                SELECT e.id FROM ps_aors a INNER JOIN ps_endpoints e ON e.id = a.id
                WHERE a.contact = ? OR a.contact LIKE ? ORDER BY e.id LIMIT 1");
            $st->execute(["sip:{$host}", "sip:{$host}:%"]);
            $this->endpointOnbellek[$anahtar] = $st->fetchColumn() ?: null;
        }
        return $this->endpointOnbellek[$anahtar];
    }

    // ─── Santral (MariaDB) yazımı ─────────────────────────────────────────────

    private function santralYaz(string $dahili, string $sifre, string $adSoyad, ?string $setVar = null): void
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

            $e = self::ENDPOINT_SABLON + ['id' => $dahili, 'aors' => $dahili, 'auth' => $dahili, 'callerid' => "{$ad} <{$dahili}>",
                                          'set_var' => $setVar];   // giden çıkış hattı (null: dialplan varsayılanı)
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
