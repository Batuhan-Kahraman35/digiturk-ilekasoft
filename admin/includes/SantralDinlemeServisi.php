<?php
/**
 * Santral canlı dinleme (ChanSpy) — ARI üzerinden
 *
 * Akış: yetkili kullanıcı Canlı Panel'de (temsilci-durumlari.php) "Dinle"ye basar → panel ARI ile kullanıcının
 * kendi dahilisini arar (context dinleme, exten = temsilci dahilisi) → panel telefonu X-Dinleme başlığını görüp
 * kendiliğinden açar → santral ChanSpy ile temsilcinin görüşmesini dinletir. Görüşme bitince dinleme de biter.
 *
 * Santral (extensions.conf [dinleme], yalnız ARI originate ile girilir; [personel]'den erişim yok):
 *   ChanSpy(PJSIP/<dahili>-, qE${DINLEME_SECENEK})   DINLEME_SECENEK: '' dinle · w fısılda · B katıl · d 4/5/6 ile geçiş
 *
 * Yetki: SantralDinlemeYetkileri (departman başına Dinle/Fisilda/Katil + TumBirimler); admin (departman 1) tümü.
 * Mod yetkisi santralde de zorlanır: yalnız üç mod da açıksa 'd' (DTMF ile serbest geçiş) verilir, aksi halde
 * mod sabittir ve mod değişimi çağrıyı yeniden başlatır.
 *
 * ARI bağlantısı: EntegrasyonKanallari (santral entegrasyonu, Instance = 'ari'); santral.ornekyazilim.com/ari/
 * yalnız panel sunucusunun IP'sine açık (Apache vhost_ssl.conf).
 */

final class SantralDinlemeServisi
{
    /** mod => ChanSpy seçeneği */
    public const MODLAR = ['dinle' => '', 'fisilda' => 'w', 'katil' => 'B'];
    public const MOD_ADLARI = ['dinle' => 'Dinle', 'fisilda' => 'Fısılda', 'katil' => 'Katıl'];
    /** Serbest geçişte (d) panel telefonunun santrale göndereceği tuşlar */
    public const DTMF = ['dinle' => '4', 'fisilda' => '5', 'katil' => '6'];
    private const ADMIN_DEPARTMAN = 1;

    private Database $db;
    private ?array $ariKanal = null;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    // ─── Yetki ──────────────────────────────────────────────────────────────

