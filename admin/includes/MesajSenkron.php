<?php
/**
 * Mesaj Merkezi — Instagram DM senkronu (API'den çekme).
 *
 * Neden: uygulama geliştirme modundayken Meta webhook'u yalnız uygulama rolü olan hesapların
 * olaylarını gönderir; gerçek müşterilerin Instagram DM'leri panele düşmez. Okuma API'si
 * (/{ig}/conversations) ise kısıtsızdır. App Review sonrası webhook gelmeye başlasa da senkron
 * zararsızdır: API mesaj kimliği webhook'un mid'i ile aynıdır, kayıt tekilliği ikinci kaydı engeller.
 *
 * Akış (hesap başına):
 *   conversations (updated_time azalan) sayfalanır
 *     → konuşma DB'de var ve son mesaj tarihi güncel ise DUR (daha eskiler de günceldir)
 *     → değişmişse o konuşmanın yeni mesajları çekilir, webhook biçimine çevrilip
 *       MesajMerkezi::isleEntry'ye verilir (telefon yakalama, başvuru eşleşmesi, okunmamış sayacı aynı kod)
 *   İlk çalışmada geriye en fazla $gun gün gidilir.
 *
 * cron: meta_islemler → islem=mesaj_senkron (gorevMetaMesajSenkron)
 */
require_once __DIR__ . '/MesajMerkezi.php';
require_once __DIR__ . '/MesajGonderim.php';

/** Kota / bütçe nedeniyle turun durması (hata sayılmaz) */
class MesajSenkronLimit extends RuntimeException {}

class MesajSenkron
{
    private const SAYFA_KONUSMA = 50;
    private const SAYFA_MESAJ   = 50;
    private const GUNCEL_ESIK   = 5;   // art arda bu kadar güncel konuşma → tur biter
    private const KULLANIM_SINIRI = 60; // Meta kullanım başlığı (%) bu değere ulaşınca tur durur

    private static int $istek = 0;
    private static int $butce = 40;
    private const MESAJ_ALANLARI ='id,created_time,from,to,message,attachments,story,shares,is_unsupported';

