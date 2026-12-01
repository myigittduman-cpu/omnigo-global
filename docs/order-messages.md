# Sipariş Mesajları hazırlık alanı

`orderMessages`, Operasyon grubunda yalnız Omnigo yöneticilerine görünen ayrı bir sayfadır. `inbox` / Pazaryeri Soruları sayfasının kayıtları, yanıtları, sayaçları ve kuyruğu değişmez.

Hepsiburada satıcı panelindeki sağdan açılan **Mesajlarım → Sohbetler → Siparişler** bölümü hedeflenir. Satıcıya Sor `/issues` servisi bu sohbetlerin kaynağı olarak kullanılmaz. Sohbet servisi ve yetkilendirme bilgileri sağlayıcıdan beklenmektedir.

Bu aşamada sayfa seçili mağazanın adını, mevcut Hepsiburada bağlantısının bulunup bulunmadığını, erişim bekleme durumunu ve boş sohbet tablosunu gösterir. Gerçek mesaj sayısı bilinmediği için sıfır sayacı, örnek müşteri konuşması, son aktarım tarihi veya gönderim düğmesi üretilmez. Sayfa harici API çağrısı yapmaz; yeni iş kuyruğu, veritabanı tablosu, kayıtlı yetki veya bağlantı ayarı oluşturmaz.

Servis bilgileri geldiğinde sohbetlerin mağaza ve bağımsız konuşma kimliğiyle ayrılması, yeni mesajların alınması ve yinelenmeyen yanıt gönderimi ayrıca uygulanacaktır. Mevcut Entegra bağlantıları, API anahtarları ve müşteri kullanıcı yetkileri bu hazırlık kapsamında değişmez.
