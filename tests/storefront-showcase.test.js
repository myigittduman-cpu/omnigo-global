import test from 'node:test';
import assert from 'node:assert/strict';
import {shopDefaults,shopProductDefaults,shopEditorView} from '../public/storefront-shop-editor-view.js';
import {shopContext,shopProducts,shopSafeUrl} from '../public/storefront-shop-model.js';
import {shopSiteView} from '../public/storefront-shop-view.js';
import {createShopState,bindShopRuntime} from '../public/storefront-shop-runtime.js';
import fs from 'node:fs';
const fixture=()=>{
 const shop=shopDefaults();shop.layout='showcase';shop.categories=[{id:'ev',label:'Ev'},{id:'mutfak',label:'Mutfak',parentId:'ev'}];shop.brands=[{id:'marka',name:'Marka'}];shop.pages=[{id:'bilgi',title:'Hakkımızda',kind:'about',body:'Bilgi\nMetni'}];
 shop.products=[{...shopProductDefaults('a'),categoryId:'mutfak',brandId:'marka',description:'Açıklama',featured:true,specifications:'Renk: Krom'}];
 return {company:{name:'Örnek',hasLogo:false},site:{brand:'Örnek',tagline:'Tanıtım',heroTitle:'Başlık',heroText:'Metin',categoryLabels:'Ev',sections:['hero','products','looks','brands','showroom','contact'],products:[{key:'a'}],images:{},shop},products:[{key:'a',title:'Işıklı Batarya',sku:'SKU-1',priceCents:123456,available:true},{key:'b',title:'Duş seti',sku:'SKU-2',priceCents:50000,available:true}],media:{},orders:[]};
};
test('Üst kategorinin ürünleri alt kategorileri kapsar, Türkçe arama ve sıralama stok kartlarını değiştirmez',()=>{
 const data=fixture(),before=structuredClone(data),ctx=shopContext(data),state=createShopState();state.category='ev';assert.deepEqual(shopProducts(ctx,state).map(p=>p.key),['a']);
 state.category='';state.query='ışıklı';assert.equal(shopProducts(ctx,state)[0].key,'a');state.query='';state.sort='price-asc';assert.deepEqual(shopProducts(ctx,state).map(p=>p.key),['b','a']);
 state.route='favorites';state.favorites.add('a');assert.equal(shopProducts(ctx,state).length,1);assert.deepEqual(data,before);
});
test('Site içi ürün ve sayfa akışı referans mağazaya yönlendirme yapmaz; güvensiz URL ve metin çalışmaz',()=>{
 const data=fixture(),state=createShopState();data.site.shop.footer.links=[{id:'x',label:'Kötü',url:'javascript:alert(1)'}];data.site.shop.contact.mapUrl='https://u:p@bad.test/';data.site.heroTitle='<script>alert(1)</script>';
 const html=shopSiteView(data,state);assert.match(html,/&lt;script&gt;/);assert.doesNotMatch(html,/javascript:|https:\/\/u:p|fiestaankastre\.com|<script>/);
 assert.match(html,/data-shop-category="mutfak"/);assert.match(html,/data-shop-page="bilgi"/);assert.match(html,/data-shop-product="a"/);
 assert.equal(shopSafeUrl('https://example.test/'),'https://example.test/');for(const url of ['javascript:alert(1)','http://bad.test/','https://u:p@bad.test/'])assert.equal(shopSafeUrl(url),'');
});
test('Galeri, teknik bilgiler, bilgi sayfası, sepet ve deneme hesabı aynı vitrin içinde çizilir',()=>{
 const data=fixture(),state=createShopState();data.media.g='/api/media';data.site.shop.products[0].galleryKeys=['g'];state.route='product';state.product='a';state.editing=false;
 assert.match(shopSiteView(data,state),/Teknik bilgiler/);assert.match(shopSiteView(data,state),/\/api\/media/);
 state.route='page';state.pageId='bilgi';assert.match(shopSiteView(data,state),/Bilgi\nMetni/);
 state.route='cart';state.cart=[{key:'a',quantity:2}];assert.match(shopSiteView(data,state),/2.469,12/);
 state.route='checkout';assert.match(shopSiteView(data,state),/Kart, IBAN veya ödeme bilgisi istenmez/);assert.match(shopSiteView(data,state),/required name="testConsent"/);
 state.route='account';assert.match(shopSiteView(data,state),/Gerçek üyelik ve kimlik doğrulama/);
});
test('Arama yalnız gönderimde çalışır, taslak modunda sipariş kaydedilmez ve demo sepet adedi korunur',()=>{
 const events={},state=createShopState(),sent=[];let paints=0;const root={addEventListener:(name,fn)=>events[name]=fn,querySelectorAll:()=>[]};
 bindShopRuntime(root,{state,context:()=>shopContext(fixture()),paint:()=>paints++,send:m=>sent.push(m)});
 assert.equal(events.input,undefined);events.submit({preventDefault(){},target:{hasAttribute:k=>k==='data-shop-search',elements:{query:{value:'  SKU-1  '}}}});assert.equal(state.query,'SKU-1');assert.equal(paints,1);
 state.cart=[{key:'a',quantity:1}];const checkout={preventDefault(){},target:{hasAttribute:k=>k==='data-shop-checkout-form'}};events.submit(checkout);assert.equal(sent.some(x=>x.action==='checkout'),false);state.editing=false;events.submit(checkout);assert.equal(sent.at(-1).action,'checkout');
 events.change({target:{dataset:{shopFilter:'route'},value:'bad'}});assert.notEqual(state.route,'bad');events.change({target:{dataset:{shopCartQuantity:'a'},value:'3'}});assert.deepEqual(sent.at(-1),{action:'quantity',key:'a',quantity:3});
});
test('Oluşturucuda tüm içerik alanları, video ve doğrudan önizleme kontrolleri bulunur',()=>{
 const d=fixture(),html=shopEditorView(d.site.shop,{urls:{},products:d.products});for(const label of ['Omnigo tarzı vitrin','Kategoriler ve mega menü','Markalar','Kampanya alanları','Görselden alışveriş','Kurumsal ve bilgi sayfaları','Ürün galerisine','Banner videosu','Arama motoru ve paylaşım'])assert.ok(html.includes(label));assert.match(html,/data-shop-preview-kind="product"/);assert.doesNotMatch(html,/Fiesta tarzı/);
});
test('Vitrin hareketi yerleşimi oynatmaz; azaltılmış harekette efekt ve video otomatik başlamaz',()=>{
 const d=fixture();d.site.shop.heroVideoKey='v';d.site.images.banner='i';d.media={v:'/video',i:'/poster'};
 const html=shopSiteView(d,createShopState());assert.match(html,/poster="\/poster"/);assert.doesNotMatch(html,/<video[^>]*autoplay/);assert.match(html,/shop-hero-image/);
 const css=fs.readFileSync(new URL('../public/storefront-shop.css',import.meta.url),'utf8');assert.match(css,/@media\(prefers-reduced-motion:reduce\)/);assert.match(css,/animation:none!important/);
 const animations=[...css.matchAll(/@keyframes [\s\S]*?(?=@keyframes|@media|$)/g)].map(x=>x[0]).join('');assert.doesNotMatch(animations,/transform:|height:|width:|margin:|padding:/);
});

