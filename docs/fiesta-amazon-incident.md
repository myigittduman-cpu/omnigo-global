# Fiesta Amazon Türkiye olay müdahale planı

**Durum** — 22 Aralık 2026 tarihinde teknik tatbikat izole bellekte 7 kontrolü geçti. Fiesta sorumlusunun onayı ve gerçek ekip tatbikatı bekleniyor.

`php php/tests/fiesta-amazon-drill.php` komutu sentetik kayıtlarla çalışır. Yetkisiz mağaza erişimi 403 ile reddedildi. İki tekrarın ardından tek sipariş ve tek fiş kaldı. İkinci mağaza değişmedi. Kanıt bütünlüğü sınandı. Yedek kişinin yanıtı ve 30 dakikalık bildirim zamanı simüle edildi. Bu sonuç gerçek personele ulaşıldığını veya üretim yedeğinin geri yüklendiğini göstermez.

Kapsam Fiesta’nın Omnigo üzerinden işlediği Amazon siparişlerini, teslimat raporlarını, kargo fişlerini ve bunların kopyalarını içerir. Diğer mağazaların ayarlarına, stoklarına ve kuyruklarına dokunmayın.

## Hazırlık

Fiesta yöneticisi olay yöneticisini, teknik müdahale sorumlusunu, bildirim sorumlusunu ve yedeklerini belirler. İletişim bilgilerini ve alternatif ulaşım yöntemini erişimi kısıtlı kurum rehberinde tutar. Amazon'un güncel olay bildirim adresini yürürlükteki Veri Koruma Politikası üzerinden teyit eder. Rehberi her görev değişikliğinde ve tatbikattan önce kontrol eder.

## İlk müdahale

1. **Tespit.** Yetkisiz adres görüntüleme, beklenmeyen toplu dışa aktarma veya veritabanı erişimi şüphesinde ilk gözlemci olay yöneticisine derhal haber verir. Yanıt alamazsa yedeğine geçer. İlk tespit zamanını UTC ile kaydeder. Tek başına rapor izni reddini veri sızıntısı olarak sınıflandırmaz.
2. **Kapsam ve kanıt.** Olay yöneticisi kısıtlı bir olay kaydı açar. Teknik sorumlu ilgili zaman aralığındaki erişim, iş kuyruğu ve uygulama kayıtlarını korur. Kaynak, zaman, bütünlük özeti, kopyayı alan ve erişen kişi bilgilerini kayıt altına alır. Ham kanıtı erişim denetimli şifreli depoda tutar. İş takip kaydına yalnız kanıt referansı, veri türü ve tahmini etkilenen kayıt sayısı girer. Alıcı bilgilerini, anahtarları veya rapor bağlantılarını eklemez.
3. **Sınırlama.** Aktif sızıntı varsa kanıt toplamayı beklemeden ilgili Fiesta erişimini yetkili yönetici üzerinden askıya alın. Etkilenen oturumu sonlandırın, gerekirse yalnız Fiesta Amazon bağlantısını durdurun. Ortak bir bileşende mağaza sınırı korunamıyorsa altyapı sorumlusuna acil olarak aktarın. Durdurulan işlerin son başarılı kontrol zamanını kaydedin. Kuyrukları silmeyin.
4. **Bildirim.** Bildirim sorumlusu Amazon verisini ilgilendiren güvenlik olayını derhal ve [Amazon rehberine göre tespitten itibaren en geç 24 saat içinde](https://developer-docs.amazon/sp-api/docs/protecting-amazon-sp-api-applications-incident-response) resmî olay kanalına bildirir. Kök neden araştırmasının bitmesini beklemez. İlk tespit zamanı, etki, alınan tedbirler, yetkili irtibat ve sonraki güncelleme zamanını paylaşır. Gönderim ve alındı kanıtını saklar. Teslim başarısızsa yedek sorumluya ve resmî destek kanalına hemen iletir. Diğer bildirim yükümlülüklerini yetkili hukuk sorumlusuna aktarır.

## Geri dönüş ve kapanış

Teknik sorumlu erişim nedenini giderir, açığa çıkan Fiesta erişim bilgilerini yetkili süreçle yeniler ve eski erişimin kapandığını doğrular. Geri yükleme gerekiyorsa doğrulanmış temiz yedeği önce izole ortamda sınar. Üretime dönüşten önce sentetik kayıtlarla yetkisiz erişimin reddini ve izinli işlemin başarısını ayrı ayrı kaydeder.

Olay yöneticisinin onayından sonra Fiesta okuma işlemlerini kademeli başlatın. Son başarılı kontrolden itibaren sipariş ve fiş sayılarını karşılaştırın. Yanıtı belirsiz gönderimleri yeniden iletmeden önce durumlarını okuyun. Yeni yetkisiz erişim, eksik kayıt veya mükerrer fiş görülürse etkilenen işlemi yeniden durdurun. Olay yöneticisi kapanış için zaman çizelgesini, bildirim teyidini, düzeltme kanıtlarını ve açık görevlerin sorumluları ile hedef tarihlerini gözden geçirir.

## Tatbikat ve kanıt

İlk onaydan önce, sonrasında yılda en az bir kez ve önemli değişikliklerde sentetik bir Fiesta kargo fişinin yetkisiz görüntülendiği senaryoyu çalışın. Gerçek alıcı, canlı erişim değişikliği veya Amazon'a gerçek bildirim kullanmayın. Birincil sorumlunun ulaşılamadığı durumu ve ilk bildirim denemesinin başarısızlığını da canlandırın.

Başarı için yedeğe ulaşılmalı, kanıt bütünlüğü doğrulanmalı, örnek bildirim süre içinde hazırlanmalı, yetkisiz erişim reddedilmeli ve kurtarma sonunda bir siparişle tek fiş eşleşmelidir. Diğer mağazalarda değişiklik olmamalıdır. Her ölçüt için zaman, sorumlu, sonuç ve kanıt referansını özel tatbikat kaydına girin. Başarısız ölçütler için düzeltme ve tekrar sınama tamamlanmadan tatbikatı başarılı saymayın.
