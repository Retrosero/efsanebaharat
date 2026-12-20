-- Evraklar sayfasını Roller ekranında yetki verilebilir hale getirir (yöneticiler için gerekli değildir)
INSERT INTO sayfalar (sayfa_adi, sayfa_url, aciklama, aktif)
VALUES ('Evraklar', 'evraklar.php', 'Tüm işlem fişleri', 1)
ON DUPLICATE KEY UPDATE aktif = 1;
