import test from 'node:test';import assert from 'node:assert/strict';
import {websiteSiteView} from '../public/website-site-view.js';
import {customerCan} from '../public/customer-access.js';
import {websiteRichMarkup,websiteRunStyle,replaceWebsiteRows} from '../public/website-rich-text.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
const data={site:{brand:'Bağımsız marka',tagline:'',heroTitle:'Yeni site',heroText:'',theme:'light',accent:'gold',images:{logo:null,banner:null},sections:['hero','products','contact'],navigation:[{kind:'page',label:'Hakkımızda',target:'about'}],catalog:[{key:'a'.repeat(64),title:'Yeni ürün',sku:'WEB-1',priceCents:123456,imageKey:null,description:'Açıklama'}],shop:{products:[],categories:[],pages:[{id:'about',title:'Hakkımızda',body:'<script>metin</script>',galleryKeys:[]}],contact:{email:'info@example.test',phone:'',address:'',hours:''},footer:{legalName:''},seo:{title:'',description:''},advantages:[]}},media:{}};
test('Bağımsız site ürün ve sayfaları gezinilebilir; metinler HTML çalıştırmaz',()=>{
 const html=websiteSiteView(data);assert.match(html,/#page\/about/);assert.match(html,/#product\/a{64}/);assert.match(html,/1\.234,56/);
 const page=websiteSiteView(data,'page/about');assert.match(page,/&lt;script&gt;metin/);assert.doesNotMatch(page,/<script>/);
 assert.match(websiteSiteView(data,'product/'+'a'.repeat(64)),/Açıklama/);assert.match(websiteSiteView(data,'catalog','bulunmayan'),/Ürün bulunamadı/);
});
test('Metin biçimleri site görünümüne yansır, zararlı stil ve metin çalışmaz',()=>{
 const document=[{align:'center',list:'none',indent:0,runs:[{text:'Yeni site',font:'Georgia',size:32,bold:true,color:'#d7b873'}]}];
 const copy=structuredClone(data);copy.site.richText={heroTitle:document};const html=websiteSiteView(copy);assert.match(html,/font-family:&#39;Georgia&#39;/);assert.match(html,/text-align:center/);assert.match(html,/font-size:32px/);
 assert.doesNotMatch(websiteRunStyle({font:'evil;url(x)',color:'url(x)',size:100000}),/evil|url|100000/);
 assert.match(websiteRichMarkup([{runs:[{text:'<img onerror=evil>'}]}]),/&lt;img/);
 assert.doesNotThrow(()=>websiteSiteView(data,'page/%zz'));
});
test('Ürün, sayfa ve menü sırası değişirken metin biçimi kendi satırında kalır',()=>{
 const a={title:'A'},b={title:'B'},site={catalog:[a,b],richText:{'catalog.0.title':['A biçimi'],'catalog.1.title':['B biçimi'],brand:['Marka']}};
 replaceWebsiteRows(site,'catalog',[b,a]);assert.deepEqual(site.richText['catalog.0.title'],['B biçimi']);assert.deepEqual(site.richText['catalog.1.title'],['A biçimi']);
 replaceWebsiteRows(site,'catalog',[a]);assert.deepEqual(site.richText['catalog.0.title'],['A biçimi']);assert.equal('catalog.1.title' in site.richText,false);assert.deepEqual(site.richText.brand,['Marka']);
});
test('Site ekranı editör yetkisi olmadan görüntülenir',()=>{
 for(const role of ['admin','client']){assert.equal(customerCan({user:{role},data:{websiteBuilder:true}},'storefront'),true);assert.equal(customerCan({user:{role},data:{websiteBuilder:false}},'storefront'),true);}
});
test('E-Ticaret Sitesi sabit üst menüye yayın ayarlarından bağımsız olarak eklenmez',()=>{
 const names={overview:'Genel Bakış',storefront:'E-Ticaret Sitesi'};
 for(const enabled of [true,false]){
  const html=workspaceNavigation(names,{user:{role:'client'},view:'overview',data:{websiteBuilder:enabled,workspaceAccess:{interfacePreset:'customer-standard',pages:{overview:'shown',storefront:'hidden'},grants:{overview:{view:true}}}}});
  assert.equal(html.includes('data-nav="storefront"'),false);
 }
});

test('Bağımsız site ziyaretçileri yalnız açık ödeme yöntemlerini görür',()=>{
 const copy=structuredClone(data),render=()=>websiteSiteView(copy);
 assert.doesNotMatch(render(),/Ödeme yöntemleri|Havale\/EFT|Kapıda Ödeme/);
 copy.site.shop.paymentMethods={bankTransfer:true,cashOnDelivery:false};
 assert.match(render(),/Havale\/EFT/);assert.doesNotMatch(render(),/Kapıda Ödeme/);
 copy.site.shop.paymentMethods={bankTransfer:false,cashOnDelivery:true};
 assert.doesNotMatch(render(),/Havale\/EFT/);assert.match(render(),/Kapıda Ödeme/);
});
