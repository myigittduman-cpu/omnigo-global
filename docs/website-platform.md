# Bağımsız müşteri siteleri ve bakım

E-Ticaret Sitesi alanı uygun müşterilerde boş proje listesi açar. Yeni proje mağaza adı, iletişim, ürün, stok kartı veya görsel kopyalamaz. Her müşteri en fazla 20 proje, projede 100 bağımsız ürün, 40 kategori, 16 sayfa ve 24 menü bağlantısı oluşturabilir. Proje görselleri proje içinde tutulur; tek yükleme 5 MB, hazırlanmış görsel 1 MB ve proje alanı 20 MB ile sınırlıdır.

Yazı tipi, 10–72 piksel boyut, vurgu, renk, hizalama ve liste biçimleri HTML yerine doğrulanan paragraflar/metin parçaları olarak saklanır. Yapıştırma düz metindir. Biçimler yeniden sıralanan ürün, sayfa ve menü satırıyla birlikte taşınır. Anlık önizleme ve ziyaretçi yayını aynı görüntüleyiciyi kullanır.

Taslak ve yayımlanmış içerik ayrıdır. Yayımla güncel kaydedilmiş sürümün görüntüsünü alır; sonraki taslak değişiklikleri yeniden yayımlanana kadar ziyaretçilere yansımaz. Yayından kaldırıldığında anonim veri ve görseller açılmaz. Web yönetimi yalnız tanımlı mağazalarda ve belirlenen Omnigo Global yönetici hesabında açılır. Fiesta müşteri hesabı kendi portalını kullanır. Sunucu ayarları OMNIGO_WEBSITE_MANAGEMENT, OMNIGO_WEBSITE_ENROLLED_COMPANIES, OMNIGO_WEBSITE_OPERATOR_ID ve OMNIGO_WEBSITE_STOCK_PROJECTS üzerinden veya bunlar tanımlı değilse public dizini dışındaki storage/website-management.json dosyasındaki enabled, companies, operator ve stockProjects metin alanlarıyla okunur. Fiesta için mağaza listesi 4 olur. Yönetim açıkken dahi taslak proje ziyaretçilere açılmaz.

Mevcut yayın adresi Omnigo içindeki `/website.html?site=…` adresidir. Bağımsız yayın paketi yalnız ziyaretçi dosyalarını ve yayımlanan içeriği içerir; portal kodu, oturum, müşteri kimliği ve alan adı doğrulama anahtarı içermez. Özel alan adı kaydı ve TXT sahiplik kontrolü hazırlanmıştır. **Alan adına özel barındırma/vhost, DNS yönlendirmesi ve HTTPS kurulumu henüz otomatikleştirilmemiştir.** Portalın izinli sunucu adları genişletilmez; ayrı ziyaretçi barındırması hazırlanıp doğrulanmadan müşteriye yönlendirme hedefi verilmez. Gerçek ödeme, sepet/sipariş oluşturma ve stok rezervasyonu bu bağımsız katalog/yayın sürümünün parçası değildir.

Yeni tablolar `WebsiteSchema::install` ile yalnız yetkili kurulumda oluşturulur. İstek sırasında şema değişmez. `website_projects` ve `website_media` şifreli yedeğe dahildir; site projesi kurulmadan geri yükleme hedefinde de bu şema hazırlanmalıdır.

Bir mağazanın müşterilerine ortak web yönetimi açılacaksa mağaza kimliği hem açık mağazalar listesinde hem OMNIGO_WEBSITE_CUSTOMER_COMPANIES değişkeninde (veya özel ayar dosyasındaki customerCompanies alanında) yer alır. Müşteri oturumu yalnız hesabına bağlı mağazayı yönetebilir. Omnigo yöneticisinin atanmış erişimi ve eski site pilotunun yönetici sınırı korunur.

## Bakım ve Sistem Sağlığı

Omnigo yöneticileri Ayarlar içinden bakım tablosunu açabilir ve satırdaki işlem penceresinden izinli görevleri kuyruğa ekleyebilir. Müşteri hesabı API üzerinden de bu veriyi alamaz. Kontroller son doğrulanmış yedeğin yaşını (36 saat), kurtarma provasının yaşını (45 gün), hatalı veya geciken aktarımları, başarısız stok komutlarını, sunucu disk bölümünü ve bakım denetiminin son çalışmasını gösterir. Kapasite göstergesi sunucunun disk bölümünü ölçer.

Arka plan işlem durumu satırda ve işlem penceresinde izlenir. Yedek görevi mevcut şifreli yedekleyiciyi çalıştırır. Arşiv doğrulaması son yedeğin ve içindeki dosyaların bütünlüğünü denetler. Ayrı test veritabanındaki geri yükleme provasının kaydı bağımsız kalır. Aktarım ve stok fiyat denetimleri kayıtları yeniden okur. Disk ölçümü ve bakım denetimi de aynı kuyruktan çalışır. Kuyruk bekleyen bir işlemin yinelenmesini engeller ve son sonucu saklar.

`php/bin/system-health-worker.php` 15 dakikada bir özel durum dosyası üretir; çakışan çalışmayı dosya kilidi önler. Ana posta işçisi de bu durumu izler; bakım işçisi durursa eski kalp atışını tespit edebilir. Kritik olay açıldığında `admin@omnigoglobal.com` adresine bir şifreli kuyruk iletisi hazırlanır. Aynı olay yeniden iletilmez. Gerçekten gönderilmiş uyarı sağlıklı duruma döndüğünde bir toparlanma iletisi hazırlanır. Gönderimden önce olayın güncelliği tekrar kontrol edilir. SMTP hatalarında mevcut posta kuyruğunun sınırlı üstel geri beklemesi kullanılır.

Bakım kontrolü dosya silmez, otomatik güncelleme kurmaz, pazaryerine stok/fiyat göndermez, mağaza ayarı/yetki değiştirmez ve üretime geri yükleme yapmaz. Sunucu dışı yedek kopyası, özel alan adı SSL denetimi ve gerçek aylık izole geri yükleme denemesi ayrı işlemlerdir; yapılmadan sağlıklı gösterilmez.
