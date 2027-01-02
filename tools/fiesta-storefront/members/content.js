import {escapeWebsite as esc} from './website-format.js';
import {siteLink} from './panel-navigation.js';

const help=new Map([
 ['Ürünler','Ürün adı, kodu veya barkodla arayın. Fiyatları ve Ana Depo stoklarını karşılaştırın.'],
 ['Detaylı Ürün Sıralama','Ürünleri ada, koda veya fiyata göre sıralayın.'],
 ['Eksik Ürün Bilgileri Tespiti','Kod, görsel, kategori, marka, fiyat ve teknik bilgi eksiklerini inceleyin.'],
 ['Varyantlar','Bir ürünün farklı seçeneklerini birbirine bağlayın.'],
 ['Ürün Özellikleri','Karşılaştırma tablosunda gösterilen teknik bilgileri düzenleyin.'],
 ['Ürün Özel Alanları','Ürün kartına ek bilgi alanları tanımlayın.'],
 ['Ürün Özelleştirme','Siparişte müşterinin belirleyebileceği ürün seçeneklerini düzenleyin.'],
 ['Ölçü Şablonları','Ölçüye göre satılan ürünlerin hesaplama ayarlarını yönetin.'],
 ['Ürün Yorumları','Müşteri yorumlarını inceleyip yayın durumlarını düzenleyin.'],
 ['Ürün Videoları','Ürün sayfalarında yer alan videoları yönetin.'],
 ['Kategoriler','Kategorileri ve alt kategorileri görselleriyle birlikte düzenleyin.'],
 ['Markalar','Marka adlarını, açıklamalarını ve görsellerini güncelleyin.'],
 ['Ürün Kataloğu','Vitrinde gösterilecek ürün kartlarını düzenleyin.'],
 ['Kombinler','Birlikte kullanılabilen ürünleri gruplayın.'],
 ['Dosya Kütüphanesi','Mağazanızın dosyalarına ve bağlantılarına erişin.'],
 ['Ürün Excel İşlemleri','Ürün bilgilerini Excel tablosu üzerinden inceleyin ve aktarın.'],
 ['Excel İşlemleri','Seçtiğiniz veri grubunu Excel ile aktarın.'],
 ['Ürün XML İşlemleri','Ürün bilgilerini XML biçiminde hazırlayın.'],
 ['Toplu Ürün Güncelleme','Birden fazla ürün kartına aynı değişikliği uygulayın.'],
 ['Toplu Ürün Görseli Yükleme','Ürün görsellerini ilgili ürün kartlarıyla eşleştirin.'],
 ['Toplu Kategori Görseli Yükleme','Birden fazla kategoriye görsel ekleyin.'],
 ['Toplu Marka Görseli Yükleme','Marka görsellerini bir arada yükleyin.'],
 ['Kurumsal Sayfalar','Mağazanızın tanıtım ve bilgilendirme sayfalarını düzenleyin.'],
 ['Yardım / SSS Yönetimi','Sık sorulan sorular ile yanıtlarını düzenleyin.'],
 ['301 Yönlendirmeler','Eski bağlantıların açacağı yeni adresleri belirleyin.'],
 ['Blog Yazıları','Yazıların içeriğini ve yayın durumunu düzenleyin.'],
 ['Blog Kategorileri','Yazılarınızı konu başlıklarına göre gruplandırın.']
]);

export function contentCard(item,icon){
 const description=help.get(item.title);
 const copy='<b>'+esc(item.title)+'</b><small>'+esc(description||'')+'</small>';
 if(!item.href)return '<div aria-disabled="true">'+copy+'</div>';
 return '<a class="fa-content-link" href="'+esc(siteLink(item.href))+'">'+icon+copy+'<span aria-hidden="true">›</span></a>';
}

export function contentAudit(rows,site){
 const info=new Map((site.shop.products||[]).map(p=>[p.key,p]));
 const brands=new Map(site.shop.brands.map(b=>[b.id,b.name]));
 for(const {item,issues} of rows){
  const brand=item.brandId||info.get(item.key)?.brandId;
  const title=String(item.title||'').trim().toLocaleUpperCase('tr').replace(/^[A-Z]{0,5}\d{4,}\s*[-–—]\s*/,'');
  if(!brands.has(brand)&&![...brands.values()].some(n=>title.startsWith(n.toLocaleUpperCase('tr')+' ')))issues.push('Marka yok');
  if(!String(item.specifications||'').split('\n').some(l=>/^[^:]+:\s*\S/.test(l)))issues.push('Teknik bilgi yok');
 }
 return rows;
}


