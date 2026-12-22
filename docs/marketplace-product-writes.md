# Ürün kartından pazaryeri stok ve fiyat gönderimi

Tek giriş noktası **Ürünler → ürüne çift tıklama → Fiyat / Stok** ekranıdır. Ayrı Pazaryeri Stokları menüsü ve o sayfanın ayar kartları kaldırılmıştır. Kayıtlı eski bağlantılar Ürünler sayfasına yönlenir. Mevcut stok modeli, pazaryeri bağlantıları ve kullanıcı izinleri değiştirilmez. Ürün kartı düzenlemesi yalnız Omnigo yöneticilerine açıktır.

Her değişiklik yalnız açıkça onaylanan mağaza, ilan ve alan için kalıcı kuyruğa alınır. Gönderimden önce güncel kimlik ve kaynak stok tekrar okunur. Sonuç takip numarası ve pazaryerinden yeniden okumayla doğrulanır. Zaman aşımından sonra belirsiz bir yazma körlemesine tekrarlanmaz. Alış fiyatı maliyettir; pazaryerine satış fiyatı olarak gönderilmez.

## PttAVM

- Kaynak `barkod`, `urunId`, `urunKodu` ve `shopId` birlikte doğrulanır. GTIN veya yerel ürün adı gönderim barkodu yerine kullanılmaz.
- `POST /api/v1/products/stock-prices` isteğinde yalnız `barcode` ve değişen `quantity` veya KDV dahil `priceWithVAT` alanı gönderilir. Aktivasyon, KDV oranı, indirim ve kargo bilgileri gönderilmez.
- Stok 0–9999; satış fiyatı 1 TL üzerindedir. Varyantlı ana ürün toplamı tek ilan gibi değiştirilmez.
- Takip sonucu `POST /api/v1/products/tracking-result/{trackingId}` üzerinden doğrulanır. Aynı başarılı değer için 5 dakika içinde yeni istek açılmaz.

Kaynaklar: [Fiyat/Stok](https://developers.pttavm.com/tr/listeleme-entegrasyonu/fiyat-stok-guncelle), [Takip sonucu](https://developers.pttavm.com/tr/listeleme-entegrasyonu/fiyat-stok-guencelleme-kontrolu).

## Koçtaş / Mirakl

- Sabit Koçtaş sunucusu ve kayıtlı `shop_id` kullanılır; hesap, teklif kimliği, SKU ve TRY para birimi doğrulanır.
- Stok, STO01 stok CSV servisine; fiyat, PRI01 fiyat CSV servisine gider. OF24 tüm ilanı değiştirebildiği için kullanılmaz.
- Kargo, teslim süresi, lojistik sınıfı, açıklama ve diğer ilan alanları yeniden yazılmaz. Ayrı depo adetleri ile çoklu kanal/dönem/kademeli fiyatlar güvenle korunamıyorsa işlem açık bir hata ile durur.
- Yalnız `SHOP_NOT_OPEN` ve/veya `ZERO_QUANTITY` nedeniyle kapalı ilanlarda stok/fiyat yazılabilir; gerçek `active` bilgisi değiştirilmez. Başka veya bilinmeyen bir kapanma nedeni gönderime açılmaz. Güncelleme mağazayı açmaz.
- Basit tek fiyat düzeninde kampanya tarihleri ve fiyat yapısı korunur. Gönderilen satış fiyatı güncel kampanyaya veya temel fiyata uygulanır. Takip sonucu satır hataları ve mağaza kimliğiyle kontrol edilir.

Kaynaklar: [STO01](https://developer.mirakl.com/content/product/mmp/rest/seller/openapi3/offers/sto01), [PRI01](https://developer.mirakl.com/content/product/mmp/rest/seller/openapi3/offers/pri01).

## İdefix

İdefix'in ilettiği bilgiye göre mevcut Entegra bağlantısı aktifken aynı API bilgileriyle eş zamanlı Omnigo işlemi yapılamaz. Bu nedenle başarılı bir GET yanıtı yazma izni kabul edilmez. Vizyona dahil mevcut canlı bağlantılar değiştirilmez; yeni anahtar üretilmez.

Gönderim adaptörü, ayrı Stage kimlik bilgileriyle `https://ide-pimapi.idefiks.net/api/connector` adresinde test edilebilir. Fiesta Ankastre (3168) yalnız Omnigo kullanır. Şifreli gönderim kararında `platform.writer=omnigo_only` seçildiğinde paralel entegrasyon onayı ve referansı aranmaz. Bu karar satıcıya, API anahtarına, etkin yöneticiye, bağlantı sürümüne ve başarılı Stage işlem sonucuna bağlıdır. İlan için ayrı doğrulama gerekir. Eski kararlar otomatik dönüştürülmez.

Envanter `inventory/list` üzerinden barkod ve SKU birlikte doğrulanarak okunur. `inventory-upload` yalnız değişen fiyat veya stok alanını gönderir; `inventory-result` satır sonucu ayrıca doğrulanır. Stage ve canlı sunucuları birbirine yönlendirilmez.

Kaynaklar: [Gönderim](https://developer.idefix.com/api/urun-entegrasyonu/stok-ve-fiyat-gonderim), [Sonuç](https://developer.idefix.com/api/urun-entegrasyonu/stok-ve-fiyat-durum-sorgulama).
