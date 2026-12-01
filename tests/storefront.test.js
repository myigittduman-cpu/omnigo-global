import test from 'node:test';
import assert from 'node:assert/strict';
import {customerCan} from '../public/customer-access.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {storePreview} from '../public/storefront-view.js';
import {cartLines,cartTotal} from '../public/storefront-preview.js';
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
