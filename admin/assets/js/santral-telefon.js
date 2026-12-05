/**
 * Panel Telefonu (WebRTC / JsSIP) - /admin/telefon penceresinde çalışır.
 *
 * - Kimlik: POST /admin/api/santral-kimlik.php (oturumdaki personelin kendi dahilisi)
 * - Panel girişinde şifre yenilendiği için kayıt 401 alırsa kimlik yeniden çekilip bağlanılır.
 * - Durum header'a BroadcastChannel('santral-telefon') ile bildirilir:
 *     { tip: 'durum', durum: 'kapali'|'baglaniyor'|'bagli'|'hata'|'caliyor'|'gorusme', dahili, metin }
 *   Header { tip: 'sor' } gönderirse güncel durum tekrar yayınlanır.
 *   Tıkla-ara: { tip: 'ara', numara, basvuruId }.
 * - Temsilci durumu (/admin/api/santral-durum.php): Hazır → Çalıyor → Çağrıda → Dispo → Hazır.
 *   Çağrı almayan durumda (Mola, Dispo...) gelen çağrı reddedilir, giden arama yapılamaz.
 *   Onaylı durumlar (Mola vb.) talep → takım lideri onayı → temsilci boşa çıkınca geçiş.
 */
(function () {
    'use strict';

    var KANAL = 'BroadcastChannel' in window ? new BroadcastChannel('santral-telefon') : null;
    var ICE = [{ urls: 'stun:stun.l.google.com:19302' }];
    var $ = function (id) { return document.getElementById(id); };

    var ua = null, oturum = null, kimlik = null;
    var durum = 'kapali', durumMetni = 'Kapalı';
    var sonKimlikYenileme = 0, sureSayaci = null, sessiz = false;
    var cikisBaglam = null;   // bir sonraki giden aramanın başvurusu {basvuruId, numara}
    var bekleyenSonuc = null; // cevaplanan görüşme bitti, sonuç formu doldurulmayı bekliyor
    var ses = null; // WebAudio (zil)
    // Temsilci durumu: { durum: {kod, ad, renk, ikon, cagri_alir, sistem, azami_dk, sure_sn}, talep, secilebilir }
    var temsilci = null, temsilciBas = 0, temsilciSaat = null, nabizSayaci = null, talepSayaci = null;
    var onayUygulaniyor = false, secimAnahtari = '';
    var CAGRI_DURUMLARI = ['caliyor', 'cagrida', 'dispo'];
    // Canlı dinleme: { s, dahili, modlar[], mod, serbest, bas } (admin/includes/SantralDinlemeServisi.php)
    var dinleme = null, dinlemeSayaci = null;
    var DINLEME_AD = { dinle: 'Dinle', fisilda: 'Fısılda', katil: 'Katıl' };
    var DINLEME_IKON = { dinle: 'bi-headphones', fisilda: 'bi-chat-left-dots', katil: 'bi-people' };
    var DINLEME_DTMF = { dinle: '4', fisilda: '5', katil: '6' };

    // ─── Yardımcılar ─────────────────────────────────────────────────────────
    function log(m) {
        var el = $('log');
        if (!el) return;
        el.insertAdjacentText('beforeend', '[' + new Date().toLocaleTimeString('tr-TR') + '] ' + m + '\n');
        el.scrollTop = el.scrollHeight;
    }

    function durumYaz(d, metin) {
        durum = d; durumMetni = metin;
        $('durumMetin').textContent = metin;
        $('durumNokta').className = 'durum-nokta ' + ({ bagli: 'bagli', caliyor: 'bekliyor', gorusme: 'bagli', baglaniyor: 'bekliyor', hata: 'hata' }[d] || '');
        yayinla();
    }

    function yayinla() {
        var td = temsilci && temsilci.durum ? { kod: temsilci.durum.kod, ad: temsilci.durum.ad, renk: temsilci.durum.renk } : null;
        if (KANAL) KANAL.postMessage({ tip: 'durum', durum: oturum ? (oturum.isEstablished() ? 'gorusme' : 'caliyor') : durum, metin: durumMetni, dahili: kimlik ? kimlik.dahili : null, temsilci: td });
    }

    /** Panel oturumu düştüyse (401) telefonu kapat; yanıtı aynen geçir */
    function oturumKontrol(r) {
        if (r.status === 401) oturumBitti();
        return r;
    }

    function kimlikAl() {
        return fetch('/admin/api/santral-kimlik.php', {
            method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(oturumKontrol).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.success) throw new Error(d.message || 'Kimlik alınamadı');
            kimlik = d;
            $('dahiliNo').textContent = d.dahili;
            return d;
        });
    }

    // ─── Zil (WebAudio, dosya gerektirmez) ───────────────────────────────────
    function zilBaslat() {
        try {
            if (!ses) ses = new (window.AudioContext || window.webkitAudioContext)();
            if (ses.state === 'suspended') ses.resume();
            zilDurdur();
            var calis = function () {
                var t = ses.currentTime;
                [0, 0.5].forEach(function (bas) {
                    var o = ses.createOscillator(), g = ses.createGain();
                    o.frequency.value = 440; o.connect(g); g.connect(ses.destination);
                    g.gain.setValueAtTime(0.0001, t + bas);
                    g.gain.exponentialRampToValueAtTime(0.25, t + bas + 0.02);
                    g.gain.exponentialRampToValueAtTime(0.0001, t + bas + 0.4);
                    o.start(t + bas); o.stop(t + bas + 0.42);
                });
            };
            calis();
            zilBaslat.zamanlayici = setInterval(calis, 3000);
        } catch (e) { log('Zil çalınamadı: ' + e.message); }
    }
    function zilDurdur() { if (zilBaslat.zamanlayici) { clearInterval(zilBaslat.zamanlayici); zilBaslat.zamanlayici = null; } }

    // ─── SIP ─────────────────────────────────────────────────────────────────
    function baglan() {
        durumYaz('baglaniyor', 'Bağlanıyor…');
        return kimlikAl().then(function (k) {
            if (ua) { try { ua.stop(); } catch (e) {} }
            ua = new JsSIP.UA({
                sockets: [new JsSIP.WebSocketInterface(k.wss)],
                uri: 'sip:' + k.dahili + '@' + k.sip_domain,
                authorization_user: k.dahili,
                password: k.sifre,
                display_name: k.ad,
                register: true,
                register_expires: 300,
                session_timers: false
            });
            ua.on('connected', function () { log('Sunucuya bağlandı'); });
            ua.on('disconnected', function () { log('Bağlantı koptu, yeniden deneniyor'); durumYaz('baglaniyor', 'Yeniden bağlanıyor…'); });
            ua.on('registered', function () { log('Kayıt başarılı (' + k.dahili + ')'); durumYaz('bagli', 'Bağlı'); kutular(); temsilciBaslat(); bekleyeniAra(); });
            ua.on('unregistered', function () { durumYaz('kapali', 'Kapalı'); kutular(); });
            ua.on('registrationFailed', function (e) {
                log('Kayıt başarısız: ' + e.cause);
                // Panel girişinde şifre yenilenmiş olabilir: kimliği bir kez yeniden çek
                if (Date.now() - sonKimlikYenileme > 30000) {
                    sonKimlikYenileme = Date.now();
                    log('Kimlik yenileniyor…');
                    setTimeout(baglan, 1000);
                } else {
                    durumYaz('hata', 'Bağlanamadı');
                }
            });
            ua.on('newRTCSession', function (e) { oturumBagla(e.session); });
            ua.start();
        }).catch(function (e) {
            log('Hata: ' + e.message);
            durumYaz('hata', e.message);
        });
    }

    var secenekler = {
        mediaConstraints: { audio: true, video: false },
        pcConfig: { iceServers: ICE },
        rtcOfferConstraints: { offerToReceiveAudio: true, offerToReceiveVideo: false }
    };

    function oturumBagla(s) {
        // Canlı dinleme çağrısı (santral X-Dinleme başlığı): ayrı akış, durum / Dispo / çağrı kaydı yok
        if (s.direction === 'incoming' && dinlemeBasligi(s) !== null) { dinlemeBagla(s); return; }
        // Tek hat: görüşmedeyken, dinlemedeyken, Dispo'dayken ya da çağrı almayan durumda (Mola...) gelen çağrı reddedilir.
        // Reddedilen çağrı da başvuruya "Cevapsız gelen çağrı" olarak yazılır.
        if (s.direction === 'incoming' && (oturum || dinleme || bekleyenSonuc || !cagriAlabilir())) {
            var neden = oturum ? 'temsilci başka görüşmedeydi' : (dinleme ? 'temsilci canlı dinleme yapıyordu'
                      : (bekleyenSonuc ? 'temsilci görüşme sonucu giriyordu'
                      : 'temsilci "' + temsilci.durum.ad + '" durumundaydı'));
            log('Gelen çağrı reddedildi (' + neden + '): ' + s.remote_identity.uri.user);
            s.terminate({ status_code: 486, reason_phrase: 'Busy Here' });
            cagriBildir({ yon: 'gelen', numara: s.remote_identity.uri.user, cevaplandi: 0, sonuc: 'gelen_cevapsiz',
                          neden: neden, call_id: s._request ? s._request.call_id : '' });
            return;
        }
        if (oturum) return;
        oturum = s;
        s._baslangic = Date.now();
        temsilciGec(s.direction === 'incoming' ? 'caliyor' : 'cagrida', s.remote_identity.uri.user);
        sessiz = false;
        var kim = (s.remote_identity.display_name || '') + ' ' + s.remote_identity.uri.user;
        $('arayan').textContent = s.remote_identity.uri.user;
        $('aramaDurum').textContent = s.direction === 'incoming' ? ('Gelen arama ' + (s.remote_identity.display_name || '')) : 'Aranıyor…';
        $('aramaIkon').className = 'bi fs-3 ' + (s.direction === 'incoming' ? 'bi-telephone-inbound caliyor-ikon text-success' : 'bi-telephone-outbound text-primary');
        log((s.direction === 'incoming' ? 'Gelen arama: ' : 'Aranıyor: ') + kim.trim());

        if (s.direction === 'incoming') {
            zilBaslat();
            document.title = '📞 Gelen arama - ' + s.remote_identity.uri.user;
            try { window.focus(); } catch (e) {}
        }

        s.on('peerconnection', function (e) { pcBagla(e.peerconnection); });
        if (s.connection) pcBagla(s.connection);
        s.on('progress', function () { if (s.direction === 'outgoing') $('aramaDurum').textContent = 'Çalıyor…'; });
        // Başvurudan başlatılan giden arama: sonuç o başvurunun İletişim Geçmişi'ne yazılır
        s._baglam = s.direction === 'outgoing' ? cikisBaglam : null;
        cikisBaglam = null;

        s.on('accepted', function () {
            s._cevaplandi = true;
            s._cevapZamani = Date.now();
            if (s.direction === 'incoming') temsilciGec('cagrida', s.remote_identity.uri.user);
            zilDurdur();
            document.title = 'Telefon - görüşmede';
            $('aramaDurum').textContent = 'Görüşmede';
            $('aramaIkon').className = 'bi bi-telephone-fill fs-3 text-success';
            sureBaslat();
            kutular();
        });
        var bitti = function (e) {
            zilDurdur(); sureDurdur();
            var kodNo = e.message && e.message.status_code ? ' (' + e.message.status_code + ')' : '';
            log('Arama bitti: ' + (e.cause || '') + kodNo);
            document.title = 'Telefon';
            oturum = null;
            var b = s._baglam;
            var karsiNo = s.remote_identity.uri.user;
            var gelen = s.direction === 'incoming';
            var simdi = Date.now();
            var calmaSn = Math.round(((s._cevapZamani || simdi) - s._baslangic) / 1000);

            // Her çağrı sunucuya: başvuru bulunur/açılır, cevaplanmadıysa otomatik iletişim kaydı yazılır
            var veri = {
                yon: gelen ? 'gelen' : 'giden', numara: karsiNo, cevaplandi: s._cevaplandi ? 1 : 0,
                calma_sn: calmaSn, konusma_sn: s._cevapZamani ? Math.round((simdi - s._cevapZamani) / 1000) : 0,
                sip_kodu: e.message && e.message.status_code ? e.message.status_code : '',
                call_id: s._request ? s._request.call_id : '', basvuru_id: b && b.basvuruId ? b.basvuruId : ''
            };
            // Kör aktarma: sonucu çağrıyı alan temsilci girer, aktaranda Dispo açılmaz
            if (s._aktarim && s._aktarim.kabul) {
                veri.aktarilan_dahili = s._aktarim.dahili;
                veri.aktarilan_ad = s._aktarim.ad;
            }
            if (!s._cevaplandi) {
                if (gelen) {
                    veri.sonuc = 'gelen_cevapsiz';
                    veri.neden = e.originator === 'local' ? 'temsilci reddetti' : 'arayan kapattı';
                } else {
                    veri.sonuc = aramaSonucKodu(e) || 'cevapsiz';
                    if (e.originator === 'local') veri.neden = 'temsilci çalarken kapattı';
                }
            }
            if (oturumBitti.gorusmeSonu) { oturumBitti.gorusmeSonu = false; setTimeout(oturumBitti, 1500); }
            var dahiliGorusme = String(karsiNo).replace(/\D/g, '').length < 10;
            if (veri.aktarilan_dahili) dahiliGorusme = true; // Dispo yok, doğrudan boşa çıkılır
            if (s._cevaplandi && !dahiliGorusme) dispoBekle(karsiNo); // sunucu yanıtına kadar yeni çağrı yok
            cagriBildir(veri);

            if (!s._cevaplandi) {
                if (gelen && e.originator === 'remote' && calmaSn >= ((kimlik && kimlik.cevapsiz_sn) || 15)) {
                    temsilciGec('cevapsiz', 'Açılmayan çağrı: ' + karsiNo);
                } else {
                    bosaCik();
                }
            } else if (dahiliGorusme) {
                bosaCik();
            }
            kutular();
        };
        s.on('ended', bitti);
        s.on('failed', bitti);
        kutular();
    }

    function pcBagla(pc) {
        pc.addEventListener('track', function (e) { $('uzakSes').srcObject = e.streams[0]; });
        pc.addEventListener('iceconnectionstatechange', function () {
            log('Ses bağlantısı: ' + pc.iceConnectionState);
            if (pc.iceConnectionState === 'failed') $('aramaDurum').textContent = 'Ses bağlantısı kurulamadı';
        });
    }

    // ─── Canlı dinleme (ChanSpy) ─────────────────────────────────────────────
    // Canlı Panel'de "Dinle" → santral bu dahiliyi X-Dinleme başlığıyla arar (yalnız santral ekler; temsilci
    // telefonundan gelen başlık iletilmez). Başlık: hedef dahili | izinli modlar | istenen mod | serbest geçiş (1/0).

    /** X-Dinleme başlığı çözülmüş hali ya da null */
    function dinlemeBasligi(s) {
        var h = s._request && s._request.getHeader ? s._request.getHeader('X-Dinleme') : null;
        if (!h) return null;
        var p = String(h).split('|');
        if (!/^\d{3,5}$/.test(p[0] || '')) return null;
        var modlar = String(p[1] || '').split(',').filter(function (m) { return DINLEME_AD[m]; });
        return { dahili: p[0], modlar: modlar, mod: DINLEME_AD[p[2]] ? p[2] : 'dinle', serbest: p[3] === '1' };
    }

    function dinlemeBagla(s) {
        var b = dinlemeBasligi(s);
        if (oturum || bekleyenSonuc || (dinleme && !dinleme.yenileniyor && dinleme.s.isEstablished())) {
            log('Dinleme çağrısı reddedildi: telefon meşgul');
            s.terminate({ status_code: 486, reason_phrase: 'Busy Here' });
            return;
        }
        // Mod değişimi: eskisini santral kapatıyor, BYE gelmeden yenisi düştüyse yerelde de kapat
        if (dinleme && dinleme.s !== s) { var eski = dinleme.s; dinleme = null; try { eski.terminate(); } catch (e) {} }
        var ad = String(s.remote_identity.display_name || '').replace(/^Dinleme\s*/, '') || b.dahili;
        dinleme = { s: s, dahili: b.dahili, ad: ad, modlar: b.modlar, mod: b.mod, serbest: b.serbest, bas: 0 };
        log('Canlı dinleme: ' + ad + ' (' + b.dahili + ')');
        $('dinlemeKim').textContent = ad + ' (' + b.dahili + ')';
        $('dinlemeDurum').textContent = 'Bağlanıyor…';
        dinlemeModCiz();

        s.on('peerconnection', function (e) { pcBagla(e.peerconnection); });
        s.on('accepted', function () {
            if (!dinleme || dinleme.s !== s) return;
            dinleme.bas = Date.now();
            // Serbest geçişte santral "dinle" ile başlar; istenen mod farklıysa tuşu gönder
            if (dinleme.serbest && dinleme.mod !== 'dinle') {
                setTimeout(function () { dtmfGonder(s, DINLEME_DTMF[dinleme.mod]); }, 700);
            }
            dinlemeModCiz();
            if (dinlemeSayaci) clearInterval(dinlemeSayaci);
            dinlemeSayaci = setInterval(function () {
                if (!dinleme || !dinleme.bas) return;
                var sn = Math.floor((Date.now() - dinleme.bas) / 1000);
                $('dinlemeSure').textContent = String(Math.floor(sn / 60)).padStart(2, '0') + ':' + String(sn % 60).padStart(2, '0');
            }, 1000);
        });
        var bitti = function (e) {
            log('Dinleme bitti' + (e && e.cause ? ': ' + e.cause : ''));
            if (!dinleme || dinleme.s !== s) return; // yerine yenisi geldi (mod değişimi)
            dinleme = null;
            if (dinlemeSayaci) { clearInterval(dinlemeSayaci); dinlemeSayaci = null; }
            $('dinlemeSure').textContent = '00:00';
            kutular();
        };
        s.on('ended', bitti);
        s.on('failed', bitti);
        kutular();
        s.answer(secenekler); // kullanıcı Canlı Panel'den kendisi başlattı: otomatik açılır
    }

    function dtmfGonder(s, ton) {
        try { s.sendDTMF(ton, { transportType: 'RFC2833' }); } catch (e) { log('Tuş gönderilemedi: ' + e.message); }
    }

    function dinlemeModCiz() {
        if (!dinleme) return;
        var acik = dinleme.s.isEstablished();
        $('dinlemeDurum').textContent = acik ? (DINLEME_AD[dinleme.mod] + ' modunda') : 'Bağlanıyor…';
        var kutu = $('dinlemeModlar');
        kutu.innerHTML = '';
        dinleme.modlar.forEach(function (m) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm ' + (m === dinleme.mod ? 'btn-info' : 'btn-outline-info');
            b.disabled = !acik;
            b.innerHTML = '<i class="bi ' + DINLEME_IKON[m] + '"></i> ';
            b.appendChild(document.createTextNode(DINLEME_AD[m]));
            b.addEventListener('click', function () { dinlemeModu(m); });
            kutu.appendChild(b);
        });
    }

    /** Serbest geçişte DTMF (4/5/6); kısmi yetkide sunucu dinlemeyi yeni modla yeniden başlatır */
    function dinlemeModu(m) {
        if (!dinleme || m === dinleme.mod || !dinleme.s.isEstablished()) return;
        if (dinleme.serbest) {
            dtmfGonder(dinleme.s, DINLEME_DTMF[m]);
            dinleme.mod = m;
            log('Dinleme modu: ' + DINLEME_AD[m]);
            dinlemeModCiz();
            return;
        }
        $('dinlemeDurum').textContent = DINLEME_AD[m] + ' moduna geçiliyor…';
        dinleme.yenileniyor = true;
        var d = dinleme;
        durumApi({ action: 'dinleme_mod', dahili: dinleme.dahili, mod: m })
            .then(function () { log('Dinleme ' + DINLEME_AD[m] + ' modunda yeniden başlatılıyor'); })
            .catch(function (e) { d.yenileniyor = false; log('Mod değiştirilemedi: ' + e.message); dinlemeModCiz(); });
    }

    function sureBaslat() {
        var bas = Date.now();
        $('sure').classList.remove('d-none');
        sureSayaci = setInterval(function () {
            var s = Math.floor((Date.now() - bas) / 1000);
            $('sure').textContent = String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
        }, 1000);
    }
    function sureDurdur() {
        if (sureSayaci) clearInterval(sureSayaci);
        sureSayaci = null;
        $('sure').textContent = '00:00';
        $('sure').classList.add('d-none');
    }

    function kutular() {
        var kayitli = ua && ua.isRegistered();
        var gelenCaliyor = oturum && oturum.direction === 'incoming' && !oturum.isEstablished();
        $('aramaKutu').classList.toggle('d-none', !oturum);
        $('cevirKutu').classList.toggle('d-none', !kayitli || !!oturum || !!bekleyenSonuc || !!dinleme);
        $('dinlemeKutu').classList.toggle('d-none', !dinleme);
        $('sonucKutu').classList.toggle('d-none', !bekleyenSonuc || !!oturum);
        durumCiz();
        $('btnCevapla').classList.toggle('d-none', !gelenCaliyor);
        $('btnSessiz').classList.toggle('d-none', !(oturum && oturum.isEstablished()));
        $('btnSessiz').innerHTML = sessiz ? '<i class="bi bi-mic-mute-fill"></i>' : '<i class="bi bi-mic-fill"></i>';
        var aktarilabilir = !!(oturum && oturum.isEstablished() && !oturum._aktarim);
        $('btnAktar').classList.toggle('d-none', !aktarilabilir);
        if (!aktarilabilir) $('aktarKutu').classList.add('d-none');
        yayinla();
    }

    /** basvuruId > 0 ise arama sonucu o başvurunun İletişim Geçmişi'ne yazılır */
    function ara(numara, basvuruId) {
        numara = String(numara || '').replace(/[^\d*#+]/g, '');
        basvuruId = parseInt(basvuruId, 10) || 0;
        if (!numara) return;
        if (!ua || !ua.isRegistered()) {
            // Telefon henüz hazır değil: bekletilir, kayıt olunca aranır
            localStorage.setItem('santralBekleyenArama', JSON.stringify({ numara: numara, basvuruId: basvuruId, zaman: Date.now() }));
            log('Telefon hazır değil, ' + numara + ' bağlanınca aranacak');
            return;
        }
        if (oturum) { log('Önce mevcut görüşmeyi bitirin'); return; }
        if (dinleme) { log('Önce canlı dinlemeyi bitirin'); return; }
        if (bekleyenSonuc) {
            log('Önce önceki görüşmenin sonucunu kaydedin');
            $('sonucKutu').classList.add('border-danger');
            setTimeout(function () { $('sonucKutu').classList.remove('border-danger'); }, 1500);
            return;
        }
        if (!cagriAlabilir()) {
            log('Arama yapmak için önce "Hazır" durumuna geçin (şu an: ' + temsilci.durum.ad + ')');
            $('durumKutu').classList.add('border-danger');
            setTimeout(function () { $('durumKutu').classList.remove('border-danger'); }, 1500);
            return;
        }
        $('numara').value = numara;
        cikisBaglam = basvuruId ? { basvuruId: basvuruId, numara: numara } : null;
        ua.call('sip:' + numara + '@' + kimlik.sip_domain, secenekler);
    }

    /** Panelden (tıkla-ara) bekletilen numara varsa ara. 2 dakikadan eskisi yok sayılır. */
    function bekleyeniAra() {
        var b = null;
        try { b = JSON.parse(localStorage.getItem('santralBekleyenArama') || 'null'); } catch (e) {}
        localStorage.removeItem('santralBekleyenArama');
        if (b && b.numara && Date.now() - b.zaman < 120000) ara(b.numara, b.basvuruId);
    }

    /**
     * Cevaplanmayan aramanın sonuç kodu (admin/includes/SantralAramaSonuc.php ile aynı kodlar).
     * Önce SIP yanıt kodu, yoksa JsSIP sebebi. Eşleşmezse null (sunucu "cevapsiz" kabul eder).
     */
    function aramaSonucKodu(e) {
        var k = e.message && e.message.status_code ? Number(e.message.status_code) : 0;
        if (k === 486 || k === 600) return 'mesgul';
        if (k === 603) return 'reddetti';
        if (k === 404 || k === 484 || k === 604) return 'gecersiz';
        if (k === 480 || k === 408) return 'cevapsiz';
        var c = JsSIP.C.causes;
        switch (e.cause) {
            case c.BUSY:               return 'mesgul';
            case c.REJECTED:           return 'reddetti';
            case c.NOT_FOUND:
            case c.ADDRESS_INCOMPLETE: return 'gecersiz';
            case c.UNAVAILABLE:
            case c.NO_ANSWER:
            case c.REQUEST_TIMEOUT:    return 'cevapsiz';
        }
        return null;
    }

    // ─── Çağrı kaydı → başvuru İletişim Geçmişi (/admin/api/santral-cagri.php) ─
    // Her gelen/giden çağrı bitince sunucuya bildirilir: başvuru bulunur ya da otomatik açılır,
    // cevaplanmadıysa sonuç otomatik yazılır, cevaplandıysa Dispo (zorunlu durum + not) açılır.

    function cagriApi(veri) {
        return fetch('/admin/api/santral-cagri.php', {
            method: 'POST', credentials: 'same-origin', body: new URLSearchParams(veri),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(oturumKontrol).then(function (r) {
            return r.json().then(function (d) { d._http = r.status; return d; });
        }).then(function (d) {
            if (!d.success) { var h = new Error(d.message || 'İşlem başarısız'); h.http = d._http; throw h; }
            return d;
        });
    }

    /** Başvuru formu açık sekmelerde İletişim Geçmişi'ni yeniler (basvuru-form dinler) */
    function iletisimYayinla(i) {
        if (i && i.html && KANAL) KANAL.postMessage({ tip: 'iletisim', basvuruId: i.basvuru_id, html: i.html });
    }

    /** Cevaplanan çağrı bitti; sunucu yanıtına kadar Dispo'da "başvuru bulunuyor" (yeni çağrı yok) */
    function dispoBekle(numara) {
        bekleyenSonuc = { yukleniyor: true, numara: numara };
        $('sonucBasvuru').textContent = numara;
        $('sonucYukleniyor').classList.remove('d-none');
        ['sonucYeni', 'sonucAdayAlan', 'sonucDetay'].forEach(function (id) { $(id).classList.add('d-none'); });
        temsilciGec('dispo', 'Numara: ' + numara);
        kutular();
    }

    /** Çağrıyı sunucuya bildir. Ağ/sunucu hatasında tekrar dener (call_id ile mükerrer kayıt olmaz). */
    function cagriBildir(veri, deneme) {
        deneme = deneme || 1;
        veri = Object.assign({ action: 'bitti', dahili: kimlik ? kimlik.dahili : '' }, veri);
        cagriApi(veri).then(function (d) {
            if (d.olusturuldu && d.basvuru) log('Numaraya ait başvuru yoktu, yeni başvuru açıldı: #' + d.basvuru.id);
            if (d.mesaj) log(d.mesaj);
            iletisimYayinla(d.iletisim);
            if (d.dispo) dispoAc(d);
            else if (bekleyenSonuc && bekleyenSonuc.yukleniyor) sonucKapat(); // dahili vb.
        }).catch(function (e) {
            var kalici = e.http && e.http < 500 && e.http !== 401;
            if (!kalici && deneme < 6) {
                log('Çağrı kaydedilemedi (' + e.message + '), ' + (deneme * 5) + ' sn sonra tekrar denenecek');
                setTimeout(function () { cagriBildir(veri, deneme + 1); }, deneme * 5000);
                return;
            }
            log('Çağrı kaydedilemedi: ' + e.message);
            if (bekleyenSonuc && bekleyenSonuc.yukleniyor) sonucKapat();
        });
    }

    /** Dispo formu: c = sunucunun çağrı özeti (cagri_id, basvuru, adaylar, olusturuldu, numara, durumlar) */
    function dispoAc(c) {
        bekleyenSonuc = c;
        temsilciGec('dispo', 'Başvuru #' + c.basvuru.id);
        $('sonucYukleniyor').classList.add('d-none');
        $('sonucDetay').classList.remove('d-none');
        $('sonucBasvuru').textContent = c.basvuru.ad + ' · ' + c.numara;
        $('sonucYeni').classList.toggle('d-none', !c.olusturuldu);

        // Numara birden çok başvurudaysa: varsayılan sunucunun seçtiği (bana atanan / en yeni)
        var adayVar = c.adaylar && c.adaylar.length > 1;
        $('sonucAdayAlan').classList.toggle('d-none', !adayVar);
        var $a = jQuery('#sonucAday');
        if ($a.hasClass('select2-hidden-accessible')) { $a.select2('close'); $a.select2('destroy'); }
        $a.empty();
        if (adayVar) {
            c.adaylar.forEach(function (x) {
                var etiket = (x.ad || 'İsimsiz') + ' · #' + x.id + ' · ' + x.tarih
                           + (Number(x.bana_atanan) === 1 ? ' · bana atanmış' : '') + (x.iletisim ? ' · ' + x.iletisim : '');
                $a.append(new Option(etiket, x.id, false, Number(x.id) === c.basvuru.id));
            });
            $a.select2({ theme: 'bootstrap-5', width: '100%' });
        }

        var durumlar = c.durumlar || [];
        $('sonucDurumAlan').classList.toggle('d-none', !durumlar.length);
        var $s = jQuery('#sonucDurum');
        if ($s.hasClass('select2-hidden-accessible')) { $s.select2('close'); $s.select2('destroy'); }
        $s.empty().append(new Option('Seçiniz…', '', true, true));
        durumlar.forEach(function (x) {
            var o = new Option(x.ad, x.id);
            o.dataset.tarih = x.tarih;
            $s.append(o);
        });
        $s.select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Seçiniz…' });
        $s.off('change.sonuc').on('change.sonuc', function () {
            var sec = this.options[this.selectedIndex];
            $('sonucRandevuAlan').classList.toggle('d-none', !(sec && sec.dataset.tarih === '1'));
        });
        $('sonucRandevuAlan').classList.add('d-none');
        $('sonucRandevu').value = '';
        $('sonucNot').value = '';
        kutular();
        try { window.focus(); } catch (e) {}
        if (c.olusturuldu) basvuruAc(c.basvuru.id, true); // bilgileri doldurulsun
    }

    /** Başvuru formu ayrı sekmede (sabit ad: tekrar basınca aynı sekme). Otomatik açılışı tarayıcı engelleyebilir. */
    function basvuruAc(id, otomatik) {
        var w = window.open('/admin/basvuru-form?id=' + encodeURIComponent(id), 'santralBasvuru');
        if (!w) {
            log('Başvuru sekmesi engellendi' + (otomatik ? ' — "Başvuruyu aç" bağlantısını kullanın' : ''));
            if (!otomatik) alert('Başvuru sekmesi açılamadı. Tarayıcının açılır pencere engelini bu site için kaldırın.');
            return;
        }
        try { w.focus(); } catch (e) {}
    }

    $('btnBasvuruAc').addEventListener('click', function (e) {
        e.preventDefault();
        if (bekleyenSonuc && bekleyenSonuc.basvuru) basvuruAc(bekleyenSonuc.basvuru.id, false);
    });

    function sonucKapat() {
        bekleyenSonuc = null;
        kutular();
        bosaCik();
    }

    // ─── Temsilci durumu (SantralTemsilciDurumlari) ──────────────────────────

    function durumApi(veri) {
        return fetch('/admin/api/santral-durum.php', {
            method: 'POST', credentials: 'same-origin', body: new URLSearchParams(veri),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(oturumKontrol).then(function (r) { return r.json(); }).then(function (d) {
            if (!d.success) throw new Error(d.message || 'İşlem başarısız');
            return d;
        });
    }

    /** Durum servisi çalışmazsa telefon kilitlenmesin: bilinmiyorsa çağrı alır sayılır */
    function cagriAlabilir() {
        return !temsilci || !temsilci.durum || !!temsilci.durum.cagri_alir;
    }

    function temsilciGuncelle(d) {
        if (!temsilci) temsilci = { durum: null, talep: null, secilebilir: [] };
        if ('durum' in d) {
            temsilci.durum = d.durum;
            temsilciBas = Date.now() - ((d.durum && d.durum.sure_sn) || 0) * 1000;
        }
        if ('talep' in d) temsilci.talep = d.talep;
        if (d.secilebilir) temsilci.secilebilir = d.secilebilir;
        if ('otomatik' in d) { otomatik = d.otomatik || {}; idleBaslat(); }
        liderDegisimKontrol();
        talepKontrol();
        kutular();
    }

    /**
     * Takım lideri durumu değiştirdiyse (durum.degistiren dolu) her geçiş için bir kez uyarı + kısa ses.
     * Gösterilen geçiş sessionStorage'da tutulur, pencere yenilense de tekrar çıkmaz.
     */
    function liderDegisimKontrol() {
        var d = temsilci && temsilci.durum;
        if (!d || !d.degistiren || !d.gecmis_id) return;
        var anahtar = 'santralLiderUyari';
        if (sessionStorage.getItem(anahtar) === String(d.gecmis_id)) return;
        sessionStorage.setItem(anahtar, String(d.gecmis_id));
        var aciklama = String(d.aciklama || '').replace(/^Takım lideri [^:]*:?\s*/, '');
        $('liderUyariMetin').textContent = d.degistiren + ' durumunuzu "' + d.ad + '" yaptı.' + (aciklama ? ' Not: ' + aciklama : '');
        $('liderUyari').classList.remove('d-none');
        log('Durum takım lideri tarafından değiştirildi: ' + d.ad + ' (' + d.degistiren + ')');
        try { window.focus(); } catch (e) {}
        try { zilBaslat(); setTimeout(zilDurdur, 1500); } catch (e) {}
    }
    $('btnLiderUyariTamam').addEventListener('click', function () { $('liderUyari').classList.add('d-none'); });

    function temsilciGec(kod, aciklama) {
        return durumApi({ action: 'gec', kod: kod, aciklama: aciklama || '' })
            .then(temsilciGuncelle)
            .catch(function (e) { log('Durum değiştirilemedi (' + kod + '): ' + e.message); });
    }

    /** Görüşme / Dispo bitti: onaylanmış talep varsa ona, yoksa Hazır'a */
    function bosaCik() {
        if (oturum || bekleyenSonuc) return;
        if (temsilci && temsilci.talep && temsilci.talep.sonuc === 'onay') { onayliUygula(); return; }
        temsilciGec('hazir');
    }

    function onayliUygula() {
        if (onayUygulaniyor || !temsilci || !temsilci.talep) return;
        onayUygulaniyor = true;
        durumApi({ action: 'onayli_gec', talep_id: temsilci.talep.id })
            .then(function (d) { log('Onaylandı, geçildi: ' + (d.durum ? d.durum.ad : '')); temsilciGuncelle(d); })
            .catch(function (e) { log('Onaylı duruma geçilemedi: ' + e.message); temsilciGec('hazir'); })
            .finally(function () { onayUygulaniyor = false; });
    }

    /** Telefon kayıt olunca bir kez: anlık durumu al, çağrı durumunda kalmışsa toparla */
    function temsilciBaslat() {
        if (nabizSayaci) return; // REGISTER yenilemelerinde tekrar çalışmasın
        // 20 sn: takım liderinin yaptığı durum değişikliği de bu nabızla gelir
        nabizSayaci = setInterval(function () {
            if (oturumYok) return;
            durumApi({ action: 'nabiz' }).then(temsilciGuncelle).catch(function (e) { log('Nabız: ' + e.message); });
        }, 20000);
        temsilciSaat = setInterval(sureCiz, 1000);
        setInterval(masaKontrol, 15000);   // otomatik mola (yedek yöntem + kaçan geçişler)
        setInterval(oturumBekci, 60000);   // panel oturumunu temsilci aktifken / görüşmedeyken uzat
        oturumBekci();
        durumApi({ action: 'anlik' }).then(function (d) {
            temsilciGuncelle(d);
            var k = d.durum ? d.durum.kod : null;
            if (bekleyenSonuc) temsilciGec('dispo', bekleyenSonuc.basvuru ? 'Başvuru #' + bekleyenSonuc.basvuru.id : 'Numara: ' + bekleyenSonuc.numara);
            else if (!k || k === 'cevrimdisi' || CAGRI_DURUMLARI.indexOf(k) >= 0) bosaCik();
            // Otomatik moladayken pencere yenilendiyse temsilci bilgisayar başında demektir: Hazır'a (elle seçilen molaya dokunulmaz)
            else if (d.durum && d.durum.otomatik) durumApi({ action: 'otomatik_donus' }).then(function (o) { temsilciGuncelle(o); if (o.dondu) hosgeldin(o.durum ? o.durum.ad : 'Hazır'); }).catch(function () {});
        }).catch(function (e) { log('Durum alınamadı: ' + e.message); });
    }

    // ─── Bilgisayar başında mı? (otomatik geçiş) ─────────────────────────────
    // Tercih: Chrome/Edge Idle Detection (bilgisayarın tamamında fare/klavye + ekran kilidi; "Telefonu Başlat"ta bir kez izin).
    //   Eşik 1 dk (API'nin en küçüğü) tutulur, asıl süre kurala göre burada sayılır.
    // Yedek: bu pencere + panel sekmelerindeki hareket (header {tip:'aktivite'} gönderir).
    // Kurallar Durum Tanımları'ndan, bulunulan duruma göre: otomatik[kod] = {dk, hedef:{kod,ad}, kilit:{kod,ad}}.
    // Zincirlenir (Hazır → 5 dk → Mola → 30 dk → Yemek); sayaç bulunulan duruma geçildiği andan başlar.
    // Dönüşte sunucu otomatik zincirden önceki duruma döndürür (elle seçilen / liderin molasına dokunmaz).

    var otomatik = {}, sonAktivite = Date.now(), sonMolaIstek = 0, sonDonusIstek = 0;
    var idleDedektor = null, idleIptal = null, idleKullanici = 'active', idleEkran = 'unlocked', idleBaslangic = null;

    function aktiviteVar() {
        sonAktivite = Date.now();
        if (!idleDedektor && temsilci && temsilci.durum && temsilci.durum.otomatik) masaKontrol();
    }
    ['mousemove', 'mousedown', 'keydown', 'wheel', 'touchstart'].forEach(function (ev) {
        document.addEventListener(ev, aktiviteVar, { passive: true });
    });

    function kuralVar() { return otomatik && Object.keys(otomatik).length > 0; }

    function idleBaslat() {
        if (!('IdleDetector' in window) || idleDedektor || !kuralVar()) return;
        navigator.permissions.query({ name: 'idle-detection' }).then(function (p) {
            if (p.state !== 'granted') {
                if (!idleBaslat.uyarildi) { idleBaslat.uyarildi = true; log('Bilgisayar geneli hareketsizlik izni yok; yalnız panel hareketleri izleniyor'); }
                return;
            }
            if (idleIptal) idleIptal.abort();
            idleIptal = new AbortController();
            var d = new IdleDetector();
            d.addEventListener('change', function () {
                idleKullanici = d.userState; idleEkran = d.screenState;
                if (d.userState === 'idle') idleBaslangic = Date.now() - 60000; // eşik 1 dk: hareketsizlik 1 dk önce başladı
                else { idleBaslangic = null; sonAktivite = Date.now(); }
                masaKontrol();
            });
            return d.start({ threshold: 60000, signal: idleIptal.signal }).then(function () {
                idleDedektor = d;
                log('Hareketsizlik algılama açık (bilgisayar geneli + ekran kilidi)');
            });
        }).catch(function (e) { log('Hareketsizlik algılama başlatılamadı: ' + e.message); });
    }

    /** Hareketsizliğin başladığı an (yoksa null) */
    function hareketsizBaslangic() {
        if (idleDedektor) return idleKullanici === 'idle' ? idleBaslangic : null;
        return Date.now() - sonAktivite >= 60000 ? sonAktivite : null;
    }

    /** Temsilci bilgisayar başında mı (oturum bekçisi de kullanır): kilit yok ve son 5 dk'da hareket var */
    function masadaMi() {
        if (idleDedektor) return idleKullanici === 'active' && idleEkran === 'unlocked';
        return Date.now() - sonAktivite < 5 * 60000;
    }

    function masaKontrol() {
        if (oturumYok || !temsilci || !temsilci.durum || oturum || bekleyenSonuc) return;
        var d = temsilci.durum;
        var kilitli = !!idleDedektor && idleEkran === 'locked';
        var hBas = hareketsizBaslangic();

        // Döndü: otomatik geçişle gelinen durumdan önceki duruma
        if (d.otomatik && !kilitli && hBas === null) {
            if (Date.now() - sonDonusIstek < 10000) return;
            sonDonusIstek = Date.now();
            durumApi({ action: 'otomatik_donus' }).then(function (o) {
                temsilciGuncelle(o);
                if (o.dondu) hosgeldin(o.durum ? o.durum.ad : 'Hazır');
            }).catch(function (e) { log('Otomatik dönüş: ' + e.message); });
            return;
        }

        // Uzakta: bulunulan durumun kuralı
        var kural = otomatik[d.kod];
        if (!kural || Date.now() - sonMolaIstek < 30000) return;
        var sebep = null;
        if (kilitli && kural.kilit) sebep = 'kilit';
        else if (hBas !== null && kural.dk && kural.hedef) {
            // Süre, hem hareketsizliğin hem de bu duruma geçişin üzerinden sayılır (zincirde her halka kendi süresini bekler)
            var bas = Math.max(hBas, temsilciBas);
            if (Date.now() - bas >= kural.dk * 60000) sebep = 'hareketsiz';
        }
        if (!sebep) return;
        sonMolaIstek = Date.now();
        durumApi({ action: 'otomatik_mola', sebep: sebep, kaynak: d.kod }).then(function (o) {
            temsilciGuncelle(o);
            if (o.durum && o.durum.kod !== d.kod) log('Bilgisayar başında değilsiniz (' + (sebep === 'kilit' ? 'ekran kilitli' : kural.dk + ' dk hareketsiz') + ') → ' + o.durum.ad);
        }).catch(function (e) { log('Otomatik geçiş: ' + e.message); });
    }

    function hosgeldin(ad) {
        $('liderUyariMetin').textContent = 'Tekrar hoş geldiniz, "' + ad + '" durumuna döndünüz.';
        $('liderUyari').classList.remove('d-none');
        log('Bilgisayar başına dönüldü → ' + ad);
    }

    // ─── Oturum bekçisi ──────────────────────────────────────────────────────
    // Panel oturumu girişten itibaren sayılır, işlem yapmak uzatmaz. Telefon açıkken: temsilci bilgisayar başındaysa
    // ya da görüşme / Dispo sürüyorsa süre bitmeden uzatılır (ana sekmelere de bildirilir). Gerçekten uzaktaysa düşer;
    // düşünce SIP kaydı bırakılır (masada olmayana çağrı çalmasın), giriş yapılınca kendiliğinden yeniden bağlanır.

    var oturumYok = false, oturumBekleTur = null;

    function oturumIstek(action) {
        return fetch('/admin/api/oturum.php?action=' + action, {
            method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (r) { return r.json(); });
    }

    function oturumBekci() {
        if (oturumYok) return;
        oturumIstek('durum').then(function (d) {
            if (!d.oturum) { oturumBitti(); return; }
            var mesgul = !!oturum || !!bekleyenSonuc;
            if (d.kalan < 180 && (mesgul || masadaMi())) {
                oturumIstek('uzat').then(function (u) {
                    if (!u.oturum) { oturumBitti(); return; }
                    log('Oturum uzatıldı (' + (mesgul ? 'görüşme sürüyor' : 'bilgisayar başında') + ')');
                    if (KANAL) KANAL.postMessage({ tip: 'oturum_uzatildi', kalan: u.kalan });
                }).catch(function () {});
            }
        }).catch(function () { /* ağ hatası: bir sonraki turda */ });
    }

    function oturumBitti() {
        if (oturumYok) return;
        if (oturum) { oturumBitti.gorusmeSonu = true; log('Oturum sona erdi; görüşme bitince telefon kapanacak'); return; }
        oturumYok = true;
        log('Panel oturumu sona erdi, telefon kapatıldı');
        if (ua) { try { ua.stop(); } catch (e) {} }
        durumYaz('hata', 'Oturum kapandı');
        $('oturumUyari').classList.remove('d-none');
        // Giriş yapılınca (aynı tarayıcı, ortak çerez) yeniden bağlan
        oturumBekleTur = setInterval(function () {
            oturumIstek('durum').then(function (d) {
                if (!d.oturum) return;
                clearInterval(oturumBekleTur);
                oturumYok = false;
                $('oturumUyari').classList.add('d-none');
                log('Oturum açıldı, telefon yeniden bağlanıyor');
                baglan();
                cagriApi({ action: 'bekleyen' }).then(function (b) { if (b.cagri && !bekleyenSonuc) dispoAc(b.cagri); }).catch(function () {});
            }).catch(function () {});
        }, 10000);
    }

    function sureCiz() {
        if (!temsilci || !temsilci.durum) return;
        var s = Math.max(0, Math.floor((Date.now() - temsilciBas) / 1000));
        var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), sn = s % 60;
        $('durumSure').textContent = (h ? h + ':' : '') + String(m).padStart(2, '0') + ':' + String(sn).padStart(2, '0');
        var asim = temsilci.durum.azami_dk && s > temsilci.durum.azami_dk * 60;
        $('durumAsim').classList.toggle('d-none', !asim);
        $('durumSure').classList.toggle('text-danger', !!asim);
        $('durumSure').classList.toggle('fw-bold', !!asim);
    }

    function durumCiz() {
        var kayitli = ua && ua.isRegistered();
        var var_ = !!(temsilci && temsilci.durum);
        $('durumKutu').classList.toggle('d-none', !kayitli || !var_);
        if (!var_) return;
        var d = temsilci.durum;
        var rozet = $('durumRozet');
        rozet.className = 'badge fs-6 text-bg-' + (d.renk || 'secondary');
        rozet.innerHTML = '';
        if (d.ikon) { var i = document.createElement('i'); i.className = 'bi ' + d.ikon + ' me-1'; rozet.appendChild(i); }
        rozet.appendChild(document.createTextNode(d.ad));
        sureCiz();

        var talepBekliyor = temsilci.talep && temsilci.talep.sonuc === 'bekliyor';
        var kilitli = !!oturum || !!bekleyenSonuc || talepBekliyor || CAGRI_DURUMLARI.indexOf(d.kod) >= 0;
        $('durumSecAlan').classList.toggle('d-none', kilitli);
        if (kilitli) return;

        // Liste yalnız değişince yeniden kurulur (Select2: close + destroy → html → init)
        var liste = (temsilci.secilebilir || []).filter(function (x) { return x.kod !== d.kod; });
        var anahtar = d.kod + '|' + JSON.stringify(liste);
        if (anahtar === secimAnahtari) return;
        secimAnahtari = anahtar;
        var $s = jQuery('#durumSec');
        if ($s.hasClass('select2-hidden-accessible')) { $s.select2('close'); $s.select2('destroy'); }
        $s.empty().append(new Option('Durum değiştir…', '', true, true));
        liste.forEach(function (x) {
            var metin = x.ad + (x.onay_gerekli ? ' · onaylı' : '') + (x.gunluk_dk ? ' (' + x.bugun_dk + '/' + x.gunluk_dk + ' dk)' : '');
            var o = new Option(metin, x.kod);
            o.dataset.onay = x.onay_gerekli ? '1' : '0';
            $s.append(o);
        });
        $s.select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Durum değiştir…' });
        $s.off('change.durum').on('change.durum', function () {
            var sec = this.options[this.selectedIndex];
            $('durumNot').classList.toggle('d-none', !(sec && sec.dataset.onay === '1'));
        });
        $('durumNot').classList.add('d-none');
        $('durumNot').value = '';
    }

    /** Talep durumu: bekliyor → hızlı sorgu; onay → boştaysa uygula; red → mesaj */
    function talepKontrol() {
        var t = temsilci && temsilci.talep;
        var alan = $('talepAlan');
        var bekliyor = t && t.sonuc === 'bekliyor';
        if (bekliyor && !talepSayaci) {
            talepSayaci = setInterval(function () {
                durumApi({ action: 'anlik' }).then(temsilciGuncelle).catch(function () {});
            }, 5000);
        } else if (!bekliyor && talepSayaci) {
            clearInterval(talepSayaci); talepSayaci = null;
        }
        if (!t) { alan.classList.add('d-none'); return; }

        alan.classList.remove('d-none', 'alert-warning', 'alert-success', 'alert-danger');
        alan.innerHTML = '';
        var metin = document.createElement('div');
        var dugme = document.createElement('button');
        dugme.type = 'button';
        dugme.className = 'btn btn-sm btn-link p-0 mt-1';
        if (bekliyor) {
            alan.classList.add('alert-warning');
            metin.textContent = '⏳ "' + t.durum_ad + '" için takım lideri onayı bekleniyor. Onay gelene kadar çağrı almaya devam edersiniz.';
            dugme.textContent = 'Talebi iptal et';
            dugme.onclick = function () { durumApi({ action: 'talep_iptal' }).then(temsilciGuncelle).catch(function (e) { alert(e.message); }); };
        } else if (t.sonuc === 'onay') {
            alan.classList.add('alert-success');
            metin.textContent = '✔ "' + t.durum_ad + '" onaylandı' + (t.onaylayan ? ' (' + t.onaylayan + ')' : '') + '. Görüşme bitince geçilecek.';
            dugme = null;
            if (!oturum && !bekleyenSonuc) onayliUygula();
        } else {
            alan.classList.add('alert-danger');
            metin.textContent = '✖ "' + t.durum_ad + '" reddedildi' + (t.onaylayan ? ' (' + t.onaylayan + ')' : '') + (t.sonuc_notu ? ': ' + t.sonuc_notu : '');
            dugme.textContent = 'Tamam';
            dugme.onclick = function () {
                durumApi({ action: 'talep_goruldu', talep_id: t.id }).catch(function () {});
                temsilci.talep = null; talepKontrol(); kutular();
            };
        }
        alan.appendChild(metin);
        if (dugme) alan.appendChild(dugme);
    }

    $('btnDurumGec').addEventListener('click', function () {
        var $s = jQuery('#durumSec');
        var kod = $s.val();
        if (!kod) return;
        var onay = $s.find('option:selected').data('onay') === 1 || $s.find('option:selected').attr('data-onay') === '1';
        var btn = this;
        btn.disabled = true;
        var is = onay
            ? durumApi({ action: 'talep', kod: kod, aciklama: $('durumNot').value.trim() }).then(function (d) { log(d.message); temsilciGuncelle(d); })
            : durumApi({ action: 'gec', kod: kod }).then(temsilciGuncelle);
        is.catch(function (e) { alert(e.message); }).finally(function () { btn.disabled = false; secimAnahtari = ''; kutular(); });
    });

    $('btnSonucKaydet').addEventListener('click', function () {
        if (!bekleyenSonuc || !bekleyenSonuc.cagri_id) return;
        var durumId = jQuery('#sonucDurum').val() || '';
        var randevuAcik = !$('sonucRandevuAlan').classList.contains('d-none');
        if ((bekleyenSonuc.durumlar || []).length && !durumId) { alert('İletişim durumu seçin.'); return; }
        if (randevuAcik && !$('sonucRandevu').value) { alert('Tarih ve saat seçin.'); return; }
        var basvuruId = (bekleyenSonuc.adaylar || []).length > 1 ? jQuery('#sonucAday').val() : bekleyenSonuc.basvuru.id;
        var btn = this;
        btn.disabled = true;
        cagriApi({
            action: 'sonuc', cagri_id: bekleyenSonuc.cagri_id, basvuru_id: basvuruId, durum_id: durumId,
            not: $('sonucNot').value.trim(), randevu: randevuAcik ? $('sonucRandevu').value : ''
        }).then(function (d) {
            log(d.message);
            iletisimYayinla(d.iletisim);
            sonucKapat();
        }).catch(function (e) {
            alert(e.message);
        }).finally(function () { btn.disabled = false; });
    });

    // ─── Düğmeler ────────────────────────────────────────────────────────────
    $('btnBaslat').addEventListener('click', function () {
        // Bilgisayar geneli hareketsizlik izni (otomatik mola) kullanıcı tıklamasıyla istenebilir; bir kez verilir
        if ('IdleDetector' in window) {
            IdleDetector.requestPermission().then(function (s) {
                log('Hareketsizlik algılama izni: ' + (s === 'granted' ? 'verildi' : 'verilmedi'));
                idleBaslat();
            }).catch(function () {});
        }
        // Mikrofon izni + ses kilidi bu tıklamayla açılır
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (akis) {
            akis.getTracks().forEach(function (t) { t.stop(); });
            if (!ses) ses = new (window.AudioContext || window.webkitAudioContext)();
            ses.resume();
            $('baslatKutu').classList.add('d-none');
            sessionStorage.setItem('santralTelefonAcik', '1');
            baglan();
        }).catch(function (e) {
            log('Mikrofon izni alınamadı: ' + e.message);
            durumYaz('hata', 'Mikrofon izni yok');
        });
    });
    $('btnCevapla').addEventListener('click', function () { if (oturum) { zilDurdur(); oturum.answer(secenekler); } });
    $('btnKapat').addEventListener('click', function () { if (oturum) oturum.terminate(); });
    $('btnDinlemeKapat').addEventListener('click', function () { if (dinleme) { try { dinleme.s.terminate(); } catch (e) {} } });
    $('btnSessiz').addEventListener('click', function () {
        if (!oturum) return;
        sessiz = !sessiz;
        if (sessiz) oturum.mute({ audio: true }); else oturum.unmute({ audio: true });
        kutular();
    });
    // ─── Kör aktarma (SIP REFER) ─────────────────────────────────────────────
    // Santral (personel bağlamı) aktarılan çağrıyı _1XXX ile dahiliye çevirir; dialplan değişikliği gerekmez.
    // Hedef listesi yalnız müsait (çağrı alan durumdaki) temsilcileri seçtirir: meşgul hedefte müşteri düşer.
    var aktarHedefler = [];

    function aktarListeCiz() {
        var q = $('aktarAra').value.trim().toLocaleLowerCase('tr');
        var kutu = $('aktarListe');
        kutu.innerHTML = '';
        var liste = aktarHedefler.filter(function (h) {
            return !q || (h.ad + ' ' + (h.birim || '') + ' ' + h.dahili).toLocaleLowerCase('tr').indexOf(q) !== -1;
        });
        if (!liste.length) {
            kutu.innerHTML = '<div class="text-muted py-2">' + (aktarHedefler.length ? 'Eşleşen temsilci yok.' : 'Dahilisi olan temsilci yok.') + '</div>';
            return;
        }
        liste.forEach(function (h) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center px-1';
            b.disabled = !h.musait;
            var sol = document.createElement('span');
            sol.textContent = h.ad + ' (' + h.dahili + ')' + (h.birim ? ' · ' + h.birim : '');
            var rozet = document.createElement('span');
            rozet.className = 'badge';
            rozet.style.background = h.durum && h.durum.renk ? h.durum.renk : '#6c757d';
            rozet.textContent = h.durum ? h.durum.ad : 'Çevrimdışı';
            b.appendChild(sol); b.appendChild(rozet);
            b.addEventListener('click', function () { aktar(h); });
            kutu.appendChild(b);
        });
    }

    function aktarAc() {
        if (!oturum || !oturum.isEstablished()) return;
        $('aktarKutu').classList.remove('d-none');
        $('aktarAra').value = '';
        $('aktarListe').innerHTML = '<div class="text-muted py-2">Yükleniyor…</div>';
        durumApi({ action: 'aktarma_hedefleri' }).then(function (d) {
            aktarHedefler = d.hedefler || [];
            aktarListeCiz();
            $('aktarAra').focus();
        }).catch(function (e) { $('aktarListe').innerHTML = '<div class="text-danger py-2"></div>'; $('aktarListe').firstChild.textContent = e.message; });
    }

    function aktar(h) {
        var s = oturum;
        if (!s || !s.isEstablished() || s._aktarim) return;
        if (!confirm(h.ad + ' (' + h.dahili + ') temsilcisine aktarılsın mı?\nAçmazsa müşteri hattan düşer.')) return;
        s._aktarim = { dahili: h.dahili, ad: h.ad, kabul: false };
        $('aramaDurum').textContent = 'Aktarılıyor: ' + h.ad + '…';
        log('Aktarılıyor: ' + h.ad + ' (' + h.dahili + ')');
        kutular();
        var geriAl = function (neden) {
            if (s !== oturum) return; // görüşme zaten bitti
            s._aktarim = null;
            $('aramaDurum').textContent = 'Görüşmede';
            log('Aktarılamadı: ' + neden);
            kutular();
        };
        try {
            var r = s.refer('sip:' + h.dahili + '@' + kimlik.sip_domain);
            if (!r) { geriAl('görüşme aktarılabilir durumda değil'); return; }
            // 202 Accepted: santral aktarımı üstlendi; ardından BYE ile bu bacak kapanır (bitti → aktarilan_dahili)
            r.on('requestSucceeded', function () { s._aktarim.kabul = true; });
            r.on('requestFailed', function (e) { geriAl('santral reddetti' + (e && e.response ? ' (' + e.response.status_code + ')' : '')); });
            r.on('failed', function (e) { geriAl('hedef ulaşılamadı' + (e && e.status_line ? ' (' + e.status_line.status_code + ')' : '')); });
        } catch (e) { geriAl(e.message); }
    }

    $('btnAktar').addEventListener('click', function () {
        if ($('aktarKutu').classList.contains('d-none')) aktarAc(); else $('aktarKutu').classList.add('d-none');
    });
    $('btnAktarKapat').addEventListener('click', function () { $('aktarKutu').classList.add('d-none'); });
    $('aktarAra').addEventListener('input', aktarListeCiz);

    $('btnAra').addEventListener('click', function () { ara($('numara').value); });
    $('numara').addEventListener('keydown', function (e) { if (e.key === 'Enter') ara(this.value); });

    // ─── Header ile haberleşme ───────────────────────────────────────────────
    if (KANAL) {
        KANAL.onmessage = function (e) {
            var m = e.data || {};
            if (m.tip === 'sor') yayinla();
            if (m.tip === 'ara') { try { window.focus(); } catch (x) {} ara(m.numara, m.basvuruId); }
            if (m.tip === 'aktivite') aktiviteVar(); // panel sekmesinde fare / klavye (yedek hareketsizlik yöntemi)
        };
    }

    window.addEventListener('beforeunload', function (e) {
        if (oturum) { e.preventDefault(); e.returnValue = ''; return ''; }
    });
    window.addEventListener('pagehide', function () {
        // Çağrı alabilir/çağrı durumundaysa çevrimdışına geç. Mola vb. sırasında dokunulmaz:
        // pencere yenileniyorsa o durumda kalınır, kapandıysa nabız kesilince (3 dk) çevrimdışı olur.
        var d = temsilci && temsilci.durum;
        if (d && (d.cagri_alir || CAGRI_DURUMLARI.indexOf(d.kod) >= 0)) {
            try {
                fetch('/admin/api/santral-durum.php', {
                    method: 'POST', credentials: 'same-origin', keepalive: true,
                    body: new URLSearchParams({ action: 'gec', kod: 'cevrimdisi', aciklama: 'Telefon penceresi kapandı' }),
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
            } catch (e) {}
        }
        if (KANAL) KANAL.postMessage({ tip: 'durum', durum: 'kapali', metin: 'Kapalı', dahili: kimlik ? kimlik.dahili : null });
        if (ua) { try { ua.stop(); } catch (e) {} }
    });

    durumYaz('kapali', 'Kapalı');
    log('Hazır.');

    // Sonucu girilmemiş görüşme sunucuda tutulur: pencere yenilense / başka tarayıcıdan açılsa da Dispo geri gelir
    sessionStorage.removeItem('santralBekleyenSonuc'); // eski sürümün anahtarı
    cagriApi({ action: 'bekleyen' }).then(function (d) {
        if (d.cagri && !bekleyenSonuc) { log('Sonucu girilmemiş görüşme var'); dispoAc(d.cagri); }
    }).catch(function (e) { log('Bekleyen görüşme sonucu alınamadı: ' + e.message); });

    // Pencere yenilendiyse ve daha önce başlatıldıysa otomatik bağlan (mikrofon izni kalıcıdır)
    if (sessionStorage.getItem('santralTelefonAcik') === '1') {
        $('baslatKutu').classList.add('d-none');
        baglan();
    }
})();
