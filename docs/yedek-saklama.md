# Omnigo portal yedekleri

## Günlük kontrol

Windows’ta **Omnigo Portal Yedek Kopyasi** görevi oturum açıldığında, saatlik telafi zamanında ve her sabah 07.30’da çalışır. Bilgisayarın internete bağlı olması ve ilgili Windows oturumunun açık kalması gerekir. Bilgisayar kapalıyken kopyalama ve temizleme bekler. Bu süre uzarsa sunucu kotasını kontrol edin.

- Son kontrolün sonucunu `data/recovery/Yedek-durumu.txt` dosyasında görebilirsiniz.
- Görev Zamanlayıcı’dan görevi seçip **Çalıştır** ile bir sonraki kontrolü beklemeden başlatabilirsiniz. Uzun süren aktarımı kesmeyin.
- Sunucuda ve bilgisayarda tarih sırasıyla en yeni yedi tam portal yedeği korunur. Bilgisayarda yedi adedi aşan kopyalar harici diske aktarılıp doğrulanana kadar bekletilir. Harici arşivler otomatik silinmez.
- **Omnigo Harici Disk Yedek Arsivi** görevi tanımlı harici disk takılıysa yerel arşivleri ve kurtarma bilgilerini `Omnigo-Yedekleri` klasörüne kopyalar. Diskin sürücü harfi değişebilir. Görev disk kimliğini denetler. `data/recovery/external-archive-task.log` içinde `waiting_for_disk` ve görev sonucu 2 diskin beklendiğini gösterir. Disk takıldığında görev beş dakika içinde yeniden dener.
- Harici kopyanın tamamlandığını `data/recovery/external-sync.json` içindeki `verified` sayısı ve `failures` listesinden kontrol edin. Arşivler şifrelidir. Geri yükleme için ilgili Windows hesabına bağlı kurtarma anahtarını ve her arşivin `.transport.json` dosyasını koruyun.

## Doğrulama ve kesintiler

1. Araç cPanel’den şifreli parçaları alır ve her parçayı SHA-256 ile karşılaştırır. Yarım kalmış indirmede sağlam parçalar tekrar kullanılabilir.
2. Bilgisayarda boyut, tüm arşivin SHA-256 değeri, şifreli içeriğin açılabilmesi, tablo satırları, belge sayısı ve dosya bütünlüğü kontrol edilir. Eksik veya değişmiş kopya sunucudan kaldırılmaz.
3. Temizleme öncesi korunan yedi setin tamlığı ve güncel yedek kaydı kontrol edilir. Her eski setin yerel kopyası tekrar okunur. Önce yalnızca o sete ait aktarım parçaları kaldırılır. Envanter ve bilgisayardaki kopya tekrar kontrol edilince özgün arşiv kaldırılır.
4. `retention-pending.json` kesilen temizlemenin hangi sette durduğunu gösterir. `retention-history.jsonl` tamamlanan temizlemeleri, `last-error.json` ise varsa son hatayı gösterir. Bu kayıtları elle değiştirmeyin.
5. Harici disk görevi sunucu göreviyle aynı anda temizlik yapmaz. Bilgisayardaki en yeni yedi arşivin listesi sunucunun son başarılı kaydıyla eşleşmelidir. Eski kopyaların bilgisayardaki ve harici diskteki verileri tekrar okunur. Dosya boyutu, SHA-256, kurtarma bilgileri ve hedef disk kimliği doğrulanır. Disk yoksa veya doğrulama başarısızsa bilgisayardaki ilgili arşiv korunur.
6. Bilgisayardaki son temizleme sonucu `local-retention.json`, yarım kalan işlem `local-retention-pending.json`, tamamlanan işlemler `local-retention-history.jsonl` içindedir. Her üç kayıt `data/recovery` dizininde tutulur. Harici disk tekrar bağlandığında yarım kalan set yeniden doğrulanır.
7. Yerel veriler, yedek dizinleri veya şifreler GitHub’a yüklenmez. GitHub’da yalnızca program kodu ve belgeler saklanır.

## Bakım

Uygulamanın ana dizininde `node tools/backup/retention.mjs --audit` sunucudaki yedek sayılarını okur. `node tools/backup/pull.mjs` kopyaları doğrular ve sunucudaki dosyaları korur. Planlı görev `--apply` seçeneğiyle çalışır. Mevcut iki görevin kurulu olduğu bilgisayarda `tools/backup/install-task.ps1 -RepairExisting` gizli başlatıcıları yeniler ve mevcut zamanlamaları korur.

Yeni bir veritabanı tablosu eklendikten sonra arşiv kontrolü durursa uygulamanın güncel, gözden geçirilmiş PHP doğrulama kodunu kullanın. Araç önce varsa `tools/backup/data/verifier/php` altındaki onaylı sürümü, ardından çalışma kopyasındaki `php` dizinini dener. Doğrulama başarısız olursa sorun giderilene kadar sunucu arşivleri korunur.
