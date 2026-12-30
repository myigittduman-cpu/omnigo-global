# Fiesta Ankastre mağaza ve panel önizlemesi

Bu paket, Omnigo’da Fiesta’nın özel vitrini ve PayTR Direkt API kurulu sürüm içindir. Kök dizindeki daha eski genel portal sürümünden bağımsız hazırlanır. Alan adı ve Cloudflare açılış sayfasını değiştirmez.

`node --test storefront.test.mjs` ile bileşen kontrollerini çalıştırın. Derleme için `node assemble.mjs <kaynak> <yeni-dizin>` kullanın. Kaynakta canlı uygulamanın public klasörü, mevcut Fiesta tasarım dosyaları ve src/WebsiteOrders.php bulunmalıdır. Araç yeni bir dizine yalnız değişen dosyaları üretir ve sunucuya bağlanmaz.

Kartlı satış, ilgili projenin yayımlanmış ödeme yöntemleriyle sınırlıdır. Önizleme yalnız fiyat ve stok sorgusu yapar. Kart bilgileri bu formda toplanmaz. Sepetteki stok kontrolü bilgilendirme amaçlıdır. Sipariş kabulü için nihai stok kontrolü ve rezervasyon sunucudaki aynı veritabanı işlemi içinde kalır.

Yayında bağımlılıkları ve sunucu dosyasını önce, website-preview.js ve website.html giriş dosyalarını en son güncelleyin. Geri dönüşte önce giriş dosyalarının önceki sürümlerini geri yükleyin. Yeni sürümle ana sayfa, ürün, sepet, ödeme, yetersiz stok ve önizlemeyi kontrol edin. PayTR denemesini sadece test modunda yapın.

## Fiesta satış faturaları

