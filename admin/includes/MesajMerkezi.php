<?php
/**
 * Mesaj Merkezi — gelen Meta olaylarını (Messenger / Instagram DM + yorumlar) Mesaj* tablolarına yazar.
 *
 * Çağıranlar:
 *   FB: webhook/meta-lead.php (page nesnesi için tek callback). Lead akışından bağımsızdır:
 *       çağrı try/catch içinde yapılır, buradaki hiçbir hata lead işlemeyi etkilemez.
 *   IG: webhook/meta-instagram.php (instagram nesnesi, Unified login hesapları).
 *
 * Güvenlik kapısı: yalnız MesajHesaplari'nda kayıtlı ve aktif (Durum=1) hesapların olayları işlenir.
 * Kayıtlı olmayan hesaptan gelen olay sessizce yok sayılır.
 *
 *   entry.messaging[]  → message (gelen + echo), delivery, read (FB: watermark, IG: mid), postback
 *   entry.changes[]    → FB: field=feed, item=comment (add / edited / remove / hide)
 *                        IG: field=comments (yalnız ekleme gelir)
 *
 * Bu sınıf yalnız KAYIT yapar; otomatik yanıt / şablon gönderimi ayrı adımdır.
 */
class MesajMerkezi
{
    private const SISTEM_KULLANICI = 1;
    private const LOG = __DIR__ . '/../../logs/mesaj-webhook.log';

    private static array $hesapOnbellek = [];
    private static array $durumOnbellek = [];

    /**
     * Tek entry'yi işler. $cfg: imzası tutan Meta entegrasyonu (AppSecret için).
     * @return array ['mesaj'=>n, 'yorum'=>n, 'durum'=>n] — hesap kayıtlı değilse null
     */
    public static function isleEntry(Database $db, array $entry, array $cfg, string $kanalKod = 'FB'): ?array
    {
        $hesapId = (string)($entry['id'] ?? '');
        $hesap   = self::hesap($db, $kanalKod, $hesapId);
        if (!$hesap) return null;

        $sayac = ['mesaj' => 0, 'yorum' => 0, 'durum' => 0];

        foreach (($entry['messaging'] ?? []) as $olay) {
            try {
                if (isset($olay['message']) || isset($olay['postback'])) {
                    if (self::mesajOlayi($db, $hesap, $olay, $cfg)) $sayac['mesaj']++;
                } elseif (isset($olay['delivery'])) {
                    $sayac['durum'] += self::durumOlayi($db, $hesap, $olay, 'ILETILDI', (int)($olay['delivery']['watermark'] ?? 0));
                } elseif (isset($olay['read'])) {
                    // FB watermark (ms) verir; IG okunan mesajın mid'ini verir → o mesajın zamanı sınır olur
                    $wm = (int)($olay['read']['watermark'] ?? 0);
                    if ($wm <= 0 && !empty($olay['read']['mid'])) $wm = self::midZamaniMs($db, (string)$olay['read']['mid']);
                    $sayac['durum'] += self::durumOlayi($db, $hesap, $olay, 'OKUNDU', $wm);
                }
            } catch (Throwable $e) {
                self::log('HATA mesaj hesap=' . $hesap['id'] . ' ' . $e->getMessage() . ' olay=' . json_encode($olay, JSON_UNESCAPED_UNICODE));
            }
        }

        foreach (($entry['changes'] ?? []) as $c) {
            $alan = (string)($c['field'] ?? '');
            $v    = $c['value'] ?? [];
            if ($kanalKod === 'IG') {
                if ($alan !== 'comments') continue;
                $v = self::igYorumDonustur($v, (int)($entry['time'] ?? 0));
            } else {
                if ($alan !== 'feed' || ($v['item'] ?? '') !== 'comment') continue;
            }
            try {
                if (self::yorumOlayi($db, $hesap, $v)) $sayac['yorum']++;
            } catch (Throwable $e) {
                self::log('HATA yorum hesap=' . $hesap['id'] . ' ' . $e->getMessage() . ' deger=' . json_encode($v, JSON_UNESCAPED_UNICODE));
            }
        }

        if ($sayac['mesaj'] || $sayac['yorum']) {
            self::log("hesap={$hesap['id']} mesaj={$sayac['mesaj']} yorum={$sayac['yorum']} durum={$sayac['durum']}");
        }
        return $sayac;
    }

