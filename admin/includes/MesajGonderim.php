<?php
/**
 * Mesaj Merkezi — giden mesajlar (Messenger / Instagram DM, yorum yanıtları).
 *
 *   dmGonder     → POST /{hesap}/messages   (24 saat içi RESPONSE, 7 güne kadar HUMAN_AGENT etiketi)
 *   yorumYanitla → FB: POST /{yorum}/comments · IG: POST /{yorum}/replies (herkese açık)
 *   ozelYanit    → POST /{hesap}/messages recipient.comment_id (yorum başına 1 kez, DM olarak)
 *
 * Başarılı gönderim Mesajlar / MesajYorumlari'na bizim satırımız olarak yazılır; webhook'tan gelen
 * echo aynı platform ID'sini taşıdığı için ikinci kez kaydedilmez (MesajMerkezi tekrar kontrolü).
 * Echo bizden önce gelirse tekil indeks yakalar, mevcut satıra gönderen kullanıcı işlenir.
 * Hatalı gönderim de HATA durumuyla kaydedilir (yazışmada görünsün).
 *
 * Webhook (MesajMerkezi) bu sınıfı kullanmaz; buradaki hata gelen mesaj akışını etkilemez.
 */
class MesajGonderim
{
    private const LOG          = __DIR__ . '/../../logs/mesaj-gonderim.log';
    public const  METIN_SINIRI = 2000;            // Meta mesaj metni sınırı
    private const PENCERE_SAAT = 24;              // standart mesajlaşma penceresi
    private const ETIKET_GUN   = 7;               // HUMAN_AGENT etiketi süresi

