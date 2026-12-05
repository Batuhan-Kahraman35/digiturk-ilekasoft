<?php
/**
 * Panel Telefonu (WebRTC) - ayrı küçük pencere
 *
 * Header'daki telefon simgesi bu sayfayı açılır pencerede (window.open, adı "santralTelefon") açar.
 * Ayrı pencere olmasının sebebi: panelde sayfa değiştirmek aktif görüşmeyi düşürmesin.
 * Bağlantı bilgisi /admin/api/santral-kimlik.php'den gelir; şifre personele gösterilmez.
 * Durum header'a BroadcastChannel('santral-telefon') ile bildirilir.
 */

require_once __DIR__ . '/../auth.php';
requireAuth();

$user = Auth::user();
$impersonate = Auth::isImpersonating();
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Telefon - <?= htmlspecialchars($user['name'] ?? '') ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/Admin/assets/css/Adminlte.min.css">
    <style>
        body { background: #f4f6f9; min-height: 100vh; }
        .telefon { max-width: 380px; margin: 0 auto; padding: 14px; }
        .durum-nokta { width: 10px; height: 10px; border-radius: 50%; display: inline-block; background: #adb5bd; }
        .durum-nokta.bagli { background: #198754; }
        .durum-nokta.hata { background: #dc3545; }
        .durum-nokta.bekliyor { background: #ffc107; }
        .arama-kart { border-radius: 14px; }
        .arayan { font-size: 1.5rem; font-weight: 700; letter-spacing: .5px; }
        .sure { font-variant-numeric: tabular-nums; }
        .btn-yuvarlak { width: 64px; height: 64px; border-radius: 50%; font-size: 1.6rem; }
        @keyframes calma { 0%,100% { transform: rotate(0) } 20% { transform: rotate(14deg) } 40% { transform: rotate(-12deg) } 60% { transform: rotate(8deg) } 80% { transform: rotate(-4deg) } }
        .caliyor-ikon { animation: calma 1s infinite; display: inline-block; }
        #log { font-size: .72rem; max-height: 120px; overflow-y: auto; white-space: pre-wrap; }
    </style>
</head>
<body>
<div class="telefon">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <div>
            <div class="fw-bold"><i class="bi bi-telephone"></i> <?= htmlspecialchars($user['name'] ?? '') ?></div>
            <small class="text-muted">Dahili: <span id="dahiliNo">—</span></small>
        </div>
        <div class="text-end">
            <span class="durum-nokta" id="durumNokta"></span>
            <small id="durumMetin" class="ms-1">Kapalı</small>
        </div>
    </div>

    <?php if ($impersonate): ?>
        <div class="alert alert-warning small">Başka kullanıcı olarak girişte telefon kullanılamaz.</div>
    <?php else: ?>

    <!-- Panel oturumu süre dolunca kapandı: telefon SIP kaydını bıraktı, girişten sonra kendiliğinden bağlanır -->
    <div id="oturumUyari" class="alert alert-warning small d-none">
        <strong><i class="bi bi-lock"></i> Panel oturumunuz sona erdi.</strong>
        Telefon kapatıldı, size çağrı gelmez. <a href="/admin/login.php" target="_blank" rel="opener">Tekrar giriş yapın</a>;
        giriş sonrası telefon kendiliğinden bağlanır.
    </div>

    <!-- Başlatma: mikrofon izni + ses kilidinin açılması için kullanıcı tıklaması gerekir -->
    <div id="baslatKutu" class="card arama-kart mb-3">
        <div class="card-body text-center">
            <p class="small text-muted mb-3">Gelen aramaları alabilmek için telefonu başlatın. Bu pencere açık kaldığı sürece panelde sayfa değiştirebilirsiniz.</p>
            <button class="btn btn-primary w-100" id="btnBaslat"><i class="bi bi-power"></i> Telefonu Başlat</button>
        </div>
    </div>

    <!-- Temsilci durumu (Hazır / Çağrıda / Dispo / Mola...): tanımlar SantralTemsilciDurumlari'ndan -->
    <div id="durumKutu" class="card arama-kart mb-3 d-none">
        <div class="card-body py-2">
            <div class="d-flex align-items-center justify-content-between">
                <span class="badge fs-6 text-bg-secondary" id="durumRozet">—</span>
                <span class="sure small text-muted" id="durumSure">00:00</span>
            </div>
            <div class="small text-danger mt-1 d-none" id="durumAsim"><i class="bi bi-alarm"></i> Süre aşıldı</div>
            <div id="durumSecAlan" class="mt-2">
                <div class="input-group input-group-sm flex-nowrap">
                    <select class="form-select form-select-sm" id="durumSec" style="width:100%"></select>
                    <button class="btn btn-outline-primary" id="btnDurumGec" type="button">Geç</button>
                </div>
                <input type="text" class="form-control form-control-sm mt-1 d-none" id="durumNot" maxlength="250" placeholder="Takım liderine not (isteğe bağlı)">
            </div>
            <div id="talepAlan" class="alert py-1 px-2 small mt-2 mb-0 d-none"></div>
            <!-- Takım lideri durumu değiştirdi -->
            <div id="liderUyari" class="alert alert-info py-1 px-2 small mt-2 mb-0 d-none">
                <div id="liderUyariMetin"></div>
                <button type="button" class="btn btn-sm btn-link p-0 mt-1" id="btnLiderUyariTamam">Tamam</button>
            </div>
        </div>
    </div>

    <!-- Arama kartı -->
    <div id="aramaKutu" class="card arama-kart mb-3 d-none">
        <div class="card-body text-center">
            <div class="mb-1"><i class="bi bi-telephone-inbound fs-3" id="aramaIkon"></i></div>
            <div class="arayan" id="arayan">—</div>
            <div class="text-muted small mb-2" id="aramaDurum">—</div>
            <div class="sure fs-5 mb-3 d-none" id="sure">00:00</div>
            <div class="d-flex justify-content-center gap-4">
                <button class="btn btn-success btn-yuvarlak d-none" id="btnCevapla" title="Cevapla"><i class="bi bi-telephone-fill"></i></button>
                <button class="btn btn-outline-secondary btn-yuvarlak d-none" id="btnSessiz" title="Mikrofonu kapat"><i class="bi bi-mic-fill"></i></button>
                <button class="btn btn-outline-primary btn-yuvarlak d-none" id="btnAktar" title="Başka temsilciye aktar"><i class="bi bi-arrow-left-right"></i></button>
                <button class="btn btn-danger btn-yuvarlak" id="btnKapat" title="Kapat"><i class="bi bi-telephone-x-fill"></i></button>
            </div>
            <!-- Kör aktarma: müsait temsilciler (admin/api/santral-durum.php?action=aktarma_hedefleri) -->
            <div id="aktarKutu" class="text-start mt-3 d-none">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <strong class="small"><i class="bi bi-arrow-left-right"></i> Aktar</strong>
                    <button type="button" class="btn-close btn-sm" id="btnAktarKapat" aria-label="Kapat"></button>
                </div>
                <input type="search" class="form-control form-control-sm mb-2" id="aktarAra" placeholder="Ad, birim ya da dahili ara…" autocomplete="off">
                <div class="list-group list-group-flush small" id="aktarListe" style="max-height: 220px; overflow-y: auto;"></div>
                <div class="form-text">Çağrı seçilen temsilcide 30 sn çalar; açılmazsa müşteri hattan düşer.</div>
            </div>
        </div>
    </div>

    <!-- Canlı dinleme: Canlı Panel'den başlatılan, santralin X-Dinleme başlığıyla aradığı çağrı (Dispo / durum yok).
         Modlar admin/includes/SantralDinlemeServisi.php'den (yetkiye göre) -->
    <div id="dinlemeKutu" class="card arama-kart mb-3 d-none border-info">
        <div class="card-body text-center">
            <div class="mb-1"><i class="bi bi-headphones fs-3 text-info"></i></div>
            <div class="fw-bold" id="dinlemeKim">—</div>
            <div class="small text-muted mb-2" id="dinlemeDurum">Bağlanıyor…</div>
            <div class="sure small mb-2" id="dinlemeSure">00:00</div>
            <div class="btn-group w-100 mb-2" role="group" id="dinlemeModlar"></div>
            <button class="btn btn-outline-danger btn-sm w-100" id="btnDinlemeKapat"><i class="bi bi-x-circle"></i> Dinlemeyi bitir</button>
        </div>
    </div>

    <!-- Görüşme sonucu (Dispo): cevaplanan her çağrıdan sonra zorunlu; kaydedilmeden yeni çağrı yok.
         Başvuru sunucuda bulunur ya da otomatik açılır (admin/includes/SantralCagriServisi.php) -->
    <div id="sonucKutu" class="card arama-kart mb-3 d-none border-primary">
        <div class="card-header py-2">
            <strong><i class="bi bi-journal-check"></i> Görüşme sonucu</strong>
            <div class="small text-muted" id="sonucBasvuru">—</div>
        </div>
        <div class="card-body">
            <div class="small text-muted mb-2 d-none" id="sonucYukleniyor"><span class="spinner-border spinner-border-sm"></span> Başvuru bulunuyor…</div>
            <div class="alert alert-info py-1 px-2 small d-none" id="sonucYeni">
                Bu numaraya ait başvuru yoktu, <strong>yeni başvuru açıldı</strong> ve size atandı.
                <a href="#" id="btnBasvuruAc">Başvuruyu aç</a> ve bilgilerini tamamlayın.
            </div>
            <div class="mb-2 d-none" id="sonucAdayAlan">
                <label class="form-label small mb-1" for="sonucAday">Başvuru <small class="text-muted">(numara birden çok başvuruda)</small></label>
                <select class="form-select form-select-sm" id="sonucAday" style="width:100%"></select>
            </div>
            <div id="sonucDetay">
            <div class="mb-2" id="sonucDurumAlan">
                <label class="form-label small mb-1" for="sonucDurum">İletişim durumu <span class="text-danger">*</span></label>
                <select class="form-select form-select-sm" id="sonucDurum" style="width:100%"></select>
            </div>
            <div class="mb-2 d-none" id="sonucRandevuAlan">
                <label class="form-label small mb-1" for="sonucRandevu">Tarih / saat <span class="text-danger">*</span></label>
                <input type="datetime-local" class="form-control form-control-sm" id="sonucRandevu">
            </div>
            <div class="mb-2" id="sonucNotAlan">
                <label class="form-label small mb-1" for="sonucNot">Not <small class="text-muted">(isteğe bağlı)</small></label>
                <textarea class="form-control form-control-sm" id="sonucNot" rows="3" maxlength="1000"></textarea>
            </div>
            <button class="btn btn-primary w-100" id="btnSonucKaydet"><i class="bi bi-check2"></i> Kaydet</button>
            </div>
        </div>
    </div>

    <!-- Arama yap -->
    <div id="cevirKutu" class="card arama-kart mb-3 d-none">
        <div class="card-body">
            <div class="input-group">
                <input type="tel" class="form-control" id="numara" placeholder="Numara (05xx...) veya dahili" autocomplete="off">
                <button class="btn btn-success" id="btnAra"><i class="bi bi-telephone-outbound"></i> Ara</button>
            </div>
        </div>
    </div>

    <details class="small text-muted">
        <summary>Bağlantı kaydı</summary>
        <div id="log" class="mt-1"></div>
    </details>
    <?php endif; ?>
</div>

<audio id="uzakSes" autoplay></audio>
<?php if (!$impersonate): ?>
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="/admin/assets/js/vendor/jssip.min.js?v=3.10.1"></script>
<script src="/admin/assets/js/santral-telefon.js?v=12"></script>
<?php endif; ?>
</body>
</html>
