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

## Uygulama sahibinin yedek ve alan adı araçları

Bu sürümde Web erişimi içindeki Sunucu yedekleri ve Alan adı kurulumu sekmeleri mevcut sahip kimliğini kullanır. Mağaza kullanıcısı ve diğer yöneticiler işlem yapamaz. Eski bakım ekranı üzerinden yedek başlatma ve eski alan adı yazma yolları da sınırlandırılır.

- Genel portal değişikliklerine ek olarak bu klasörün src dosyalarını bağımsız web sürümüne dahil edin. Web üye veritabanının korumalı yedeğini alın. İlk kurulumda CLI ile WebsitePanelMember::install ve pinOwner adımlarının ardından WebsiteOwnerDomain::install(WebsitePanelMember::registry($db)) çalıştırın. Bu işlem yeni bağlantı tablosunu oluşturur. Önceden yapılandırılmış mağazaların adresleri değiştirilemez.
- Yeni mağaza için portalın güncel bağımsız web varlıklarından Node.js ve JSZip ile bir ortak paket üretin. Bu klasörde node package.cjs . PUBLIC_DIZINI panel.b64 komutu kullanılır. PHP ZipArchive, cURL ve DNS işlevlerini sağlayın. Çıktıyı altı ardışık parçaya bölüp web kökü dışına storage/website-panel-template-0.b64 ile storage/website-panel-template-5.b64 adlarıyla koyun. Sıralı parçaların base64 çözümünden çıkan ZIP dosyasının SHA-256 özetini WebsiteOwnerDomain::package ile aynı sürümde doğrulayın. Yeni bir paket üretildiğinde sınıftaki sabit özet de güncellenmelidir. Pakette kimlik bilgisi bulunmaz. Her kurulumda mağaza kodu, proje, alan adı, doğrulama ve giriş sayfası yeniden hazırlanır.
- Ek kullanıcılar ve alan adı eşleştirmeleri yeni portal arşivinin yanındaki şifreli .ogbackup.web dosyasındadır. Kurum içi kopyalama ve saklama işlerinde ikisini birlikte koruyun. Eski arşivlerde bu dosya bulunmayabilir. Şifreleme anahtarlarını ve barındırma ayarlarını ayrı koruyun.
- Mevcut bakım işçisi kuyruğu alır. Geçici kopya bağımsız SQLite veri tablolarından ve belge dizininden oluşur. Uygulama, dış entegrasyon ve gönderim görevleri bu kopyaya bağlanmaz. Alan 24 saat sonunda veya kapatma sonrasında ilk bakım çalışmasında temizlenir. Tablo ve belge sınırları sırasıyla 7 GiB ve 2 GiB, işlem süresi bir saattir. Daha büyük kurtarmalar için boş bir hedefte standart CLI yordamını kullanın.
- Durum dosyası ve geçici alan yalnız sunucu storage/website-recovery dizinindedir. Web ekranından canlı siparişlere, kullanıcı giriş bilgilerine veya yayın alanına toplu geri dönüş yapılamaz. Yalnız aynı şirket ve proje kimliğindeki seçili site sürümü güncel taslak numarası doğrulanınca taslağa alınır.
- php test/operations.php ../../../php komutu yalıtılmış sınamayı çalıştırır. DNS sonuçları bu sınamada taklit edilir. İsteğe bağlı ikinci ve üçüncü bağımsız değişkenlerle src ve paket parçalarının dizinini vererek ZIP üretimini de sınayın.
