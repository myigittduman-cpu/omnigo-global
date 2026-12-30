# Fiesta Ankastre mağaza ve panel önizlemesi

Bu paket, Omnigo’da Fiesta’nın özel vitrini ve PayTR Direkt API kurulu sürüm içindir. Kök dizindeki daha eski genel portal sürümünden bağımsız hazırlanır. Alan adı ve Cloudflare açılış sayfasını değiştirmez.

`node --test storefront.test.mjs` ile bileşen kontrollerini çalıştırın. Derleme için `node assemble.mjs <kaynak> <yeni-dizin>` kullanın. Kaynakta canlı uygulamanın public klasörü, mevcut Fiesta tasarım dosyaları ve src/WebsiteOrders.php bulunmalıdır. Araç yeni bir dizine yalnız değişen dosyaları üretir ve sunucuya bağlanmaz.

Kartlı satış, ilgili projenin yayımlanmış ödeme yöntemleriyle sınırlıdır. Önizleme yalnız fiyat ve stok sorgusu yapar. Kart bilgileri bu formda toplanmaz. Sepetteki stok kontrolü bilgilendirme amaçlıdır. Sipariş kabulü için nihai stok kontrolü ve rezervasyon sunucudaki aynı veritabanı işlemi içinde kalır.

Yayında bağımlılıkları ve sunucu dosyasını önce, website-preview.js ve website.html giriş dosyalarını en son güncelleyin. Geri dönüşte önce giriş dosyalarının önceki sürümlerini geri yükleyin. Yeni sürümle ana sayfa, ürün, sepet, ödeme, yetersiz stok ve önizlemeyi kontrol edin. PayTR denemesini sadece test modunda yapın.

## Fiesta satış faturaları

Yönetici Portalı’nda `/parasut-connect.html?company=4` adresinden Fiesta’nın kendi [bağlantı sayfasına](https://www.fiestaankastre.com/admin/parasut) geçin. DevHub dönüş adresi `https://www.fiestaankastre.com/parasut-oauth-live.html` olarak kayıtlıdır. Fiesta’nın istemci ve yetki bilgileri yalnız kendi Cloudflare projesinde kalır. Omnigo sunucusu, mağazaya özel imzalayıcı ile ürün, depo ve fatura eşleştirme istekleri yapar. İmzalayıcıyı erişim yetkisi yerine kullanmayın. Oturumun doğrulanması için yönetici panelinden bağlantı kontrolünü çalıştırın. Bu aşamada resmî belge ve pazaryeri stok gönderimi kapalıdır.

Mevcut Fiesta web sürümünün ayrı bir kopyasında `src` ve `public` klasörlerinin yanından `git -c core.autocrlf=false apply --check <paket>/parasut-orders.patch` çalıştırın. Kontrol geçerse aynı komutu `--check` olmadan uygulayın. Yama, özel Fiesta sürümünde sipariş ayrıntısını ve yetki kontrollerini koruyarak doğrulama adımını ekler. Daha eski genel sipariş sürümüyle bu dosyaları değiştirmeyin. Ana depodaki `FiestaParasutBridge.php`, `CommerceTransport.php`, `ParasutGateway.php`, `ParasutConnectionCheck.php`, `ParasutConnectionRoutes.php` ve `public/parasut-connect.*` güncellemelerini de kullanın. Önce sunucu dosyalarını, sonra betik ve stilleri, son olarak HTML girişlerini yayımlayın.

`php php/tests/commerce.php` ve `php tools/fiesta-storefront/parasut-orders.test.php <yamalı-kopya>` komutları yalnız yapay veriler kullanır. Canlı yetki için yönetici ekranındaki satış bağlantısı kontrolü gerekir. Ödenmiş ve onaylanmış siparişte Paraşüt kayıt kimliğiyle eşleştirme, aktif TL faturasındaki tam Omnigo sipariş numarasını ve toplamı doğrular. Eşleştirme fatura oluşturmaz, resmileştirme, ödeme veya stok hareketi başlatmaz.

## Fiesta ana depo ve sipariş denemesi

Fiesta için stok kartlarının kimliği Paraşüt ürün numarasından üretilir. Eski kartlar kaldırılanlar tablosunda kalır. Aynı kodu kullanan kartlar birleştirilmez. Ana depoda satırı bulunan arşivli Paraşüt ürünleri de ayrı stok kartı olarak listelenir. Paraşüt’teki arşiv durumu korunur ve bu kartlar satışa kapalıdır. Ana depoda satırı olmayan etkin ürünler miktar belirtilmeden gösterilir. Ana depo dışındaki miktarlar kullanılmaz. Eksik, negatif, kodu belirsiz ve satış engelli kartların miktarı korunur ve bu ürünler denemeye kapatılır.

`php/bin/fiesta-parasut-inventory.php` yalnız komut satırında çalışır. Sunucu görevi saatte bir çağrılır, son başarılı okumadan yaklaşık iki saat geçtiğinde imzalı okumayı yeniler. İlk geçiş ayrı bir işlemdir. `FiestaParasutCards::synchronize` çağrısında ilk kurulum seçeneği, doğrulanmış mağaza yedeği ve durdurulmuş eski stok kuyruğu gerektirir. Zamanlanmış görev ilk kurulumu kendiliğinden başlatmaz. Başarısız işlemlerde kart güncellemesi geri alınır. Görev ve kart güncellemesinin sonucu sunucuda `storage/releases/fiesta-parasut-inventory-status.json` dosyasından denetlenebilir.

Yönetici Portalı’ndaki **Sipariş ve stok denemesi** geçici bir deneme siparişini kullanıcıya özel şifreli halde saklar. Belge onayı, ana depo hareketi ve 13 kanal hedefi simülasyondur. Bu ekranın Paraşüt’e belge yazma veya canlı stok kuyruğuna gönderme yetkisi yoktur. İlk denemede Fiesta web mağazası ve önceki stok göndericisi kapalı kalır. Gerçek gönderime geçmeden önce Paraşüt yazma yetkisi, sipariş satırındaki ürün kimliği, ilan hedefleri ve sağlayıcı belge doğrulaması ayrıca ele alınmalıdır. Arşivlenen eski kuyruk tekrar oynatılmamalıdır.

`php php/tests/fiesta-parasut-plan.php` geçişi, geri almayı, mükerrer siparişleri, son adet rezervasyonunu, iptali ve depo doğrulamasını yalnız test verileriyle sınar.
