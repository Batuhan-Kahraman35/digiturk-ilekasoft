<?php
/**
 * SIP Bağlantı Testi (sağlayıcıdan bağımsız)
 *
 * Hattın SIP şifresini sağlayıcının registrar'ına kimlik doğrulamalı REGISTER göndererek doğrular.
 * İstek `Expires: 0` ve rastgele bir Contact ile gider: sağlayıcıda kayıt oluşturmaz, hattı kullanan
 * mevcut cihazın / santralin kaydını düşürmez.
 *
 * Sağlayıcı bilgisi koddan değil hattın kanalından okunur:
 *   - EntegrasyonKanallari_Host / _Port   : registrar adresi (boşsa "sunucu_yok")
 *   - EntegrasyonKanallari_Ayarlar (JSON) : isteğe bağlı
 *       sip_transport : udp (varsayılan) | tcp | tls
 *       sip_domain    : SIP URI alan adı (varsayılan Host)
 *       sip_kullanici : SIP kullanıcı adı kalıbı, {no} = TelefonNo (varsayılan "{no}")
 *       sip_dogrulama : sifre (varsayılan) | ip — ip: operatör santrali IP'sinden tanır, REGISTER/şifre yok.
 *                       Bu kanalda şifreli deneme yerine OPTIONS gönderilir; herhangi bir SIP yanıtı
 *                       sunucuya erişildiğini gösterir (IP yetkisini panel sunucusundan doğrulamak mümkün değil).
 *                       Kanal tek kez denenir, sonuç kanalın tüm hatlarına yazılır.
 *
 * Sonuç VoIPHesaplar_BaglantiDurum / _BaglantiMesaj / _BaglantiTarihi kolonlarına yazılır.
 * Durumlar: kuruldu | erisildi (IP doğrulamalı) | sifre_hatali | hesap_bloke | ulasilamadi | sunucu_yok | sifre_yok | hata
 * hesap_bloke: sağlayıcı 401/403 gerekçesinde "block" yazıyor (ör. Sippy "401 Account is Blocked") —
 * şifre değil hat sağlayıcıda kapatılmış.
 * Şifre hiçbir çıktıya / mesaja yazılmaz.
 */

require_once __DIR__ . '/../db.php';

class SipBaglantiTesti
{
    /** Kanal ayarı IP doğrulamalı mı (SQL ifadesi; k = EntegrasyonKanallari). */
    public const IP_DOGRULAMA_SQL = "CASE WHEN ISJSON(k.EntegrasyonKanallari_Ayarlar) = 1
        AND JSON_VALUE(k.EntegrasyonKanallari_Ayarlar, '$.sip_dogrulama') = 'ip' THEN 1 ELSE 0 END";

    private $db;
    private int $zamanAsimi;
    /** IP doğrulamalı kanalların bu nesnedeki test sonucu (kanal_id → sonuç); toplu testte kanal tek kez denenir. */
    private array $ipSonuc = [];

    public function __construct($db, int $zamanAsimiSn = 4)
    {
        $this->db = $db;
        $this->zamanAsimi = $zamanAsimiSn;
    }