    // ─── Messenger ─────────────────────────────────────────────────────────────

    private static function mesajOlayi(Database $db, array $hesap, array $olay, array $cfg): bool
    {
        $m      = $olay['message'] ?? null;
        $pb     = $olay['postback'] ?? null;
        $echo   = !empty($m['is_echo']);
        $gonderen = (string)($olay['sender']['id'] ?? '');
        $alici    = (string)($olay['recipient']['id'] ?? '');
        $karsi    = $echo ? $alici : $gonderen;              // echo: sayfa → kişi
        if ($karsi === '' || $karsi === $hesap['HesapID']) return false;

        $mid = (string)($m['mid'] ?? ($pb['mid'] ?? ''));
        if ($mid !== '' && $db->fetchOne("SELECT TOP 1 Mesajlar_id FROM Mesajlar WHERE Mesajlar_PlatformMesajID = ?", [$mid])) {
            return false;                                     // webhook tekrarı / bizim gönderimin echo'su
        }
        if (!empty($m['is_deleted'])) return false;

        // İçerik
        $tur = 'text'; $metin = null; $ekUrl = null;
        if ($pb) {
            $tur = 'postback'; $metin = (string)($pb['title'] ?? $pb['payload'] ?? '');
        } else {
            $metin = isset($m['text']) ? (string)$m['text'] : null;
            $ek    = $m['attachments'][0] ?? null;
            if ($ek) {
                $tur   = (string)($ek['type'] ?? 'file');
                $ekUrl = $ek['payload']['url'] ?? null;
                if ($tur === 'fallback') { $ekUrl = $ek['payload']['url'] ?? null; $metin = $metin ?? ($ek['payload']['title'] ?? null); }
            } elseif (isset($m['sticker_id'])) {
                $tur = 'sticker';
            }
            if (isset($m['reply_to']['story'])) $tur = 'story_reply';
        }

        $tarih = self::msTarih($olay['timestamp'] ?? null);
        $gelen = !$echo;

        $konusma = self::konusmaGetir($db, $hesap, $karsi, $cfg);
        $now     = date('Y-m-d H:i:s');

        try {
            $db->insert('Mesajlar', [
                'Mesajlar_Konusma_id'       => $konusma['MesajKonusmalari_id'],
                'Mesajlar_PlatformMesajID'  => $mid !== '' ? $mid : null,
                'Mesajlar_Gelen'            => $gelen ? 1 : 0,
                'Mesajlar_Tur'              => mb_substr($tur, 0, 30),
                'Mesajlar_Metin'            => $metin,
                'Mesajlar_EkUrl'            => $ekUrl ? mb_substr((string)$ekUrl, 0, 1000) : null,
                'Mesajlar_Otomatik'         => 0,
                'Mesajlar_MesajDurum_id'    => $gelen ? null : self::durumId($db, 'GONDERILDI'),
                'Mesajlar_MesajTarihi'      => $tarih,
                'OlusturanKullanici'        => self::SISTEM_KULLANICI,
                'OlusturmaTarihi'           => $now,
                'Durum'                     => 1,
            ]);
        } catch (Throwable $e) {
            if ($mid !== '' && $db->fetchOne("SELECT TOP 1 Mesajlar_id FROM Mesajlar WHERE Mesajlar_PlatformMesajID = ?", [$mid])) {
                return false;                                 // eşzamanlı tekrar: tekil indeks yakaladı
            }
            throw $e;
        }

        // Konuşma özeti
        $ozet = $metin !== null && $metin !== '' ? $metin : '[' . $tur . ']';
        $ozet = mb_substr(preg_replace('/\s+/u', ' ', $ozet), 0, 200);
        if ($gelen) {
            $kapali = (int)($konusma['Kapanis'] ?? 0) === 1;
            $db->execute("
                UPDATE MesajKonusmalari SET
                    MesajKonusmalari_SonMesajTarihi      = CASE WHEN ISNULL(MesajKonusmalari_SonMesajTarihi,'19000101') < ? THEN ? ELSE MesajKonusmalari_SonMesajTarihi END,
                    MesajKonusmalari_SonGelenMesajTarihi = CASE WHEN ISNULL(MesajKonusmalari_SonGelenMesajTarihi,'19000101') < ? THEN ? ELSE MesajKonusmalari_SonGelenMesajTarihi END,
                    MesajKonusmalari_SonMesajOzet        = ?,
                    MesajKonusmalari_OkunmamisSayisi     = MesajKonusmalari_OkunmamisSayisi + 1,
                    MesajKonusmalari_KonusmaDurum_id     = " . ($kapali ? '?' : 'MesajKonusmalari_KonusmaDurum_id') . ",
                    GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                WHERE MesajKonusmalari_id = ?",
                array_merge([$tarih, $tarih, $tarih, $tarih, $ozet], $kapali ? [self::acikDurumId($db)] : [],
                            [self::SISTEM_KULLANICI, $now, $konusma['MesajKonusmalari_id']])
            );
            self::telefonYakala($db, $konusma, (string)$metin);
            if ($tur === 'text') self::formIsaretle($db, (int)$konusma['MesajKonusmalari_id'], (string)$metin, $tarih);
        } else {
            // Sayfadan (Business Suite veya bizim panel) giden mesaj: okunmamış sıfırlanır
            $db->execute("
                UPDATE MesajKonusmalari SET
                    MesajKonusmalari_SonMesajTarihi  = CASE WHEN ISNULL(MesajKonusmalari_SonMesajTarihi,'19000101') < ? THEN ? ELSE MesajKonusmalari_SonMesajTarihi END,
                    MesajKonusmalari_SonMesajOzet    = ?,
                    MesajKonusmalari_OkunmamisSayisi = 0,
                    GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                WHERE MesajKonusmalari_id = ?",
                [$tarih, $tarih, $ozet, self::SISTEM_KULLANICI, $now, $konusma['MesajKonusmalari_id']]
            );
        }
        return true;
    }

