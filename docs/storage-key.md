# Harici anahtar sağlayıcısı ve arşiv uyumu

Teslimat şifreleme, pazaryeri bağlantı kasası ve zamanlanmış yedekleme aynı kök anahtarın dosya üzerinden sağlanmasını destekler. Bu seçenek harici hizmeti kurmaz ve tek başına KMS kullanımını kanıtlamaz.

1. Sağlayıcının yetkili aracısı mevcut 32 baytlık ikili anahtarı yalnız uygulama hesabının okuyabildiği salt okunur bir dosya olarak mevcut php/storage/backup.key konumunda sunsun. Anahtarı metne dönüştürmeyin. Eski arşivlerin geri yüklenebilirliğini koruyun. Özel bir bağlantı anahtarı yolu varsa aynı anahtarı kullandığını doğrulamadan bu seçeneği açmayın.
2. Güvenilir asıl anahtarın SHA-256 özetini 64 küçük onaltılık karakter olarak OMNIGO_STORAGE_KEY_SHA256 işlem ortamında tanımlayın. PHP-FPM, CLI ve tüm işçilere aynı değer aktarılmalı. HTTP başlıkları veya yalnız FastCGI istek parametreleri kullanılmaz. Anahtarın kendisini bu değişkene koymayın.
3. İzole bir ortamda eski teslimatın okunmasını, yeni kaydın arşivden geri yüklenmesini ve sağlayıcı kesintisinde yeni anahtar üretilmediğini doğrulayın. php php/tests/storage-key.php sentetik örnekleri çalıştırır. Sağlayıcı tarafı erişim kayıtlarını ve kurtarma yetkisini ayrıca doğrulayın.

Değişken tanımsızsa mevcut dosya düzeni korunur. Tanımlıysa farklı anahtar veya geçersiz özet okumayı ve yazmayı durdurur. Yedek işçisi dosya yoksa yeni anahtar üretmez. Sorunda aynı anahtarın erişimini geri getirin. Parmak izi değişikliği anahtar geçişi sağlamaz. Eski arşivlerin açıkça verilen kurtarma anahtarıyla doğrulanması bu ayardan bağımsızdır. Diğer dosya okuyucuları aynı bağlama noktasına bağlı kalır ve kendi başlarına bu özet kontrolünü yapmaz.