    /** Departmanın dinleme yetkisi: ['modlar' => ['dinle', ...], 'tum' => bool]; yetki yoksa modlar boş */
    public function yetki(int $departman): array
    {
        if ($departman === self::ADMIN_DEPARTMAN) return ['modlar' => array_keys(self::MODLAR), 'tum' => true];
        $r = $this->db->fetchOne("
            SELECT SantralDinlemeYetkileri_Dinle AS dinle, SantralDinlemeYetkileri_Fisilda AS fisilda,
                   SantralDinlemeYetkileri_Katil AS katil, SantralDinlemeYetkileri_TumBirimler AS tum
            FROM dbo.SantralDinlemeYetkileri
            WHERE SantralDinlemeYetkileri_Departman_id = ? AND Durum = 1
        ", [$departman]);
        if (!$r) return ['modlar' => [], 'tum' => false];
        return ['modlar' => array_values(array_filter(array_keys(self::MODLAR), fn($m) => (int)$r[$m] === 1)), 'tum' => (int)$r['tum'] === 1];
    }

    /**
     * Canlı Panel kapsamına eklenecek koşul ($kol = kullanıcı id kolonu): dinleme yetkisi olan kullanıcı
     * dinleyebileceği temsilcileri görür. Yetki yoksa null.
     */
    public function kapsamSql(int $kid, int $departman, string $kol): ?array
    {
        $y = $this->yetki($departman);
        if (!$y['modlar']) return null;
        if ($y['tum']) return ['1=1', []];
        $b = $this->birim($kid);
        if ($b === null) return null;
        return ["$kol IN (SELECT kullanici_id FROM dbo.Kullanicilar WHERE kullanici_birim_id = ?)", [$b]];
    }

    /** Kullanıcı bu temsilciyi dinleyebilir mi (kendisi hariç) */
    public function dinleyebilirMi(int $kid, int $departman, int $hedefKid): bool
    {
        if ($kid === $hedefKid) return false;
        $y = $this->yetki($departman);
        if (!$y['modlar']) return false;
        if ($y['tum']) return true;
        $b = $this->birim($kid);
        return $b !== null && $b === $this->birim($hedefKid);
    }

    // ─── Dinleme ────────────────────────────────────────────────────────────

    /**
     * Dinlemeyi başlatır: kullanıcının açık dinleme çağrısı varsa kapatılır, ardından kendi dahilisi aranır.
     * @return array ['mesaj' => string]
     */
    public function baslat(int $kid, int $departman, int $hedefKid, string $mod): array
    {
        if (!isset(self::MODLAR[$mod])) throw new InvalidArgumentException('Geçersiz dinleme modu.');
        if (!$this->dinleyebilirMi($kid, $departman, $hedefKid)) throw new RuntimeException('Bu temsilciyi dinleme yetkiniz yok.');
        $modlar = $this->yetki($departman)['modlar'];
        if (!in_array($mod, $modlar, true)) throw new RuntimeException('"' . self::MOD_ADLARI[$mod] . '" yetkiniz yok.');

        $ben   = $this->dahili($kid);
        $hedef = $this->dahili($hedefKid);
        if (!$ben)   throw new RuntimeException('Size tanımlı bir dahili yok.');
        if (!$hedef) throw new RuntimeException('Temsilcinin dahilisi yok.');

        $kanallar = $this->ari('GET', '/channels');
        $benimki  = $this->kanalBul($kanallar, $ben['no']);
        foreach ($benimki as $k) {
            if (($k['dialplan']['context'] ?? '') !== 'dinleme') throw new RuntimeException('Görüşmedeyken dinleme başlatılamaz.');
        }
        $hedefKanal = array_filter($this->kanalBul($kanallar, $hedef['no']), fn($k) => ($k['state'] ?? '') === 'Up'
            && ($k['dialplan']['context'] ?? '') !== 'dinleme');
        if (!$hedefKanal) throw new RuntimeException($hedef['ad'] . ' şu an görüşmede değil.');

        $uc = $this->ari('GET', '/endpoints/PJSIP/' . rawurlencode($ben['no']));
        if (($uc['state'] ?? '') !== 'online') throw new RuntimeException('Telefon pencereniz açık değil. Önce telefonu başlatın.');

        // Önceki dinleme (başka temsilci ya da başka mod) kapatılır
        foreach ($benimki as $k) $this->ari('DELETE', '/channels/' . rawurlencode($k['id']));

        $serbest = count($modlar) === count(self::MODLAR);
        $secenek = $serbest ? 'd' : self::MODLAR[$mod];
        $this->ari('POST', '/channels', [
            'endpoint'  => 'PJSIP/' . $ben['no'],
            'context'   => 'dinleme',
            'extension' => $hedef['no'],
            'priority'  => 1,
            'callerId'  => '"Dinleme ' . self::ascii($hedef['ad']) . '" <' . $hedef['no'] . '>',
            'timeout'   => 20,
        ], ['variables' => [
            'DINLEME_SECENEK'            => $secenek,
            // Panel telefonu dinleme çağrısını bu başlıktan tanır: hedef dahili | izinli modlar | istenen mod | serbest geçiş
            // (serbest geçişte ChanSpy dinle ile başlar; istenen mod farklıysa telefon açınca DTMF gönderir)
            'PJSIP_HEADER(add,X-Dinleme)' => $hedef['no'] . '|' . implode(',', $modlar) . '|' . $mod . '|' . ($serbest ? '1' : '0'),
        ]]);
        return ['mesaj' => $hedef['ad'] . ' dinleniyor: telefon pencereniz kendiliğinden açılacak.'];
    }

    /** Kullanıcının (telefon penceresindeki) dinleme çağrısında mod değişimi: çağrı yeniden kurulur */
    public function modDegistir(int $kid, int $departman, string $hedefDahili, string $mod): array
    {
        $h = $this->db->fetchOne("
            SELECT TOP 1 SantralDahilileri_Kullanici_id AS kid FROM dbo.SantralDahilileri
            WHERE SantralDahilileri_DahiliNo = ? AND Durum = 1
        ", [$hedefDahili]);
        if (!$h) throw new InvalidArgumentException('Dahili bulunamadı.');
        return $this->baslat($kid, $departman, (int)$h['kid'], $mod);
    }

    // ─── Yetki tanımları (Dinleme Yetkileri sekmesi) ────────────────────────

    /** Tüm aktif departmanlar ve dinleme yetkileri (admin listede yok: her zaman tüm yetki) */
    public function yetkiListesi(): array
    {
        return $this->db->fetchAll("
            SELECT d.departman_id AS departman_id, d.departman_adi AS departman,
                   ISNULL(y.SantralDinlemeYetkileri_Dinle, 0) AS dinle, ISNULL(y.SantralDinlemeYetkileri_Fisilda, 0) AS fisilda,
                   ISNULL(y.SantralDinlemeYetkileri_Katil, 0) AS katil, ISNULL(y.SantralDinlemeYetkileri_TumBirimler, 0) AS tum
            FROM dbo.Kullanici_Departmanlar d
            LEFT JOIN dbo.SantralDinlemeYetkileri y ON y.SantralDinlemeYetkileri_Departman_id = d.departman_id AND y.Durum = 1
            WHERE d.departman_durum = 1 AND d.departman_id <> ?
            ORDER BY d.departman_adi
        ", [self::ADMIN_DEPARTMAN]);
    }

    public function yetkiKaydet(int $departman, bool $dinle, bool $fisilda, bool $katil, bool $tum, int $islemYapan): void
    {
        if ($departman === self::ADMIN_DEPARTMAN) throw new InvalidArgumentException('Admin her zaman tüm yetkilere sahiptir.');
        if (!$this->db->fetchOne("SELECT 1 AS v FROM dbo.Kullanici_Departmanlar WHERE departman_id = ? AND departman_durum = 1", [$departman])) {
            throw new InvalidArgumentException('Departman bulunamadı.');
        }
        // Fısılda / Katıl dinlemeden ayrı verilemez
        if (($fisilda || $katil) && !$dinle) $dinle = true;
        $var = $this->db->fetchOne("SELECT SantralDinlemeYetkileri_id AS id FROM dbo.SantralDinlemeYetkileri WHERE SantralDinlemeYetkileri_Departman_id = ?", [$departman]);
        $p = [(int)$dinle, (int)$fisilda, (int)$katil, (int)$tum];
        if ($var) {
            $this->db->execute("
                UPDATE dbo.SantralDinlemeYetkileri
                SET SantralDinlemeYetkileri_Dinle = ?, SantralDinlemeYetkileri_Fisilda = ?, SantralDinlemeYetkileri_Katil = ?,
                    SantralDinlemeYetkileri_TumBirimler = ?, Durum = 1, GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
                WHERE SantralDinlemeYetkileri_id = ?
            ", array_merge($p, [$islemYapan, (int)$var['id']]));
        } else {
            $this->db->insert('dbo.SantralDinlemeYetkileri', [
                'SantralDinlemeYetkileri_Departman_id' => $departman,
                'SantralDinlemeYetkileri_Dinle'        => $p[0],
                'SantralDinlemeYetkileri_Fisilda'      => $p[1],
                'SantralDinlemeYetkileri_Katil'        => $p[2],
                'SantralDinlemeYetkileri_TumBirimler'  => $p[3],
                'OlusturanKullanici'                   => $islemYapan,
            ]);
        }
    }

    // ─── Yardımcılar ────────────────────────────────────────────────────────

    /** ARI isteği (JSON). Hata durumunda kullanıcıya gösterilebilir RuntimeException */
    private function ari(string $metod, string $yol, array $sorgu = [], ?array $govde = null): array
    {
        $k = $this->ariKanal();
        $url = rtrim($k['host'], '/') . '/ari' . $yol . ($sorgu ? '?' . http_build_query($sorgu) : '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $metod,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => $k['kullanici'] . ':' . $k['sifre'],
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        ]);
        if ($govde !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($govde, JSON_UNESCAPED_UNICODE));
        $yanit = curl_exec($ch);
        $http  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hata  = curl_error($ch);
        if ($yanit === false || $http === 0) {
            error_log('[SantralDinleme] ARI ' . $metod . ' ' . $yol . ': ' . $hata);
            throw new RuntimeException('Santrale bağlanılamadı.');
        }
        if ($http >= 400) {
            if ($metod === 'DELETE' && $http === 404) return []; // kanal bu arada kapanmış
            error_log('[SantralDinleme] ARI ' . $metod . ' ' . $yol . ' HTTP ' . $http . ': ' . substr((string)$yanit, 0, 300));
            throw new RuntimeException($http === 404 && str_starts_with($yol, '/endpoints')
                ? 'Telefon pencereniz açık değil. Önce telefonu başlatın.'
                : 'Santral isteği reddetti (' . $http . ').');
        }
        $d = json_decode((string)$yanit, true);
        return is_array($d) ? $d : [];
    }

    private function ariKanal(): array
    {
        if ($this->ariKanal !== null) return $this->ariKanal;
        $r = $this->db->fetchOne("
            SELECT TOP 1 k.EntegrasyonKanallari_Host AS host, k.EntegrasyonKanallari_Kullanici AS kullanici,
                   k.EntegrasyonKanallari_Sifre AS sifre
            FROM dbo.EntegrasyonKanallari k
            INNER JOIN dbo.Entegrasyonlar e ON e.Entegrasyonlar_id = k.EntegrasyonKanallari_Entegrasyon_id
            WHERE e.Entegrasyonlar_Tip = N'santral' AND k.EntegrasyonKanallari_Instance = N'ari' AND k.Durum = 1 AND e.Durum = 1
            ORDER BY k.EntegrasyonKanallari_id
        ");
        if (!$r || !$r['host'] || !$r['kullanici'] || !$r['sifre']) throw new RuntimeException('Santral ARI bağlantısı tanımlı değil.');
        return $this->ariKanal = $r;
    }

    /** Dahilinin açık kanalları (ad "PJSIP/<dahili>-…") */
    private function kanalBul(array $kanallar, string $dahili): array
    {
        return array_values(array_filter($kanallar, fn($k) => str_starts_with((string)($k['name'] ?? ''), 'PJSIP/' . $dahili . '-')));
    }

    private function dahili(int $kid): ?array
    {
        $r = $this->db->fetchOne("
            SELECT TOP 1 d.SantralDahilileri_DahiliNo AS no,
                   LTRIM(RTRIM(ISNULL(k.kullanici_ad,'') + ' ' + ISNULL(k.kullanici_soyad,''))) AS ad
            FROM dbo.SantralDahilileri d
            INNER JOIN dbo.Kullanicilar k ON k.kullanici_id = d.SantralDahilileri_Kullanici_id
            WHERE d.SantralDahilileri_Kullanici_id = ? AND d.Durum = 1
        ", [$kid]);
        if (!$r || !preg_match('/^1\d{3}$/', (string)$r['no'])) return null;
        return ['no' => (string)$r['no'], 'ad' => $r['ad']];
    }

    private function birim(int $kid): ?int
    {
        $r = $this->db->fetchOne("SELECT kullanici_birim_id FROM dbo.Kullanicilar WHERE kullanici_id = ?", [$kid]);
        return $r && $r['kullanici_birim_id'] !== null ? (int)$r['kullanici_birim_id'] : null;
    }

    /** SIP görünen adı için Türkçe karakterleri sadeleştirir (tırnak ve açılı parantez atılır) */
    private static function ascii(string $s): string
    {
        $s = strtr($s, ['ç' => 'c', 'Ç' => 'C', 'ğ' => 'g', 'Ğ' => 'G', 'ı' => 'i', 'İ' => 'I', 'ö' => 'o', 'Ö' => 'O', 'ş' => 's', 'Ş' => 'S', 'ü' => 'u', 'Ü' => 'U']);
        return trim(preg_replace('/[^A-Za-z0-9 .\-]/', '', $s));
    }
}
