# Portal hesap politikası

Yeni ve değişen parolalar en az 12 karakter, bir noktalama işareti veya simge ve en fazla 128 UTF-8 baytı gerektirir. Değiştirilmemiş eski parolalar kendiliğinden yeni kurala uygun sayılmaz.

## Etkinleştirme öncesi

Yönetici ve müşteri portalı aynı ayarları ve posta hizmetini kullanmalı. Sunucudaki kullanıcı e-postalarının güncel, hesap sahiplerine ait ve erişilebilir olduğu, parola kurtarma bağlantılarının doğru portala gittiği ve posta işçisinin kodları zamanında gönderdiği doğrulanmalıdır. Siteye özel hesaplar ayrı oturum akışındadır. Bu kontroller site oturumlarını kapsamaz.

1. Mevcut AdminMfaSchema ve AccountSettingsSchema tablolarını, admin_mfa özelliğini, şifreli posta kuyruğunu ve kurtarma işlevini kontrol edin. Gerçek müşteri verisi içermeyen ortamda her iki rol için giriş ve kurtarmayı doğrulayın.
2. OMNIGO_REQUIRE_PORTAL_MFA=1 e-posta kodunu portalda iki rol için zorunlu yapar. Sunucuların ve posta işçisinin ayarı aynı olmalıdır. Daha önce kodla doğrulanmamış oturumlar yeniden giriş ister. Posta altyapısı hazır olmadan açmayın.
3. OMNIGO_REQUIRE_PASSWORD_EXPIRY=1, 365 günü dolan veya değişim zamanı doğrulanamayan parolalarda oturum ve giriş erişimini durdurur. Kullanıcı giriş ekranından parola yenileyebilir. İki zorunlu ayar birlikte açıkken değişim tarihi bilinmeyen veya süresi dolan hesaplar doğru parola ve e-posta koduyla giriş yapınca en fazla 10 dakikalık yeni bir yenileme oturumu alır. Bu oturumda yalnızca kendi oturum bilgileri, parola yenileme ve çıkış açıktır. Yenileme sonrasında yeniden giriş gerekir. Kayıp geçmişi giriş tarihiyle doldurmayın.
4. Ayarlar varsayılan olarak kapalıdır. Aynı isimlerin küçük harfli, OMNIGO_ öneki olmayan boolean yapılandırma değerleri işlem ortamına göre önceliklidir. İnceleme ortamı gerçek posta göndermez. Etkinleştirme ayrı canlı işletim kararıdır.

## Doğrulama

php/bin/portal-access-readiness.php MySQL üzerinde iki rolü sayısal olarak kontrol eder. Süresi dolan veya tarihi bilinmeyen parolalar yenileme gerektirir. Doğrulanmamış oturumlar tekrar giriş gerektirir. Bu sayılar tek başına etkinleştirmeyi engellemez. Geçersiz e-posta, yönetici yokluğu, eksik tablo ve posta yapılandırması engeldir. Postanın alıcıya ulaştığı ayrıca kontrol edilmelidir.

php/tests/admin-email-mfa.php ve php/tests/admin-mfa-http.mjs sentetik veriler kullanır. Canlı kabulde iki rolde e-posta ulaşımını, oturum açmayı, süre dolmasını, parola yenilemeyi ve mağazalar arası erişim sınırlarını ayrıca doğrulayın. Bu kontroller Amazon tarafından uygunluk onayı anlamına gelmez.
