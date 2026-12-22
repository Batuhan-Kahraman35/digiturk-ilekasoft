# MCP Modülü Rehberi

## 1. Mimari

```
claude.ai özel bağlayıcı
   │  OAuth 2.1 (PKCE) ──► /.well-known/* → mcp/oauth/metadata.php
   │                       mcp/oauth/register.php   (dinamik istemci kaydı)
   │                       /admin/mcp-yetkilendir.php (personel girişi + izin)
   │                       mcp/oauth/token.php
   └─ JSON-RPC (Bearer) ──► /mcp → mcp/index.php
                              └─ McpAracKayit
                                   ├─ Mcp_Araclar (ad, açıklama, sayfa, gereken yetki)
                                   ├─ PageAuth  (departman → sayfa yetkisi)
                                   ├─ Mcp_YazmaIzinleri (yazma araçları için)
                                   ├─ Mcp_Onizlemeler   (onay kodu)
                                   └─ projedeki McpArac sınıfları
```

Sunucu oturumsuzdur (Streamable HTTP, yalnız JSON yanıt; SSE yok).

## 2. Güvenlik kuralları

- Token, yetki kodu ve onay kodu yalnız SHA-256 özetiyle saklanır.
- Araç görünürlüğü panelle birebir: sayfada `gor` yoksa araç listelenmez, `tools/call` da reddedilir.
- Satır kapsamı (`kendi_kullanicini_gor`, `firma_gor`, `sube_gor`) her okuma aracında `McpCagri::$yetki`
  ile uygulanır; panel sayfası hangi kısıtı uyguluyorsa araç da aynısını uygular.
- Yazma araçları (`McpYazmaAraci`):
  - `Mcp_YazmaIzinleri` kaydı yoksa listelenmez (varsayılan kapalı).
  - `onizle()` hiçbir kayıt yazmaz, dışarı hiçbir şey göndermez.
  - `uygula()` yalnız geçerli, kullanılmamış, aynı kullanıcı + araç + parametrelere ait `onay_kodu` ile çalışır.
    Kod kullanıldı işaretlendikten sonra işlem başlar; aynı kodla ikinci kez çalışmaz.
- Asla döndürülmeyecekler: şifre/hash, API anahtarı, secret, token, entegrasyon ayar JSON'ları.
  Kimlik bilgisi tutan sayfalar (API bilgileri, entegrasyon ayarları) hiçbir araca bağlanmaz.
- Kişisel veri maskelenir: `McpArac::ibanMaskele()`, `McpArac::tcMaskele()`; maaş döndürülmez.
- Her çağrı `Mcp_IslemLog`'a yazılır (önizleme dahil). Aracın kendi işlem logu (SMS, entegrasyon) ayrıca tutulur.

## 3. Projeye kurulum

### 3.1 Modül

Modül klasörü web sitelerinin `open_basedir` alanı dışındadır; çalışma anında projedeki kopya kullanılır.

```powershell
git remote add mcp-modul D:\Inetpub\moduller\mcp-modul
git subtree add --prefix=admin/includes/mcp mcp-modul main --squash
```

### 3.2 Proje dosyaları

`admin/includes/<Proje>McpBaglam.php`: `ornek/OrnekBaglam.php` örnek alınır.

```php
<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/PageAuth.php';
require_once __DIR__ . '/mcp/src/mcp.php';
// require_once araç sınıfları ...

class PortalMcpBaglam extends McpTemelBaglam { /* sayfaTablosu, kapsam, sunucuBilgisi, talimat, araclar */ }
```

`mcp/index.php`

```php
<?php
require_once __DIR__ . '/../admin/includes/PortalMcpBaglam.php';
McpSunucu::mcp(new PortalMcpBaglam());
```

`mcp/oauth/metadata.php`, `register.php`, `token.php`: aynı kalıp; `McpSunucu::metadata()` / `kayit()` / `token()`.

`admin/mcp-yetkilendir.php`

```php
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/PortalMcpBaglam.php';
McpYetkiEkrani::calistir(new PortalMcpBaglam(), 'requireAuth', static fn() => (int)$_SESSION['user_id']);
```

