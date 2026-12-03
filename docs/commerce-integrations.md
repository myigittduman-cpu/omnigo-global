# Ödeme ve muhasebe bağlantıları — başvuru/test hazırlığı

Bu geliştirme **yereldedir; canlı portallara dağıtılmadı**. PayTR, iyzico ve Paraşüt hesabı/API istemcisi henüz olmadığı için gerçek sağlayıcı testleri tamamlanmış sayılmaz. Yeni alan varsayılan kapalıdır; uygulama isteğinde şema kurulmaz, görev oluşturulmaz, mevcut mağaza/Entegra bağlantıları taşınmaz.

## Kapsam

- PayTR iFrame API: imzalı test ödeme isteği, sağlayıcı ödeme adresi ve imzalı sunucu bildirimi. Taksit kapalı; kaynak tutar kuruş olarak sunucudan gelir.
- iyzico Checkout Form: sandbox isteği, HMAC yetkilendirmesi ve imzalı sonuç sorgusu. Tarayıcı dönüşü yalnız sonuç sorgusunu kuyruğa alır.
- Paraşüt: Authorization Code + PKCE, test firma yetkisi kontrolü, süreye göre token yenileme ve bir defalık 401 yenilemesi. Yedi pazaryerinin mevcut sipariş kayıtları ile doğrulanmış bağımsız site test ödemesinden **test satış faturası** hazırlanabilir.
- Paraşüt müşteri/ürün kimlikleri ve KDV oranı açıkça eşleştirilir. Eksik eşleştirme, iptal/iade veya uyuşmayan kalem toplamı gönderimi durdurur. KDV ya da şirket bilgisi tahmin edilmez.
- e-Fatura/e-Arşiv resmileştirme, gerçek tahsilat, gerçek site siparişi oluşturma, stok rezervasyonu, iadeler ve otomatik toplu faturalama bu test sürümünde açık değildir.

## Başvuru için gerekenler

| Sağlayıcı | İzlenecek yol | Sonraki doğrulama |
| --- | --- | --- |
| PayTR | Omnigo altyapısına bağlanacak işletmenin mağaza başvurusu ve test yetkisi; merchant ID/key/salt güvenli ekrana girilir. | Sağlayıcı paneline sunucu bildirim adresi tanımlanır, test ödeme/bildirim/tekrar bildirim doğrulanır. |
| iyzico | Sandbox işletme hesabı; sandbox API key/secret key güvenli ekrana girilir. Canlı işletme onayı ayrıdır. | Başarılı/başarısız ödeme, sonuç sorgusu ve tutar/kimlik eşleşmesi sandbox'ta denenir. |
| Paraşüt | DevHub API başvurusu, confidential istemci ve staging firma hesabı. Birden fazla müşteriye hizmet için uygun iş ortaklığı planı sağlayıcıyla netleştirilir. | Test firma onayı, token yenileme ve aynı siparişin tekrarında tek fatura kontrol edilir. |

Gerçek işletme başvurusu, sözleşme ve ücretli plan seçimi bu kod tarafından yapılmaz. Başvuru formu, sağlayıcı onayı ve anahtarlar olmadan bağlantı “tamamlandı” olarak gösterilmez. Paraşüt geri dönüş adresi başvuruda sabit tanımlanır; mağazaya göre değiştirilmez. Mağaza bağlamı sunucudaki tek kullanımlık OAuth state kaydından alınır. Kayıtlı adres en fazla üçtür ve yeni başvurularda sonradan değiştirilemez.

## Yalıtılmış test kurulumu

Yalnız ayrı test veritabanında `CommerceSchema::install($db)` çağırılır. Canlı veritabanında çalıştırmayın. Test yapılandırması PHP dosyasında, kaynak deposu dışında tutulur; `.env` değiştirilmez:

```php
'commerce' => [
    'enabled' => true,
    'key_path' => '/private/test-commerce.key', // Ayrı, 32 baytlık şifreleme anahtarı
    'parasut_redirect' => 'https://TEST-PORTAL-ADRESI/commerce-setup.html',
],
```

HTTPS test adresi ve sağlayıcıya kaydedilen adres birebir aynı olmalı. Paraşüt test bağlantısı, DevHub örnek uygulamasındaki `id-staging.parasut.com` kimlik sunucusunu ve `api-staging.parasut.com/v4` API adresini kullanır. Firma erişimi staging hesabının tokenıyla ayrıca doğrulanmalıdır.

`key_path` anahtarı ayrıca güvenli biçimde yedeklenmelidir. Veritabanı yedeği bu anahtarı içermez; aynı anahtar olmadan şifreli test bağlantıları ve işler çözülemez. Geri yükleme sonrası sağlayıcı yetkileri yeniden doğrulanmalıdır.

`/commerce-setup.html?company=MAĞAZA_KİMLİĞİ` ekranına yalnız yönetici erişebilir. Anahtarlar şifreli kaydedilir ve tekrar okunabilir biçimde API'ye verilmez. Bağlantı güncellemesi sürümlüdür; eski sıradaki işler yeni anahtarla sessizce gönderilmez. Vizyona ve Fiesta'da bağımsız site ödeme testi mevcut `WebsiteAccess` kuralıyla kapalıdır. Paraşüt sipariş kaynağı yalnız okunur; bağlantı tanımı veya iş oluşturma hiçbir mağazada otomatik yapılmaz.

Test işçisini açıkça çalıştırmak için:

```text
php php/bin/commerce-worker.php
```

İşçi tek çalışmada en çok beş test işi inceler. Cron/Windows görevi kurulmadı. İleride zamanlanacaksa AGENTS.md'deki görünmez Windows görev yardımcısı kullanılmalı. Gerçek sağlayıcı uçtan uca testi öncesi HTTPS ve callback erişimi ayrı test sunucusunda hazırlanmalı.