Yönetici Portalı’nda `/parasut-connect.html?company=4` adresinden Fiesta’nın kendi [bağlantı sayfasına](https://www.fiestaankastre.com/admin/parasut) geçin. DevHub dönüş adresi `https://www.fiestaankastre.com/parasut-oauth-live.html` olarak kayıtlıdır. Fiesta’nın istemci ve yetki bilgileri yalnız kendi Cloudflare projesinde kalır. Omnigo sunucusu, mağazaya özel imzalayıcı ile ürün, depo, fatura eşleştirme ve doğrulanmış siparişler için satış teklifi istekleri yapar. İmzalayıcıyı erişim yetkisi yerine kullanmayın. Oturumun doğrulanması için yönetici panelinden bağlantı kontrolünü çalıştırın. Resmî belge için ayrıca siparişe özel yönetici onayı gerekir. Pazaryeri gönderimi varsayılan olarak kapalıdır.

Mevcut Fiesta web sürümünün ayrı bir kopyasında `src` ve `public` klasörlerinin yanından `git -c core.autocrlf=false apply --check <paket>/parasut-orders.patch` çalıştırın. Kontrol geçerse aynı komutu `--check` olmadan uygulayın. Yama, özel Fiesta sürümünde sipariş ayrıntısını ve yetki kontrollerini koruyarak doğrulama adımını ekler. Daha eski genel sipariş sürümüyle bu dosyaları değiştirmeyin. Ana depodaki `FiestaParasutBridge.php`, `CommerceTransport.php`, `ParasutGateway.php`, `ParasutConnectionCheck.php`, `ParasutConnectionRoutes.php` ve `public/parasut-connect.*` güncellemelerini de kullanın. Önce sunucu dosyalarını, sonra betik ve stilleri, son olarak HTML girişlerini yayımlayın.

`php php/tests/commerce.php` ve `php tools/fiesta-storefront/parasut-orders.test.php <yamalı-kopya>` komutları yalnız yapay veriler kullanır. Canlı yetki için yönetici ekranındaki satış bağlantısı kontrolü gerekir. Ödenmiş ve onaylanmış siparişte Paraşüt kayıt kimliğiyle eşleştirme, aktif TL faturasındaki tam Omnigo sipariş numarasını ve toplamı doğrular. Eşleştirme fatura oluşturmaz, resmileştirme, ödeme veya stok hareketi başlatmaz.

## Fiesta ana depo ve sipariş denemesi

Fiesta için stok kartlarının kimliği Paraşüt ürün numarasından üretilir. Eski kartlar kaldırılanlar tablosunda kalır. Aynı kodu kullanan kartlar birleştirilmez. Ana depoda satırı bulunan arşivli Paraşüt ürünleri de ayrı stok kartı olarak listelenir. Paraşüt’teki arşiv durumu korunur ve bu kartlar satışa kapalıdır. Ana depoda satırı olmayan etkin ürünler miktar belirtilmeden gösterilir. Ana depo dışındaki miktarlar kullanılmaz. Eksik, negatif, kodu belirsiz ve satış engelli kartların miktarı korunur ve bu ürünler denemeye kapatılır.

`php/bin/fiesta-parasut-inventory.php` yalnız komut satırında çalışır. Sunucu görevi saatte bir çağrılır, son başarılı okumadan yaklaşık iki saat geçtiğinde imzalı okumayı yeniler. İlk geçiş ayrı bir işlemdir. `FiestaParasutCards::synchronize` çağrısında ilk kurulum seçeneği, doğrulanmış mağaza yedeği ve durdurulmuş eski stok kuyruğu gerektirir. Zamanlanmış görev ilk kurulumu kendiliğinden başlatmaz. Başarısız işlemlerde kart güncellemesi geri alınır. Görev ve kart güncellemesinin sonucu sunucuda `storage/releases/fiesta-parasut-inventory-status.json` dosyasından denetlenebilir.

Yönetici Portalı’ndaki **Sipariş ve stok denemesi** geçici bir deneme siparişini kullanıcıya özel şifreli halde saklar. Belge onayı, ana depo hareketi ve 13 kanal hedefi simülasyondur. Bu ekranın Paraşüt’e belge yazma veya canlı stok kuyruğuna gönderme yetkisi yoktur. İlk denemede Fiesta web mağazası ve önceki stok göndericisi kapalı kalır. Gerçek gönderime geçmeden önce Paraşüt yazma yetkisi, sipariş satırındaki ürün kimliği, ilan hedefleri ve sağlayıcı belge doğrulaması ayrıca ele alınmalıdır. Arşivlenen eski kuyruk tekrar oynatılmamalıdır.

`php php/tests/fiesta-parasut-plan.php` geçişi, geri almayı, mükerrer siparişleri, son adet rezervasyonunu, iptali ve depo doğrulamasını yalnız test verileriyle sınar.

## Fiesta siparişleri, satış teklifleri ve iç onay

Fiesta yöneticisi **Ana menü → Finans ve analiz → Paraşüt · Faturalar** yoluyla siparişleri inceler. **Yeni taslak** yalnız Omnigo’da saklanır. Kayıtlı bir taslak açılıp düzenlenebilir. Bu taslakların müşteri bilgileri Paraşüt’e iletilmez, rezervasyon yapılmaz. Yerel taslaklar resmî kesime kapalıdır.

Sunucuda `php/bin/fiesta-parasut-orders.php` iki dakikada bir çalışır. İlk çalışmada Fiesta’nın özel depolama alanında `fiesta-parasut-orders-v1.sqlite` oluşturulur. Sipariş ve müşteri bilgileri şirket ve sipariş kimliğine bağlı olarak şifrelenir. Bu dosya, işlem günlüğü ve anahtarın uygun yedekleme prosedürüyle korunması gerekir. Kaynak MySQL tablolarına yazılmaz. `storage/releases/fiesta-parasut-orders-status.json` son kontrol zamanını, durum sayılarını ve hata kodunu içerir. Yeni aktarımı durdurmak için yalnız bu sipariş görevi durdurulabilir. Kayıtlar ve başlangıç tarihi korunmalıdır.

İlk çalışmanın ardından oluşturulan doğrulanmış Fiesta siparişleri değerlendirilir. Geçmiş siparişler, testler ve stok hareketleri aktarılmaz. Aktarım yeni bir pazaryeri bağlantısı kurmaz. Kaynaktan gelen satırlarda tekil ürün kodu, stok, tutar ve KDV doğrulanır. Çelişki varsa sırada inceleme görünür. Doğrulanmış alıcının eksik fatura bilgilerini yönetici tamamlayabilir. İptalde yerel rezervasyon bırakılır. Daha önce oluşmuş teklifler otomatik silinmez.

Teklif ve müşteri işlemleri yalnız Fiesta’nın imzalı köprüsünden geçer. Her sipariş için sabit bir dış referans kullanılır. Omnigo iç onayı kaynak siparişi ve Paraşüt’teki teklifi tekrar kontrol eder. Yönetici, belge tercihi, onay zamanı ve teklif numarası yerel olarak saklanır. İlk aktarımda yalnız `sales_offers` kullanılır. Siparişi otomatik aktaran görev resmî kesim yapamaz. Bu akış tahsilat kaydı oluşturmaz.

### Yönetici onayı ve stok kontrolü

Yönetici, doğrulanmış teklif için belge türünü seçip iç onay verir. **Alıcıyı ve stoğu doğrula** adımında Paraşüt alıcı kaydı, tarih, ürünler ve Ana Depo kontrol edilir. Yönetici özeti doğrulayıp sipariş numarasını girer ve yalnız bu sipariş için kesime onay verir. Onay beş dakika geçerlidir. Fiesta bağlantısı tek kullanımlık onayı, yöneticiyi, siparişi ve depo miktarlarını tekrar denetler. Fatura ile elektronik belgenin sonucu ayrı kontrol edilir. [Paraşüt e-belge rehberindeki](https://devhub.parasut.com/fatura-irsaliye-rehberi) iş takibi tamamlanmadan siparişi sonuçlanmış saymayın.

Kesim isteğinden sonra yanıt kesilirse yalnız **Belge ve depo durumunu sorgula** kullanın. Paraşüt’te satış faturası veya depo hareketi oluşmuş olabilir. Yeniden belge oluşturmayın. İptal veya hareket farkında belgeyi ve depoyu ayrıca inceleyin. Doğrulanmış stok çıkışından sonra Omnigo, güncel Ana Depo sayısını esas alır ve diğer açık rezervasyonları ayırır. 11 pazaryeri için ayrı ayrı hedef ve engel gösterilir. Eksik, eski veya tekrarlı ilan, uyuşmayan barkod ve sonuçlanmamış kuyruk kaydı gönderimi engeller.

`FIESTA_PARASUT_STOCK_FROM` tanımlı olmadığında yalnız gönderim planı saklanır. Canlı geçiş için ayrıca yetkilendirme sonrası sunucuda başlangıç zamanı Unix saniyesi olarak belirlenir. Gönderim etkinleştirildiğinde eski planlar çalıştırılmaz. İlan kimliği, miktar ve bağlantı izinleri gönderim öncesi kontrol edilir. Kabul edilen isteğin sonucu sağlayıcıdan okunur. Belirsiz işlem otomatik yinelenmez.

**Tahmini Kâr** ekranı Fiesta için Ana Depo’daki ürünleri Paraşüt kimliğiyle okur. Kartta pozitif TL fiyatı varsa alış ve satış tutarları gösterilir. Hesap mevcut kart tutarlarını kullanır. Yeni KDV veya kur dönüşümü uygulanmaz. Desi için mevcut referans listesi kullanılır. Bu ekranın geçici hesapları ürün kartlarını değiştirmez.

`php php/tests/fiesta-parasut-orders.php` ve `php php/tests/fiesta-parasut-plan.php` komutları yalıtılmış verilerle çalışır. `connector` dizinindeki TypeScript kodu Fiesta’nın kendi Pages projesine aittir. Derleme sırası `invoices.ts parasut.ts bridge.ts estimates.ts history.ts offers.ts fiscal.ts site.ts` şeklindedir. `tsc --strict --lib es2023,dom --target es2022 --module none --outFile service.js invoices.ts parasut.ts bridge.ts estimates.ts history.ts offers.ts fiscal.ts site.ts --noEmitOnError --skipLibCheck --removeComments` komutundan sonra `node --test worker.test.cjs history.test.mjs` çalıştırılır. Testte geçici anahtar ve yerel veritabanı kullanılır. Üretim paketi yalnız doğrulama anahtarıyla oluşturulur. Özel anahtarlar ve yetki kayıtları kaynak depoya eklenmez.
