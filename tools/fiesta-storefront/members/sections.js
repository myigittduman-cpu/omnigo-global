import {escapeWebsite as esc} from './website-format.js';
import {siteLink} from './panel-navigation.js';

// Key on route IDs so catalog items and similarly named tools are never tagged.
const preparing=new Set([
 'desk-servicesmsDraft','desk-serviceopenCampaign','desk-serviceiyzCampaign','desk-servicereviewsLink',
 'desk-servicegaLink','desk-serviceadsLink','desk-servicemetaLink','desk-servicetiktokLink',
 'desk-serviceopenLink','desk-serviceclarityLink','desk-servicesocialLink','desk-servicemailingDraft',
 'desk-servicetelegramLink','desk-serviceconsentLink'
]);
export function serviceBadge(id){
 if(id==='desk-servicecardOffer')return '<em class="og-preparing" data-card-status hidden></em>';
 return preparing.has(id)?'<em class="og-preparing">Hazırlanıyor</em>':'';
}

// Only the card campaign can be switched on here. Read it when visible,
// coalesce lookups and let the saved server revision supersede stale reads.
const offers=new WeakMap();
export async function syncCardStatus(root,session,scope,draft){
 const markers=root.querySelectorAll('[data-card-status]');
 if(!draft&&!markers.length)return;
 let state=offers.get(session);
 if(state?.scope!==scope||(!draft&&state.expires<Date.now())){
  state={scope,expires:Date.now()+30000,revision:-1};
  offers.set(session,state);
 }
 if(!draft&&state.revision<0){
  try{
   state.pending??=session.request('/websites?'+scope+'&desk=servicecardOffer');
   draft=(await state.pending).draft;
  }catch{
   if(offers.get(session)===state&&state.revision<0)offers.delete(session);
   return;
  }
 }
 if(offers.get(session)!==state)return;
 if(draft&&Number.isInteger(draft.revision)&&draft.revision>=state.revision){
  state.revision=draft.revision;
  state.enabled=draft.enabled===true;
  state.expires=Date.now()+30000;
  state.pending=null;
 }
 if(state.revision<0)return;
 for(const marker of markers){
  marker.hidden=state.enabled;
  marker.textContent=state.enabled?'':'Hazırlanıyor';
 }
}

