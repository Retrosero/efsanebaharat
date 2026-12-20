<?php

namespace Tests\Integration;

/** evraklar.php: tüm işlem türleri, içerik satırları, tarih filtresi ve yetki */
final class EvraklarTest extends IntegrationTestCase
{
    private static array $idler = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$pdo === null) {
            return;
        }
        $musteri = self::$fixture['musteri'];
        // Gerçek verilerle karışmaması için uzak tarihler kullanılır
        $fatura = self::$pdo->prepare(
            "INSERT INTO faturalar (fatura_no, fatura_turu, iptal, fatura_tarihi, musteri_id, toplam_tutar, indirim_tutari, genel_toplam)
             VALUES (?, ?, ?, ?, ?, 100, 10, 90)"
        );
        foreach ([['EVR-SATIS', 'satis', 0, '2001-01-10'], ['EVR-ALIS', 'alis', 0, '2001-01-11'], ['EVR-IADE', 'satis', 1, '2001-01-12']] as [$no, $tur, $iptal, $tarih]) {
            $fatura->execute([$no, $tur, $iptal, $tarih, $musteri]);
            self::$idler[$no] = (int)self::$pdo->lastInsertId();
        }
        self::$pdo->prepare(
            "INSERT INTO fatura_detaylari (fatura_id, urun_id, urun_adi, miktar, olcum_birimi, birim_fiyat, toplam_fiyat, kdv_tutari, net_tutar)
             VALUES (?, ?, 'Evrak <b>Kekik</b>', 0.25, 'kg', 400, 100, 0, 100)"
        )->execute([self::$idler['EVR-SATIS'], self::$fixture['kg_urun']]);

        // Eski düzenleme hatasının izi: kalem tutarı 0, genel_toplam kalemlerle uyuşmuyor
        self::$pdo->prepare('UPDATE faturalar SET indirim_tutari = 0 WHERE id = ?')->execute([self::$idler['EVR-ALIS']]);
        self::$pdo->prepare(
            "INSERT INTO fatura_detaylari (fatura_id, urun_id, urun_adi, miktar, birim_fiyat, toplam_fiyat, kdv_tutari, net_tutar)
             VALUES (?, ?, '', 3, 33.33, 0, 0, 0)"
        )->execute([self::$idler['EVR-ALIS'], self::$fixture['adet_urun']]);

        $odeme = self::$pdo->prepare(
            "INSERT INTO odeme_tahsilat (islem_turu, musteri_id, tutar, odeme_turu, islem_tarihi, evrak_no) VALUES (?, ?, 50, ?, ?, ?)"
        );
        $odeme->execute(['tahsilat', $musteri, 'cek', '2001-01-13', 'EVR-TAHSILAT']);
        self::$pdo->prepare("INSERT INTO odeme_detay (odeme_id, cek_senet_no, vade_tarihi) VALUES (?, 'CEK-777', '2001-03-01')")
            ->execute([(int)self::$pdo->lastInsertId()]);
        $odeme->execute(['tediye', $musteri, 'nakit', '2001-01-14', 'EVR-TEDIYE']);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$pdo !== null) {
            self::$pdo->exec("DELETE FROM faturalar WHERE fatura_no LIKE 'EVR-%'");
            self::$pdo->exec("DELETE FROM odeme_tahsilat WHERE evrak_no LIKE 'EVR-%'");
        }
    }

    /** Listelenen evrak numaraları, sayfadaki sırayla */
    private function liste(string $sorgu): array
    {
        $r = $this->get('evraklar.php' . $sorgu);
        $this->assertSame(200, $r['status']);
        preg_match_all('#hidden md:table-cell">(EVR-[A-Z]+)</td>#', $r['body'], $m);
        return $m[1];
    }

    public function testTumTurlerYenidenEskiyeListelenir(): void
    {
        $this->girisYap();
        $this->assertSame(
            ['EVR-TEDIYE', 'EVR-TAHSILAT', 'EVR-IADE', 'EVR-ALIS', 'EVR-SATIS'],
            $this->liste('?baslangic=2001-01-01&bitis=2001-01-31')
        );
        $govde = $this->get('evraklar.php?baslangic=2001-01-01&bitis=2001-01-31')['body'];
        foreach (['Satış', 'Alış', 'İade', 'Tahsilat', 'Tediye'] as $tur) {
            $this->assertMatchesRegularExpression('#rounded-full[^>]*>' . $tur . '</span>#', $govde);
        }
    }

    public function testTarihAraligiSinirlariDahildir(): void
    {
        $this->girisYap();
        $this->assertSame(['EVR-TAHSILAT', 'EVR-IADE', 'EVR-ALIS'], $this->liste('?baslangic=2001-01-11&bitis=2001-01-13'));
        // Ters girilen aralık düzeltilir, tek uçlu aralık çalışır
        $this->assertSame(['EVR-TAHSILAT', 'EVR-IADE', 'EVR-ALIS'], $this->liste('?baslangic=2001-01-13&bitis=2001-01-11'));
        $this->assertSame(['EVR-SATIS'], $this->liste('?bitis=2001-01-10'));
        $this->assertStringContainsString('Bu tarih aralığında evrak yok.', $this->get('evraklar.php?baslangic=2000-01-01&bitis=2000-01-02')['body']);
    }

    public function testGecersizParametrelerHataVermez(): void
    {
        $this->girisYap();
        foreach (['?baslangic=2001-02-31', '?baslangic[]=x&sayfa[]=1', "?bitis=' OR 1=1", '?sayfa=-5', '?sayfa=999999'] as $sorgu) {
            $r = $this->get('evraklar.php' . str_replace(' ', '%20', $sorgu));
            $this->assertSame(200, $r['status'], $sorgu);
            $this->assertStringContainsString('class="evrak-satiri', $r['body'], $sorgu);
        }
    }

    public function testIcerikSatirdaGizliGelir(): void
    {
        $this->girisYap();
        $govde = $this->get('evraklar.php?baslangic=2001-01-01&bitis=2001-01-31')['body'];
        $id = self::$idler['EVR-SATIS'];
        $this->assertMatchesRegularExpression('#<tr id="icerik-fatura-' . $id . '"[^>]* hidden>#', $govde);
        $icerik = substr($govde, strpos($govde, '<tr id="icerik-fatura-' . $id . '"'));
        $this->assertStringContainsString('Evrak &lt;b&gt;Kekik&lt;/b&gt;', $icerik);
        $this->assertStringContainsString('0,25 kg', $icerik);
        $this->assertStringContainsString('İskonto: 10,00 ₺', $icerik);
        $this->assertStringContainsString('CEK-777', $govde);
        $this->assertStringContainsString('01.03.2001', $govde);
    }

    public function testTutarsizEskiFaturadaFarkGosterilir(): void
    {
        $this->girisYap();
        $govde = $this->get('evraklar.php?baslangic=2001-01-11&bitis=2001-01-11')['body'];
        $this->assertStringContainsString('kalemlerin toplamı 100,00 ₺', $govde);
        $this->assertStringContainsString('99,99 ₺', $govde);
        $this->assertStringContainsString('Test Kavanoz (adet)', $govde);
        $this->assertStringNotContainsString('kalemlerin toplamı', $this->get('evraklar.php?baslangic=2001-01-10&bitis=2001-01-10')['body']);
    }

    public function testYetkisizCalisanGoremez(): void
    {
        self::$pdo->exec("DELETE i FROM rol_sayfa_izinleri i JOIN sayfalar s ON s.id = i.sayfa_id WHERE i.rol_id = 2 AND s.sayfa_url = 'evraklar.php'");
        $this->girisYap(self::CALISAN_EPOSTA);
        $r = $this->get('evraklar.php');
        $this->assertSame(302, $r['status']);
        $this->assertStringContainsString('error.php', $r['headers']['location'] ?? '');
    }
}