### 3.3 IIS (`web.config`, `<rules>` içinde, genel yönlendirmelerden önce)

```xml
<rule name="MCP Korunan Kaynak Metadata" stopProcessing="true">
  <match url="^\.well-known/oauth-protected-resource(/.*)?$" />
  <action type="Rewrite" url="mcp/oauth/metadata.php?tip=kaynak" appendQueryString="false" />
</rule>
<rule name="MCP Yetki Sunucusu Metadata" stopProcessing="true">
  <match url="^\.well-known/(oauth-authorization-server|openid-configuration)(/.*)?$" />
  <action type="Rewrite" url="mcp/oauth/metadata.php?tip=sunucu" appendQueryString="false" />
</rule>
<!-- /mcp klasör olduğu için IIS 301 ile /mcp/ adresine yönlendirir; POST bozulmasın diye doğrudan yazılır -->
<rule name="MCP Uc Nokta" stopProcessing="true">
  <match url="^mcp/?$" />
  <action type="Rewrite" url="mcp/index.php" />
</rule>
```

`Authorization` başlığı PHP'ye `HTTP_AUTHORIZATION` olarak ulaşmalıdır (FastCGI'de varsayılan).

### 3.4 Veritabanı

1. `sql/kurulum.sql` projenin veritabanında çalıştırılır.
2. Araç kayıtları projenin SQL'iyle eklenir:

```sql
INSERT INTO dbo.Mcp_Araclar (Mcp_Araclar_Ad, Mcp_Araclar_Baslik, Mcp_Araclar_Aciklama,
       Mcp_Araclar_sayfa_id, Mcp_Araclar_Yetki, Mcp_Araclar_Sira, OlusturmaTarihi, Durum)
SELECT 'banka_bakiyeler', N'Banka bakiyeleri', N'Aktif banka hesaplarinin guncel bakiyesi.',
       s.sayfalar_id, 'gor', 10, GETDATE(), 1
FROM dbo.tanim_sayfalar s WHERE s.sayfalar_sayfa_url = 'banka-hesap-bakiyeleri.php';
```

### 3.5 claude.ai

Ayarlar → Bağlayıcılar → Özel bağlayıcı ekle → `https://<host>/mcp`. İlk bağlantıda panel girişi ve izin ekranı açılır.

## 4. Araç yazma

- `sema()`: `['ozellik' => [...JSON Schema...], 'zorunlu' => [...]]`. `additionalProperties=false` otomatik eklenir.
  Yazma araçlarına `onay_kodu` parametresini modül ekler; araç kendisi tanımlamaz.
- Okuma aracı `calistir()`, yazma aracı `onizle()` + `uygula()` uygular.
- Kullanıcıya aynen gösterilecek hatalar için `McpAracHata` veya `InvalidArgumentException` fırlatılır.
- `onizle()` ile `uygula()` aynı doğrulamayı yapmalıdır (ortak özel metot). Önizleme ile uygulama arasında
  veri değişmiş olabilir; `uygula()` doğrulamayı tekrar eder.
- Büyük sonuçlarda `limit` zorunlu üst sınırla (`McpArac::limit()`); tarih parametreleri `McpArac::tarihCoz()`.
- `kayitRef()`: logda hangi kayda dokunulduğu (`fatura:123`).
- Görsel/dosya döndürmek için sonuçta `__icerik` (MCP content dizisi) kullanılır.

## 5. destek.ornekyazilim.com geçişi (yapılacak)

Destek kendi kopyasıyla (`admin/includes/McpSunucu.php`) çalışıyor. Modüle geçerken:

1. `Mcp_IslemLog` tablosuna `Mcp_IslemLog_KayitRef NVARCHAR(100) NULL` eklenir (eski `Ticket_id` kalır).
2. `Mcp_YazmaIzinleri` ve `Mcp_Onizlemeler` tabloları eklenir; yazma araçlarını kullanan personele izin verilir.
3. `TicketAjanServis` çağrıları araç sınıflarına sarılır; `onizleme` parametresi yerine `onay_kodu` akışı kullanılır.
4. `Mcp_Araclar_Yazma` kolonu kullanılmaz hâle gelir.
