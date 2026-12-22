<?php
/**
 * Örnek proje bağlamı ve iki örnek araç (okuma + yazma).
 * Projede admin/includes/<Proje>McpBaglam.php olarak uyarlanır.
 */

class OrnekMcpBaglam extends McpTemelBaglam
{
    protected function sayfaTablosu(): string
    {
        return 'tanim_sayfalar';
    }

    public function kapsam(): string
    {
        return 'ornek';
    }

    public function sunucuBilgisi(): array
    {
        return ['name' => 'ornek-proje', 'title' => 'Örnek Proje', 'version' => '1.0.0'];
    }

    public function talimat(array $kullanici): string
    {
        $ad = trim($kullanici['kullanici_ad'] . ' ' . $kullanici['kullanici_soyad']);
        return "Ornek proje paneli. Bagli personel: {$ad}. Islemler bu personelin adina ve panel yetkileriyle yapilir.";
    }

    public function araclar(): array
    {
        $liste = [];
        foreach ([new OrnekFirmaAra(), new OrnekNotEkle()] as $a) {
            $liste[$a->ad()] = $a;
        }
        return $liste;
    }
}

/** Okuma aracı */
class OrnekFirmaAra extends McpArac
{
    public function ad(): string
    {
        return 'firma_ara';
    }

    public function sema(): array
    {
        return [
            'ozellik' => [
                'ifade' => ['type' => 'string', 'description' => 'Firma adında aranacak metin'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            'zorunlu' => ['ifade'],
        ];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $satirlar = $c->db()->fetchAll(
            "SELECT TOP (?) firma_id, firma_adi FROM firmalar WHERE firma_adi LIKE ? AND firma_durum = 1 ORDER BY firma_adi",
            [self::limit($arg, 20, 100), '%' . trim((string)$arg['ifade']) . '%']
        );
        return ['adet' => count($satirlar), 'firmalar' => self::satirlar($satirlar)];
    }
}

/** Yazma aracı: önizleme zorunlu */
class OrnekNotEkle extends McpYazmaAraci
{
    public function ad(): string
    {
        return 'not_ekle';
    }

    public function sema(): array
    {
        return [
            'ozellik' => [
                'firma_id' => ['type' => 'integer'],
                'not'      => ['type' => 'string', 'maxLength' => 1000],
            ],
            'zorunlu' => ['firma_id', 'not'],
        ];
    }

    private function firma(array $arg, McpCagri $c): array
    {
        $f = $c->db()->fetchOne("SELECT firma_id, firma_adi FROM firmalar WHERE firma_id = ?", [(int)$arg['firma_id']]);
        if (!$f) {
            throw new McpAracHata('Firma bulunamadi: ' . (int)$arg['firma_id']);
        }
        return $f;
    }

    public function onizle(array $arg, McpCagri $c): array
    {
        return ['yapilacak' => 'Firma notu eklenecek', 'firma' => $this->firma($arg, $c), 'not' => $arg['not']];
    }

    public function uygula(array $arg, McpCagri $c): array
    {
        $f = $this->firma($arg, $c);
        $id = $c->db()->insert('firma_notlari', [
            'firma_notlari_firma_id' => $f['firma_id'],
            'firma_notlari_metin'    => $arg['not'],
            'OlusturanKullanici'     => $c->kullaniciId(),
            'OlusturmaTarihi'        => $c->baglam->simdi(),
            'Durum'                  => 1,
        ]);
        return ['eklendi' => true, 'not_id' => (int)$id];
    }

    public function kayitRef(array $arg, array $sonuc): ?string
    {
        return 'firma:' . (int)$arg['firma_id'];
    }
}
