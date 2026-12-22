# Değişiklik Geçmişi

## 1.0.0 — 01.12.2026

İlk sürüm. destek.ornekyazilim.com MCP sunucusundan (v1.27.0) ayrıldı ve projeden bağımsız hâle getirildi.

- Proje bağlantısı `McpBaglam` arayüzüyle; `McpTemelBaglam` ortak varsayılanları sağlar
  (yalnız sayfa tablosu, kapsam, sunucu bilgisi, talimat ve araç listesi projede yazılır).
- Araçlar sınıf olarak: `McpArac` (okuma) / `McpYazmaAraci` (önizle + uygula).
  Yazma türü koddan belirlenir; `Mcp_Araclar_Yazma` kolonu kaldırıldı.
- Yazma izni: `Mcp_YazmaIzinleri` (personel bazlı tek anahtar, varsayılan kapalı). İzinsiz personele
  yazma araçları listelenmez.
- Zorunlu önizleme: `Mcp_Onizlemeler`. `onay_kodu` 10 dk geçerli, tek kullanımlık, kullanıcı + araç +
  parametre özetine bağlı.
- `Mcp_IslemLog_Ticket_id` yerine genel `Mcp_IslemLog_KayitRef` (ör. `ticket:548`, `fatura:12`).
- HTTP uç noktaları (`McpSunucu`) ve izin ekranı (`McpYetkiEkrani`) modülde; projede birkaç satırlık dosyalar kalır.
