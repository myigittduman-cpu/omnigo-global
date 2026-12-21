# Harici anahtar sağlayıcısı ve arşiv uyumu

Teslimat şifreleme, pazaryeri bağlantı kasası ve zamanlanmış yedekleme aynı kök anahtarın dosya üzerinden sağlanmasını destekler. Bu seçenek harici hizmeti kurmaz ve tek başına KMS kullanımını kanıtlamaz.

1. Sağlayıcının yetkili aracısı mevcut 32 baytlık ikili anahtarı yalnız uygulama hesabının okuyabildiği salt okunur bir dosya olarak mevcut php/storage/backup.key konumunda sunsun. Anahtarı metne dönüştürmeyin. Eski arşivlerin geri yüklenebilirliğini koruyun. Özel bir bağlantı anahtarı yolu varsa aynı anahtarı kullandığını doğrulamadan bu seçeneği açmayın.
2. Güvenilir asıl anahtarın SHA-256 özetini 64 küçük onaltılık karakter olarak OMNIGO_STORAGE_KEY_SHA256 işlem ortamında tanımlayın. PHP-FPM, CLI ve tüm işçilere aynı değer aktarılmalı. HTTP başlıkları veya yalnız FastCGI istek parametreleri kullanılmaz. Anahtarın kendisini bu değişkene koymayın.
3. İzole bir ortamda eski teslimatın okunmasını, yeni kaydın arşivden geri yüklenmesini ve sağlayıcı kesintisinde yeni anahtar üretilmediğini doğrulayın. php php/tests/storage-key.php sentetik örnekleri çalıştırır. Sağlayıcı tarafı erişim kayıtlarını ve kurtarma yetkisini ayrıca doğrulayın.

Değişken tanımsızsa mevcut dosya düzeni korunur. Tanımlıysa farklı anahtar veya geçersiz özet okumayı ve yazmayı durdurur. Yedek işçisi dosya yoksa yeni anahtar üretmez. Sorunda aynı anahtarın erişimini geri getirin. Parmak izi değişikliği anahtar geçişi sağlamaz. Eski arşivlerin açıkça verilen kurtarma anahtarıyla doğrulanması bu ayardan bağımsızdır. Diğer dosya okuyucuları aynı bağlama noktasına bağlı kalır ve kendi başlarına bu özet kontrolünü yapmaz.

## AWS KMS ile mevcut veriyi koruyarak geçiş

AWS hesabında ücret ve veri işleme yetkisi onaylandıktan sonra kurumun seçtiği bölgede tools/operations/omnigo-storage-kms.json CloudFormation şablonu kullanılır. Mevcut iki ayrı rol gerekir. Uygulama rolüne bağlamla sınırlandırılmış kms:Decrypt, geçiş rolüne aynı bağlamda kms:Encrypt ve kms:Decrypt verilir. Hesaptaki diğer IAM politikaları ayrıca kontrol edilmelidir. Şablon silinirse anahtar korunur ve ücret işlemeye devam edebilir.

1. Eski yedek ve kurtarma kopyasını bağımsız olarak doğrulayın. Güncel composer.lock ile php içinde composer install --no-dev --no-scripts --no-plugins çalıştırın. Web ve işçiler için PHP sürümü ve bağımlılıkları kontrol edin. Sağlayıcı kapalıyken anahtar dosyası kullanılır.
2. AWS SDK standart kimlik zincirine kısa ömürlü rol kimliği sağlayın. İşlem ortamında OMNIGO_KMS_KEY_ARN tam anahtar ARN değeri ve OMNIGO_STORAGE_KEY_SHA256 güvenilir parmak izi bulunmalı. Kod, günlük veya teslim notunda anahtar, parmak izi ve kimlik bilgisi tutmayın. Yalnızca tüm ilgili servislerin aynı anahtarı kullandığı doğrulanınca devam edin.
3. OMNIGO_STORAGE_PROVIDER henüz tanımlanmadan geçiş rolüyle php php/bin/prepare-aws-storage-key.php --prepare çalıştırılır. Mevcut 32 baytlık anahtar, şifrelenmek üzere TLS üzerinden AWS KMS hizmetine gider. Sipariş ve adres verisi gönderilmez. Oluşan backup.key.kms yeniden çözülerek asıl anahtarla karşılaştırılır. Komut dosyanın üzerine yazmaz. Başarısız olursa durun.
4. Uygulama rolüyle --verify çalıştırın. Önce izole kopyada OMNIGO_STORAGE_PROVIDER=aws-kms ile php php/bin/storage-key-readiness.php sonucunun kms_decrypt_verified olmasını bekleyin. CLI, PHP-FPM ve her işçinin aynı sağlayıcıyı kullanması gerekir. Ayrı anahtar yolları için ayrı doğrulama olmadan geçiş yapmayın. Arşiv geri okuma, mevcut sipariş, oturum, e-posta ve yedek kontrollerini doğrulayın.
5. Gerçek anahtarı ve şifrelenmiş kopyayı değiştirmeden kesintisiz geçişi doğrulayın. Zarf dosyasının korumalı yedeğini saklayın. Aktif KMS yolunda arızada otomatik yerel anahtar kullanımı yoktur. Hata halinde yayını durdurun, eski doğrulanmış yapılandırmaya kontrollü dönün. Eski anahtarın düz dosyası etkin sunucuda kaldıkça tam anahtar izolasyonu sağlanmış sayılmaz. Arşiv kurtarma kopyasını koruyun.

Her PHP isteğinde ilk kullanımda çözümleme olur. Uzun çalışan süreçte aynı kaynak için bellek süresi en fazla 60 saniyedir. Maliyet için gerçek istek sayısını izleyin. Geçiş KMS anahtar rotasyonunu veya kayıt silmeyi başlatmaz.
