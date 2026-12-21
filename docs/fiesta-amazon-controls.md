# Fiesta Amazon Türkiye gönderim rolü

Başvuru durumu **doğrulama bekliyor**. Bu kayıt kurumun uygunluk beyanı değildir. İlgili belgelerde gerçek sipariş, adres veya kimlik bilgisi paylaşmayın.

## Ağ erişimi

22.12.2026 tarihli salt okunur üretim kontrolünde 0.9.913 sürümü, yerel veritabanı bağlantısı, özel uygulama dizininde web erişimini reddeden kural ve web kökünde dizin listeleme yasağı ile HSTS yapılandırması görüldü. Dinleme arayüzleri, güvenlik duvarı ve yönetim servislerinin fiilî erişimi için barındırma sağlayıcısından tarihli, hassas bilgileri kapatılmış kural özeti alın. Veritabanına yerel bağlantı kurulması, başka bağlantıların engellendiğini kanıtlamaz.

## Cihaz erişimi

Fiesta sorumlusu yetkili cihazların yönetim kapsamını, kişisel cihaz erişim kuralını ve taşınabilir ortama kopyalama kısıtını belgelemeli. Yönetilen cihazla başarılı erişim ve yönetilmeyen cihazla engellenmiş erişim için sentetik veri kullanılan tarihli kayıtları karşılaştırın. Bir cihazın bildirim hizmetine kaydolmasını kurumsal yönetim kanıtı saymayın.

## Olay müdahalesi

[Planı](fiesta-amazon-incident.md) sorumlulara onaylatın. Tatbikat kaydına gerçek bildirim göndermeden hazırlanan ilk yanıtın süresini, erişim sınırlandırmasını ve geri dönüş sonucunu ekleyin.

## Bulguların takibi

[Düzeltme kayıt aracını](../tools/audit/fiesta-remediation.md) mevcut yetkili değerlendirme kayıtlarıyla çalıştırın. Tarihli değerlendirme raporlarını kayıtlarla karşılaştırın. Cevapsız veya gecikmiş bulguları ve doğrulamayı yapan kişiyi ayrıca inceleyin.

## Yazılım düzeltmeleri

Geliştirme veya üretim sırasında bildirilen her doğrulanmış soruna sorumlu ve son tarih atayın. Düzeltmeye değişiklik kimliği, ilgili işlevin önceki hatayı kapsayan testi ve bağımsız kontrol kaydını bağlayın. Üretimde sürümü ve sonucu doğrulayın. Başarısız kontrolde kaydı yeniden açın. Kurumun bu süreci kullandığına ilişkin gerçek örnek ve onay olmadan uygulandığını beyan etmeyin.

## Son kontrol

Fiesta adına yetkili kişi tüm cevapların güncelliğini doğrulamalı. Özellikle saklama süresini teslimat kaydı sayısından çıkarmayın. Canlı kontrolde süreyi doğrulayacak teslim edilmiş kayıt yoktu. Amazon onayından sonra uygulamanın rolünü ve satıcı yetkilendirmesini doğrulayın. Fiesta için rapor oluşturma, tamamlanma ve belge erişimi sonuçlarını ayrı kaydedin. İndirme bağlantısını veya rapor içeriğini günlüğe yazmayın.

[Amazon güvenlik rehberi](https://developer-docs.amazon/sp-api/lang-en_US/docs/guidance-to-address-key-security-controls-in-sp-api-integration) · [Amazon sipariş raporları](https://developer-docs.amazon/sp-api/docs/report-type-values-order)