// Each row starts with a heading. Stable route ids keep a hidden tool from moving its neighbours.
const panels={
 '0-0':[
  ['Siparişler',['orders','Siparişleri durumlarına göre izleyin ve ayrıntılarını açın.'],['classic','Siparişleri tabloda süzün, sütunları seçin ve Excel’e aktarın.'],['pending','Ödemesi tamamlanmayan siparişleri inceleyin.']],
  ['Sipariş Oluşturma',['desk-orderEntry','Yeni sipariş için müşteri ve ürün bilgilerini hazırlayın.'],['desk-cartLinks','Seçtiğiniz ürünlerden paylaşılabilir bir sepet oluşturun.']],
  ['Ödemeler',['desk-payments','Mağazanıza ulaşan ödeme bildirimlerini kontrol edin.'],['desk-receivables','Müşterilerinize ait cari ödeme kayıtlarını inceleyin.']]],
 '0-1':[
  ['İadeler',['returns','İptal ve iade kayıtlarını sipariş detaylarıyla inceleyin.'],['desk-returnReasons','İade sırasında seçilebilecek nedenleri düzenleyin.']],
  ['Talepler',['desk-restock','Ürün stoğa geldiğinde haber bekleyenleri görün.'],['desk-requests','Ürün ve fiyat taleplerini takip edin.']],
  ['Sepetler',['desk-openCarts','Alışverişi tamamlanmamış sepetleri inceleyin.']]],
 '0-2':[
  ['Üyeler',['customers','Üye bilgilerini, adresleri ve siparişleri inceleyin.'],['desk-guests','Üyelik açmadan alışveriş yapan müşterileri bulun.'],['desk-blacklist','Ödeme kısıtı uygulanacak kayıtları yönetin.'],['desk-customersSheet','Müşteri kayıtlarını Excel biçiminde alın.']],
  ['Bayilik',['desk-dealers','Bayi kayıtlarını ve üyelik bilgilerini yönetin.'],['desk-dealerGroups','Bayileri satış koşullarına göre gruplandırın.'],['desk-priceTypes','Bayi fiyat tiplerini ve ürüne özel fiyatları düzenleyin.'],['desk-dealerFields','Üye ve bayi kayıtlarına ek alanlar tanımlayın.']],
  ['İletişim',['desk-subscribers','Duyuru almak isteyen e-posta abonelerini görün.'],['desk-servicesmsDraft','SMS sağlayıcısı ve gönderi taslağını hazırlayın.']]],
 '0-3':[
  ['Kampanyalar',['desk-offers','Promosyonların geçerlilik ve indirim koşullarını belirleyin.'],['desk-coupons','Kupon kodlarını ve kullanım sınırlarını yönetin.'],['desk-tracking','Kampanya bağlantılarını izleme kodlarıyla ayırın.']],
  ['Sepet & Ödeme Fırsatları',['desk-checkoutProducts','Ödeme adımında önerilecek ürünleri belirleyin.'],['desk-itemDiscount','Ürüne özel sepet indirimlerini düzenleyin.'],['desk-cartProducts','Sepette gösterilecek ek ürünleri seçin.'],['desk-freeShipping','Ücretsiz kargo için gereken sepet tutarını belirleyin.'],['desk-limits','Satın alma sınırlarını ve kampanya koşullarını ayarlayın.']],
  ['Ödeme İndirimleri',['desk-transferDiscount','Banka transferine özel indirim tanımlayın.'],['desk-pickupDiscount','Mağazadan teslim alacak müşteriler için indirim belirleyin.'],['desk-servicecardOffer','Kartla ödeme kampanyasının koşullarını hazırlayın.']]],
 '0-4':[
  ['Ödeme Kurulumu',['payment','Mağazada kullanılacak ödeme seçeneklerini düzenleyin.'],['desk-servicecardLink','Sanal POS bağlantısının kurulumunu inceleyin.'],['bank','Havale ve EFT için hesap bilgilerini düzenleyin.']]],
 '2-0':[
  ['Anasayfa Tasarımı',['home','Ana sayfa bölümlerini ve gösterim sırasını düzenleyin.'],['desk-dealerHome','Bayilere özel ana sayfa içeriğini hazırlayın.']],
  ['Bileşenler',['desk-slides','Geçişli görselleri ve açacakları bağlantıları yönetin.'],['campaigns','Kampanya görsellerini ve hedef sayfaları belirleyin.'],['desk-video','Ana sayfada gösterilecek video bağlantılarını ekleyin.'],['looks','Görseldeki ürünleri ürün sayfalarına bağlayın.'],['desk-html','Özel içerik bloklarını düzenleyin.'],['desk-triples','Yan yana üç tanıtım alanının içeriğini belirleyin.'],['desk-stories','Hikâye görsellerini ve bağlantılarını yönetin.'],['desk-spotlight','Öne çıkarmak istediğiniz içeriği belirleyin.'],['desk-compare','Önce ve sonra görsellerini eşleştirin.'],['desk-filters','Ürün listelerinin filtre seçeneklerini ayarlayın.']]],
 '2-1':[
  ['Site Geneli Bileşenler',['footer','Alt bilgi bağlantılarını ve metinlerini düzenleyin.'],['banner','Sayfaların üstündeki duyuruyu belirleyin.'],['desk-ticker','Kayan duyuru metinlerini düzenleyin.'],['desk-popup','Açılır duyuru penceresini yapılandırın.'],['desk-exit','Siteden çıkış öncesinde gösterilecek mesajı hazırlayın.'],['desk-search','Arama kutusunun içerik ve görünümünü düzenleyin.'],['desk-notFound','Bulunamayan sayfalar için açıklama ve bağlantı hazırlayın.']]],
 '2-2':[
  ['Menü Bileşenleri',['menu','Üst menü bağlantılarını ve sırasını düzenleyin.'],['desk-leftMenu','Yan menüdeki sayfaları belirleyin.'],['desk-dealerMenu','Bayilere gösterilecek menüyü düzenleyin.']]],
 '2-3':[
  ['Tema',['theme','Temanın görünüm ve renk seçeneklerini düzenleyin.']],
  ['Logo ve Özel Kodlar',['logo','Mağaza logosunu görüntüleyin ve güncelleyin.'],['desk-extras','Siteye özel kod ve etiket alanlarını inceleyin.']],
  ['Mağaza Tasarımı',['components','Sayfa bileşenlerini taslak üzerinde düzenleyin.'],['desk-storeTheme','Tema seçeneklerini önizleyip mağazanıza uygulayın.']]],
 '3-0':[
  ['Reklam Yönetimi',['desk-ads','Dijital reklam kanallarını bir arada inceleyin.'],['desk-serviceopenCampaign','ChatGPT kampanya bilgilerini hazırlayın.'],['desk-serviceiyzCampaign','iyzads kampanya ayarlarını tanımlayın.']],
  ['Google Merchant',['desk-merchant','Google ürün kataloğu ayarlarını inceleyin.'],['desk-servicereviewsLink','Google müşteri değerlendirmesi bağlantısını hazırlayın.']],
  ['Dönüşüm & Ölçüm',['desk-servicegaLink','Analytics ölçüm kimliği ve olay tercihlerini yönetin.'],['desk-serviceadsLink','Google Ads dönüşüm etiketini tanımlayın.'],['desk-servicemetaLink','Meta pikseli ve dönüşüm ayarlarını inceleyin.'],['desk-servicetiktokLink','TikTok ölçüm bağlantısını hazırlayın.'],['desk-serviceopenLink','ChatGPT dönüşüm ölçümü ayarlarını inceleyin.'],['desk-serviceclarityLink','Clarity proje bağlantısını yapılandırın.']]],
 '3-1':[
  ['Araçlar',['desk-automation','Olay ve koşullara göre otomasyon kurallarını düzenleyin.']],
  ['Yapay Zeka',['desk-servicestudioDraft','Ürün tanıtımı için görsel ve metin hazırlayın.'],['desk-serviceaiRules','Metin üretiminde kullanılacak tercihleri belirleyin.']],
  ['Entegrasyonlar',['desk-connection','Omnigo ile mağaza arasındaki bağlantıyı kontrol edin.'],['desk-xml','Katalog aktarımına ait XML seçeneklerini düzenleyin.']]],
 '3-2':[
  ['Site Eklentileri',['desk-whatsapp','Sipariş hattı numarasını ve karşılama mesajını belirleyin.'],['desk-servicesocialLink','Sosyal hesapla oturum açma ayarlarını inceleyin.'],['desk-cod','Kapıda ödeme için doğrulama seçeneklerini yönetin.']],
  ['E-Posta & Bildirim',['desk-servicemailAccount','Gönderici hesabı ayarlarını inceleyin.'],['desk-servicemailingDraft','Aboneler için e-posta taslağı hazırlayın.'],['desk-servicetelegramLink','Telegram bildirim bağlantısını yapılandırın.']],
  ['İzin & Onay',['desk-cookies','Çerez tercihleri ve bilgilendirme metnini düzenleyin.'],['desk-serviceconsentLink','Ticari ileti izinleri için İYS ayarlarını inceleyin.']]],
 '3-3':[
  ['Arama Verisi',['desk-searchConsole','Google arama verilerini ve bağlantı durumunu inceleyin.']],
  ['Sayfa SEO',['seo','Ana sayfanın arama başlığı ve açıklamasını düzenleyin.'],['desk-pageSeo','Sabit sayfaların arama bilgilerini yönetin.'],['desk-productSeo','Ürünlerin arama başlıklarını ve açıklamalarını düzenleyin.']],
  ['Teknik SEO',['desk-robots','Arama motoru tarama kurallarını düzenleyin.'],['desk-llms','Yapay zekâ araçlarına sunulan site rehberini hazırlayın.'],['desk-links','Site bağlantıları ve adres ayarlarını yönetin.']],
  ['Site Performansı & Sunucu',['desk-cache','Önbellek seçeneklerini ve görselleri kontrol edin.'],['desk-optimize','Görsel boyutu ve sıkıştırma seçeneklerini belirleyin.'],['desk-hosting','Barındırma ve sunucu bilgilerini inceleyin.']]],
 '3-4':[
  ['Kargo & Teslimat',['desk-shipping','Kargo ve teslimat koşullarını belirleyin.'],['desk-pickup','Şube ve mağazadan teslim alma noktalarını yönetin.']],
  ['Ülke, İl & Bölge',['desk-locations','Hizmet verilen il ve ilçeleri belirleyin.'],['desk-regions','Teslimat ve satış bölgelerini düzenleyin.']],
  ['Para Birimi & Dil',['desk-currencies','Kullanılacak para birimlerini yönetin.'],['desk-rates','Tanımlanan para birimlerinin kurlarını inceleyin.'],['desk-words','Vitrinde ve üye ekranlarında kullanılan metinleri düzenleyin.']],
  ['Bölgesel Ayarlar',['desk-localPrices','Bölgeye göre fiyat kurallarını düzenleyin.'],['desk-customs','Gümrük vergisi koşullarını belirleyin.'],['desk-geo','Ziyaretçinin bölgesine göre yönlendirme tanımlayın.']]],
 '4-0':[
  ['Satış Takibi',['reports','Mağazanızın güncel satış ve üye hareketlerini izleyin.'],['allOrders','Siparişlerin tarih, durum ve tutarlarını karşılaştırın.'],['chart','Siparişlerin ödeme durumuna göre dağılımını inceleyin.'],['finance','Satış tutarlarını ve mali sonuçları inceleyin.']],
  ['Dağılım & İadeler',['desk-heat','Şehirlere göre satış yoğunluğunu karşılaştırın.'],['cities','İl bazında sipariş ve satış tutarlarını inceleyin.'],['returnChart','İptal ve iade sayılarını tutarlarıyla karşılaştırın.']]],
 '4-1':[
  ['Satış & Stok',['items','Satılan ürünleri adet ve tutarlarıyla inceleyin.'],['desk-stock','Ürünlerin Ana Depo miktarlarını karşılaştırın.'],['desk-variantStock','Varyantlara ait stokları inceleyin.']],
  ['Müşteri İlgisi',['desk-views','Görüntülenen ürünleri ve ilgi sayılarını inceleyin.'],['desk-likes','Favorilere eklenen ürünleri görün.'],['desk-cartItems','Sepetlerde kalan ürünleri karşılaştırın.'],['desk-compared','Karşılaştırmaya eklenen ürünleri inceleyin.'],['desk-ratings','Yorum ve puanları ürüne göre inceleyin.']]],
 '4-2':[
  ['Kampanyalar',['desk-offerReport','Promosyon kullanımını inceleyin.'],['desk-couponReport','Kuponların kullanım sayılarını karşılaştırın.']],
  ['Trafik & Reklam',['desk-sources','Siparişlerin geldiği kanalları inceleyin.'],['desk-shared','Paylaşılmış sepetleri takip edin.'],['desk-adReport','Takip kodu bulunan siparişleri inceleyin.'],['desk-adChart','Reklamların sonuçlarını karşılaştırın.']]],
 '4-3':[
  ['Müşteri & Site Raporları',['desk-visits','Mağaza ziyaretlerini inceleyin.'],['desk-birthdays','Doğum günü yaklaşan üyeleri bulun.'],['desk-searches','Ziyaretçilerin aradığı kelimeleri inceleyin.'],['desk-postViews','Blog yazılarının okunma sayılarını karşılaştırın.'],['desk-missing','Bulunamayan sayfa adreslerini inceleyin.']]],
 '5-0':[
  ['Yöneticiler & Yetkiler',['desk-account','Mağaza yönetim hesabının bilgilerini inceleyin.'],['desk-grants','Hesabınıza tanımlanan erişim haklarını görün.']],
  ['Geçmiş Kayıtlar',['desk-history','Yönetim panelindeki işlem geçmişini inceleyin.'],['desk-notifications','Müşteri bildirimlerinin geçmişini kontrol edin.']]],
 '5-1':[
  ['Ayarlar & Bakım',['appearance','Site genelinde kullanılan temel ayarları düzenleyin.'],['desk-maintenance','Bakım ekranını ve ziyaretçi mesajını yapılandırın.'],['desk-trash','Kaldırma seçeneklerini ve etkilenecek kayıtları inceleyin.']],
  ['Mağaza & Firma Bilgileri',['contact','Firma adresi ve iletişim kanallarını düzenleyin.'],['store','Mağaza adı ve iletişim bilgilerini kontrol edin.'],['publication','Site adresini ve yayın bilgilerini inceleyin.']]]
};

