<?php
/**
 * Santral çağrı kaydı: her gelen/giden çağrı bir başvurunun İletişim Geçmişi'ne yazılır.
 *
 * Akış (panel telefonu çağrı bitince /admin/api/santral-cagri.php → bitti):
 *   1. Numaranın son 10 hanesi (alan 3 + numara 7) ile başvuru aranır — yetki kapsamı UYGULANMAZ:
 *      numara başka birimin başvurusuna aitse oraya yazılır (mükerrer başvuru açılmaz).
 *      Birden çok eşleşmede: temsilciye atanan, yoksa en yeni.
 *      Tıkla-ara bağlamı (basvuru_id) numarası tutuyorsa doğrudan o başvuru.
 *   2. Eşleşme yoksa başvuru otomatik açılır (telefon dolu, görüşen temsilciye atanır).
 *   3. SantralCagrilari'na satır yazılır.
 *   4. Cevaplanmadıysa: arama sonucu koduna bağlı iletişim durumu çağrı satırına ve başvurunun son
 *      durumuna yazılır; İletişim Geçmişi'ne ayrı satır açılmaz (formda çağrı satırı olarak görünür).
 *      Cevaplandıysa: Dispo — temsilci sonucYaz() ile durum + not girer, kayıt çağrıya bağlanır.
 *
 * Yetki "kendi çağrın": sonucu yalnız çağrının temsilcisi, yalnız bir kez yazabilir; başvuruya
 * erişim yetkisi gerekmez (başka birimin başvurusuna yazılabilmesi bu yüzden).
 * 10 haneden kısa numara (dahili görüşme) başvuruya yazılmaz, yalnız SantralCagrilari'na girer.
 */

require_once __DIR__ . '/BasvuruIletisim.php';
require_once __DIR__ . '/SantralAramaSonuc.php';

final class SantralCagriServisi
{
    /** Temsilcisi olmayan (CDR) kayıtların OlusturanKullanici değeri */
    private const SISTEM_KULLANICI = 1;
    /** Panel kaydıyla CDR eşleşmesinde başlangıç saati toleransı (sn) */
    private const CDR_ESLESME_SN = 120;

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /** Numaranın son 10 hanesi; 10 haneden kısaysa '' */
    public static function son10(string $numara): string
    {
        $d = preg_replace('/\D/', '', $numara);
        return strlen($d) >= 10 ? substr($d, -10) : '';
    }

