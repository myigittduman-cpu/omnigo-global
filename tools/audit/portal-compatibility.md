# Portal uyumluluk profili

Bu araç yalnızca mevcut canlı davranışı yeniden üretir. Dağıtım yapmaz. Yerel public dosyalarını değiştirmez. Bağlantı ekranında bölüm seçimi ve ayrı ödeme/muhasebe kartları yerel geliştirmede kalır. Canlı tek kartın kullandığı commerce-health-card.js dosyası ayrıca doğrulanır. Yerel sürümü bu profille birlikte kullanmayın. Çevirilerde canlı teslimat metinleri korunur ve aylık sipariş etiketi eklenmez.

- `node tools/audit/portal-compatibility.mjs` yerel LF kaynaklarından dört çıktıyı bellekte oluşturur. JSON içindeki satır numaraları birden başlar. Değişiklikler sondan uygulanır. Kaynak veya çıktı SHA-256 değeri uyuşmazsa işlem durur.
- `node tools/audit/portal-compatibility.mjs --live` iki alan adında dört dosya ile kart bağımlılığını oturumsuz GET kullanarak karşılaştırır. Uyuşmazlıkta paketlemeyi durdurun ve davranış farkını inceleyin. Özeti otomatik yenilemeyin.
- `node tools/audit/portal-compatibility.mjs --emit reporting.js` yalnız seçilen çıktıyı stdout üzerinden UTF-8 verir. Diğer adlar connection-health.js, locales/catalog.js ve locales/management-clarity.js. Paketleyicide Node execFileSync ile Buffer olarak okuyun. Windows PowerShell metin yönlendirmesi kodlamayı değiştirebilir. Kaynakların üzerine yazmayın.

Uyumlu bir paket için doğrulanmış canlı kart bağımlılığını koruyun. Bu dört çıktı tek başına tam bir portal paketi oluşturmaz. Normal dağıtım araçları bu profili kendiliğinden uygulamaz.
