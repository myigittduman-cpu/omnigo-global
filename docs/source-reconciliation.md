# Canlı kaynak eşleştirmesi

Kaynak denetimi, çalışma klasöründeki kaydedilmemiş değişiklikleri değil seçilen Git commitini karşılaştırır. CRLF farkları normalize edilir. PHP src/bin, ortak public ve bootstrap.php ile php/public giriş noktaları eşlenir.

Yalnız public/updates/admin/latest.json ve public/updates/client/latest.json dağıtım tarafından üretilen güncelleme bildirimleridir. Başka bir dosya bu istisnayı devralmaz. Beklenmeyen PHP, JS, CSS veya JSON dosyası denetimde hata üretir.

Kullanım: node tools/operations/check-live-source.mjs özel-denetim.json [commit]

Denetim raporu müşteri bilgisi içerebileceği için Git'e eklenmez. Eski kullanılmayan kaynaklar, içerikleri ve hashleri doğrulandıktan sonra özel storage/releases dizininde geri alınabilir arşive taşınır.

Koçtaş soru kontrolü mevcut isteğe bağlı tarama ile, hakedişi mevcut manuel/panel işleyişiyle sürer. Pasif önizleme araçları CLI ile sınırlıdır; dağıtım bunları çalıştırmaz. SMTP tanımlanmamışsa mevcut sunucu varsayılanı korunur.

Ay Kapanışı yalnız seçili mağazanın yerel satış anlık görüntülerini okur; yeni bir pazaryeri isteği veya yetki değişikliği üretmez. Mevcut müşteri mali görünürlük sınırları sunucu yanıtında uygulanır. Geçmiş hakediş aktarımı yalnız tamamlanmış, tarihli kaynaklardan yapılır; yeni kayıtlar pending kalır, banka onayı oluşmaz. Mevcut manuel kayıtlar ve silme geçmişi korunur.