## API ve güvenlik

- `/api/commerce/connections?company=ID`: yönetici GET/PUT; yalnız test alanları, sürüm ve maskeli durum.
- `/api/commerce/oauth/start`, `/oauth/context`, `/oauth/complete`: oturum/mağaza bağlı, 10 dakika geçerli, tek kullanımlık PKCE akışı. Başvuru sonrası secret yalnız backend'de tutulur.
- `/api/commerce/checkout?company=ID`: `provider`, `site`, `requestKey` (64 hex), `items[{key,quantity}]`, `buyer`. Fiyat yayımlanmış katalogdan alınır. Kart numarası/CVV Omnigo'ya gelmez.
- `/api/commerce/invoices/preview`: `source=marketplace`, `orderId`, `contactId`, `issueDate`, `products={SKU:{id,vatRate}}`. Site testi için `source=website`, `paymentJob` ve ürün anahtarı eşleştirmesi kullanılır.
- `/api/commerce/invoices`: aynı içerik ve önizlemenin `previewHash` değeriyle yönetici onayından sonra kuyruk kaydı. Uzak faturanın external reference UUID'si tüm tekrarlarda sabittir. Aynı pazaryeri/siparişin iki yerel kopyası ikinci fatura açamaz.
- `/api/commerce/jobs?company=ID&key=İŞ_KİMLİĞİ`: yalnız ilgili mağazanın durumu. Ödeme URL'si oturum açmış yöneticiye özel kabul edilmelidir; loga yazılmamalıdır.
- `POST /api/commerce/parasut/inventory?company=ID`: yönetici, yetkilendirilmiş test bağlantısı ve `{productId,warehouseId,requestKey}` ile depo stok kontrolünü kuyruğa alır. Sonuç iş durumundan okunur. Boş depo kaydı sıfıra çevrilmez. İş Paraşüt'te, Omnigo ürünlerinde veya pazaryerlerinde stok değiştirmez.
- `POST /api/commerce/parasut/stock-preview?company=ID`: yönetici, yetkilendirilmiş Paraşüt test firması ve `{warehouseId, requestKey, products:[{productKey, productId}]}` ile bir ila üç Omnigo kartının eşleştirme önizlemesini kuyruğa alır. Ana depo kimliği açıkça seçilir. Paraşüt ürün kimliği ile stok kodu veya barkod karşılaştırılır ve çelişen barkodlar reddedilir. Sonuç, iş durumunda `matched`, `card_missing`, `product_missing`, `tracking_disabled` veya `identity_mismatch` olarak görünür. Eşleşen ürünlerde seçilen deponun güncel adedi döner. Eşleştirme önizlemesi şifreli iş sonucudur ve otomatik bağlantı veya stok gönderimi başlatmaz. Her alış, satış, iade veya manuel düzeltme sonrasında yeni bir `requestKey` ile yeniden ölçüm alınabilir.
- PayTR: `/api/commerce/callback/paytr`; iyzico: `/api/commerce/callback/iyzico?job=İŞ_KİMLİĞİ`. İki dar kapsamlı callback oturum/CSRF istemez; Host, yöntem, içerik boyutu ve sağlayıcı imzası/sonuç sorgusu zorunludur. Diğer API uçları mevcut oturum ve CSRF korumasını kullanır.
- Ödeme sonucunun tek geçerli başarılı durumu bu sürümde **test_paid**'dir. Kullanıcının başarı sayfasına gitmesi ödeme kanıtı değildir. Gerçek stok, hakediş ve ödeme tablosuna yazılmaz.
- Kuyruk ve bağlantılar AES-GCM ile mağaza/iş bağlamına bağlı şifrelenir. Sağlayıcıdan gelen ham hata gövdeleri kullanıcılara/loglara taşınmaz. Sabit HTTPS hedefleri, TLS doğrulaması, boyut/zaman sınırı, süreli iş kilidi ve en fazla dört deneme vardır. 429/5xx yeniden beklenir; 403 kalıcıdır.
- Yedek geri yüklemede bekleyen/çalışan işler `held` durumuna getirilir, eski OAuth onayları geçersiz olur. Ödeme ya da fatura gönderimi kendiliğinden tekrar başlamaz.

## Doğrulama

`php php/tests/commerce.php` saf sahte sağlayıcı yanıtlarıyla işlevleri sınar. `PHP_BINARY` belirtilerek `node --test php/tests/commerce-http.mjs` gerçek yerel HTTP sınırını sınar. Bu testler sağlayıcı hesabının onaylı olduğunu veya gerçek sandbox servislerinin çalıştığını kanıtlamaz. Başvuru/onay, gerçek test anahtarları ve sağlayıcı uçtan uca testleri tamamlanana kadar canlı dağıtım yapılmamalı.

## Birincil belgeler

- [PayTR istek hazırlama](https://dev.paytr.com/iframe-api/iframe-api-1-adim), [ödeme bildirimi](https://dev.paytr.com/iframe-api/iframe-api-2-adim)
- [iyzico HMAC yetkilendirmesi](https://docs.iyzico.com/en/getting-started/preliminaries/authentication/hmacsha256-auth), [resmî PHP örnekleri](https://github.com/iyzico/iyzipay-php/tree/master/samples)
- [Paraşüt OAuth rehberi](https://devhub.parasut.com/oauth-rehberi), [API başvurusu](https://devhub.parasut.com/api-basvuru), [fatura rehberi](https://devhub.parasut.com/fatura-irsaliye-rehberi), [planlar](https://devhub.parasut.com/ucretlendirme)
