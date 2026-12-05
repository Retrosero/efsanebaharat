<?php

namespace Tests\Integration;

/** urun_sil.php: geçmişi olan ürün silinmez, pasife alınır; fatura satırları ve stok hareketleri korunur */
final class UrunSilTest extends IntegrationTestCase
{
    private function urunEkle(string $ad): int
    {
        self::$pdo->prepare('INSERT INTO urunler (urun_adi, urun_kodu, birim_fiyat, stok_miktari, olcum_birimi, kdv_orani) VALUES (?, ?, 10, 100, ?, 0)')
            ->execute([$ad, 'SIL' . bin2hex(random_bytes(4)), 'adet']);
        return (int)self::$pdo->lastInsertId();
    }

    private function sayi(string $sql, int $id): int
    {
        $s = self::$pdo->prepare($sql);
        $s->execute([$id]);
        return (int)$s->fetchColumn();
    }

    private function sil(int $id): array
    {
        $r = $this->istek('POST', 'urun_sil.php', ['id' => $id], ['Accept: application/json']);
        $json = json_decode($r['body'], true);
        $this->assertIsArray($json, 'JSON bekleniyordu: ' . substr($r['body'], 0, 300));
        return $json;
    }

    public function testSatisiOlanUrunPasifeAlinirSatirlarKalir(): void
    {
        $this->girisYap();
        $urun = $this->urunEkle('Silinecek Satışlı Ürün');
        $r = $this->postJson('satis_kaydet.php', [
            'musteri_id' => self::$fixture['musteri'],
            'items' => [['id' => $urun, 'qty' => 3, 'price' => 10, 'olcumBirimi' => 'adet']],
            'saleDate' => date('Y-m-d'),
        ]);
        $satis = json_decode($r['body'], true);
        $this->assertTrue($satis['success'] ?? false, $r['body']);
        $fatura = (int)$satis['fatura_id'];
        $satir = $this->sayi('SELECT COUNT(*) FROM fatura_detaylari WHERE urun_id = ?', $urun);
        $hareket = $this->sayi('SELECT COUNT(*) FROM stok_hareketleri WHERE urun_id = ?', $urun);
        $this->assertSame(1, $satir);

        $yanit = $this->sil($urun);
        $this->assertTrue($yanit['success']);
        $this->assertTrue($yanit['pasif'] ?? false, 'geçmişi olan ürün pasife alınmalı');

        $this->assertSame(0, $this->sayi('SELECT aktif FROM urunler WHERE id = ?', $urun));
        $this->assertSame($satir, $this->sayi('SELECT COUNT(*) FROM fatura_detaylari WHERE urun_id = ?', $urun));
        $this->assertSame($hareket, $this->sayi('SELECT COUNT(*) FROM stok_hareketleri WHERE urun_id = ?', $urun));
        $this->assertSame(1, $this->sayi('SELECT COUNT(*) FROM fatura_detaylari WHERE fatura_id = ?', $fatura));

        // Pasif ürün ürün listesinde ve satış ekranında görünmez, fatura detayında görünür
        $this->assertStringNotContainsString('Silinecek Satışlı Ürün', $this->get('urunler.php')['body']);
        $this->assertStringNotContainsString('Silinecek Satışlı Ürün', $this->get('satis.php')['body']);
        $this->assertStringContainsString('Silinecek Satışlı Ürün', $this->get('urunler.php?pasif=1')['body']);
        $this->assertStringContainsString('Silinecek Satışlı Ürün', $this->get('fatura_detay.php?id=' . $fatura)['body']);
    }

    public function testGecmisiOlmayanUrunTamamenSilinir(): void
    {
        $this->girisYap();
        $urun = $this->urunEkle('Silinecek Geçmişsiz Ürün');
        $yanit = $this->sil($urun);
        $this->assertTrue($yanit['success']);
        $this->assertFalse($yanit['pasif'] ?? false);
        $this->assertSame(0, $this->sayi('SELECT COUNT(*) FROM urunler WHERE id = ?', $urun));
    }

    public function testVeritabaniSatisiOlanUrununSilinmesiniEngeller(): void
    {
        $urun = $this->urunEkle('Doğrudan Silinemez Ürün');
        self::$pdo->prepare("INSERT INTO stok_hareketleri (urun_id, hareket_tipi, miktar, olcum_birimi) VALUES (?, 'giris', 1, 'adet')")->execute([$urun]);
        try {
            self::$pdo->prepare('DELETE FROM urunler WHERE id = ?')->execute([$urun]);
            $this->fail('Hareketi olan ürün veritabanından silinebildi');
        } catch (\PDOException $e) {
            $this->assertSame('23000', $e->getCode());
        }
        $this->assertSame(1, $this->sayi('SELECT COUNT(*) FROM stok_hareketleri WHERE urun_id = ?', $urun));
    }
}
