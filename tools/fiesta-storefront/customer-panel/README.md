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

- Genel portal değişikliklerine ek olarak bu klasörün src dosyalarını bağımsız web sürümüne dahil edin. Web üye veritabanının korumalı yedeğini alın. İlk kurulumda CLI ile WebsitePanelMember::install ve pinOwner adımlarının ardından WebsiteOwnerDomain::install(WebsitePanelMember::registry($db)) çalıştırın. Bu işlem alan adı, Pages hesabı ve kurulum kuyruğu tablolarını oluşturur. Önceden yapılandırılmış mağazaların adresleri değiştirilemez.
- Yeni mağaza için portalın güncel bağımsız web varlıklarından Node.js ve JSZip ile bir ortak paket üretin. Bu klasörde node package.cjs . PUBLIC_DIZINI panel.b64 komutu kullanılır. PHP ZipArchive, cURL ve DNS işlevlerini sağlayın. Çıktıyı altı ardışık parçaya bölüp web kökü dışına storage/website-panel-template-0.b64 ile storage/website-panel-template-5.b64 adlarıyla koyun. Sıralı parçaların base64 çözümünden çıkan ZIP dosyasının SHA-256 özetini WebsiteOwnerDomain::build ile aynı sürümde doğrulayın. Yeni bir paket üretildiğinde sınıftaki sabit özet de güncellenmelidir. Pakette kimlik bilgisi bulunmaz. Her kurulumda mağaza kodu, proje, alan adı, doğrulama ve giriş sayfası yeniden hazırlanır.
- Ek kullanıcılar ve alan adı eşleştirmeleri yeni portal arşivinin yanındaki şifreli .ogbackup.web dosyasındadır. Kurum içi kopyalama ve saklama işlerinde ikisini birlikte koruyun. Eski arşivlerde bu dosya bulunmayabilir. Şifreleme anahtarlarını ve barındırma ayarlarını ayrı koruyun.
- Mevcut bakım işçisi kuyruğu alır. Geçici kopya bağımsız SQLite veri tablolarından ve belge dizininden oluşur. Uygulama, dış entegrasyon ve gönderim görevleri bu kopyaya bağlanmaz. Alan 24 saat sonunda veya kapatma sonrasında ilk bakım çalışmasında temizlenir. Tablo ve belge sınırları sırasıyla 7 GiB ve 2 GiB, işlem süresi bir saattir. Daha büyük kurtarmalar için boş bir hedefte standart CLI yordamını kullanın.
- Durum dosyası ve geçici alan yalnız sunucu storage/website-recovery dizinindedir. Web ekranından canlı siparişlere, kullanıcı giriş bilgilerine veya yayın alanına toplu geri dönüş yapılamaz. Yalnız aynı şirket ve proje kimliğindeki seçili site sürümü güncel taslak numarası doğrulanınca taslağa alınır.
- php test/operations.php ../../../php komutu yalıtılmış sınamayı çalıştırır. DNS sonuçları bu sınamada taklit edilir. İsteğe bağlı ikinci ve üçüncü bağımsız değişkenlerle src ve paket parçalarının dizinini vererek ZIP üretimini de sınayın.

## Cloudflare Pages otomatik kurulumu

- Yalnız OG Yönetici Portalı’ndaki kayıtlı uygulama sahibi, Web erişimi > Alan adı kurulumu bölümünden tek bir Omnigo hesabı bağlar. Belirteç o hesapta yalnız Cloudflare Pages düzenleme yetkisiyle oluşturulur. Bu belirteç DNS yetkisi almaz. Bağlantı kontrolü projeleri okur. Yazma izni ilk yeni projede sınanır. Hesap belirteci DeliveryCipher ile şifrelenir ve müşteri paketine, kurtarma arşivine veya API yanıtına eklenmez.
- PHP 8.2 veya üstü, ZipArchive, OpenSSL, cURL, DNS ve web kökü dışındaki mevcut anahtar gerekir. Sunucuda Node.js gerekmez. Paket hazırlama ortamında JSZip ile hash-wasm 4.12.0 kullanılır. Ortak şablon için node manifest.cjs panel.b64 website-pages-assets.json çalıştırın. Çıktıyı storage dizinine koyup SHA-256 değerini WebsitePagesAssets::DIGEST ile karşılaştırın. Şablon değişirse iki özeti ve çıktı dosyalarını birlikte güncelleyin. Sabit dosyaların anahtarları Cloudflare Pages Direct Upload kurallarına göre hesaplanır. Mağazaya özgü ana sayfa ve menü kodunu sadece ilgili alan adında çalışan modül sunar.
- Kurulum kaydı web kullanıcısının ayarlarından bağımsızdır. Proje ve yayın kimlikleri eşleşmeden alan adı eklenmez. Açık ekrandaki kontrolleri mevcut sistem bakım işçisi de yürütür. DNS, HTTPS ve mağaza kanıtı doğrulandıktan sonra mağaza girişi açılır. Durdurmak dış hizmetten dosya veya proje silmez. Yarım kalan özel alan adı varsa DNS kayıtlarını kontrol edin. Eski kurulumun özel alan adını Pages üzerinden ayırdıktan sonra yeni projeye geçin.
- Müşteriyle paylaşılacak giriş adresi mağazanın kendi alanındaki `/admin/login` yoludur. Yeni otomatik kurulumlarda yalnız ilgili projenin `pages.dev` adresindeki `/admin` ve `/admin/login` yolları, mağazanın HTTPS paket doğrulaması başarılıysa girişe yönlendirir. Yönlendirme yalnız GET ve HEAD isteklerini kabul eder. Sorgu parametreleri, oturum bilgileri ve form verileri aktarılmaz. Doğrulama bekleniyorsa 503 yanıtı alınır. Bağlantı DNS veya TLS aşamasında kesiliyorsa doğrudan mağaza adresini kullanın.
- Portal sunucusu mağaza adresi için IPv4 yanıtı alamadığında TXT sahipliği, etkin alan adı, proje ve yayın kimliği doğrulanmışsa Cloudflare DNS üzerinden aynı mağaza adını tekrar sorgular. Kayıt çelişkisi, özel IP, sertifika hatası veya paket uyuşmazlığı varsa etkinleştirme yapılmaz.
### Yeni mağazada otomatik DNS

