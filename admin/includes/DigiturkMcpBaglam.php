<?php
/**
 * Digiturk MCP bağlamı (mcp-modul adaptörü)
 *
 * Modül: admin/includes/mcp (git subtree, Batuhan-Kahraman35/mcp-modul)
 * Araçlar: admin/includes/mcp-araclar/*.php, kayıtları Mcp_Araclar tablosunda (sayfa = Menu_Sayfalar)
 * Yetki: personelin departmanı → Menu_SayfaYetkileri (PageAuth); yazma araçları ayrıca Mcp_YazmaIzinleri.
 * Satır kapsamını (birim_gor, kendi_kullanicini_gor) her araç kendi sorgusunda uygular.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/PageAuth.php';
require_once __DIR__ . '/mcp/src/mcp.php';

foreach (glob(__DIR__ . '/mcp-araclar/*.php') ?: [] as $mcpAracDosyasi) {
    require_once $mcpAracDosyasi;
}
unset($mcpAracDosyasi);

class DigiturkMcpBaglam extends McpTemelBaglam
{
    /** Koddaki araç sınıfları; yeni araç buraya ve Mcp_Araclar tablosuna eklenir */
    private const ARAC_SINIFLARI = [
        McpBasvuruAra::class,
        McpBasvuruDetay::class,
        McpBasvuruOzet::class,
        McpCagriRaporu::class,
        McpHakedisOzet::class,
    ];

    protected function sayfaTablosu(): string
    {
        return 'Menu_Sayfalar';
    }

    public function kapsam(): string
    {
        return 'digiturk';
    }

    public function sunucuBilgisi(): array
    {
        $surum = $this->db()->fetchOne(
            "SELECT TOP 1 surum_versiyon FROM Sistem_Surum_Notlari WHERE surum_durum = 1 ORDER BY surum_tarih DESC"
        );
        return [
            'name'    => 'ornek-digiturk',
            'title'   => 'OrnekYazilim Digiturk',
            'version' => (string)($surum['surum_versiyon'] ?? '0.0.0'),
        ];
    }

    public function talimat(array $kullanici): string
    {
        $ad = trim($kullanici['kullanici_ad'] . ' ' . $kullanici['kullanici_soyad']);
        return "OrnekYazilim Digiturk paneli. Bagli personel: {$ad}. "
            . 'Islemler bu personelin adina ve panel yetkileriyle yapilir; personelin goremedigi kayitlar donmez. '
            . 'Tutarlar TL, tarihler YYYY-MM-DD. Kisisel veriler (TC, telefon) maskelidir.';
    }

    public function araclar(): array
    {
        $liste = [];
        foreach (self::ARAC_SINIFLARI as $sinif) {
            $arac = new $sinif();
            $liste[$arac->ad()] = $arac;
        }
        return $liste;
    }
}
