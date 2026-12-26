# Teslimat kodu ve web takibi

Fiesta Ankastre ve Terzioğlu Shop çıktılarında Omnigo takip numarası ve bağlantısı gösterilmez. Taşıyıcı barkodu korunur. Vizyona evrakında takip numarası ve bağlantı bulunur.

Her teslimat evrağı için sekiz rakamdan oluşan, baştaki sıfırları koruyan bir kod ayrılır. Kod veritabanının tamamında birincil anahtardır; mağaza veya kullanıcı bazında yeniden başlamaz. Rastgele üretimde çakışma olursa yeniden denenir. Aynı teslimatın PDF, Excel, yazdırma ve WhatsApp çıktıları aynı kodu kullanır. Kodlar silinip başka teslimata atanmaz. Sekiz rakamlık alan sonludur (100 milyon kombinasyon); alan dolduğunda veya tekrar denemeler tükendiğinde başka kayıtla aynı kod üretilmez, işlem açık hata verir.

Mevcut paket birleştirme kuralı korunur: aynı pazaryeri siparişinin aynı alıcı/adres için birleştirilen paketleri tek evrak ve kod kullanır. Farklı mağaza, sipariş veya teslimat adresi ayrı kod alır. Teslimatın alıcı/adres kimliği değişirse yeni evrak farklı kod alır; eski kod yeniden kullanılmaz ve yeni kişiye ait bilgi göstermez. İndirme tarihi değişikliği veya yeniden baskı kodu değiştirmez.

`DeliverySelection` seçim, şehir, sürüm ve güncel sevkiyat uygunluğunu doğruladıktan sonra kodları aynı işlem içinde ayırır. Siparişin sürümü, hazırlanma durumu, pazaryeri bağlantıları veya kullanıcı izinleri değiştirilmez. Önceki arşivden yeniden alınan evraklara da kod ayrılır. Önceden cihaza indirilmiş dosyalar kendiliğinden değişmez; yeniden indirilmelidir.

## Web alanı

Müşteriye verilecek adres `https://takip.omnigoglobal.com/` olur. Bu alanın ayrı belge kökünde yalnız takip sayfası, gerekli görsel/stil/betik dosyaları ve `php/tracking-public/` giriş dosyaları bulunur. Ortak portalın veritabanı ve kod kayıtları kullanılır; yönetici/müşteri girişleri, şirket listeleri ve diğer portal API'leri bu alanda sunulmaz. Ana portal adreslerinin Host, oturum veya rol ayarları genişletilmez.

`/delivery-tracking.html` oturum gerektirmeyen, masaüstü ve mobil uyumlu sorgulama ekranıdır. Sorgu yalnız Enter veya düğmeyle yapılır. Kod URL'ye, tarayıcı saklama alanına veya otomatik önerilere yazılmaz. `/api/delivery-tracking` yalnız JSON POST kabul eder; mevcut Host, Origin ve çapraz site denetimleri korunur. Her IP için iki portalın ortak veritabanında 15 dakikada en fazla 10 sorguya izin verilir.

Genel sorguda sonuç yalnız teslimat kodu, mevcut durum etiketi ve sorgulama zamanıdır. İsim, telefon, adres, sipariş numarası, ürün, tutar, evrak veya şirket içi kimlik verilmez. Vizyona, Fiesta Ankastre ve Terzioğlu Shop mağaza bağlantılarında ayrıca sunucuda maskelenmiş alıcı bilgileri ve bu teslimata bağlı sipariş satırlarının ürün adları ve adetleri gösterilir. Durum mevcut pazaryeri aktarımı ve fiziksel sevkiyat kayıtlarından hesaplanır; GPS, araç konumu, yeni kargo firması entegrasyonu, SMS veya teslimat tarihi tahmini eklenmemiştir. Eksik/çelişkili kayıtta teslim edildi gibi bir sonuç üretilmez.

## Kurulum ve yedek

Canlıya alınmadan önce mevcut yayın akışıyla geri dönüş yedeği alınmalı ve iki portalın **aynı merkezi veritabanında** `DeliverySchema::install($db)` çalıştırılmalıdır. Kodlar portal başına ayrı veritabanlarında üretilmemelidir. `delivery_tracking_codes` yedek kapsamına dahildir; geri yükleme kayıtların kodlarını ve kaynak bağlantılarını korur. Yeni tabloyu tanımayan eski yedekleme koduna tek başına dönülmemelidir.

Yerelde hazırlanmış olması canlıda etkin olduğu anlamına gelmez. Şema ve PHP sınıfları, ortak evrak üreticileri ve web dosyaları birlikte yayımlanmalıdır. Müşteri kişisel bilgileri test amacıyla kullanılmaz.