#### Spaceship DNS ile www bağlantısı

Uygulama sahibi, Cloudflare Pages bağlantısını bir kez kurar. Kullanıcı Yetkileri → Web erişimi → Alan adı kurulumu → Spaceship hesabını bağla bölümünde yalnız `dnsrecords:read` ve `dnsrecords:write` izinli ayrı anahtar çiftini kaydeder. İsteğe bağlı kontrol alanı ile okuma izni sınanır. Alan boş bırakılırsa anahtarlar ilk kurulumda kontrol edilir. Anahtarlar sunucuda şifrelenir.

Mağaza oluştururken kayıtlı alan adını girin. Spaceship’in standart ad sunucuları kullanılıyorsa Omnigo bağlı hesaptaki kayıtları denetler. Mevcut site, genel kayıt, farklı sahiplik veya belirsiz yanıt algılanırsa kurulumu durdurur. Yalnız boş `www` CNAME ve `_omnigo.www` TXT kayıtları eklenir. DNSSEC, ad sunucuları, kök adres ve e-posta ayarları korunur. Web paneli giriş adresi `https://www.magazaniz.com/admin/login` biçimindedir. Taslak ayrıca yayımlanır.

Bağlantı hatasında Alan adı kurulumu bölümünden yeniden deneyin. Bağlantıyı kaldırmak mevcut DNS kayıtlarını silmez. Anahtarı iptal etmek için Spaceship API ayarlarını kullanın.

#### Cloudflare DNS ile kurulum

1. Uygulama sahibi Web erişimi → Alan adı kurulumu → DNS hesabını bağla bölümünde aynı Cloudflare hesabına ait ayrı bir yıllık belirteç tanımlar. Bu belirtece yalnız Omnigo Global hesabındaki alanlar için Zone Read ve DNS Edit verilir. Şifreli saklanan belirteçler tarayıcıya geri gönderilmez. Bağlantı ayarları tüm yeni mağazalarda ortaktır.
2. Mağaza Kurulumu → Firma bilgileri → Web mağazası alanına örneğin `ornek.com.tr` veya `www.ornek.com.tr` yazın. Boş bırakıldığında web sitesi kurulmaz. Oluşturduktan sonra ana web kullanıcı adını ve ilk şifreyi güvenli bir yerde saklayın. İlk şifre yalnız bu adımda kopyalanabilir. Yenilemek için Web kullanıcıları bölümünü kullanın.
3. Omnigo önce www adresini denetler. Mevcut site, farklı sahiplik kaydı veya alanı kapsayan genel DNS kaydı olduğunda işlemi durdurur. Çakışmayı inceleyip giderdikten sonra Alan adı kurulumu bölümünden yeniden deneyin.
4. Alan adı Cloudflare’da etkin değilse ekrandaki ad sunucularını alan adı kayıt firmasına girmeniz gerekir. Önce mevcut site, posta ve diğer alan adı kayıtlarını, DNSSEC durumunu kontrol edin. Eksik kayıtları güvenli şekilde taşıyın. Ad sunucularını değiştirmek bütün alanın trafiğini etkiler. Omnigo kendiliğinden kayıt firması ayarlarını değiştirmez.
5. Alan adı etkinleşince paket yayımlanır. Omnigo yalnız boş www ve _omnigo.www kayıtlarını ekler, sertifika ve paket doğrulamasıyla paneli bağlar. Müşteriyle paylaşılacak adres `https://www.ornek.com.tr/admin/login` biçimindedir. Kök alan yönlendirmesi ve müşteriye açık taslağın yayımlanması ayrı işlemlerdir.
6. Kurulumu durdurma seçeneği Cloudflare’daki alanı, oluşturulan kayıtları ve projeyi silmez. Belirteçleri süreleri dolmadan yenileyin. DNS bağlantısını kaldırmak Pages erişimini etkilemez. Pages hesabını kaldırmak iki belirteci de Omnigo’dan kaldırır.

- Deneme için php test/pages.php ../../../php src PAKET_DIZINI PAKET_DIZINI/website-pages-assets.json GECICI_DIZIN/deneme ve node test/worker-check.cjs GECICI_DIZIN/deneme panel.b64 çalıştırın. Sahte taşıyıcı yalnız CLI testinde kullanılır. Gerçek Cloudflare hesabı veya DNS değişikliği gerekmez.
- [Cloudflare Pages belirteç ayarı](https://developers.cloudflare.com/pages/how-to/use-direct-upload-with-continuous-integration/) · [Yayın API’si](https://developers.cloudflare.com/api/pages/deployments/methods/create/) · [Özel alan adları](https://developers.cloudflare.com/pages/configuration/custom-domains/)
