<?php
/**
 * Projeye bağlanma arayüzü
 *
 * Modül projenin veritabanını, kullanıcı tablosunu ve sayfa yetkilerini bu arayüz üzerinden kullanır.
 * Çoğu proje McpTemelBaglam'ı genişletip yalnız farklı olan metotları ezer.
 */

interface McpBaglam
{
    /** Projenin Database nesnesi (fetchOne, fetchAll, execute, insert, update) */
    public function db(): object;

    /** Şu an, 'Y-m-d H:i:s' */
    public function simdi(): string;

    /** https://host (sonunda / yok) */
    public function tabanUrl(): string;

    /** OAuth kapsam adı (ör. "portal", "ticket") */
    public function kapsam(): string;

    /** MCP sunucu kimliği: ['name' => ..., 'title' => ..., 'version' => ...] */
    public function sunucuBilgisi(): array;

    /** initialize yanıtındaki talimat metni */
    public function talimat(array $kullanici): string;

    /**
     * Aktif kullanıcı. En az: kullanici_id, kullanici_ad, kullanici_soyad, kullanici_departman_id, kullanici_email.
     * Pasif veya yoksa null.
     */
    public function kullanici(int $kullaniciId): ?array;

    /** PageAuth::checkPagePermissions() biçiminde yetki (has_access, can_view, can_add, can_edit, can_delete ...) */
    public function sayfaYetkisi(array $kullanici, string $sayfa): array;

    /** Aktif Mcp_Araclar kayıtları: ad, baslik, aciklama, yetki, sayfa (sayfa dosya adı) */
    public function aracTanimlari(): array;

    /** Koddaki araç nesneleri: [ad => McpArac] */
    public function araclar(): array;

    /** Yetkilendirme ekranının yolu (ör. /admin/mcp-yetkilendir.php) */
    public function yetkilendirmeYolu(): string;

    /** Yetkilendirme ekranında kullanılacak AdminLTE CSS adresi */
    public function cssAdresi(): string;
}

/**
 * Ortak varsayılanlar: kullanicilar tablosu, Mcp_Araclar + sayfa tablosu, PageAuth, date().
 */
abstract class McpTemelBaglam implements McpBaglam
{
    private array $yetkiOnbellek = [];

    /** Sayfa tanım tablosu (portal: tanim_sayfalar, destek: Menu_Sayfalar) */
    abstract protected function sayfaTablosu(): string;

    public function db(): object
    {
        return Database::getInstance();
    }

    public function simdi(): string
    {
        return date('Y-m-d H:i:s');
    }

    public function tabanUrl(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
        $host  = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    public function kullanici(int $kullaniciId): ?array
    {
        return $this->db()->fetchOne(
            "SELECT kullanici_id, kullanici_ad, kullanici_soyad, kullanici_departman_id, kullanici_email
             FROM kullanicilar WHERE kullanici_id = ? AND kullanici_durum = 1",
            [$kullaniciId]
        ) ?: null;
    }

    public function sayfaYetkisi(array $kullanici, string $sayfa): array
    {
        $anahtar = (int)$kullanici['kullanici_id'] . '|' . $sayfa;
        return $this->yetkiOnbellek[$anahtar] ??= PageAuth::checkPagePermissions(
            (int)$kullanici['kullanici_id'],
            (int)$kullanici['kullanici_departman_id'],
            $sayfa
        );
    }

    public function aracTanimlari(): array
    {
        $tablo = $this->sayfaTablosu();
        return $this->db()->fetchAll(
            "SELECT a.Mcp_Araclar_Ad AS ad, a.Mcp_Araclar_Baslik AS baslik, a.Mcp_Araclar_Aciklama AS aciklama,
                    a.Mcp_Araclar_Yetki AS yetki, RTRIM(LTRIM(s.sayfalar_sayfa_url)) AS sayfa
             FROM Mcp_Araclar a
             JOIN {$tablo} s ON s.sayfalar_id = a.Mcp_Araclar_sayfa_id AND s.sayfalar_durum = 1
             WHERE a.Durum = 1
             ORDER BY a.Mcp_Araclar_Sira, a.Mcp_Araclar_id"
        ) ?: [];
    }

    public function yetkilendirmeYolu(): string
    {
        return '/admin/mcp-yetkilendir.php';
    }

    public function cssAdresi(): string
    {
        return '/admin/assets/css/adminlte.min.css';
    }
}
