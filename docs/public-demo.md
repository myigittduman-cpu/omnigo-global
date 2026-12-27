# OG İş Ortağım müşteri demosu

[Örnek mağaza](https://portal.omnigoglobal.com/demo/) kargo fişlerini, mağaza e-postası kısayollarını ve Shopify sekmelerini gösterir. [Araçla teslimat](https://portal.omnigoglobal.com/demo/?mode=delivery) görünümünde teslimat listeleri, sevkiyatlar ve şehir dışı ürünler bulunur. Bunlar sentetik bir mağazanın iki kullanım örneğidir. Gerçek müşteri izinlerini veya hesapları değiştirmezler.

## Mimari

- `node tools/build-public-demo.mjs` güncel `public/app.js` kabuğunu, ortak stil bağlantılarını, import map ve CSP özetini üretir. Giriş dalındaki değişiklik yalnız demo kopyasında uygulanır. Giriş denetimini gerçek uygulamada değiştirmeyin.
- `entry.js` ortak sohbet panelini ve Omnigo AI düğmesini bağlar. `assistant.js` örnek mağazanın satış, stok ve ödeme kayıtlarından soruya göre yanıt ve grafik oluşturur. Harici yapay zekâ hizmeti çağrılmaz.
- `api.js` yalnızca tanımlı örnek yolları kabul eder. Üretim API’sine geçiş yoktur. `operations.js` pazaryeri işlemlerini, `customer.js` hesap ve müşteri modüllerini, `delivery.js` teslimat belgelerini, `chat.js` örnek konuşmaları besler.
- Örnek destek talepleri, sohbetler, bildirim tercihleri ve ekran ayarları yalnızca bellek içinde değişir. `isolation.js` diğer sekmelerin tarayıcı depolamasından bağımsızdır. Yenileme veya görünüm değiştirme örnek oturumu sıfırlar.
- Gerçek belge yükleme, hesap güvenliği değişiklikleri, pazaryeri güncellemeleri, harici e-posta gönderimi, cihaz kaydı ve arka plan eşitlemesi kapalıdır. Kişisel bilgi ve gerçek kimlik bilgileri kullanmayın.
- CSP yalnızca yerel görsel ve rapor kaynaklarına bağlantı izni verir. Import map değişirse HTML ve CSP birlikte yayımlanır. Yalnız müşteri alan adında çalışır.

## Doğrulama

`node --test tests/public-demo.test.js tests/demo-*.test.js` ile örnek veri, erişim, ortak kabuk ve güvenlik sınırlarını denetleyin. İki görünümü masaüstü, telefon ve yatay ekranda açın. Menüleri, alt sekmeleri, Omnigo AI sorularını ve raporları kontrol edin. Ağ kaydında üretim API çağrısı olmamalıdır.
