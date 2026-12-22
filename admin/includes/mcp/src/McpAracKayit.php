<?php
/**
 * Araç listesi ve çağrısı
 *
 * Görünürlük:
 *   1. Araç Mcp_Araclar'da aktif ve kodda tanımlı olmalı
 *   2. Personelin departmanı bağlı sayfada gereken yetkiye (gor/ekle/duzenle/sil) sahip olmalı
 *   3. Yazma araçları ayrıca Mcp_YazmaIzinleri kaydı ister (varsayılan kapalı)
 *
 * Yazma akışı (zorunlu önizleme):
 *   onay_kodu yok → onizle() çalışır, tek kullanımlık onay kodu üretilir (10 dk, parametre özetine bağlı)
 *   onay_kodu var → kod aynı kullanıcı + araç + parametrelerle eşleşirse kullanıldı işaretlenir, uygula() çalışır
 */

class McpAracKayit
{
    public const ONAY_OMRU_SN = 600;

    private const YETKI_ANAHTARI = ['gor' => 'can_view', 'ekle' => 'can_add', 'duzenle' => 'can_edit', 'sil' => 'can_delete'];

    private McpBaglam $b;
    private array $kullanici;
    private ?int $tokenId;
    private ?array $tanimOnbellek = null;
    private ?bool $yazmaIzniOnbellek = null;

    public function __construct(McpBaglam $b, array $kullanici, ?int $tokenId = null)
    {
        $this->b = $b;
        $this->kullanici = $kullanici;
        $this->tokenId = $tokenId;
    }

    /** Aktif tanımlar + kod nesnesi: [ad => ['tanim' => ..., 'arac' => McpArac]] */
    private function tanimlar(): array
    {
        if ($this->tanimOnbellek !== null) {
            return $this->tanimOnbellek;
        }
        $nesneler = $this->b->araclar();
        $liste = [];
        foreach ($this->b->aracTanimlari() as $t) {
            if (isset($nesneler[$t['ad']])) {
                $liste[$t['ad']] = ['tanim' => $t, 'arac' => $nesneler[$t['ad']]];
            }
        }
        return $this->tanimOnbellek = $liste;
    }

    public function yazmaIzniVar(): bool
    {
        return $this->yazmaIzniOnbellek ??= (bool)$this->b->db()->fetchOne(
            "SELECT 1 AS var FROM Mcp_YazmaIzinleri WHERE Mcp_YazmaIzinleri_kullanici_id = ? AND Durum = 1",
            [(int)$this->kullanici['kullanici_id']]
        );
    }

    private function yetki(array $tanim): array
    {
        return $this->b->sayfaYetkisi($this->kullanici, (string)$tanim['sayfa']);
    }

    /** Neden kullanılamadığı; kullanılabiliyorsa null */
    private function engel(array $kayit): ?string
    {
        $y = $this->yetki($kayit['tanim']);
        $anahtar = self::YETKI_ANAHTARI[$kayit['tanim']['yetki']] ?? null;
        if (empty($y['has_access']) || $anahtar === null || empty($y[$anahtar])) {
            return 'Bu araci kullanma yetkiniz yok (panel sayfa yetkisi).';
        }
        if ($kayit['arac'] instanceof McpYazmaAraci && !$this->yazmaIzniVar()) {
            return 'Claude ile kayit yazma izniniz yok. Yoneticiniz MCP Yonetimi ekranindan acabilir.';
        }
        return null;
    }

    private static function nesneSema(array $sema, bool $yazma): array
    {
        $ozellik = $sema['ozellik'] ?? [];
        if ($yazma) {
            $ozellik['onay_kodu'] = [
                'type' => 'string',
                'description' => 'Bos birakin: yalniz onizleme yapilir, hicbir sey yazilmaz/gonderilmez ve onay_kodu doner. '
                    . 'Onizlemeyi kullaniciya gosterip onay aldiktan sonra ayni parametrelerle bu kodu vererek tekrar cagirin.',
            ];
        }
        return array_filter([
            'type' => 'object',
            'properties' => $ozellik ?: new stdClass(),
            'required' => ($sema['zorunlu'] ?? []) ?: null,
            'additionalProperties' => false,
        ], static fn($v) => $v !== null);
    }

