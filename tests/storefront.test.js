import test from 'node:test';
import assert from 'node:assert/strict';
import {customerCan} from '../public/customer-access.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {storePreview} from '../public/storefront-view.js';
import {cartLines,cartTotal} from '../public/storefront-preview.js';
import {storefrontDraftPreview} from '../public/storefront-editor-preview.js';
const data={site:{brand:'Terzioğlu Shop',tagline:'Tanıtım',heroTitle:'Başlık',heroText:'Metin',categoryLabels:'Mutfak, Banyo',theme:'navy',accent:'gold',sections:['hero','categories','products'],products:[]},products:[]};
test('Pilot menüsü yalnız sunucunun açtığı mağazada ve yönetici rolünde görünür',()=>{
 for(const role of ['admin','client'])for(const enabled of [true,false]){
  const state={user:{id:1,role},company:2,view:'overview',data:{storefrontPilot:enabled}};
  assert.equal(customerCan(state,'storefront'),role==='admin'&&enabled);
  assert.equal(workspaceNavigation({storefront:'E-Ticaret Sitesi'},state).includes('data-nav="storefront"'),role==='admin'&&enabled);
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