    /** Numaraya ait başvurular: temsilciye atanan önce, sonra en yeni */
    public function numaraBasvurulari(string $son10, int $kid, int $limit = 20): array
    {
        if ($son10 === '') return [];
        return $this->db->fetchAll("
            SELECT TOP ($limit) b.Basvurular_id AS id,
                   LTRIM(RTRIM(CONCAT(b.Isim, ' ', b.Soyisim))) AS ad,
                   CONVERT(VARCHAR(10), b.OlusturmaTarihi, 104) AS tarih,
                   idr.BasvuruIletisimDurum_Mesaj AS iletisim,
                   CASE WHEN b.Basvurular_AtananKullanici_ID = ? THEN 1 ELSE 0 END AS bana_atanan
            FROM dbo.Basvurular b
            LEFT JOIN dbo.BasvuruIletisimDurum idr ON idr.BasvuruIletisimDurum_id = b.Basvurular_IletisimDurum_ID
            WHERE b.phoneAreaNumber = ? AND b.phoneNumber = ?
            ORDER BY CASE WHEN b.Basvurular_AtananKullanici_ID = ? THEN 0 ELSE 1 END, b.OlusturmaTarihi DESC, b.Basvurular_id DESC
        ", [$kid, substr($son10, 0, 3), substr($son10, 3), $kid]);
    }

    /**
     * Eşleşme yoksa: telefonu dolu başvuru açar. Görüşen temsilci varsa ona atanır;
     * yoksa (CDR'dan gelen, kimsenin açmadığı çağrı) atanmamış kalır ve dağıtım havuzuna girer.
     */
    private function basvuruOlustur(string $son10, int $kid, string $yon, string $kaynak): int
    {
        $simdi = date('Y-m-d H:i:s');
        $olusturan = $kid ?: self::SISTEM_KULLANICI;
        $id = (int)$this->db->insert('Basvurular', [
            'phoneCountryNumber'            => '90',
            'phoneAreaNumber'               => substr($son10, 0, 3),
            'phoneNumber'                   => substr($son10, 3),
            'Basvuru_Aciklama'              => ($kaynak === 'cdr' ? 'Santral' : 'Panel telefonu') . ': ' . ($yon === 'gelen' ? 'gelen' : 'giden')
                                               . ' çağrıdan otomatik açıldı (90' . $son10 . ')',
            'OlusturanKullanici'            => $olusturan,
            'OlusturmaTarihi'               => $simdi,
            'GuncelleyenKullanici'          => $olusturan,
            'GuncellemeTarihi'              => $simdi,
            'Basvurular_AtananKullanici_ID' => $kid ?: null,
            'Basvurular_AtamaTarihi'        => $kid ? $simdi : null,
        ]);
        $sonra = $this->db->fetchOne("SELECT * FROM Basvurular WHERE Basvurular_id = ?", [$id]);
        basvuruLogKaydet($this->db, $id, 'EKLE', null, $sonra, $olusturan, ($kaynak === 'cdr' ? 'Santral CDR' : 'Panel telefonu') . ': numaraya ait başvuru yoktu, otomatik açıldı');
        return $id;
    }

    /** Panel telefonu: çağrı bitti → kaydet + pencereye özet (Dispo gerekiyorsa adaylarla) */
    public function bitti(array $c, int $kid): array
    {
        $c['kaynak'] = 'panel';
        return $this->ozet($this->kaydet($c, $kid), $kid);
    }

    /**
     * Çağrıyı kaydeder (panel ya da CDR).
     * @param array $c yon (giden|gelen), numara, cevaplandi, sonuc (kod), sip_kodu, calma_sn, konusma_sn,
     *                 call_id, basvuru_id (tıkla-ara bağlamı), dahili, neden (açıklama),
     *                 kaynak (panel|cdr), baslangic (Y-m-d H:i:s; yoksa şimdi − süre), uniqueid (CDR linkedid), kayit (ses dosyası)
     * @param int $kid Görüşen/arayan temsilci; 0 = yok (kimsenin açmadığı gelen çağrı)
     * @return int SantralCagrilari_id
     */
    private function kaydet(array $c, int $kid): int
    {
        $kaynak = ($c['kaynak'] ?? 'panel') === 'cdr' ? 'cdr' : 'panel';
        $uniqueid = substr(trim((string)($c['uniqueid'] ?? '')), 0, 150);
        $yon = ($c['yon'] ?? '') === 'gelen' ? 'gelen' : 'giden';
        $numara = substr(preg_replace('/[^\d+*#]/', '', (string)($c['numara'] ?? '')), 0, 20);
        if ($numara === '') throw new InvalidArgumentException('Numara yok.');
        $cevaplandi = !empty($c['cevaplandi']);
        $calma   = max(0, min(86400, (int)($c['calma_sn'] ?? 0)));
        $konusma = $cevaplandi ? max(0, min(86400, (int)($c['konusma_sn'] ?? 0))) : 0;
        $callId  = substr(trim((string)($c['call_id'] ?? '')), 0, 200);

        // Aynı çağrı iki kez bildirilmesin (pencere yenilenmesi / tekrar deneme)
        if ($callId !== '') {
            $var = $this->db->fetchOne("SELECT SantralCagrilari_id AS id FROM dbo.SantralCagrilari WHERE SantralCagrilari_SipCallId = ?", [$callId]);
            if ($var) return (int)$var['id'];
        }
        if ($uniqueid !== '') {
            $var = $this->db->fetchOne("SELECT SantralCagrilari_id AS id FROM dbo.SantralCagrilari WHERE SantralCagrilari_Uniqueid = ?", [$uniqueid]);
            if ($var) return (int)$var['id'];
        }

        $sonuc = null;
        if (!$cevaplandi) {
            $sonuc = (string)($c['sonuc'] ?? '');
            if (!SantralAramaSonuc::gecerliMi($sonuc)) $sonuc = $yon === 'gelen' ? 'gelen_cevapsiz' : 'cevapsiz';
        }

        // Başvuru
        $son10 = self::son10($numara);
        $basvuruId = 0; $olusturuldu = false;
        if ($son10 !== '') {
            $baglam = (int)($c['basvuru_id'] ?? 0);
            if ($baglam > 0) {
                $b = $this->db->fetchOne("SELECT phoneAreaNumber, phoneNumber FROM dbo.Basvurular WHERE Basvurular_id = ?", [$baglam]);
                if ($b && ($b['phoneAreaNumber'] . $b['phoneNumber']) === $son10) $basvuruId = $baglam;
            }
            if (!$basvuruId) {
                $eslesen = $this->numaraBasvurulari($son10, $kid, 1);
                if ($eslesen) $basvuruId = (int)$eslesen[0]['id'];
            }
            if (!$basvuruId) {
                $basvuruId = $this->basvuruOlustur($son10, $kid, $yon, $kaynak);
                $olusturuldu = true;
            }
        }

        // Cevaplanmayan çağrının iletişim durumu (arama sonucu koduna bağlı) çağrı satırına yazılır
        $durum = $sonuc !== null ? SantralAramaSonuc::durumBul($this->db, $sonuc) : null;
        $neden = mb_substr(trim((string)($c['neden'] ?? '')), 0, 250);

        // Kör aktarma (panel telefonu): cevaplanıp başka dahiliye aktarılan çağrı. Sonucu (Dispo) aktarılan temsilci girer.
        $aktarilan = substr(preg_replace('/\D/', '', (string)($c['aktarilan_dahili'] ?? '')), 0, 10);
        if ($cevaplandi && $aktarilan !== '') {
            $sonuc = SantralAramaSonuc::AKTARILDI;
            $hedefAd = mb_substr(trim((string)($c['aktarilan_ad'] ?? '')), 0, 100);
            $neden = mb_substr(($hedefAd !== '' ? $hedefAd . ' (' . $aktarilan . ')' : $aktarilan) . ' dahilisine aktarıldı', 0, 250);
        }

        $basVerilen = !empty($c['baslangic']) ? DateTime::createFromFormat('Y-m-d H:i:s', (string)$c['baslangic']) : false;
        if ($basVerilen) {
            $bas   = $basVerilen;
            $bitis = (clone $bas)->modify('+' . ($calma + $konusma) . ' seconds');
        } else {
            $bitis = new DateTime();
            $bas   = (clone $bitis)->modify('-' . ($calma + $konusma) . ' seconds');
        }
        $kayit = substr(trim((string)($c['kayit'] ?? '')), 0, 255);
        $satir = [
            'SantralCagrilari_Yon'                => $yon,
            'SantralCagrilari_Numara'             => $numara,
            'SantralCagrilari_Kullanici_id'       => $kid ?: null,
            'SantralCagrilari_Dahili'             => substr((string)($c['dahili'] ?? ''), 0, 10) ?: null,
            'SantralCagrilari_Basvuru_id'         => $basvuruId ?: null,
            'SantralCagrilari_BasvuruOlusturuldu' => $olusturuldu ? 1 : 0,
            'SantralCagrilari_Cevaplandi'         => $cevaplandi ? 1 : 0,
            'SantralCagrilari_Sonuc'              => $sonuc,
            'SantralCagrilari_IletisimDurum_ID'   => $durum ? (int)$durum['id'] : null,
            'SantralCagrilari_Aciklama'           => $neden !== '' ? $neden : null,
            'SantralCagrilari_SipKodu'            => (int)($c['sip_kodu'] ?? 0) ?: null,
            'SantralCagrilari_BaslangicTarihi'    => $bas->format('Y-m-d H:i:s'),
            'SantralCagrilari_BitisTarihi'        => $bitis->format('Y-m-d H:i:s'),
            'SantralCagrilari_CalmaSn'            => $calma,
            'SantralCagrilari_KonusmaSn'          => $konusma,
            'SantralCagrilari_SipCallId'          => $callId !== '' ? $callId : null,
            'SantralCagrilari_Kaynak'             => $kaynak,
            'OlusturanKullanici'                  => $kid ?: self::SISTEM_KULLANICI,
            'OlusturmaTarihi'                     => date('Y-m-d H:i:s'),
            'Durum'                               => 1,
        ];
        // CDR alanları (panel kaydında boş; CDR eşitlemesi sonradan bağlar)
        if ($uniqueid !== '') $satir['SantralCagrilari_Uniqueid'] = $uniqueid;
        if ($kayit !== '')    $satir['SantralCagrilari_KayitDosyasi'] = $kayit;
        $cagriId = (int)$this->db->insert('dbo.SantralCagrilari', $satir);

        // Cevaplanmayan çağrı: İletişim Geçmişi'ne ayrı satır açılmaz (formda çağrı satırı olarak görünür);
        // başvurunun son iletişim durumu güncellenir (dağıtım / filtreler buna bakar).
        // CDR çağrıyı birkaç dakika geç yazar: arada girilmiş daha yeni bir Dispo/kayıt ezilmesin diye
        // durum doğrudan yazılmaz, tüm kayıtlar arasında en yenisine eşitlenir.
        if (!$cevaplandi && $basvuruId && $durum) {
            $log = ($kaynak === 'cdr' ? 'Santral CDR: ' : 'Panel telefonu: ') . SantralAramaSonuc::etiket($sonuc);
            if ($kaynak === 'cdr') iletisimSonDurumEsitle($this->db, $basvuruId, $kid ?: self::SISTEM_KULLANICI, $log);
            else basvuruIletisimDurumuYaz($this->db, $basvuruId, (int)$durum['id'], $kid, $log);
        }

        return $cagriId;
    }

    /** Çağrının telefon penceresine dönen özeti (Dispo bekliyorsa aday başvurularla) */
    public function ozet(int $cagriId, int $kid): array
    {
        $r = $this->db->fetchOne("
            SELECT c.SantralCagrilari_id AS id, c.SantralCagrilari_Yon AS yon, c.SantralCagrilari_Numara AS numara,
                   c.SantralCagrilari_Basvuru_id AS basvuru_id, c.SantralCagrilari_BasvuruOlusturuldu AS olusturuldu,
                   c.SantralCagrilari_Cevaplandi AS cevaplandi, c.SantralCagrilari_KonusmaSn AS konusma_sn,
                   c.SantralCagrilari_IletisimGecmisi_id AS gecmis_id, c.SantralCagrilari_Sonuc AS sonuc,
                   c.SantralCagrilari_Kaynak AS kaynak,
                   LTRIM(RTRIM(CONCAT(b.Isim, ' ', b.Soyisim))) AS ad
            FROM dbo.SantralCagrilari c
            LEFT JOIN dbo.Basvurular b ON b.Basvurular_id = c.SantralCagrilari_Basvuru_id
            WHERE c.SantralCagrilari_id = ? AND c.SantralCagrilari_Kullanici_id = ?
        ", [$cagriId, $kid]);
        if (!$r) throw new InvalidArgumentException('Çağrı bulunamadı.');

        // Dispo yalnız panel telefonundaki görüşmede (CDR'dan gelen, panel dışı görüşmeye sonuç istenmez)
        $dispo = (int)$r['cevaplandi'] === 1 && $r['gecmis_id'] === null && $r['basvuru_id'] !== null && $r['kaynak'] === 'panel'
              && $r['sonuc'] === null; // aktarılan çağrının sonucunu alan temsilci girer
        $adaylar = [];
        if ($dispo && !(int)$r['olusturuldu']) {
            $adaylar = $this->numaraBasvurulari(self::son10((string)$r['numara']), $kid);
            if (count($adaylar) < 2) $adaylar = [];
        }
        return [
            'cagri_id'    => (int)$r['id'],
            'yon'         => $r['yon'],
            'numara'      => $r['numara'],
            'dispo'       => $dispo,
            'basvuru'     => $r['basvuru_id'] !== null ? ['id' => (int)$r['basvuru_id'], 'ad' => $r['ad'] ?: 'İsimsiz başvuru'] : null,
            'olusturuldu' => (bool)(int)$r['olusturuldu'],
            'adaylar'     => $adaylar,
            'konusma_sn'  => (int)$r['konusma_sn'],
            'mesaj'       => $r['sonuc'] !== null && $r['basvuru_id'] !== null
                ? 'Başvuru #' . (int)$r['basvuru_id'] . ' çağrı kaydı: ' . SantralAramaSonuc::etiket($r['sonuc']) : null,
        ];
    }

    /** Temsilcinin sonucu girilmemiş son cevaplanan çağrısı (pencere yenilenince Dispo geri gelir) */
    public function bekleyenDispo(int $kid): ?array
    {
        $r = $this->db->fetchOne("
            SELECT TOP 1 SantralCagrilari_id AS id FROM dbo.SantralCagrilari
            WHERE SantralCagrilari_Kullanici_id = ? AND SantralCagrilari_Cevaplandi = 1
              AND SantralCagrilari_IletisimGecmisi_id IS NULL AND SantralCagrilari_Basvuru_id IS NOT NULL
              AND SantralCagrilari_Kaynak = 'panel' AND SantralCagrilari_Sonuc IS NULL
            ORDER BY SantralCagrilari_id DESC
        ", [$kid]);
        return $r ? $this->ozet((int)$r['id'], $kid) : null;
    }

    /**
     * Dispo: cevaplanan çağrının sonucu (zorunlu durum, isteğe bağlı not / randevu).
     * $basvuruId çağrının başvurusu ya da aynı numaranın başka bir başvurusu olabilir (aday seçimi).
     * @return int Sonucun yazıldığı başvuru
     */
    public function sonucYaz(int $cagriId, int $kid, int $departmanId, bool $admin, int $basvuruId, int $durumId, string $not, string $randevuHam): int
    {
        $o = $this->ozet($cagriId, $kid);
        if (!$o['dispo']) throw new InvalidArgumentException('Bu çağrının sonucu zaten kaydedilmiş.');

        if ($basvuruId !== $o['basvuru']['id']) {
            $gecerli = array_map(fn($a) => (int)$a['id'], $this->numaraBasvurulari(self::son10($o['numara']), $kid));
            if (!in_array($basvuruId, $gecerli, true)) throw new InvalidArgumentException('Seçilen başvuru bu numaraya ait değil.');
        }

        // Durum zorunlu; departmanın seçebileceği hiç durum yoksa yalnız not yazılır (temsilci Dispo'da kilitlenmesin)
        $durum = null;
        if ($durumId > 0) {
            $durum = iletisimDurumlariSecilebilir($this->db, $departmanId, $admin, $durumId)[0] ?? null;
            if (!$durum) throw new InvalidArgumentException('Bu iletişim durumunu seçme yetkiniz yok.');
        } elseif (iletisimDurumlariSecilebilir($this->db, $departmanId, $admin)) {
            throw new InvalidArgumentException('İletişim durumu seçin.');
        }
        $randevu = null;
        if ($durum && (int)$durum['tarih'] === 1) {
            $randevu = iletisimRandevuTarihi($randevuHam);
            if ($randevu === null) throw new InvalidArgumentException('"' . $durum['ad'] . '" için tarih ve saat seçmelisiniz.');
        }
        $not = trim($not);
        if (mb_strlen($not) > 1000) throw new InvalidArgumentException('Not en fazla 1000 karakter olabilir.');

        // Çağrı bilgisi (yön, süre, numara) not'a yazılmaz: formda bağlı çağrı satırından gösterilir
        $gid = iletisimKaydiYaz($this->db, $basvuruId, $durum ? $durumId : null, $not, $randevu, $kid, 'Panel telefonu: görüşme sonucu');

        $this->db->execute("
            UPDATE dbo.SantralCagrilari
            SET SantralCagrilari_IletisimGecmisi_id = ?, SantralCagrilari_Basvuru_id = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
            WHERE SantralCagrilari_id = ? AND SantralCagrilari_IletisimGecmisi_id IS NULL
        ", [$gid, $basvuruId, $kid, $cagriId]);
        return $basvuruId;
    }

    // ─── CDR eşitleme (cron: voip_islemler / islem=cdr) ────────────────────────

    /**
     * Santral CDR'ını (MariaDB cdr) SantralCagrilari'na eşitler. Bir çağrı birden çok CDR satırı üretir
     * (aynı linkedid); linkedid başına tek çağrı olarak işlenir.
     *   - Panel telefonunun zaten yazdığı çağrı (aynı temsilci + numara + ±2 dk) → yalnız linkedid ve
     *     ses kaydı dosyası bağlanır.
     *   - Yazılmamış çağrı (temsilci çevrimdışı, panel dışı softphone, kimsenin açmadığı gelen çağrı) →
     *     kaydet() ile başvuruya yazılır (kaynak=cdr; Dispo istenmez).
     *   - Dahiliden dahiliye görüşme atlanır.
     * Bitişinden 2 dk geçmemiş çağrılar beklenir (panelin önce yazması için). Tekrar çalışması güvenlidir.
     *
     * @param PDO $pdo Santral MariaDB (SantralDahiliServisi::santralPdo)
     * @param int $saat Geriye bakılacak süre
     * @param bool $kuru true: hiçbir şey yazılmaz, yapılacaklar "plan" listesinde döner
     * @return array islenen, eslesen, eklenen, atlanan, hatalar[], plan[]
     */
    public function cdrEsitle(PDO $pdo, int $saat = 24, bool $kuru = false): array
    {
        $saat = max(1, min(720, $saat));
        $st = $pdo->prepare("
            SELECT id, start, answer, end, src, dst, dcontext, channel, dstchannel, lastapp,
                   duration, billsec, disposition, accountcode, uniqueid, linkedid, userfield
            FROM cdr
            WHERE start >= ? AND end <= ?
            ORDER BY id
        ");
        $st->execute([date('Y-m-d H:i:s', time() - $saat * 3600), date('Y-m-d H:i:s', time() - 120)]);

        $gruplar = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $gruplar[$r['linkedid'] ?: $r['uniqueid']][] = $r;
        }

        $s = ['islenen' => 0, 'eslesen' => 0, 'eklenen' => 0, 'atlanan' => 0, 'hatalar' => [], 'plan' => []];
        $dahiliKid = [];
        foreach ($this->db->fetchAll("SELECT SantralDahilileri_DahiliNo AS no, SantralDahilileri_Kullanici_id AS kid FROM dbo.SantralDahilileri") as $d) {
            $dahiliKid[(string)$d['no']] = (int)$d['kid'];
        }

        foreach ($gruplar as $linkedid => $satirlar) {
            try {
                $c = self::cdrCagri($satirlar);
                if (!$c) { $s['atlanan']++; continue; }
                $s['islenen']++;
                $c['uniqueid'] = (string)$linkedid;
                $kid = $c['dahili'] !== '' ? ($dahiliKid[$c['dahili']] ?? 0) : 0;

                // Zaten işlenmiş
                if ($this->db->fetchOne("SELECT 1 AS v FROM dbo.SantralCagrilari WHERE SantralCagrilari_Uniqueid = ?", [$c['uniqueid']])) {
                    $s['atlanan']++; continue;
                }

                // Panelin yazdığı çağrıyla eşleştir
                $son10 = self::son10($c['numara']);
                $panel = $son10 === '' ? null : $this->db->fetchOne("
                    SELECT TOP 1 SantralCagrilari_id AS id FROM dbo.SantralCagrilari
                    WHERE SantralCagrilari_Kaynak = 'panel' AND SantralCagrilari_Uniqueid IS NULL
                      AND SantralCagrilari_Yon = ? AND SantralCagrilari_Son10 = ?
                      AND (? = 0 OR SantralCagrilari_Kullanici_id = ?)
                      AND ABS(DATEDIFF(SECOND, SantralCagrilari_BaslangicTarihi, ?)) <= ?
                    ORDER BY ABS(DATEDIFF(SECOND, SantralCagrilari_BaslangicTarihi, ?))
                ", [$c['yon'], $son10, $kid, $kid, $c['baslangic'], self::CDR_ESLESME_SN, $c['baslangic']]);
                $etiket = $c["yon"] . " " . $c["numara"] . " dahili=" . ($c["dahili"] ?: "-") . " kid=$kid " . ($c["cevaplandi"] ? "cevaplandi " . $c["konusma_sn"] . "sn" : "cevapsiz:" . $c["sonuc"]) . " " . $c["baslangic"];
                if ($panel) {
                    if ($kuru) { $s["plan"][] = "BAGLA panel#" . $panel["id"] . " <- $linkedid | $etiket"; $s["eslesen"]++; continue; }
                    $this->db->execute("
                        UPDATE dbo.SantralCagrilari
                        SET SantralCagrilari_Uniqueid = ?, SantralCagrilari_KayitDosyasi = ?, GuncellemeTarihi = GETDATE()
                        WHERE SantralCagrilari_id = ?
                    ", [$c['uniqueid'], $c['kayit'] !== '' ? $c['kayit'] : null, (int)$panel['id']]);
                    $s['eslesen']++;
                    $this->aktarimBacaklariniBagla($c, $son10, $dahiliKid);
                    continue;
                }

                $c["kaynak"] = "cdr";
                if ($kuru) { $s["plan"][] = "EKLE $linkedid | $etiket"; $s["eklenen"]++; continue; }
                $this->kaydet($c, $kid);
                $this->aktarimBacaklariniBagla($c, $son10, $dahiliKid);
                $s['eklenen']++;
            } catch (Throwable $e) {
                $s['hatalar'][] = $linkedid . ': ' . $e->getMessage();
            }
        }
        return $s;
    }

    /**
     * Kör aktarma: aynı linkedid'de ana kayıttan sonra çağrıyı açan diğer dahililer. Onların panel kaydına
     * yalnız ses kaydı dosyası bağlanır (linkedid tekil, ana kayıtta kalır; tekrar çalışmada grup zaten işlenmiş sayılır).
     */
    private function aktarimBacaklariniBagla(array $c, string $son10, array $dahiliKid): void
    {
        if ($son10 === '' || empty($c['bacaklar']) || $c['kayit'] === '') return;
        foreach ($c['bacaklar'] as $dahili) {
            $bk = $dahiliKid[$dahili] ?? 0;
            if (!$bk) continue;
            $this->db->execute("
                UPDATE dbo.SantralCagrilari
                SET SantralCagrilari_KayitDosyasi = ?, GuncellemeTarihi = GETDATE()
                WHERE SantralCagrilari_id = (
                    SELECT TOP 1 SantralCagrilari_id FROM dbo.SantralCagrilari
                    WHERE SantralCagrilari_Kaynak = 'panel' AND SantralCagrilari_Uniqueid IS NULL
                      AND SantralCagrilari_KayitDosyasi IS NULL
                      AND SantralCagrilari_Son10 = ? AND SantralCagrilari_Kullanici_id = ?
                      AND SantralCagrilari_BaslangicTarihi BETWEEN DATEADD(SECOND, -?, ?) AND DATEADD(SECOND, ?, ?)
                    ORDER BY SantralCagrilari_BaslangicTarihi
                )
            ", [$c['kayit'], $son10, $bk, self::CDR_ESLESME_SN, $c['baslangic'], self::CDR_ESLESME_SN, $c['bitis']]);
        }
    }

    /**
     * Bir linkedid'nin CDR satırlarından çağrı özeti. Dialplan (extensions.conf):
     *   giden: dcontext dis-arama, accountcode giden, channel PJSIP/<dahili>-…, dst 90XXXXXXXXXX
     *   gelen: dcontext from-peakcell, accountcode gelen, src arayan, temsilci dstchannel PJSIP/<dahili>-…
     *          (Answer() dialplan'da yapıldığı için gelende "cevaplandı" = bir dahilinin ANSWERED satırı)
     * Dahili-dahili (personel → 1XXX) ve tanınmayan bağlamlar null döner.
     */
    private static function cdrCagri(array $satirlar): ?array
    {
        $yon = null;
        foreach ($satirlar as $r) {
            if ($r['accountcode'] === 'gelen' || $r['dcontext'] === 'from-peakcell') { $yon = 'gelen'; break; }
            if ($r['accountcode'] === 'giden' || $r['dcontext'] === 'dis-arama')     { $yon = 'giden'; }
        }
        if (!$yon) return null;

        $dahiliBul = fn(?string $kanal) => preg_match('#^PJSIP/(\d{3,5})-#', (string)$kanal, $m) ? $m[1] : '';
        $bas = min(array_column($satirlar, 'start'));
        $kayit = '';
        foreach ($satirlar as $r) if (!empty($r['userfield'])) { $kayit = $r['userfield']; break; }

        $cevap = null; $dahili = ''; $numara = ''; $enUzun = 0; $disp = ''; $bacaklar = [];
        foreach ($satirlar as $r) {
            $enUzun = max($enUzun, (int)$r['duration']);
            if ($yon === 'giden') {
                if ($numara === '' && $r['dcontext'] === 'dis-arama') $numara = (string)$r['dst'];
                if ($dahili === '') $dahili = $dahiliBul($r['channel']);
                if ($r['disposition'] === 'ANSWERED' && (int)$r['billsec'] > 0 && str_contains((string)$r['dstchannel'], 'hat-')) $cevap = $r;
                // Aktarım: müşteri bacağı personel bağlamında başka dahiliye çevrildi
                $d = $dahiliBul($r['dstchannel']);
                if ($d !== '' && $r['disposition'] === 'ANSWERED' && (int)$r['billsec'] > 0) $bacaklar[$d] = $d;
                if ($r['lastapp'] === 'Dial' || $disp === '') $disp = (string)$r['disposition'];
            } else {
                if ($numara === '') $numara = (string)$r['src'];
                $d = $dahiliBul($r['dstchannel']);
                if ($d !== '' && $r['disposition'] === 'ANSWERED' && (int)$r['billsec'] > 0) {
                    // Aktarımda ilk açan ana kayıt, sonrakiler bacak
                    if (!$cevap) { $cevap = $r; $dahili = $d; } elseif ($d !== $dahili) $bacaklar[$d] = $d;
                }
            }
        }
        if ($numara === '') return null;

        $c = [
            'yon' => $yon, 'numara' => $numara, 'dahili' => $dahili, 'baslangic' => $bas, 'kayit' => $kayit,
            'cevaplandi' => $cevap ? 1 : 0,
            'bitis' => max(array_column($satirlar, 'end')),
        ];
        unset($bacaklar[$dahili]);
        $c['bacaklar'] = array_values($bacaklar);
        if ($cevap) {
            $c['konusma_sn'] = (int)$cevap['billsec'];
            $c['calma_sn'] = $cevap['answer'] ? max(0, strtotime($cevap['answer']) - strtotime($bas)) : 0;
        } else {
            $c['calma_sn'] = $enUzun;
            $c['sonuc'] = $yon === 'gelen' ? 'gelen_cevapsiz' : match ($disp) {
                'BUSY' => 'mesgul',
                'FAILED', 'CONGESTION' => 'gecersiz',
                default => 'cevapsiz',
            };
            $c['neden'] = $yon === 'gelen' ? 'hiçbir temsilci açmadı' : '';
        }
        return $c;
    }
}