    /** delivery/read: watermark'a kadar giden mesajların durumu yükseltilir (OKUNDU > ILETILDI). */
    private static function durumOlayi(Database $db, array $hesap, array $olay, string $kod, int $watermarkMs): int
    {
        if ($watermarkMs <= 0) return 0;
        $karsi = (string)($olay['sender']['id'] ?? '');
        $k = $db->fetchOne(
            "SELECT MesajKonusmalari_id FROM MesajKonusmalari WHERE MesajKonusmalari_Hesap_id = ? AND MesajKonusmalari_KarsiTarafID = ?",
            [$hesap['id'], $karsi]
        );
        if (!$k) return 0;

        $hedef   = self::durumId($db, $kod);
        $izinli  = $kod === 'OKUNDU'
            ? [self::durumId($db, 'GONDERILDI'), self::durumId($db, 'ILETILDI')]
            : [self::durumId($db, 'GONDERILDI')];
        $izinli  = array_values(array_filter($izinli));
        if (!$hedef || !$izinli) return 0;

        $ph = implode(',', array_fill(0, count($izinli), '?'));
        $db->execute("
            UPDATE Mesajlar SET Mesajlar_MesajDurum_id = ?,
                   Mesajlar_OkunmaTarihi = " . ($kod === 'OKUNDU' ? '?' : 'Mesajlar_OkunmaTarihi') . ",
                   GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
            WHERE Mesajlar_Konusma_id = ? AND Mesajlar_Gelen = 0
              AND Mesajlar_MesajTarihi <= ? AND Mesajlar_MesajDurum_id IN ($ph)",
            array_merge([$hedef], $kod === 'OKUNDU' ? [self::msTarih($watermarkMs)] : [],
                        [self::SISTEM_KULLANICI, $k['MesajKonusmalari_id'], self::msTarih($watermarkMs)], $izinli)
        );
        return 1;
    }

    // ─── Yorumlar ──────────────────────────────────────────────────────────────

