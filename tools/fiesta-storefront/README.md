# Fiesta Ankastre mağaza ve panel önizlemesi

Bu paket, Omnigo’da Fiesta’nın özel vitrini ve PayTR Direkt API kurulu sürüm içindir. Kök dizindeki daha eski genel portal sürümünden bağımsız hazırlanır. Alan adı ve Cloudflare açılış sayfasını değiştirmez.

`node --test storefront.test.mjs` ile bileşen kontrollerini çalıştırın. Derleme için `node assemble.mjs <kaynak> <yeni-dizin>` kullanın. Kaynakta canlı uygulamanın public klasörü, mevcut Fiesta tasarım dosyaları ve src/WebsiteOrders.php bulunmalıdır. Araç yeni bir dizine yalnız değişen dosyaları üretir ve sunucuya bağlanmaz.

Kartlı satış, ilgili projenin yayımlanmış ödeme yöntemleriyle sınırlıdır. Önizleme yalnız fiyat ve stok sorgusu yapar. Kart bilgileri bu formda toplanmaz. Sepetteki stok kontrolü bilgilendirme amaçlıdır. Sipariş kabulü için nihai stok kontrolü ve rezervasyon sunucudaki aynı veritabanı işlemi içinde kalır.

Yayında bağımlılıkları ve sunucu dosyasını önce, website-preview.js ve website.html giriş dosyalarını en son güncelleyin. Geri dönüşte önce giriş dosyalarının önceki sürümlerini geri yükleyin. Yeni sürümle ana sayfa, ürün, sepet, ödeme, yetersiz stok ve önizlemeyi kontrol edin. PayTR denemesini sadece test modunda yapın.
