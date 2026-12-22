<?php
/**
 * Araç sınıfları
 *
 * McpArac        : salt okuma aracı → calistir()
 * McpYazmaAraci  : kayıt yazan / dışarı gönderen araç → onizle() + uygula()
 *                  Önizleme zorunludur; uygula() yalnız önizlemenin verdiği tek kullanımlık
 *                  onay koduyla ve aynı parametrelerle çalışır (McpAracKayit uygular).
 *
 * Araç adı, başlığı, açıklaması, bağlı sayfa ve gereken panel yetkisi Mcp_Araclar tablosundadır;
 * giriş şeması ve iş mantığı koddadır.
 */

abstract class McpArac
{
    /** Mcp_Araclar_Ad ile aynı */
    abstract public function ad(): string;

    /**
     * Giriş parametreleri: ['ozellik' => [ad => JSON Schema], 'zorunlu' => [ad, ...]]
     */
    abstract public function sema(): array;

    /** Salt okuma araçlarının işi */
    public function calistir(array $arg, McpCagri $c): array
    {
        throw new LogicException(static::class . '::calistir() uygulanmamis.');
    }

    /** Sonuç ve log için kısa kayıt referansı (ör. "fatura:123"); yoksa null */
    public function kayitRef(array $arg, array $sonuc): ?string
    {
        return null;
    }

    // ---- Yardımcılar ----

    /** TR12 **** **** **** **** **34 56 → son 4 hane açık */
    public static function ibanMaskele(?string $iban): ?string
    {
        $t = preg_replace('/\s+/', '', (string)$iban);
        if ($t === '') {
            return null;
        }
        return substr($t, 0, 4) . str_repeat('*', max(0, strlen($t) - 8)) . substr($t, -4);
    }

    /** 12345678901 → *******8901 */
    public static function tcMaskele(?string $tc): ?string
    {
        $t = trim((string)$tc);
        return $t === '' ? null : str_repeat('*', max(0, strlen($t) - 4)) . substr($t, -4);
    }

    /** sqlsrv DateTime → metin, diğerleri olduğu gibi */
    public static function satir(array $satir): array
    {
        foreach ($satir as $k => $v) {
            if ($v instanceof DateTimeInterface) {
                $satir[$k] = $v->format('Y-m-d H:i:s');
            }
        }
        return $satir;
    }

    public static function satirlar(array $satirlar): array
    {
        return array_map([self::class, 'satir'], $satirlar);
    }

    /** limit parametresini 1..$ust aralığına sıkıştırır */
    public static function limit(array $arg, int $varsayilan = 50, int $ust = 500): int
    {
        return max(1, min($ust, (int)($arg['limit'] ?? $varsayilan)));
    }

    /** 'YYYY-MM-DD' veya 'GG.AA.YYYY' (saat isteğe bağlı) → 'YYYY-MM-DD[ H:i:s]'; boşsa null, geçersizse hata */
    public static function tarihCoz(?string $deger): ?string
    {
        $d = trim((string)$deger);
        if ($d === '') {
            return null;
        }
        foreach (['Y-m-d', 'd.m.Y', 'Y-m-d H:i', 'd.m.Y H:i', 'Y-m-d H:i:s'] as $bicim) {
            $t = DateTime::createFromFormat('!' . $bicim, $d);
            if ($t && $t->format($bicim) === $d) {
                return $t->format(str_contains($bicim, 'H') ? 'Y-m-d H:i:s' : 'Y-m-d');
            }
        }
        throw new InvalidArgumentException("Gecersiz tarih: {$d} (YYYY-MM-DD veya GG.AA.YYYY)");
    }
}

abstract class McpYazmaAraci extends McpArac
{
    /**
     * Hiçbir kayıt yazmadan ve dışarı hiçbir şey göndermeden yapılacak işlemin planı:
     * etkilenecek kayıtlar, alıcılar, gidecek metin, tutarlar vb.
     */
    abstract public function onizle(array $arg, McpCagri $c): array;

    /** Gerçek işlem (onay kodu doğrulandıktan sonra çağrılır) */
    abstract public function uygula(array $arg, McpCagri $c): array;

    final public function calistir(array $arg, McpCagri $c): array
    {
        throw new LogicException('Yazma araci onizle/uygula ile calisir.');
    }
}

/**
 * Bir araç çağrısının bağlamı: kullanıcı, sayfa yetkisi, proje bağlamı
 */
final class McpCagri
{
    public function __construct(
        public readonly McpBaglam $baglam,
        public readonly array $kullanici,
        public readonly array $yetki,
        public readonly ?int $tokenId
    ) {
    }

    public function db(): object
    {
        return $this->baglam->db();
    }

    public function kullaniciId(): int
    {
        return (int)$this->kullanici['kullanici_id'];
    }

    public function adSoyad(): string
    {
        return trim(($this->kullanici['kullanici_ad'] ?? '') . ' ' . ($this->kullanici['kullanici_soyad'] ?? ''));
    }

    public function yonetici(): bool
    {
        return !empty($this->yetki['is_admin']);
    }
}