    private static function yorumOlayi(Database $db, array $hesap, array $v): bool
    {
        $yorumId = (string)($v['comment_id'] ?? '');
        $verb    = (string)($v['verb'] ?? '');
        if ($yorumId === '') return false;

        $mevcut = $db->fetchOne(
            "SELECT MesajYorumlari_id FROM MesajYorumlari WHERE MesajYorumlari_Hesap_id = ? AND MesajYorumlari_YorumID = ?",
            [$hesap['id'], $yorumId]
        );
        $now = date('Y-m-d H:i:s');

        if ($verb === 'remove' || $verb === 'hide' || $verb === 'unhide' || $verb === 'edited') {
            if (!$mevcut) {
                if ($verb !== 'edited') return false;         // kaydı olmayan yorumun silinmesi/gizlenmesi: yok say
            } else {
                $alan = match ($verb) {
                    'remove' => ['Durum' => 0],
                    'hide'   => ['MesajYorumlari_Gizli' => 1],
                    'unhide' => ['MesajYorumlari_Gizli' => 0],
                    'edited' => ['MesajYorumlari_Metin' => (string)($v['message'] ?? '')],
                };
                $db->update('MesajYorumlari', $alan + ['GuncelleyenKullanici' => self::SISTEM_KULLANICI, 'GuncellemeTarihi' => $now],
                            ['MesajYorumlari_id' => $mevcut['MesajYorumlari_id']]);
                return true;
            }
        } elseif ($verb !== 'add') {
            return false;
        }
        if ($mevcut) return false;                            // add tekrarı

        $gonderiId = (string)($v['post_id'] ?? '');
        $ustId     = (string)($v['parent_id'] ?? '');
        $kimden    = (string)($v['from']['id'] ?? '');
        $gelen     = $kimden !== $hesap['HesapID'];
        $tarih     = isset($v['created_time']) && is_numeric($v['created_time'])
            ? date('Y-m-d H:i:s', (int)$v['created_time'])
            : ((class_exists('MetaLeadIsle') ? MetaLeadIsle::yerelTarih($v['created_time'] ?? null) : null) ?? $now);

        try {
            $db->insert('MesajYorumlari', [
                'MesajYorumlari_Hesap_id'      => $hesap['id'],
                'MesajYorumlari_YorumID'       => $yorumId,
                'MesajYorumlari_UstYorumID'    => ($ustId !== '' && $ustId !== $gonderiId) ? $ustId : null,
                'MesajYorumlari_GonderiID'     => $gonderiId,
                'MesajYorumlari_GonderiLink'   => isset($v['post']['permalink_url']) ? mb_substr((string)$v['post']['permalink_url'], 0, 1000) : null,
                'MesajYorumlari_Gelen'         => $gelen ? 1 : 0,
                'MesajYorumlari_KarsiTarafID'  => $kimden !== '' ? $kimden : null,
                'MesajYorumlari_KarsiTarafAdi' => isset($v['from']['name']) ? mb_substr((string)$v['from']['name'], 0, 200) : null,
                'MesajYorumlari_Metin'         => isset($v['message']) ? (string)$v['message'] : null,
                'MesajYorumlari_YorumTarihi'   => $tarih,
                'OlusturanKullanici'           => self::SISTEM_KULLANICI,
                'OlusturmaTarihi'              => $now,
                'Durum'                        => 1,
            ]);
        } catch (Throwable $e) {
            if ($db->fetchOne("SELECT 1 AS x FROM MesajYorumlari WHERE MesajYorumlari_Hesap_id = ? AND MesajYorumlari_YorumID = ?", [$hesap['id'], $yorumId])) {
                return false;
            }
            throw $e;
        }

        // Bizim yanıtımız geldiyse üst yorum yanıtlandı sayılır
        if (!$gelen && $ustId !== '' && $ustId !== $gonderiId) {
            $db->execute("UPDATE MesajYorumlari SET MesajYorumlari_Yanitlandi = 1, GuncellemeTarihi = GETDATE()
                          WHERE MesajYorumlari_Hesap_id = ? AND MesajYorumlari_YorumID = ?", [$hesap['id'], $ustId]);
        }
        return true;
    }

    /**
     * IG comments değeri → FB feed yorum biçimi (yorumOlayi tek yerden işlesin).
     * IG: {id, text, parent_id?, from:{id, username}, media:{id, media_product_type}}; zaman entry.time'dan.
     */
    private static function igYorumDonustur(array $v, int $zaman): array
    {
        return [
            'comment_id'   => (string)($v['id'] ?? ''),
            'verb'         => 'add',
            'post_id'      => (string)($v['media']['id'] ?? ''),
            'parent_id'    => (string)($v['parent_id'] ?? ''),
            'from'         => ['id' => (string)($v['from']['id'] ?? ''), 'name' => $v['from']['username'] ?? null],
            'message'      => $v['text'] ?? null,
            'created_time' => $zaman > 0 ? $zaman : time(),
        ];
    }

    // ─── Yardımcılar ───────────────────────────────────────────────────────────

    /** Kayıtlı mesajın zamanı (ms) — IG read olayında watermark yerine. Yoksa 0. */
    private static function midZamaniMs(Database $db, string $mid): int
    {
        $r = $db->fetchOne("SELECT TOP 1 Mesajlar_MesajTarihi AS t FROM Mesajlar WHERE Mesajlar_PlatformMesajID = ?", [$mid]);
        return $r ? strtotime((string)$r['t']) * 1000 : 0;
    }

    /** Aktif hesap (kanal kodu + platform hesap ID). Sayfa token'ı FB için ReklamFacebookSayfalari'ndan. */
    private static function hesap(Database $db, string $kanalKod, string $hesapId): ?array
    {
        if ($hesapId === '') return null;
        $anahtar = $kanalKod . ':' . $hesapId;
        if (array_key_exists($anahtar, self::$hesapOnbellek)) return self::$hesapOnbellek[$anahtar];

        $r = $db->fetchOne("
            SELECT h.MesajHesaplari_id AS id, h.MesajHesaplari_HesapID AS HesapID, k.tanim_MesajKanallari_Kod AS Kanal,
                   h.MesajHesaplari_VarsayilanAtanan_id AS VarsayilanAtanan,
                   COALESCE(NULLIF(h.MesajHesaplari_Token, ''), s.ReklamFacebookSayfalari_Token) AS Token
            FROM MesajHesaplari h
            JOIN tanim_MesajKanallari k ON k.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id AND k.Durum = 1
            LEFT JOIN ReklamFacebookSayfalari s ON s.ReklamFacebookSayfalari_id = h.MesajHesaplari_ReklamSayfa_id
            WHERE k.tanim_MesajKanallari_Kod = ? AND h.MesajHesaplari_HesapID = ? AND h.Durum = 1
        ", [$kanalKod, $hesapId]);
        return self::$hesapOnbellek[$anahtar] = ($r ?: null);
    }

    /** Konuşmayı bulur, yoksa açar (profil adı Graph'tan, kısa zaman aşımıyla). */
    private static function konusmaGetir(Database $db, array $hesap, string $karsi, array $cfg): array
    {
        $sql = "
            SELECT k.MesajKonusmalari_id, k.MesajKonusmalari_KarsiTarafAdi, k.MesajKonusmalari_Telefon,
                   k.MesajKonusmalari_Basvurular_id, d.tanim_MesajKonusmaDurumlari_Kapanis AS Kapanis
            FROM MesajKonusmalari k
            LEFT JOIN tanim_MesajKonusmaDurumlari d ON d.tanim_MesajKonusmaDurumlari_id = k.MesajKonusmalari_KonusmaDurum_id
            WHERE k.MesajKonusmalari_Hesap_id = ? AND k.MesajKonusmalari_KarsiTarafID = ?";
        $k = $db->fetchOne($sql, [$hesap['id'], $karsi]);
        if ($k) {
            if (empty($k['MesajKonusmalari_KarsiTarafAdi'])) self::profilGuncelle($db, $hesap, $karsi, (int)$k['MesajKonusmalari_id'], $cfg);
            return $k;
        }

        $profil = self::profil($hesap, $karsi, $cfg);
        $now    = date('Y-m-d H:i:s');
        try {
            $db->insert('MesajKonusmalari', [
                'MesajKonusmalari_Hesap_id'           => $hesap['id'],
                'MesajKonusmalari_KarsiTarafID'       => $karsi,
                'MesajKonusmalari_KarsiTarafAdi'      => $profil['ad'],
                'MesajKonusmalari_KarsiTarafKullaniciAdi' => $profil['kullaniciAdi'],
                'MesajKonusmalari_ProfilResmi'        => $profil['resim'],
                'MesajKonusmalari_AtananKullanici_id' => $hesap['VarsayilanAtanan'] ?: null,
                'MesajKonusmalari_KonusmaDurum_id'    => self::acikDurumId($db),
                'OlusturanKullanici'                  => self::SISTEM_KULLANICI,
                'OlusturmaTarihi'                     => $now,
                'Durum'                               => 1,
            ]);
        } catch (Throwable $e) {
            // Eşzamanlı ilk mesaj: tekil indeks (Hesap_id, KarsiTarafID) diğerini yakaladı
            $k = $db->fetchOne($sql, [$hesap['id'], $karsi]);
            if ($k) return $k;
            throw $e;
        }
        $k = $db->fetchOne($sql, [$hesap['id'], $karsi]);
        if (!$k) throw new RuntimeException("Konusma acilamadi karsi=$karsi");
        return $k;
    }

    private static function profilGuncelle(Database $db, array $hesap, string $karsi, int $konusmaId, array $cfg): void
    {
        $p = self::profil($hesap, $karsi, $cfg);
        if ($p['ad'] === null) return;
        $db->update('MesajKonusmalari', [
            'MesajKonusmalari_KarsiTarafAdi' => $p['ad'],
            'MesajKonusmalari_KarsiTarafKullaniciAdi' => $p['kullaniciAdi'],
            'MesajKonusmalari_ProfilResmi'   => $p['resim'],
            'GuncellemeTarihi'               => date('Y-m-d H:i:s'),
        ], ['MesajKonusmalari_id' => $konusmaId]);
    }

    /** Karşı tarafın profili (FB: PSID, IG: IGSID). Hata/izin yoksa boş döner; kayıt yine açılır. */
    private static function profil(array $hesap, string $psid, array $cfg): array
    {
        $bos   = ['ad' => null, 'kullaniciAdi' => null, 'resim' => null];
        $token = (string)($hesap['Token'] ?? '');
        $base  = rtrim((string)($cfg['BaseURL'] ?? ''), '/');
        if ($token === '' || $base === '') return $bos;
        $ig = ($hesap['Kanal'] ?? 'FB') === 'IG';

        $url = $base . '/' . rawurlencode($psid) . '?' . http_build_query([
            'fields'          => $ig ? 'name,username,profile_pic' : 'first_name,last_name,name,profile_pic',
            'access_token'    => $token,
            'appsecret_proof' => hash_hmac('sha256', $token, (string)($cfg['AppSecret'] ?? '')),
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_SSL_VERIFYPEER => false]);
        $d = json_decode((string)curl_exec($ch), true) ?: [];
        if (isset($d['error'])) {
            self::log('Profil alinamadi psid=' . $psid . ' ' . ($d['error']['message'] ?? ''));
            return $bos;
        }
        $ad = trim((string)($d['name'] ?? trim(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? ''))));
        $ka = trim((string)($d['username'] ?? ''));
        if ($ad === '' && $ka !== '') $ad = '@' . $ka;     // IG'de ad boş olabilir
        return [
            'ad'           => $ad !== '' ? mb_substr($ad, 0, 200) : null,
            'kullaniciAdi' => $ka !== '' ? mb_substr($ka, 0, 100) : null,
            'resim'        => isset($d['profile_pic']) ? mb_substr((string)$d['profile_pic'], 0, 1000) : null,
        ];
    }

    /**
     * Mesajda cep telefonu geçiyorsa konuşmaya yazar; konuşma başvuruya bağlı değilse
     * aynı numaralı en son başvuruya otomatik bağlar (BaglayanKullanici NULL = otomatik).
     */
    private static function telefonYakala(Database $db, array $konusma, string $metin): void
    {
        if ($metin === '' || !empty($konusma['MesajKonusmalari_Telefon'])) return;
        $rakam = preg_replace('/\D+/', '', $metin);
        if (!preg_match('/(?:90|0)?(5\d{9})/', $rakam, $m)) return;
        $tel = $m[1];

        $alan = ['MesajKonusmalari_Telefon' => $tel, 'GuncellemeTarihi' => date('Y-m-d H:i:s')];
        if (empty($konusma['MesajKonusmalari_Basvurular_id'])) {
            $b = $db->fetchOne("
                SELECT TOP 1 Basvurular_id FROM Basvurular
                WHERE phoneAreaNumber = ? AND phoneNumber = ?
                ORDER BY Basvurular_id DESC", [substr($tel, 0, 3), substr($tel, 3)]);
            if ($b) {
                $alan['MesajKonusmalari_Basvurular_id'] = $b['Basvurular_id'];
                $alan['MesajKonusmalari_BaglamaTarihi'] = date('Y-m-d H:i:s');
            }
        }
        $db->update('MesajKonusmalari', $alan, ['MesajKonusmalari_id' => $konusma['MesajKonusmalari_id']]);
    }

    private static function durumId(Database $db, string $kod): ?int
    {
        if (!array_key_exists($kod, self::$durumOnbellek)) {
            $r = $db->fetchOne("SELECT tanim_MesajDurumlari_id AS id FROM tanim_MesajDurumlari WHERE tanim_MesajDurumlari_Kod = ? AND Durum = 1", [$kod]);
            self::$durumOnbellek[$kod] = $r ? (int)$r['id'] : null;
        }
        return self::$durumOnbellek[$kod];
    }

    /** İlk açık (kapanış olmayan) konuşma durumu — sıralamada ilk = "Yeni". */
    private static function acikDurumId(Database $db): int
    {
        static $id = null;
        if ($id === null) {
            $r = $db->fetchOne("SELECT TOP 1 tanim_MesajKonusmaDurumlari_id AS id FROM tanim_MesajKonusmaDurumlari
                                WHERE tanim_MesajKonusmaDurumlari_Kapanis = 0 AND Durum = 1
                                ORDER BY tanim_MesajKonusmaDurumlari_Sira, tanim_MesajKonusmaDurumlari_id");
            if (!$r) throw new RuntimeException('Acik konusma durumu tanimi yok');
            $id = (int)$r['id'];
        }
        return $id;
    }

    /** Meta timestamp (ms) → yerel 'Y-m-d H:i:s' (sunucu saat dilimi). */
    /**
     * Meta lead formu doldurulunca gelen otomatik mesaj (tanim_MesajFormIfadeleri ile başlar):
     * konuşmaya form tarihi yazılır ve form anı + pencere kadar gizlenir. Pencere içindeki otomatik ekler
     * (Ara kartı, Meta hazır soruları, form serbest alanı) konuşmayı açmaz; sonradan yazılan gerçek mesaj açar.
     * Hata mesaj kaydını etkilemez.
     */
    private static function formIsaretle(Database $db, int $konusmaId, string $metin, string $tarih): void
    {
        if ($metin === '') return;
        try {
            $f = $db->fetchOne("
                SELECT TOP 1 tanim_MesajFormIfadeleri_PencereSaniye AS pencere FROM tanim_MesajFormIfadeleri
                WHERE Durum = 1 AND ? LIKE tanim_MesajFormIfadeleri_Ifade + N'%'
                ORDER BY tanim_MesajFormIfadeleri_Sira", [mb_substr($metin, 0, 400)]);
            if (!$f) return;
            $gizle = date('Y-m-d H:i:s', strtotime($tarih) + max(0, (int)$f['pencere']));
            $db->execute("
                UPDATE MesajKonusmalari SET
                    MesajKonusmalari_FormTarihi        = CASE WHEN ISNULL(MesajKonusmalari_FormTarihi, '19000101') < ? THEN ? ELSE MesajKonusmalari_FormTarihi END,
                    MesajKonusmalari_GizlemeTarihi     = CASE WHEN ISNULL(MesajKonusmalari_GizlemeTarihi, '19000101') < ? THEN ? ELSE MesajKonusmalari_GizlemeTarihi END,
                    MesajKonusmalari_GizleyenKullanici = NULL
                WHERE MesajKonusmalari_id = ?", [$tarih, $tarih, $gizle, $gizle, $konusmaId]);
        } catch (Throwable $e) {
            self::log('HATA form isaretleme konusma=' . $konusmaId . ' ' . $e->getMessage());
        }
    }

    private static function msTarih($ms): string
    {
        return is_numeric($ms) && $ms > 0 ? date('Y-m-d H:i:s', intdiv((int)$ms, 1000)) : date('Y-m-d H:i:s');
    }

    private static function log(string $mesaj): void
    {
        @file_put_contents(self::LOG, date('Y-m-d H:i:s') . ' ' . $mesaj . PHP_EOL, FILE_APPEND);
    }
}

