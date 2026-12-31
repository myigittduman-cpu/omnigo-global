# Müşteri alan adında site yönetimi

Bu paket Omnigo’nun bağımsız web paneline yöneliktir. Mağaza müşterisi kendi alan adında `/admin/login` üzerinden oturum açar. Ana menü `/admin`, modern siparişler `/admin/siparisler`, iadeler `/admin/iadeler`, ürünler `/admin/urunler` yolunu kullanır. Listeyi `panel/map.mjs` aynı sürümün menü tanımlarından çıkarır.

## Portal

- Bu dosyaları bağımsız web sürümündeki `WebsiteSessionRoutes` ve `WebsiteRoutes` ile birlikte kullanın. Bu sürümde `/api/website-session/panel/` öneki `WebsitePanel` sınıfına gider. Müşteri alan adı için genel API’ye yeni bir giriş noktası açılmaz.
- `src` ve `public` altındaki aynı adlı dosyaları etkin sürümle karşılaştırın. `public/fiesta-login.conf` eski giriş yolları için Apache kurallarıdır. Genel API yönlendirmesinden önceki Fiesta kuralının yerine geçer. Diğer müşteriler için eski bağlantı varsa yalnız ilgili alan adının kuralını ekleyin.
- `WebsiteDomainLogin` Fiesta’yı yerleşik olarak tanır. Diğer müşteriler için mağaza sahibi doğrulanmış tam alan adını, benzersiz kısa adı ve şirket numarasını `OMNIGO_WEBSITE_LOGIN_DOMAINS` değişkenine veya mevcut dağıtım ayarının `loginDomains` alanına JSON metni olarak ekleyin. Örnek değer `{"17":{"host":"www.magaza.example","store":"magaza"}}` olur. Alan adı yayımlanmış web projesiyle ve müşteri hesabıyla aynı olmalıdır.
- Uygulama sahibi OG Yönetici Portalı’nda **Kullanıcı Yetkileri → Mağaza → Kullanıcı hesapları → Web erişimi** yolunu kullanır. Yönetim kilidi, yönetici oturumu ve kalıcı sahip kimliği birlikte doğrulanır. Müşteri panelinden kullanıcı yönetimi açılamaz.
- İlk kurulumda korumalı üye veritabanını yedekleyin. Sunucuda CLI ile `WebsitePanelMember::install($db)` ve `WebsitePanelMember::pinOwner($db)` çalıştırın. Kurulum eşleşen tek uygulama sahibinin kimliğini sabitler. İkinci bir kimlik üzerine yazamaz. Ardından bu klasördeki üç web sınıfını, `WebsiteOwnerAccess.php` dosyasını, güncel portalın kullanıcı yönetimi denetimlerini ve `public/website-owner-access.*` dosyalarını birlikte dağıtın.
- Her mağazada bir ana hesap ve isteğe bağlı ek kullanıcılar bulunur. Ek kullanıcıların tamamı mağazanın müşteri ve sipariş verilerini okuyabilir. Görüntüleme, sipariş, taslak ve medya, tam site yönetimi seçenekleri işlem yetkilerini sınırlar. Kullanıcı düzenlendiğinde eski oturumları geçersiz olur. Panel girişlerini durdurmak müşteri sitesinin yayınını değiştirmez.
- Yeni mağazanın hesabını yönetici açabilir. Müşteri alan adında giriş için doğrulanmış DNS, HTTPS, aşağıdaki yönlendirici ve alan adı kaydı ayrıca gerekir. Üye kaydı, erişim ayarları ve işlem geçmişi web kökü dışındaki `storage/website-panel-members.sqlite` dosyasında tutulur. Sunucu yedeklerine dahil edin. Şifreleri komut satırına ve depoya eklemeyin.
- İzole denetim için bu klasörde `php test/owner-access.php ../../../php` ve `php test/auth.php ../../../php` komutlarını çalıştırın. Denetimler yalnız bellekte oluşturulan verileri kullanır.
- Anahtarlar ve parolalar istemci paketine konulmaz. Mağaza kendi alan adıyla güvenli bağlantı üzerinden formu alır. Yalnız özel web oturumunu ve ilgili istekleri sabit Omnigo adresine iletir. Genel portal ve ödeme çerezleri iletilmez.

## Derleme ve doğrulama

Node.js 24, JSZip ve güncel bağımsız panelin public dizini gerekir. Bu dizinde mevcut ekran betikleri, `website-login-globe.js`, `workspace-globe.js`, `assets/omnigo-logo.png` ve `assets/site-favicon.png` yer alır. Birinci girdi geçerli mağazanın doğrulanmış son ZIP dosyasıdır. Hazır Omnigo yönlendiricisi veya özel Worker içermeyen Pages sitesi desteklenir. Farklı bir Worker varsa önce uygulamaya özgü yolları koruyan bir giriş noktası hazırlayın. Çıktı yeni bir dosya olmalıdır.

```sh
node panel/build.cjs onceki.zip yeni.zip www.magaza.example magaza "Mağaza" 17 /path/to/public
php test/auth.php /path/to/php
node --test test/routes.test.cjs
```

Üretim öncesi denemede yalnız okuma işlemlerini kullanın. Ana sayfa ile varsa muhasebe bağlantısının değişmediğini, giriş, çıkış, geçmiş, ürün önizleme, alt menüler ve eski bağlantıları kontrol edin. Cloudflare’da `/admin/login` yolunu dış adrese gönderen eski bir kural varsa müşterinin kendi giriş yolunu açacak şekilde devre dışı bırakın. Ana alan adının www yönlendirmesini koruyun. Bu derleme başka bir müşterinin sitesine veya DNS kayıtlarına kendiliğinden değişiklik uygulamaz.