function identifier(item){
 return new URL(item.href||'/',location.href).searchParams.get('mode')||item.id;
}
export function pinKey(section,item){
 return section.key+'-'+identifier(item);
}
export function sectionCards(section,icon){
 const items=new Map(section.items.map(item=>[identifier(item),item]));
 function render(item,copy){
  const text='<b>'+esc(item.title)+'</b><small>'+esc(copy)+'</small>';
  if(!item.href)return '<div aria-disabled="true">'+text+'<small>Bu hesapta kullanılamıyor</small></div>';
  const badge=serviceBadge(item.id);
  return '<article><a aria-label="'+esc(item.title)+'" href="'+esc(siteLink(item.href))+'">'+icon(item)+'<span>'+text+badge+'</span></a>'+
   '<button type="button" data-pin="'+esc(pinKey(section,item))+'" aria-label="'+esc(item.title)+' · Hızlı erişim" aria-pressed="false" title="Hızlı erişim">☆</button></article>';
 }
 const row=(title,html)=>html?(title===section.name?'':'<h2 class="og-group">'+esc(title)+'</h2>')+'<div class="fa-actions">'+html+'</div>':'';
 const html=(panels[section.key]||[]).map(([title,...group])=>row(title,group.map(([id,copy])=>{
  const item=items.get(id);
  if(!item)return '';
  items.delete(id);
  return render(item,copy);
 }).join(''))).join('');
 return html+row('Diğer işlemler',[...items.values()].map(item=>render(item,section.name)).join(''));
}