    /** Aktif Meta entegrasyonu → ['BaseURL','AppSecret'] */
    public static function config(Database $db): ?array
    {
        $r = $db->fetchOne("
            SELECT TOP 1 Entegrasyonlar_BaseURL AS BaseURL, Entegrasyonlar_ApiKey AS AppSecret
            FROM Entegrasyonlar WHERE Entegrasyonlar_Tip = 'meta' AND Durum = 1
            ORDER BY Entegrasyonlar_id DESC");
        if (!$r || empty($r['BaseURL'])) return null;
        $r['BaseURL'] = rtrim((string)$r['BaseURL'], '/');
        return $r;
    }

    /** Hesap + token (FB: ReklamFacebookSayfalari token'ı yedek) */
    public static function hesap(Database $db, int $hesapId): ?array
    {
        return $db->fetchOne("
            SELECT h.MesajHesaplari_id AS id, h.MesajHesaplari_HesapID AS HesapID, k.tanim_MesajKanallari_Kod AS Kanal,
                   COALESCE(NULLIF(h.MesajHesaplari_Token, ''), s.ReklamFacebookSayfalari_Token) AS Token
            FROM MesajHesaplari h
            JOIN tanim_MesajKanallari k ON k.tanim_MesajKanallari_id = h.MesajHesaplari_Kanal_id
            LEFT JOIN ReklamFacebookSayfalari s ON s.ReklamFacebookSayfalari_id = h.MesajHesaplari_ReklamSayfa_id
            WHERE h.MesajHesaplari_id = ? AND h.Durum = 1", [$hesapId]) ?: null;
    }

    /**
     * HUMAN_AGENT etiketi Meta onaylı mı? (App Review "Human Agent" izni)
     * EntegrasyonKanallari_Ayarlar JSON {"human_agent": true} — onay gelince elle işaretlenir.
     * Onaysız etiketli gönderim (#100) "Önceden onay olmadan mesajlar HUMAN_AGENT ile etiketlenemez" döner.
     */
    public static function temsilciEtiketiOnayli(Database $db): bool
    {
        static $onay = null;
        if ($onay !== null) return $onay;
        $onay = false;
        $satirlar = $db->fetchAll("
            SELECT k.EntegrasyonKanallari_Ayarlar AS Ayarlar
            FROM Entegrasyonlar e
            JOIN EntegrasyonKanallari k ON k.EntegrasyonKanallari_Entegrasyon_id = e.Entegrasyonlar_id AND k.Durum = 1
            WHERE e.Entegrasyonlar_Tip = 'meta' AND e.Durum = 1");
        foreach ($satirlar as $r) {
            $ayar = json_decode((string)($r['Ayarlar'] ?? ''), true) ?: [];
            if (!empty($ayar['human_agent'])) { $onay = true; break; }
        }
        return $onay;
    }

    /**
     * Gönderim penceresi: ['izin'=>bool, 'etiket'=>null|'HUMAN_AGENT', 'aciklama'=>string]
     */
    public static function pencere(?string $sonGelen, bool $etiketOnayli = false): array
    {
        if (!$sonGelen) return ['izin' => false, 'etiket' => null, 'aciklama' => 'Kişiden gelen mesaj yok; ilk mesajı biz başlatamayız.'];
        $gecen = time() - strtotime($sonGelen);
        if ($gecen <= self::PENCERE_SAAT * 3600) return ['izin' => true, 'etiket' => null, 'aciklama' => ''];
        if ($gecen <= self::ETIKET_GUN * 86400) {
            if (!$etiketOnayli) {
                return ['izin' => false, 'etiket' => null, 'aciklama' => 'Kişinin son mesajının üzerinden 24 saat geçti; Meta "temsilci yanıtı" izni onaylanmadığı için mesaj gönderilemiyor. Kişi yeniden yazınca yanıtlayabilirsiniz.'];
            }
            return ['izin' => true, 'etiket' => 'HUMAN_AGENT', 'aciklama' => '24 saat geçti; mesaj "temsilci yanıtı" etiketiyle gider (7 güne kadar).'];
        }
        return ['izin' => false, 'etiket' => null, 'aciklama' => 'Son mesajın üzerinden 7 günden fazla geçti; Meta bu kişiye mesaj gönderilmesine izin vermiyor.'];
    }

    // ─── DM ────────────────────────────────────────────────────────────────────

    /** @return array ['ok'=>bool, 'mesaj'=>string, 'mesaj_id'=>?int] */
    public static function dmGonder(Database $db, int $konusmaId, string $metin, int $kullaniciId, ?int $sablonId = null, bool $otomatik = false): array
    {
        $metin = trim($metin);
        if ($metin === '') return self::sonuc(false, 'Mesaj boş olamaz.');
        if (mb_strlen($metin) > self::METIN_SINIRI) return self::sonuc(false, 'Mesaj ' . self::METIN_SINIRI . ' karakteri geçemez.');

        $k = $db->fetchOne("
            SELECT MesajKonusmalari_id, MesajKonusmalari_Hesap_id, MesajKonusmalari_KarsiTarafID, MesajKonusmalari_SonGelenMesajTarihi
            FROM MesajKonusmalari WHERE MesajKonusmalari_id = ? AND Durum = 1", [$konusmaId]);
        if (!$k) return self::sonuc(false, 'Konuşma bulunamadı.');

        $p = self::pencere($k['MesajKonusmalari_SonGelenMesajTarihi'] ?? null, self::temsilciEtiketiOnayli($db));
        if (!$p['izin']) return self::sonuc(false, $p['aciklama']);

        $cfg   = self::config($db);
        $hesap = self::hesap($db, (int)$k['MesajKonusmalari_Hesap_id']);
        if (!$cfg || !$hesap || empty($hesap['Token'])) return self::sonuc(false, 'Hesabın erişim anahtarı bulunamadı.');

        $alan = [
            'recipient'      => json_encode(['id' => (string)$k['MesajKonusmalari_KarsiTarafID']]),
            'message'        => json_encode(['text' => $metin], JSON_UNESCAPED_UNICODE),
            'messaging_type' => $p['etiket'] ? 'MESSAGE_TAG' : 'RESPONSE',
        ];
        if ($p['etiket']) $alan['tag'] = $p['etiket'];

        $r   = self::post($cfg, $hesap, '/' . rawurlencode((string)$hesap['HesapID']) . '/messages', $alan);
        $mid = (string)($r['data']['message_id'] ?? '');
        $now = date('Y-m-d H:i:s');

        $satir = [
            'Mesajlar_Konusma_id'           => $konusmaId,
            'Mesajlar_PlatformMesajID'      => $mid !== '' ? $mid : null,
            'Mesajlar_Gelen'                => 0,
            'Mesajlar_Tur'                  => 'text',
            'Mesajlar_Metin'                => $metin,
            'Mesajlar_Sablon_id'            => $sablonId ?: null,
            'Mesajlar_Otomatik'             => $otomatik ? 1 : 0,
            'Mesajlar_GonderenKullanici_id' => $kullaniciId ?: null,
            'Mesajlar_MesajEtiketi'         => $p['etiket'],
            'Mesajlar_MesajDurum_id'        => self::durumId($db, $r['ok'] && $mid !== '' ? 'GONDERILDI' : 'HATA'),
            'Mesajlar_Hata'                 => $r['ok'] && $mid !== '' ? null : mb_substr(self::hata($r), 0, 500),
            'Mesajlar_MesajTarihi'          => $now,
            'OlusturanKullanici'            => $kullaniciId ?: 1,
            'OlusturmaTarihi'               => $now,
            'Durum'                         => 1,
        ];

        if (!$r['ok'] || $mid === '') {
            self::log("DM HATA konusma=$konusmaId " . self::hata($r));
            $id = $db->insert('Mesajlar', $satir);
            return self::sonuc(false, 'Meta mesajı kabul etmedi: ' . self::hata($r), (int)$id);
        }

        $id = self::mesajKaydet($db, $satir, $mid, $kullaniciId, $sablonId, $otomatik, $p['etiket']);
        $db->execute("
            UPDATE MesajKonusmalari SET
                MesajKonusmalari_SonMesajTarihi = ?, MesajKonusmalari_SonMesajOzet = ?,
                MesajKonusmalari_OkunmamisSayisi = CASE WHEN ? = 1 THEN MesajKonusmalari_OkunmamisSayisi ELSE 0 END,
                GuncelleyenKullanici = ?, GuncellemeTarihi = ?
            WHERE MesajKonusmalari_id = ?",
            [$now, mb_substr(preg_replace('/\s+/u', ' ', $metin), 0, 200), $otomatik ? 1 : 0, $kullaniciId ?: 1, $now, $konusmaId]);
        if ($sablonId) self::sablonSay($db, $sablonId);

        return self::sonuc(true, 'Mesaj gönderildi.', $id);
    }

    // ─── Yorumlar ──────────────────────────────────────────────────────────────

    /** Yorumun altına herkese açık yanıt */
    public static function yorumYanitla(Database $db, int $yorumId, string $metin, int $kullaniciId, ?int $sablonId = null): array
    {
        $metin = trim($metin);
        if ($metin === '') return self::sonuc(false, 'Yanıt boş olamaz.');
        if (mb_strlen($metin) > self::METIN_SINIRI) return self::sonuc(false, 'Yanıt ' . self::METIN_SINIRI . ' karakteri geçemez.');

        $y = self::yorum($db, $yorumId);
        if (!$y) return self::sonuc(false, 'Yorum bulunamadı.');

        $cfg   = self::config($db);
        $hesap = self::hesap($db, (int)$y['MesajYorumlari_Hesap_id']);
        if (!$cfg || !$hesap || empty($hesap['Token'])) return self::sonuc(false, 'Hesabın erişim anahtarı bulunamadı.');

        $yol = '/' . rawurlencode((string)$y['MesajYorumlari_YorumID']) . ($hesap['Kanal'] === 'IG' ? '/replies' : '/comments');
        $r   = self::post($cfg, $hesap, $yol, ['message' => $metin]);
        $yid = (string)($r['data']['id'] ?? '');
        if (!$r['ok'] || $yid === '') {
            self::log("YORUM HATA yorum=$yorumId " . self::hata($r));
            return self::sonuc(false, 'Meta yanıtı kabul etmedi: ' . self::hata($r));
        }

        $now = date('Y-m-d H:i:s');
        try {
            $db->insert('MesajYorumlari', [
                'MesajYorumlari_Hesap_id'             => $y['MesajYorumlari_Hesap_id'],
                'MesajYorumlari_YorumID'              => $yid,
                'MesajYorumlari_UstYorumID'           => $y['MesajYorumlari_YorumID'],
                'MesajYorumlari_GonderiID'            => $y['MesajYorumlari_GonderiID'],
                'MesajYorumlari_GonderiLink'          => $y['MesajYorumlari_GonderiLink'],
                'MesajYorumlari_Gelen'                => 0,
                'MesajYorumlari_KarsiTarafID'         => $hesap['HesapID'],
                'MesajYorumlari_Metin'                => $metin,
                'MesajYorumlari_YorumTarihi'          => $now,
                'MesajYorumlari_Sablon_id'            => $sablonId ?: null,
                'MesajYorumlari_YanitlayanKullanici_id' => $kullaniciId ?: null,
                'OlusturanKullanici'                  => $kullaniciId ?: 1,
                'OlusturmaTarihi'                     => $now,
                'Durum'                               => 1,
            ]);
        } catch (Throwable $e) {
            // Webhook bizden önce kaydetti: yalnız yanıtlayanı işle
            $db->execute("UPDATE MesajYorumlari SET MesajYorumlari_YanitlayanKullanici_id = ?, MesajYorumlari_Sablon_id = ?, GuncellemeTarihi = GETDATE()
                          WHERE MesajYorumlari_Hesap_id = ? AND MesajYorumlari_YorumID = ?",
                          [$kullaniciId ?: null, $sablonId ?: null, $y['MesajYorumlari_Hesap_id'], $yid]);
        }
        $db->execute("UPDATE MesajYorumlari SET MesajYorumlari_Yanitlandi = 1, MesajYorumlari_YanitlayanKullanici_id = ?,
                             GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
                      WHERE MesajYorumlari_id = ?", [$kullaniciId ?: null, $kullaniciId ?: 1, $yorumId]);
        if ($sablonId) self::sablonSay($db, $sablonId);

        return self::sonuc(true, 'Yanıt yayınlandı.');
    }

    /** Yorum sahibine DM (özel yanıt) — yorum başına 1 kez, 7 gün içinde */
    public static function ozelYanit(Database $db, int $yorumId, string $metin, int $kullaniciId, ?int $sablonId = null, bool $otomatik = false): array
    {
        $metin = trim($metin);
        if ($metin === '') return self::sonuc(false, 'Mesaj boş olamaz.');
        if (mb_strlen($metin) > self::METIN_SINIRI) return self::sonuc(false, 'Mesaj ' . self::METIN_SINIRI . ' karakteri geçemez.');

        $y = self::yorum($db, $yorumId);
        if (!$y) return self::sonuc(false, 'Yorum bulunamadı.');
        if (!empty($y['MesajYorumlari_OzelYanitTarihi'])) return self::sonuc(false, 'Bu yoruma daha önce özel mesaj gönderildi (Meta yorum başına bir kez izin verir).');
        if ((int)$y['MesajYorumlari_Gelen'] !== 1) return self::sonuc(false, 'Kendi yorumumuza özel mesaj gönderilemez.');
        if (time() - strtotime((string)$y['MesajYorumlari_YorumTarihi']) > self::ETIKET_GUN * 86400) {
            return self::sonuc(false, 'Yorumun üzerinden 7 günden fazla geçti; özel mesaj gönderilemez.');
        }

        $cfg   = self::config($db);
        $hesap = self::hesap($db, (int)$y['MesajYorumlari_Hesap_id']);
        if (!$cfg || !$hesap || empty($hesap['Token'])) return self::sonuc(false, 'Hesabın erişim anahtarı bulunamadı.');

        $r = self::post($cfg, $hesap, '/' . rawurlencode((string)$hesap['HesapID']) . '/messages', [
            'recipient' => json_encode(['comment_id' => (string)$y['MesajYorumlari_YorumID']]),
            'message'   => json_encode(['text' => $metin], JSON_UNESCAPED_UNICODE),
        ]);
        $mid   = (string)($r['data']['message_id'] ?? '');
        $karsi = (string)($r['data']['recipient_id'] ?? ($y['MesajYorumlari_KarsiTarafID'] ?? ''));
        if (!$r['ok'] || $mid === '') {
            self::log("OZEL HATA yorum=$yorumId " . self::hata($r));
            return self::sonuc(false, 'Meta mesajı kabul etmedi: ' . self::hata($r));
        }

        $now       = date('Y-m-d H:i:s');
        $mesajId   = null;
        $konusmaId = $karsi !== '' ? self::konusmaBulAc($db, (int)$y['MesajYorumlari_Hesap_id'], $karsi, $y['MesajYorumlari_KarsiTarafAdi'] ?? null, $kullaniciId) : null;
        if ($konusmaId) {
            $mesajId = self::mesajKaydet($db, [
                'Mesajlar_Konusma_id'           => $konusmaId,
                'Mesajlar_PlatformMesajID'      => $mid,
                'Mesajlar_Gelen'                => 0,
                'Mesajlar_Tur'                  => 'text',
                'Mesajlar_Metin'                => $metin,
                'Mesajlar_Sablon_id'            => $sablonId ?: null,
                'Mesajlar_Otomatik'             => $otomatik ? 1 : 0,
                'Mesajlar_GonderenKullanici_id' => $kullaniciId ?: null,
                'Mesajlar_MesajDurum_id'        => self::durumId($db, 'GONDERILDI'),
                'Mesajlar_MesajTarihi'          => $now,
                'OlusturanKullanici'            => $kullaniciId ?: 1,
                'OlusturmaTarihi'               => $now,
                'Durum'                         => 1,
            ], $mid, $kullaniciId, $sablonId, $otomatik, null);
            $db->execute("UPDATE MesajKonusmalari SET MesajKonusmalari_SonMesajTarihi = ?, MesajKonusmalari_SonMesajOzet = ?, GuncellemeTarihi = ?
                          WHERE MesajKonusmalari_id = ?", [$now, mb_substr(preg_replace('/\s+/u', ' ', $metin), 0, 200), $now, $konusmaId]);
        }
        $db->execute("UPDATE MesajYorumlari SET MesajYorumlari_OzelYanitTarihi = ?, MesajYorumlari_Konusma_id = COALESCE(?, MesajYorumlari_Konusma_id),
                             MesajYorumlari_Yanitlandi = 1, MesajYorumlari_YanitlayanKullanici_id = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                      WHERE MesajYorumlari_id = ?", [$now, $konusmaId, $kullaniciId ?: null, $kullaniciId ?: 1, $now, $yorumId]);
        if ($sablonId) self::sablonSay($db, $sablonId);

        return self::sonuc(true, 'Özel mesaj gönderildi.', $mesajId);
    }

    // ─── Yardımcılar ───────────────────────────────────────────────────────────

    private static function yorum(Database $db, int $yorumId): ?array
    {
        return $db->fetchOne("SELECT * FROM MesajYorumlari WHERE MesajYorumlari_id = ? AND Durum = 1", [$yorumId]) ?: null;
    }

    /** Mesajlar satırı; echo bizden önce geldiyse mevcut satıra gönderen bilgisi işlenir. */
    private static function mesajKaydet(Database $db, array $satir, string $mid, int $kullaniciId, ?int $sablonId, bool $otomatik, ?string $etiket): ?int
    {
        try {
            return (int)$db->insert('Mesajlar', $satir);
        } catch (Throwable $e) {
            $m = $db->fetchOne("SELECT Mesajlar_id FROM Mesajlar WHERE Mesajlar_PlatformMesajID = ?", [$mid]);
            if (!$m) throw $e;
            $db->execute("UPDATE Mesajlar SET Mesajlar_GonderenKullanici_id = ?, Mesajlar_Sablon_id = ?, Mesajlar_Otomatik = ?,
                                 Mesajlar_MesajEtiketi = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
                          WHERE Mesajlar_id = ?",
                          [$kullaniciId ?: null, $sablonId ?: null, $otomatik ? 1 : 0, $etiket, $kullaniciId ?: 1, $m['Mesajlar_id']]);
            return (int)$m['Mesajlar_id'];
        }
    }

    /** Özel yanıt sonrası konuşma (yoksa açılır; ilk açık durumla) */
    private static function konusmaBulAc(Database $db, int $hesapId, string $karsi, ?string $ad, int $kullaniciId): ?int
    {
        $sql = "SELECT MesajKonusmalari_id FROM MesajKonusmalari WHERE MesajKonusmalari_Hesap_id = ? AND MesajKonusmalari_KarsiTarafID = ?";
        $k = $db->fetchOne($sql, [$hesapId, $karsi]);
        if ($k) return (int)$k['MesajKonusmalari_id'];

        $d = $db->fetchOne("SELECT TOP 1 tanim_MesajKonusmaDurumlari_id AS id FROM tanim_MesajKonusmaDurumlari
                            WHERE tanim_MesajKonusmaDurumlari_Kapanis = 0 AND Durum = 1
                            ORDER BY tanim_MesajKonusmaDurumlari_Sira, tanim_MesajKonusmaDurumlari_id");
        if (!$d) return null;
        try {
            $db->insert('MesajKonusmalari', [
                'MesajKonusmalari_Hesap_id'        => $hesapId,
                'MesajKonusmalari_KarsiTarafID'    => $karsi,
                'MesajKonusmalari_KarsiTarafAdi'   => $ad ? mb_substr($ad, 0, 200) : null,
                'MesajKonusmalari_KonusmaDurum_id' => $d['id'],
                'OlusturanKullanici'               => $kullaniciId ?: 1,
                'OlusturmaTarihi'                  => date('Y-m-d H:i:s'),
                'Durum'                            => 1,
            ]);
        } catch (Throwable $e) {
            // eşzamanlı açılış: tekil indeks
        }
        $k = $db->fetchOne($sql, [$hesapId, $karsi]);
        return $k ? (int)$k['MesajKonusmalari_id'] : null;
    }

    private static function sablonSay(Database $db, int $sablonId): void
    {
        $db->execute("UPDATE MesajSablonlari SET MesajSablonlari_KullanimSayisi = MesajSablonlari_KullanimSayisi + 1 WHERE MesajSablonlari_id = ?", [$sablonId]);
    }

    public static function durumId(Database $db, string $kod): ?int
    {
        static $onbellek = [];
        if (!array_key_exists($kod, $onbellek)) {
            $r = $db->fetchOne("SELECT tanim_MesajDurumlari_id AS id FROM tanim_MesajDurumlari WHERE tanim_MesajDurumlari_Kod = ? AND Durum = 1", [$kod]);
            $onbellek[$kod] = $r ? (int)$r['id'] : null;
        }
        return $onbellek[$kod];
    }

    /** Graph POST → ['ok','kod','data'] (token loglanmaz) */
    private static function post(array $cfg, array $hesap, string $yol, array $alan): array
    {
        $token = (string)$hesap['Token'];
        $alan['access_token']    = $token;
        $alan['appsecret_proof'] = hash_hmac('sha256', $token, (string)$cfg['AppSecret']);

        $ch = curl_init($cfg['BaseURL'] . $yol);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($alan),
            CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $cevap = curl_exec($ch);
        $kod   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err   = curl_error($ch);
        $data  = json_decode((string)$cevap, true) ?: [];
        if ($err) $data['error']['message'] = 'Bağlantı hatası: ' . $err;
        return ['ok' => ($kod >= 200 && $kod < 300 && !$err && !isset($data['error'])), 'kod' => $kod, 'data' => $data];
    }

    private static function hata(array $r): string
    {
        $e = $r['data']['error'] ?? [];
        $m = (string)(($e['error_user_msg'] ?? '') ?: ($e['message'] ?? '') ?: ('HTTP ' . $r['kod']));
        if (!empty($e['error_subcode'])) $m .= " [alt kod $e[error_subcode]]";
        if (!empty($e['fbtrace_id']))    $m .= " [trace $e[fbtrace_id]]";
        return isset($e['code']) ? "($e[code]) $m" : $m;
    }

    private static function sonuc(bool $ok, string $mesaj, ?int $mesajId = null): array
    {
        return ['ok' => $ok, 'mesaj' => $mesaj, 'mesaj_id' => $mesajId];
    }

    private static function log(string $mesaj): void
    {
        @file_put_contents(self::LOG, date('Y-m-d H:i:s') . ' ' . $mesaj . PHP_EOL, FILE_APPEND);
    }
}
