# Geçici kurulum mağazaları

Alan adı ve site kurulumunu sınayan otomatik araçlarda ilk mağaza kaydı için `Omnigo <işlem> Test <kod>` kalıbı ayrılmıştır. İşlem bölümünde İngilizce harfler, rakamlar, kısa çizgi ve sözcükler arasında tek boşluk kullanılır. Kod, altı rastgele baytın 12 karakterlik onaltılık gösterimidir. Örneğin `Omnigo Minute DNS Test 012345abcdef` bu kapsamdadır. Yeni bir araç eklerken ilk kayıttan önce adı `PortalCompanies::isProbe` ile doğrulayın. Temizlik tamamlanana kadar adı değiştirmeyin.

Gerçek müşteri oluşturma ve yeniden adlandırma işlemlerinde bu kalıp reddedilir. Yalnızca web sitesi kullanan, henüz kullanıcısı veya pazaryeri bağlantısı bulunmayan gerçek mağazalar ve adında “Test” geçen diğer müşteriler görünür kalır.

## Ekran ve rapor geliştirme

- Kullanıcının erişebildiği mağazaları `PortalCompanies::forUser` ile alın. Seçili mağaza için kayıt okumadan önce `Security::company` üzerinden yetki ve görünürlük kontrolü yapın.
- Tüm mağazaları karşılaştıran raporlarda, dışa aktarmalarda ve kontrol betiklerinde `PortalCompanies::all` kullanın. Birleşik sorgularda `visible` veya `related` koşulunu sayma, toplama ve sayfalamadan önce uygulayın. Mağazaya bağlı olmayan yönetici kayıtlarını koruyun.
- Kurulum, temizleme, yedekleme ve teknik denetim kayıtları korunur. Filtre veri silmez. Yeni kontrol senaryolarını `php/tests/portal-companies.php` ve ilgili HTTP testleriyle doğrulayın.
