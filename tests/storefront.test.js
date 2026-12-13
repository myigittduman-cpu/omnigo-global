import test from 'node:test';
import assert from 'node:assert/strict';
import {customerCan} from '../public/customer-access.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {storePreview,storefrontResult} from '../public/storefront-view.js';
import {cartLines,cartTotal} from '../public/storefront-preview.js';
import {storefrontDraftPreview} from '../public/storefront-editor-preview.js';
import {moveSiteSection} from '../public/storefront-sections.js';
const data={site:{brand:'Terzioğlu Shop',tagline:'Tanıtım',heroTitle:'Başlık',heroText:'Metin',categoryLabels:'Mutfak, Banyo',theme:'navy',accent:'gold',sections:['hero','categories','products'],products:[]},products:[]};
test('Klasik vitrin kaydedilmiş iletişimi gösterir; boş alan üretmez ve HTML çalıştırmaz',()=>{
 const input=structuredClone(data);input.site.sections=['contact'];input.site.shop={contact:{phone:'0212 555 00 00',email:'magaza@example.test',address:'<script>adres</script>',hours:''}};
 const view=storePreview(input);assert.match(view,/0212 555 00 00/);assert.match(view,/magaza@example.test/);assert.match(view,/&lt;script&gt;adres/);assert.doesNotMatch(view,/<script>|<p><\/p>|İletişim bilgileri gerçek/);
 input.site.shop.contact={};assert.match(storePreview(input),/İletişim bilgileri gerçek/);
});
test('E-Ticaret Sitesi erişimi iki rolde salt görüntülemeye açıktır ve sabit ana menüde yer almaz',()=>{
 for(const role of ['admin','client'])for(const enabled of [true,false]){
  const state={user:{id:1,role},company:2,view:'overview',data:{storefrontPilot:enabled}};
  assert.equal(customerCan(state,'storefront'),true);
  for(const action of ['edit','add','delete','export'])assert.equal(customerCan(state,'storefront',action),false);
  assert.doesNotMatch(workspaceNavigation({storefront:'E-Ticaret Sitesi'},state),/data-nav="storefront"/);
 }
});
test('Site metinleri HTML olarak çalışmaz, kategoriler ve bölüm sırası taslaktan gelir',()=>{
 const input=structuredClone(data);input.site.heroTitle='<img src=x onerror=alert(1)>';input.site.categoryLabels='<script>, Banyo';
 const view=storePreview(input);assert.doesNotMatch(view,/<img src=x|<script>/);assert.match(view,/&lt;img/);assert.match(view,/&lt;script&gt;/);
 assert.ok(view.indexOf('site-hero')<view.indexOf('site-categories'));assert.match(view,/Gerçek satış ve ödeme kapalı/);
});
test('Sepet satırları tutarlı sıralanır ve kuruş üzerinden toplanır',()=>{
 const cart=new Map([['b',3],['a',2]]),products=[{key:'a',priceCents:123456},{key:'b',priceCents:10001}];
 assert.deepEqual(cartLines(cart),[{key:'a',quantity:2},{key:'b',quantity:3}]);assert.equal(cartTotal(products,cart),276915);
});
test('Kaydedilmemiş taslak metinleri, bölüm sırası ve ürün fiyatı aynı önizlemeye yansır; kayıt değişmez',()=>{
 const original=structuredClone(data),metadata=new Map([['a',{key:'a',sku:'ABC',title:'Batarya',available:true}]]);
 const draft={...data.site,brand:'Yeni marka',heroTitle:'Yeni banner',theme:'light',sections:['products','hero'],products:[{key:'a',price:'12.345,67'}]};
 const preview=storefrontDraftPreview(data,draft,metadata),html=storePreview(preview,{editing:true});
 assert.equal(preview.products[0].priceCents,1234567);assert.deepEqual(data,original);assert.equal(metadata.get('a').priceCents,undefined);
 assert.ok(html.indexOf('site-products')<html.indexOf('site-hero'));assert.match(html,/Yeni banner/);assert.match(html,/Yeni marka/);assert.match(html,/12.345,67/);
 assert.doesNotMatch(html,/data-site-cart-open/);assert.match(html,/data-site-cart-add="a" disabled/);
});
test('Yeni ürünün boş veya yazımı süren fiyatı önizlemeyi bozmaz; sıfır fiyatlı satış gibi sunulmaz',()=>{
 for(const price of ['',',','1,234','0']){
  const preview=storefrontDraftPreview(data,{...data.site,products:[{key:'missing',price}]},new Map());
  assert.equal(preview.products[0].priceMissing,true);assert.equal(preview.products[0].available,false);
  assert.match(storePreview(preview,{editing:true}),/Fiyat bekleniyor/);
 }
});
test('Sürükleme sırası eksiksiz kalır; ileri, geri ve geçersiz bırakma kayıtlı diziyi değiştirmez',()=>{
 const original=['hero','categories','products','benefits','contact'];
 const moved=moveSiteSection(original,'hero','products',true);assert.deepEqual(moved,['categories','products','hero','benefits','contact']);
 assert.deepEqual(moveSiteSection(moved,'hero','categories'),original);
 assert.deepEqual(moveSiteSection(original,'missing','hero'),original);assert.deepEqual(moveSiteSection(original,'hero','hero'),original);
 assert.deepEqual(original,['hero','categories','products','benefits','contact']);
});
test('Banner, site logosu, galeri ve ürün görseli kaydedilmemiş önizlemeye yansır',()=>{
 const draft={...data.site,sections:['hero','products','benefits'],images:{banner:'banner',logo:'logo',gallery:['gallery']},products:[{key:'p',price:'10,00',imageKey:'product'}]};
 const media={banner:'/api/banner',logo:'/api/logo',gallery:'/api/gallery',product:'/api/product'};
 const preview=storefrontDraftPreview({...data,media},draft,new Map([['p',{key:'p',title:'Ürün',imageUrl:'/old.jpg'}]]));
 const html=storePreview(preview,{editing:true});for(const url of Object.values(media))assert.ok(html.includes(url));assert.doesNotMatch(html,/old.jpg/);
});
test('Kayıt yoksa oluştur, taslak varsa devam et açılır; mevcut taslak yanlışlıkla sıfırlanmaz',()=>{
 const fresh=storefrontResult({...data,version:0,orders:[]});assert.match(fresh,/data-site-create >/);assert.match(fresh,/data-site-continue disabled/);
 const saved=storefrontResult({...data,version:2,orders:[]});assert.match(saved,/data-site-create disabled/);assert.match(saved,/data-site-continue >/);
});