    /**
     * @param array $opt gun (30), maks_konusma (300), tam (bool: güncel konuşmada durmadan $gun sınırına kadar), dry (bool), log (callable)
     *             maks_istek (40: tur başına Graph isteği)
     * @return array ['hesap','konusma','mesaj','yeniKonusma','istek','limit'=>?string,'hata'=>[]]
     */
    public static function instagram(Database $db, array $opt = []): array
    {
        self::$istek = 0;
        self::$butce = max(5, min(200, (int)($opt['maks_istek'] ?? 40)));
        $gun   = max(1, min(90, (int)($opt['gun'] ?? 30)));
        $maks  = max(1, (int)($opt['maks_konusma'] ?? 300));
        $dry   = !empty($opt['dry']);
        // tam (vars.): gun sınırına kadar taranır, güncel konuşmalar yalnız atlanır (liste sayfası maliyeti).
        // tam=false: art arda GUNCEL_ESIK güncel konuşmada durur — yalnız ilk aktarım bittikten sonra güvenli.
        $tam   = !array_key_exists('tam', $opt) || !empty($opt['tam']);
        $L     = $opt['log'] ?? static fn(string $_) => null;
        $sinir = time() - $gun * 86400;
        $ozet  = ['hesap' => 0, 'konusma' => 0, 'mesaj' => 0, 'yeniKonusma' => 0, 'istek' => 0, 'limit' => null, 'hata' => []];

        $cfg = MesajGonderim::config($db);
        if (!$cfg) { $ozet['hata'][] = 'Aktif Meta entegrasyonu yok'; return $ozet; }

        $hesaplar = $db->fetchAll("
            SELECT h.MesajHesaplari_id AS id FROM MesajHesaplari h
            JOIN tanim_MesajKanallari k ON k.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
            WHERE k.tanim_MesajKanallari_Kod = 'IG' AND h.Durum = 1 AND NULLIF(h.MesajHesaplari_Token, '') IS NOT NULL");

        foreach ($hesaplar as $hr) {
            $hesap = MesajGonderim::hesap($db, (int)$hr['id']);
            if (!$hesap) continue;
            $ozet['hesap']++;
            try {
                self::hesapSenkron($db, $cfg, $hesap, $sinir, $maks, $tam, $dry, $L, $ozet);
            } catch (MesajSenkronLimit $e) {
                // Hata değil: işlenen konuşmalar kaydedildi, kalanı sonraki turda (durma kuralı oradan devam eder)
                $ozet['limit'] = $e->getMessage();
                $L('DURDU: ' . $e->getMessage() . ' — kalanı sonraki turda');
                break;
            } catch (Throwable $e) {
                $ozet['hata'][] = 'hesap=' . $hesap['id'] . ' ' . $e->getMessage();
                $L('HATA hesap=' . $hesap['id'] . ' ' . $e->getMessage());
            }
        }
        $ozet['istek'] = self::$istek;
        return $ozet;
    }

    private static function hesapSenkron(Database $db, array $cfg, array $hesap, int $sinir, int $maks, bool $tam, bool $dry, callable $L, array &$ozet): void
    {
        $igId  = (string)$hesap['HesapID'];
        $url   = self::url($cfg, $hesap, '/' . rawurlencode($igId) . '/conversations', [
            'platform' => 'instagram', 'fields' => 'id,updated_time,participants', 'limit' => self::SAYFA_KONUSMA,
        ]);
        $sayac = 0; $guncelArka = 0;

        while ($url) {
            $r = self::get($url);
            if (isset($r['error'])) throw new RuntimeException('conversations: ' . ($r['error']['message'] ?? '?'));

            foreach (($r['data'] ?? []) as $c) {
                $guncel = strtotime((string)($c['updated_time'] ?? ''));
                if (!$guncel || $guncel < $sinir) { $L("Sınıra ulaşıldı ({$c['updated_time']})"); return; }
                if (++$sayac > $maks) { $L("Tur başına en fazla $maks konuşma; kalanı sonraki turda"); return; }

                $kisi = null;
                foreach (($c['participants']['data'] ?? []) as $p) {
                    if ((string)($p['id'] ?? '') !== $igId) { $kisi = $p; break; }
                }
                if (!$kisi || empty($kisi['id'])) continue;
                $karsi = (string)$kisi['id'];

                $k = $db->fetchOne("
                    SELECT MesajKonusmalari_id, MesajKonusmalari_KarsiTarafAdi, MesajKonusmalari_KarsiTarafKullaniciAdi,
                           CONVERT(VARCHAR(19), MesajKonusmalari_SonMesajTarihi, 120) AS son
                    FROM MesajKonusmalari WHERE MesajKonusmalari_Hesap_id = ? AND MesajKonusmalari_KarsiTarafID = ?",
                    [$hesap['id'], $karsi]);
                $son = ($k && $k['son']) ? strtotime($k['son']) : 0;

                // Güncel konuşma: art arda GUNCEL_ESIK tane görülünce dur (liste updated_time azalan).
                // Tek güncel konuşmada durulmaz: webhook'la gelmiş (test hesabı) konuşma araya girebilir.
                if ($son && $son >= $guncel - 1) {
                    if (!$tam && ++$guncelArka >= self::GUNCEL_ESIK) { $L("Art arda " . self::GUNCEL_ESIK . " güncel konuşma; tur bitti"); return; }
                    continue;
                }
                $guncelArka = 0;

                $ozet['konusma']++;
                $olaylar = self::mesajlar($cfg, $hesap, (string)$c['id'], max($son, $sinir));
                if (!$k) $ozet['yeniKonusma']++;
                $L(sprintf('@%s yeni=%d%s', $kisi['username'] ?? $karsi, count($olaylar), $k ? '' : ' (yeni konuşma)'));
                if ($dry || !$olaylar) continue;

                $s = MesajMerkezi::isleEntry($db, ['id' => $igId, 'messaging' => $olaylar], $cfg, 'IG');
                $ozet['mesaj'] += (int)($s['mesaj'] ?? 0);

                // Profil okunamadıysa (geliştirme modu) kullanıcı adını katılımcı listesinden yaz
                if (!empty($kisi['username'])) {
                    $db->execute("
                        UPDATE MesajKonusmalari SET
                            MesajKonusmalari_KarsiTarafKullaniciAdi = COALESCE(NULLIF(MesajKonusmalari_KarsiTarafKullaniciAdi, ''), ?),
                            MesajKonusmalari_KarsiTarafAdi          = COALESCE(NULLIF(MesajKonusmalari_KarsiTarafAdi, ''), ?)
                        WHERE MesajKonusmalari_Hesap_id = ? AND MesajKonusmalari_KarsiTarafID = ?",
                        [mb_substr((string)$kisi['username'], 0, 100), '@' . mb_substr((string)$kisi['username'], 0, 199), $hesap['id'], $karsi]);
                }
            }
            $url = self::sonraki($r, $cfg, $hesap);
        }
    }

    /**
     * Konuşmanın $sonrasi'ndan yeni mesajları → webhook messaging olayları (eskiden yeniye).
     */
    private static function mesajlar(array $cfg, array $hesap, string $konusmaId, int $sonrasi): array
    {
        $igId = (string)$hesap['HesapID'];
        $url  = self::url($cfg, $hesap, '/' . rawurlencode($konusmaId) . '/messages', ['fields' => self::MESAJ_ALANLARI, 'limit' => self::SAYFA_MESAJ]);
        $liste = [];

        while ($url) {
            $r = self::get($url);
            if (isset($r['error'])) throw new RuntimeException('messages: ' . ($r['error']['message'] ?? '?'));
            foreach (($r['data'] ?? []) as $m) {
                $t = strtotime((string)($m['created_time'] ?? ''));
                if (!$t || $t < $sonrasi) break 2;                  // azalan sıra: kalanlar eski
                $liste[] = self::olay($m, $igId, $t);
            }
            $url = self::sonraki($r, $cfg, $hesap);
        }
        return array_reverse(array_filter($liste));
    }

    /** API mesajı → webhook messaging olayı (MesajMerkezi::mesajOlayi biçimi) */
    private static function olay(array $m, string $igId, int $t): ?array
    {
        $kimden = (string)($m['from']['id'] ?? '');
        $kime   = (string)($m['to']['data'][0]['id'] ?? '');
        if ($kimden === '' || empty($m['id'])) return null;
        $echo = $kimden === $igId;

        $msg = ['mid' => (string)$m['id']];
        if ($echo) $msg['is_echo'] = true;
        if (isset($m['message']) && $m['message'] !== '') $msg['text'] = (string)$m['message'];

        $ekler = [];
        foreach (($m['attachments']['data'] ?? []) as $a) {
            if (!empty($a['image_data']['url']))          $ekler[] = ['type' => 'image', 'payload' => ['url' => $a['image_data']['url']]];
            elseif (!empty($a['video_data']['url']))      $ekler[] = ['type' => 'video', 'payload' => ['url' => $a['video_data']['url']]];
            elseif (!empty($a['animated_gif_url']))       $ekler[] = ['type' => 'image', 'payload' => ['url' => $a['animated_gif_url']]];
            elseif (!empty($a['file_url']))               $ekler[] = ['type' => (str_starts_with((string)($a['mime_type'] ?? ''), 'audio') ? 'audio' : 'file'), 'payload' => ['url' => $a['file_url']]];
            else                                          $ekler[] = ['type' => 'file', 'payload' => []];
        }
        if (!$ekler && !empty($m['shares']['data'][0]['link'])) {
            $ekler[] = ['type' => 'share', 'payload' => ['url' => $m['shares']['data'][0]['link']]];
        }
        if (!empty($m['story']['reply_to'])) {
            $msg['reply_to'] = ['story' => $m['story']['reply_to']];
            if (!$ekler && !empty($m['story']['reply_to']['link'])) $ekler[] = ['type' => 'story_reply', 'payload' => ['url' => $m['story']['reply_to']['link']]];
        } elseif (!empty($m['story']['mention'])) {
            $ekler[] = ['type' => 'story_mention', 'payload' => ['url' => $m['story']['mention']['link'] ?? null]];
        }
        if (!$ekler && !isset($msg['text']) && !empty($m['is_unsupported'])) $ekler[] = ['type' => 'unsupported', 'payload' => []];
        if ($ekler) $msg['attachments'] = $ekler;

        return [
            'sender'    => ['id' => $kimden],
            'recipient' => ['id' => $echo ? $kime : $igId],
            'timestamp' => $t * 1000,
            'message'   => $msg,
        ];
    }

    private static function url(array $cfg, array $hesap, string $yol, array $q): string
    {
        $token = (string)$hesap['Token'];
        return $cfg['BaseURL'] . $yol . '?' . http_build_query($q + [
            'access_token' => $token, 'appsecret_proof' => hash_hmac('sha256', $token, (string)$cfg['AppSecret']),
        ]);
    }

    /** paging.next — Graph imzayı (appsecret_proof) taşımayabilir, eklenir */
    private static function sonraki(array $r, array $cfg, array $hesap): ?string
    {
        $n = $r['paging']['next'] ?? null;
        if (!$n) return null;
        if (strpos($n, 'appsecret_proof=') === false) {
            $n .= '&appsecret_proof=' . hash_hmac('sha256', (string)$hesap['Token'], (string)$cfg['AppSecret']);
        }
        return $n;
    }

    /**
     * GET + kota koruması. Aynı Meta uygulaması lead akışında da kullanıldığı için senkron
     * kotayı tüketmemeli: istek bütçesi dolarsa, kullanım başlıkları KULLANIM_SINIRI'nı aşarsa
     * veya Meta hız sınırı hatası dönerse LimitAsildi fırlatılır; tur sonlanır, kalan iş sonraki tura kalır.
     */
    private static function get(string $url): array
    {
        if (self::$istek >= self::$butce) throw new MesajSenkronLimit('Tur istek bütçesi (' . self::$butce . ') doldu');
        self::$istek++;

        $basliklar = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADERFUNCTION => function ($c, $satir) use (&$basliklar) {
                $p = explode(':', $satir, 2);
                if (count($p) === 2) $basliklar[strtolower(trim($p[0]))] = trim($p[1]);
                return strlen($satir);
            },
        ]);
        $cevap = curl_exec($ch);
        $err   = curl_error($ch);
        if ($err) return ['error' => ['message' => 'Bağlantı hatası: ' . $err]];
        $d = json_decode((string)$cevap, true) ?: ['error' => ['message' => 'Geçersiz yanıt']];