    /** Tek hattı test eder, sonucu DB'ye yazar. */
    public function test(int $hesapId): array
    {
        $r = $this->db->fetchOne("
            SELECT v.VoIPHesaplar_id, v.VoIPHesaplar_TelefonNo, v.VoIPHesaplar_SipSifre, v.VoIPHesaplar_Kanal_id,
                   k.EntegrasyonKanallari_Host, k.EntegrasyonKanallari_Port, k.EntegrasyonKanallari_Ayarlar,
                   " . self::IP_DOGRULAMA_SQL . " AS IpDogrulama
            FROM VoIPHesaplar v
            INNER JOIN EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = v.VoIPHesaplar_Kanal_id
            WHERE v.VoIPHesaplar_id = ?", [$hesapId]);
        if (!$r) return ['durum' => 'hata', 'mesaj' => 'Hat bulunamadı'];

        if ((int)$r['IpDogrulama'] === 1) {
            $kanal = (int)$r['VoIPHesaplar_Kanal_id'];
            $sonuc = $this->ipSonuc[$kanal] ??= $this->calistir($r, true);
        } else {
            $sonuc = $this->calistir($r);
        }
        $this->db->execute("
            UPDATE VoIPHesaplar
               SET VoIPHesaplar_BaglantiDurum = ?, VoIPHesaplar_BaglantiMesaj = ?, VoIPHesaplar_BaglantiTarihi = GETDATE()
             WHERE VoIPHesaplar_id = ?",
            [$sonuc['durum'], mb_substr($sonuc['mesaj'], 0, 255), $hesapId]);
        $t = $this->db->fetchOne("SELECT CONVERT(VARCHAR(19), VoIPHesaplar_BaglantiTarihi, 120) AS t FROM VoIPHesaplar WHERE VoIPHesaplar_id = ?", [$hesapId]);
        return $sonuc + ['tarih' => $t['t'] ?? null];
    }

    /**
     * Toplu test (cron). Varsayılan: Durum=1, aktif hesap, şifresi kayıtlı (veya kanalı IP doğrulamalı), kanalı aktif hatlar.
     * $bekleMs: istekler arası bekleme (sağlayıcı art arda denemeyi saldırı saymasın).
     */
    public function tumunuTest(int $bekleMs = 1000, bool $blokeDahil = false, ?int $kanalId = null): array
    {
        $w = ["v.Durum = 1", "k.Durum = 1", "(ISNULL(v.VoIPHesaplar_SipSifre, '') <> '' OR " . self::IP_DOGRULAMA_SQL . " = 1)"];
        $p = [];
        $w[] = $blokeDahil ? "v.VoIPHesaplar_HesapDurum IN ('aktif','bloke')" : "v.VoIPHesaplar_HesapDurum = 'aktif'";
        if ($kanalId) { $w[] = "v.VoIPHesaplar_Kanal_id = ?"; $p[] = $kanalId; }

        $hatlar = $this->db->fetchAll("
            SELECT v.VoIPHesaplar_id, v.VoIPHesaplar_TelefonNo, v.VoIPHesaplar_Kanal_id
            FROM VoIPHesaplar v
            INNER JOIN EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = v.VoIPHesaplar_Kanal_id
            WHERE " . implode(' AND ', $w) . "
            ORDER BY v.VoIPHesaplar_Kanal_id, v.VoIPHesaplar_TelefonNo", $p);

        $sayac = []; $satirlar = [];
        foreach ($hatlar as $i => $h) {
            // IP doğrulamalı kanalın sonucu önbellekteyse istek gitmez, beklemeye gerek yok
            $onbellekte = isset($this->ipSonuc[(int)$h['VoIPHesaplar_Kanal_id']]);
            if ($i > 0 && $bekleMs > 0 && !$onbellekte) usleep($bekleMs * 1000);
            $s = $this->test((int)$h['VoIPHesaplar_id']);
            $sayac[$s['durum']] = ($sayac[$s['durum']] ?? 0) + 1;
            $satirlar[] = "{$h['VoIPHesaplar_TelefonNo']}: {$s['durum']} ({$s['mesaj']})";
        }
        return ['toplam' => count($hatlar), 'sayac' => $sayac, 'satirlar' => $satirlar];
    }

    // ─── SIP ──────────────────────────────────────────────────────────────────

    private function calistir(array $r, bool $ipDogrulama = false): array
    {
        $host = trim((string)$r['EntegrasyonKanallari_Host']);
        if ($host === '') return ['durum' => 'sunucu_yok', 'mesaj' => 'Kanalda SIP sunucusu tanımlı değil'];

        $sifre = trim(str_replace("\u{00A0}", '', (string)$r['VoIPHesaplar_SipSifre']));
        if ($sifre === '' && !$ipDogrulama) return ['durum' => 'sifre_yok', 'mesaj' => 'SIP şifresi kayıtlı değil'];

        $ayar      = json_decode((string)($r['EntegrasyonKanallari_Ayarlar'] ?? ''), true) ?: [];
        $tasima    = strtolower($ayar['sip_transport'] ?? 'udp');
        $port      = (int)($r['EntegrasyonKanallari_Port'] ?: ($tasima === 'tls' ? 5061 : 5060));
        $domain    = trim($ayar['sip_domain'] ?? '') ?: $host;
        $kullanici = str_replace('{no}', trim((string)$r['VoIPHesaplar_TelefonNo']), $ayar['sip_kullanici'] ?? '{no}');

        if (!in_array($tasima, ['udp', 'tcp', 'tls'], true)) {
            return ['durum' => 'hata', 'mesaj' => "Desteklenmeyen taşıma: $tasima"];
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if ($ip === $host && !filter_var($host, FILTER_VALIDATE_IP)) {
            return ['durum' => 'ulasilamadi', 'mesaj' => "DNS çözülemedi: $host"];
        }

        try {
            $baglanti = $this->baglan($tasima, $ip, $port, $host);
        } catch (Throwable $e) {
            return ['durum' => 'ulasilamadi', 'mesaj' => $e->getMessage()];
        }

        try {
            $ctx = [
                'tasima' => $tasima, 'domain' => $domain, 'kullanici' => $kullanici,
                'yerel' => $baglanti['yerel'], 'callId' => bin2hex(random_bytes(10)) . '@ornekyazilim-test',
                'tag' => bin2hex(random_bytes(4)), 'contact' => 'baglantitest' . bin2hex(random_bytes(3)),
            ];

            // IP doğrulama: kayıt yok; OPTIONS'a gelen herhangi bir nihai yanıt sunucuya erişildiğini gösterir
            if ($ipDogrulama) {
                [$y0, $k0, $ms0] = $this->istek($baglanti, $ctx, 1, '', 'OPTIONS');
                if ($k0 === null) return ['durum' => 'ulasilamadi', 'mesaj' => "Sunucu cevap vermedi ({$this->zamanAsimi} sn)"];
                return ['durum' => 'erisildi', 'mesaj' => 'IP doğrulama · OPTIONS ' . $this->ozet($y0, $k0, $ms0)];
            }

            [$y1, $k1, $ms1] = $this->istek($baglanti, $ctx, 1, '');
            if ($k1 === null) return ['durum' => 'ulasilamadi', 'mesaj' => "Sunucu cevap vermedi ({$this->zamanAsimi} sn)"];
            if ($k1 === 200)  return ['durum' => 'kuruldu', 'mesaj' => "200 OK, kimlik doğrulama istenmedi ({$ms1} ms)"];
            if (!in_array($k1, [401, 407], true)) return ['durum' => 'hata', 'mesaj' => $this->ozet($y1, $k1, $ms1)];

            if (!preg_match('/^(WWW|Proxy)-Authenticate:\s*Digest\s+(.+)$/mi', $y1, $m)) {
                return ['durum' => 'hata', 'mesaj' => 'Digest challenge okunamadı'];
            }
            $ch = [];
            preg_match_all('/(\w+)=(?:"([^"]*)"|([^,\s]+))/', $m[2], $pp, PREG_SET_ORDER);
            foreach ($pp as $x) $ch[strtolower($x[1])] = ($x[2] ?? '') !== '' ? $x[2] : ($x[3] ?? '');

            $algo = strtoupper($ch['algorithm'] ?? 'MD5');
            if ($algo !== 'MD5') return ['durum' => 'hata', 'mesaj' => "Desteklenmeyen algoritma: $algo"];

            $uri  = "sip:$domain";
            $ha1  = md5("$kullanici:{$ch['realm']}:$sifre");
            $ha2  = md5("REGISTER:$uri");
            $auth = "Digest username=\"$kullanici\", realm=\"{$ch['realm']}\", nonce=\"{$ch['nonce']}\", uri=\"$uri\"";
            if (!empty($ch['qop']) && in_array('auth', array_map('trim', explode(',', $ch['qop'])), true)) {
                $cnonce = bin2hex(random_bytes(8));
                $auth  .= ", response=\"" . md5("$ha1:{$ch['nonce']}:00000001:$cnonce:auth:$ha2") . "\", algorithm=MD5, qop=auth, nc=00000001, cnonce=\"$cnonce\"";
            } else {
                $auth .= ", response=\"" . md5("$ha1:{$ch['nonce']}:$ha2") . "\", algorithm=MD5";
            }
            if (!empty($ch['opaque'])) $auth .= ", opaque=\"{$ch['opaque']}\"";
            $baslik = $m[1] === 'Proxy' ? 'Proxy-Authorization' : 'Authorization';

            [$y2, $k2, $ms2] = $this->istek($baglanti, $ctx, 2, "$baslik: $auth");
            if ($k2 === null) return ['durum' => 'ulasilamadi', 'mesaj' => "Yetkili isteğe cevap gelmedi ({$this->zamanAsimi} sn)"];
            if ($k2 === 200)  return ['durum' => 'kuruldu', 'mesaj' => "200 OK ({$ms2} ms)"];
            if (in_array($k2, [401, 403, 407], true)) {
                $mesaj = $this->ozet($y2, $k2, $ms2);
                return ['durum' => stripos($mesaj, 'block') !== false ? 'hesap_bloke' : 'sifre_hatali', 'mesaj' => $mesaj];
            }
            return ['durum' => 'hata', 'mesaj' => $this->ozet($y2, $k2, $ms2)];
        } finally {
            $this->kapat($baglanti);
        }
    }

    private function ozet(string $yanit, int $kod, int $ms): string
    {
        $neden = trim((string)strtok(substr($yanit, 12), "\r\n"));
        return trim("$kod $neden") . " ({$ms} ms)";
    }

    private function baglan(string $tasima, string $ip, int $port, string $host): array
    {
        if ($tasima === 'udp') {
            $s = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            if (!$s) throw new RuntimeException('UDP soketi açılamadı');
            socket_set_option($s, SOL_SOCKET, SO_RCVTIMEO, ['sec' => $this->zamanAsimi, 'usec' => 0]);
            if (!@socket_connect($s, $ip, $port)) throw new RuntimeException("Bağlanılamadı: $ip:$port");
            socket_getsockname($s, $yIp, $yPort);
            return ['tip' => 'udp', 's' => $s, 'yerel' => "$yIp:$yPort"];
        }
        $adres = ($tasima === 'tls' ? 'tls' : 'tcp') . "://$ip:$port";
        $ctx = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
        $s = @stream_socket_client($adres, $no, $hata, $this->zamanAsimi, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) throw new RuntimeException("Bağlanılamadı: $ip:$port ($hata)");
        stream_set_timeout($s, $this->zamanAsimi);
        return ['tip' => 'stream', 's' => $s, 'yerel' => stream_socket_get_name($s, false)];
    }

    private function kapat(array $b): void
    {
        if ($b['tip'] === 'udp') socket_close($b['s']); else fclose($b['s']);
    }

    /** İstek gönderir; 1xx ara yanıtları atlayıp nihai yanıtı döner: [ham, kod, ms]. */
    private function istek(array $b, array $c, int $cseq, string $yetki, string $metot = 'REGISTER'): array
    {
        $via = strtoupper($c['tasima']);
        $kayit = $metot === 'REGISTER';
        $msj = "$metot sip:{$c['domain']} SIP/2.0\r\n"
             . "Via: SIP/2.0/$via {$c['yerel']};branch=z9hG4bK" . bin2hex(random_bytes(6)) . ";rport\r\n"
             . "Max-Forwards: 70\r\n"
             . "From: <sip:{$c['kullanici']}@{$c['domain']}>;tag={$c['tag']}\r\n"
             . "To: <sip:" . ($kayit ? "{$c['kullanici']}@" : '') . "{$c['domain']}>\r\n"
             . "Call-ID: {$c['callId']}\r\n"
             . "CSeq: $cseq $metot\r\n"
             . "Contact: <sip:{$c['contact']}@{$c['yerel']};transport={$c['tasima']}>" . ($kayit ? ";expires=0\r\nExpires: 0" : '') . "\r\n"
             . ($kayit ? '' : "Accept: application/sdp\r\n")
             . ($yetki !== '' ? "$yetki\r\n" : '')
             . "User-Agent: OrnekYazilim-BaglantiTesti\r\n"
             . "Content-Length: 0\r\n\r\n";

        $t0 = microtime(true);
        if ($b['tip'] === 'udp') socket_send($b['s'], $msj, strlen($msj), 0); else fwrite($b['s'], $msj);

        $bitis = $t0 + $this->zamanAsimi;
        while (microtime(true) < $bitis) {
            $y = $this->oku($b);
            if ($y === null) break;
            $kod = (int)substr($y, 8, 3);
            if ($kod >= 200) return [$y, $kod, (int)round((microtime(true) - $t0) * 1000)];
        }
        return [null, null, (int)round((microtime(true) - $t0) * 1000)];
    }

    private function oku(array $b): ?string
    {
        if ($b['tip'] === 'udp') {
            $buf = '';
            $n = @socket_recv($b['s'], $buf, 65535, 0);
            return ($n === false || $n === 0) ? null : $buf;
        }
        $y = '';
        while (!feof($b['s'])) {
            $satir = fgets($b['s']);
            if ($satir === false) return $y === '' ? null : $y;
            $y .= $satir;
            if ($satir === "\r\n") break;
        }
        if (preg_match('/^(Content-Length|l):\s*(\d+)/mi', $y, $m) && (int)$m[2] > 0) $y .= fread($b['s'], (int)$m[2]);
        return $y === '' ? null : $y;
    }
}