test('Ödeme yöntemleri ayrı ayarlanır, vitrinde yalnız açık yöntemler görünür ve seçim gönderilir',()=>{
 const data=fixture(),state=createShopState(),events={},sent=[];
 const root={addEventListener:(name,fn)=>events[name]=fn,querySelectorAll:()=>[]};
 state.route='checkout';state.cart=[{key:'a',quantity:1}];state.editing=false;
 const checkout=()=>shopSiteView(data,state);
 const settings=shopEditorView(data.site.shop,{urls:{},products:data.products});
 assert.match(settings,/data-shop-field="paymentMethods.bankTransfer"[^>]*>Havale\/EFT/);
 assert.match(settings,/data-shop-field="paymentMethods.cashOnDelivery"[^>]*>Kapıda Ödeme/);
 assert.doesNotMatch(checkout(),/name="paymentMethod"/);
 data.site.shop.paymentMethods.bankTransfer=true;
 assert.match(checkout(),/value="bankTransfer" required checked/);
 assert.doesNotMatch(checkout(),/value="cashOnDelivery"/);
 data.site.shop.paymentMethods.cashOnDelivery=true;
 bindShopRuntime(root,{state,context:()=>shopContext(data),paint:()=>{},send:message=>sent.push(message)});
 events.change({target:{name:'paymentMethod',value:'cashOnDelivery',dataset:{}}});
 assert.match(checkout(),/value="cashOnDelivery" required checked/);
 events.submit({preventDefault(){},target:{hasAttribute:key=>key==='data-shop-checkout-form',elements:{paymentMethod:{value:'cashOnDelivery'}}}});
 assert.deepEqual(sent.at(-1),{action:'checkout',paymentMethod:'cashOnDelivery'});
 data.site.shop.paymentMethods.bankTransfer=false;
 assert.doesNotMatch(checkout(),/value="bankTransfer"/);
 assert.match(checkout(),/value="cashOnDelivery" required checked/);
});
