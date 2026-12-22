# MCP Modülü

> **EN:** A reusable PHP 8.3 / MSSQL module that turns an admin panel into a remote MCP server
> for claude.ai custom connectors: OAuth 2.1 (dynamic client registration, PKCE), tools gated by the
> panel's page permissions, opt-in write access and mandatory preview for write tools. Written in Turkish.

Panel projelerini claude.ai özel bağlayıcısına açan ortak MCP sunucusu.

| | |
|---|---|
| Oluşturma | 01.12.2026 |
| Sürüm | 1.0.0 (bkz. [CHANGELOG.md](CHANGELOG.md)) |
| Kullanan projeler | portal.ornekyazilim.com (kurulum aşamasında) · destek.ornekyazilim.com (geçiş bekliyor, kendi kopyası çalışıyor) |

## İçerik

```
src/mcp.php             Yükleyici
src/McpBaglam.php       Proje arayüzü + McpTemelBaglam (kullanicilar, PageAuth, Mcp_Araclar varsayılanları)
src/McpOAuth.php        OAuth 2.1: istemci kaydı, PKCE S256 yetki kodu, erişim/yenileme token'ı
src/McpArac.php         McpArac (okuma), McpYazmaAraci (önizle + uygula), McpCagri, maskeleme yardımcıları
src/McpAracKayit.php    tools/list + tools/call: sayfa yetkisi, yazma izni, onay kodu, işlem logu
src/McpSunucu.php       HTTP uç noktaları: /mcp, metadata, register, token
src/McpYetkiEkrani.php  OAuth izin ekranı
sql/kurulum.sql         Mcp_* tabloları
ornek/OrnekBaglam.php   Örnek bağlam + okuma ve yazma aracı
docs/mcp.md             Mimari, güvenlik kuralları, kurulum ve araç yazma rehberi
```

## Yetki modeli (özet)

1. Personel kendi panel hesabıyla bağlanır; token o kullanıcıya bağlıdır.
2. Araç, bağlı olduğu panel sayfasında personelin departmanı gereken yetkiye sahipse listelenir.
3. Yazma araçları ayrıca `Mcp_YazmaIzinleri` kaydı ister. Kayıt yoksa izin kapalıdır (varsayılan).
4. Yazma araçlarında önizleme zorunludur: ilk çağrı yalnız plan + tek kullanımlık `onay_kodu` döner;
   işlem ancak aynı parametreler ve bu kodla yapılır.

Kurulum adımları: [docs/mcp.md](docs/mcp.md).