    /** tools/list */
    public function listele(): array
    {
        $liste = [];
        foreach ($this->tanimlar() as $ad => $k) {
            if ($this->engel($k) !== null) {
                continue;
            }
            $yazma = $k['arac'] instanceof McpYazmaAraci;
            $liste[] = [
                'name'        => $ad,
                'title'       => $k['tanim']['baslik'],
                'description' => $k['tanim']['aciklama'] . ($yazma ? ' [Yazma araci: once onizleme, sonra onay_kodu ile uygulama]' : ''),
                'inputSchema' => self::nesneSema($k['arac']->sema(), $yazma),
                'annotations' => [
                    'title'           => $k['tanim']['baslik'],
                    'readOnlyHint'    => !$yazma,
                    'destructiveHint' => $yazma,
                    'idempotentHint'  => !$yazma,
                    'openWorldHint'   => false,
                ],
            ];
        }
        return $liste;
    }

    /** tools/call → MCP CallToolResult */
    public function cagir(string $ad, array $arg): array
    {
        $baslangic = microtime(true);
        $onizleme = false;
        $ref = null;

        try {
            $k = $this->tanimlar()[$ad] ?? null;
            if (!$k) {
                throw new McpAracHata("Tanimsiz arac: {$ad}");
            }
            if (($engel = $this->engel($k)) !== null) {
                throw new McpAracHata($engel);
            }

            $arac = $k['arac'];
            $c = new McpCagri($this->b, $this->kullanici, $this->yetki($k['tanim']), $this->tokenId);

            if ($arac instanceof McpYazmaAraci) {
                $kod = trim((string)($arg['onay_kodu'] ?? ''));
                unset($arg['onay_kodu']);
                if ($kod === '') {
                    $onizleme = true;
                    $sonuc = $arac->onizle($arg, $c);
                    $sonuc = [
                        'onizleme'  => true,
                        'onay_kodu' => $this->onayOlustur($ad, $arg),
                        'gecerlilik_dk' => intdiv(self::ONAY_OMRU_SN, 60),
                        'uyari'     => 'ONIZLEME: hicbir kayit yazilmadi, hicbir sey gonderilmedi. Bu plani kullaniciya gosterin; '
                            . 'onaylarsa ayni parametreler ve bu onay_kodu ile araci tekrar cagirin.',
                    ] + $sonuc;
                } else {
                    $this->onayKullan($ad, $arg, $kod);
                    $sonuc = $arac->uygula($arg, $c);
                }
            } else {
                $sonuc = $arac->calistir($arg, $c);
            }

            $ref = $arac->kayitRef($arg, $sonuc);
            $this->logla($ad, $ref, $onizleme, true, $arg, null, $baslangic);

            if (isset($sonuc['__icerik'])) {
                return ['content' => $sonuc['__icerik'], 'isError' => false];
            }
            return [
                'content'           => [['type' => 'text', 'text' => json_encode($sonuc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
                'structuredContent' => $sonuc,
                'isError'           => false,
            ];
        } catch (Throwable $e) {
            // Beklenen hatalar (yetki, doğrulama) aynen; diğerleri genel mesajla döner, ayrıntı loga
            $mesaj = ($e instanceof McpAracHata || $e instanceof InvalidArgumentException)
                ? $e->getMessage()
                : 'Islem sirasinda hata olustu: ' . $e->getMessage();
            $this->logla($ad, $ref, $onizleme, false, $arg, $e->getMessage(), $baslangic);
            return ['content' => [['type' => 'text', 'text' => $mesaj]], 'isError' => true];
        }
    }

    /** Parametrelerin sıra bağımsız özeti */
    private static function parametreOzeti(array $arg): string
    {
        $sirala = static function ($v) use (&$sirala) {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v);
            }
            return array_map($sirala, $v);
        };
        return hash('sha256', json_encode($sirala($arg), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function onayOlustur(string $arac, array $arg): string
    {
        $kod = 'onay_' . McpOAuth::rastgele(18);
        $now = $this->b->simdi();
        $kid = (int)$this->kullanici['kullanici_id'];
        $this->b->db()->insert('Mcp_Onizlemeler', [
            'Mcp_Onizlemeler_kullanici_id'   => $kid,
            'Mcp_Onizlemeler_Token_id'       => $this->tokenId,
            'Mcp_Onizlemeler_Arac'           => substr($arac, 0, 64),
            'Mcp_Onizlemeler_ParametreOzet'  => self::parametreOzeti($arg),
            'Mcp_Onizlemeler_KodHash'        => McpOAuth::ozet($kod),
            'Mcp_Onizlemeler_SonGecerlilik'  => McpOAuth::tarih($this->b, self::ONAY_OMRU_SN),
            'OlusturanKullanici'             => $kid,
            'OlusturmaTarihi'                => $now,
            'GuncelleyenKullanici'           => $kid,
            'GuncellemeTarihi'               => $now,
            'Durum'                          => 1,
        ]);
        return $kod;
    }

    /** Onay kodunu doğrular ve tek kullanımlık olarak tüketir; uymazsa hata */
    private function onayKullan(string $arac, array $arg, string $kod): void
    {
        $db = $this->b->db();
        $kayit = $db->fetchOne(
            "SELECT Mcp_Onizlemeler_id, Mcp_Onizlemeler_kullanici_id, Mcp_Onizlemeler_Arac,
                    Mcp_Onizlemeler_ParametreOzet, Mcp_Onizlemeler_SonGecerlilik
             FROM Mcp_Onizlemeler WHERE Mcp_Onizlemeler_KodHash = ? AND Durum = 1",
            [McpOAuth::ozet($kod)]
        );
        $yeniden = ' Araci onay_kodu olmadan cagirip yeni onizleme alin.';
        if (!$kayit || (int)$kayit['Mcp_Onizlemeler_kullanici_id'] !== (int)$this->kullanici['kullanici_id']
            || $kayit['Mcp_Onizlemeler_Arac'] !== $arac) {
            throw new McpAracHata('Gecersiz onay_kodu.' . $yeniden);
        }
        if (McpOAuth::gectiMi($this->b, $kayit['Mcp_Onizlemeler_SonGecerlilik'])) {
            throw new McpAracHata('onay_kodu suresi dolmus.' . $yeniden);
        }
        if (!hash_equals((string)$kayit['Mcp_Onizlemeler_ParametreOzet'], self::parametreOzeti($arg))) {
            throw new McpAracHata('Parametreler onizlemedekiyle ayni degil.' . $yeniden);
        }

        $isaretlenen = $db->fetchOne(
            "UPDATE Mcp_Onizlemeler SET Mcp_Onizlemeler_KullanimTarihi = ?, GuncellemeTarihi = ?
             OUTPUT INSERTED.Mcp_Onizlemeler_id
             WHERE Mcp_Onizlemeler_id = ? AND Mcp_Onizlemeler_KullanimTarihi IS NULL",
            [$this->b->simdi(), $this->b->simdi(), (int)$kayit['Mcp_Onizlemeler_id']]
        );
        if (!$isaretlenen) {
            throw new McpAracHata('Bu onay_kodu daha once kullanilmis.' . $yeniden);
        }
    }

    private function logla(string $arac, ?string $ref, bool $onizleme, bool $basarili, array $arg, ?string $hata, float $baslangic): void
    {
        try {
            $now = $this->b->simdi();
            $kid = (int)$this->kullanici['kullanici_id'];
            $this->b->db()->insert('Mcp_IslemLog', [
                'Mcp_IslemLog_kullanici_id' => $kid,
                'Mcp_IslemLog_Token_id'     => $this->tokenId,
                'Mcp_IslemLog_Arac'         => substr($arac, 0, 64),
                'Mcp_IslemLog_KayitRef'     => $ref !== null ? mb_substr($ref, 0, 100, 'UTF-8') : null,
                'Mcp_IslemLog_Onizleme'     => $onizleme ? 1 : 0,
                'Mcp_IslemLog_Basarili'     => $basarili ? 1 : 0,
                'Mcp_IslemLog_Parametreler' => json_encode($arg, JSON_UNESCAPED_UNICODE),
                'Mcp_IslemLog_Hata'         => $hata !== null ? mb_substr($hata, 0, 1000, 'UTF-8') : null,
                'Mcp_IslemLog_SureMs'       => (int)round((microtime(true) - $baslangic) * 1000),
                'Mcp_IslemLog_Ip'           => McpOAuth::istemciIp(),
                'OlusturanKullanici'        => $kid,
                'OlusturmaTarihi'           => $now,
                'GuncelleyenKullanici'      => $kid,
                'GuncellemeTarihi'          => $now,
                'Durum'                     => 1,
            ]);
        } catch (Throwable $e) {
            error_log('Mcp_IslemLog yazilamadi: ' . $e->getMessage());
        }
    }
}

/** Kullanıcıya aynen gösterilecek hata (yetki, doğrulama, onay kodu) */
class McpAracHata extends Exception
{
}
