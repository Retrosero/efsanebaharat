-- Ürün silme koruması
-- Ürün silindiğinde geçmiş fatura satırlarının ve stok hareketlerinin de silinmesini (ON DELETE CASCADE) engeller.
-- Bu değişiklikten sonra satışı/hareketi olan ürün veritabanından silinemez; uygulama böyle ürünleri pasife alır.
-- Canlı veritabanında bir kez çalıştırılır (phpMyAdmin > SQL).

ALTER TABLE `fatura_detaylari` DROP FOREIGN KEY `fatura_detaylari_ibfk_2`;
ALTER TABLE `fatura_detaylari`
  ADD CONSTRAINT `fatura_detaylari_ibfk_2` FOREIGN KEY (`urun_id`) REFERENCES `urunler` (`id`) ON DELETE RESTRICT;

ALTER TABLE `stok_hareketleri` DROP FOREIGN KEY `stok_hareketleri_ibfk_1`;
ALTER TABLE `stok_hareketleri`
  ADD CONSTRAINT `stok_hareketleri_ibfk_1` FOREIGN KEY (`urun_id`) REFERENCES `urunler` (`id`) ON DELETE RESTRICT;
