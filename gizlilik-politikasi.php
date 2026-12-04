<?php
/**
 * Gizlilik Politikası — herkese açık (Meta App Review zorunlu sayfası).
 * App settings → Temel → "Privacy Policy URL" olarak girilecek:
 *   https://proje.ornekyazilim.com/gizlilik-politikasi.php
 *
 * Firma adı / e-posta / adres: dbo.tanim_site_ayarlari (Site Yönetimi)
 */
require_once __DIR__ . '/admin/db.php';
require_once __DIR__ . '/admin/includes/SiteAyarHelper.php';

define('FIRMA_ADI',       SiteAyarHelper::firmaAdi());
define('ILETISIM_EPOSTA', SiteAyarHelper::iletisimEposta());
define('WEB_ADRESI',      SiteAyarHelper::kokUrl());
const YURURLUK_TARIHI = '04.12.2026';
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gizlilik Politikası — <?= htmlspecialchars(FIRMA_ADI) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-5" style="max-width: 860px;">
    <h1 class="mb-1">Gizlilik Politikası</h1>
    <p class="text-muted">Yürürlük tarihi: <?= htmlspecialchars(YURURLUK_TARIHI) ?></p>
    <hr>

    <p><strong><?= htmlspecialchars(FIRMA_ADI) ?></strong> ("biz", "şirket") olarak kişisel verilerinizin
    gizliliğine önem veriyoruz. Bu politika, Facebook ve Instagram reklam (Lead Ads) formları ile
    Facebook sayfamıza ve Instagram hesabımıza gönderdiğiniz mesaj ve yorumlar aracılığıyla elde ettiğimiz
    verilerin nasıl işlendiğini açıklar. Veri sorumlusu <?= htmlspecialchars(FIRMA_ADI) ?>'dır.</p>

    <h4 class="mt-4">1. Topladığımız Veriler</h4>
    <p><strong>a) Lead formları:</strong> Facebook/Instagram lead formlarını doldurduğunuzda yalnızca formda
    paylaştığınız bilgileri alırız:</p>
    <ul>
        <li>Ad ve soyad</li>
        <li>Telefon numarası</li>
        <li>E-posta adresi</li>
        <li>Formda yer alan diğer iletişim/talep bilgileri</li>
    </ul>
    <p><strong>b) Mesajlar ve yorumlar:</strong> Facebook sayfamıza (Messenger) veya Instagram hesabımıza
    mesaj gönderdiğinizde ya da gönderilerimize yorum yazdığınızda şunları alırız:</p>
    <ul>
        <li>Meta'nın bizim sayfamıza/hesabımıza özel verdiği kullanıcı kimliği (sayfa kapsamlı ID)</li>
        <li>Herkese açık profil adınız, kullanıcı adınız ve profil fotoğrafınız</li>
        <li>Gönderdiğiniz mesajların ve yorumların içeriği, ekleri ve gönderim zamanı</li>
        <li>Mesajda kendiniz paylaştığınız telefon numarası, adres gibi bilgiler</li>
    </ul>

    <h4 class="mt-4">2. Verileri Nasıl Toplarız</h4>
    <p>Verileriniz yalnızca siz bizimle iletişime geçtiğinizde sistemimize aktarılır:</p>
    <ul>
        <li>Bir lead formunu gönüllü olarak doldurup gönderdiğinizde, Meta'nın <em>Lead Ads</em> altyapısı
            üzerinden</li>
        <li>Facebook sayfamıza veya Instagram hesabımıza mesaj gönderdiğinizde ya da gönderilerimize yorum
            yazdığınızda, Meta'nın Messenger Platformu ve Instagram API'si üzerinden</li>
    </ul>
    <p>Bizimle iletişime geçmemiş kişilerin verilerini toplamayız; başka bir kaynaktan veri satın almayız.</p>

    <h4 class="mt-4">3. Verileri İşleme Amaçlarımız</h4>
    <ul>
        <li>Talebiniz/başvurunuz doğrultusunda sizinle iletişime geçmek</li>
        <li>Mesajlarınıza ve yorumlarınıza müşteri temsilcilerimizin yanıt verebilmesi</li>
        <li>Mesajınızı, daha önce yaptığınız başvuruyla eşleştirerek aynı bilgileri tekrar sormamak</li>
        <li>Ürün ve hizmetlerimiz hakkında, talep ettiğiniz bilgiyi vermek</li>
        <li>Başvuru ve müşteri kayıtlarını yönetmek</li>
        <li>Reklamlarımızın etkinliğini ölçmek</li>
    </ul>

    <h4 class="mt-4">4. Otomatik Mesajlar</h4>
    <p>Bize ilk kez yazdığınızda tek bir karşılama mesajı, başvurunuzun durumu değiştiğinde ise tek bir
    bilgilendirme/memnuniyet mesajı otomatik olarak gönderilebilir. Otomatik mesajlar yalnızca son
    mesajınızın üzerinden 24 saat geçmeden gönderilir. Bizimle iletişime geçmemiş kişilere mesaj
    göndermeyiz; toplu veya istenmeyen tanıtım mesajı göndermeyiz. Diğer tüm yanıtları müşteri
    temsilcilerimiz kendisi yazar.</p>

    <h4 class="mt-4">5. Verilerin Paylaşımı</h4>
    <p>Verilerinizi pazarlama amacıyla üçüncü taraflara satmayız. Yalnızca hizmetin sunulması için
    gerekli olduğunda (ör. abonelik başvurunuzun hizmet sağlayıcıya iletilmesi, çağrı merkezi/iş ortağı)
    ve yasal yükümlülükler kapsamında paylaşırız. Reklam ölçümü için başvurunuzun durumuna ilişkin bilgi
    (ör. "başvuru tamamlandı"), Meta'ya Dönüşüm API'si üzerinden iletilebilir. Reklam kitlesi oluşturmak
    için iletişim bilgileriniz Meta'ya yalnızca geri döndürülemez şekilde şifrelenmiş (hash) olarak
    aktarılabilir.</p>

    <h4 class="mt-4">6. Saklama Süresi</h4>
    <p>Verileriniz, işleme amacının gerektirdiği süre boyunca veya ilgili mevzuatın öngördüğü süreyle
    saklanır; süre sonunda silinir veya anonim hale getirilir. Silme talebinizde mesaj ve yorum
    kayıtlarınız da silinir.</p>

    <h4 class="mt-4">7. Facebook/Meta Verileri</h4>
    <p>Meta platformlarından (Facebook, Messenger, Instagram) alınan veriler, Meta Platform Şartları'na ve
    Geliştirici Politikaları'na uygun şekilde işlenir. Bu verileri yalnızca yukarıda belirtilen amaçlarla
    kullanır, satmaz ve izinsiz üçüncü taraflarla paylaşmayız. Mesaj ve yorum içeriklerini reklam
    hedeflemesinde kullanmayız.</p>

    <h4 class="mt-4">8. Haklarınız (KVKK md. 11)</h4>
    <p>Kişisel verilerinize erişme, düzeltme, silme, işlenmesine itiraz etme ve verilerinizin
    silinmesini talep etme hakkına sahipsiniz. Talepleriniz için
    <a href="/veri-silme.php">Veri Silme</a> sayfamızı kullanabilir veya bizimle iletişime geçebilirsiniz.</p>

    <h4 class="mt-4">9. Veri Güvenliği</h4>
    <p>Verileriniz yetkisiz erişime karşı uygun teknik ve idari tedbirlerle korunur.</p>

    <h4 class="mt-4">10. Veri Silme Talebi</h4>
    <p>Verilerinizin silinmesini istiyorsanız <a href="/veri-silme.php">veri silme sayfamızdan</a> talep
    oluşturabilirsiniz.</p>

    <h4 class="mt-4">11. İletişim</h4>
    <p>Sorularınız için: <a href="mailto:<?= htmlspecialchars(ILETISIM_EPOSTA) ?>"><?= htmlspecialchars(ILETISIM_EPOSTA) ?></a><br>
    Web: <a href="<?= htmlspecialchars(WEB_ADRESI) ?>"><?= htmlspecialchars(WEB_ADRESI) ?></a></p>

    <h4 class="mt-4">12. Değişiklikler</h4>
    <p>Bu politika zaman zaman güncellenebilir. Güncel sürüm bu sayfada yayımlanır.</p>

    <hr class="mt-4">
    <p class="text-muted small">&copy; <?= date('Y') ?> <?= htmlspecialchars(FIRMA_ADI) ?>. Tüm hakları saklıdır.</p>
</div>
</body>
</html>