        $kod = (int)($d['error']['code'] ?? 0);
        if (in_array($kod, [4, 17, 32, 613, 80002, 80006], true)) {
            throw new MesajSenkronLimit('Meta hız sınırı (#' . $kod . ') ' . ($d['error']['message'] ?? ''));
        }
        $kullanim = self::kullanim($basliklar);
        if ($kullanim >= self::KULLANIM_SINIRI) throw new MesajSenkronLimit("Meta kullanımı %$kullanim (sınır %" . self::KULLANIM_SINIRI . ')');
        return $d;
    }

    /** x-app-usage / x-business-use-case-usage başlıklarındaki en yüksek yüzde */
    private static function kullanim(array $b): int
    {
        $enYuksek = 0;
        $app = json_decode($b['x-app-usage'] ?? '', true) ?: [];
        foreach (['call_count', 'total_cputime', 'total_time'] as $k) $enYuksek = max($enYuksek, (int)($app[$k] ?? 0));
        foreach ((json_decode($b['x-business-use-case-usage'] ?? '', true) ?: []) as $liste) {
            foreach ((array)$liste as $u) {
                foreach (['call_count', 'total_cputime', 'total_time'] as $k) $enYuksek = max($enYuksek, (int)($u[$k] ?? 0));
            }
        }
        return $enYuksek;
    }
}
