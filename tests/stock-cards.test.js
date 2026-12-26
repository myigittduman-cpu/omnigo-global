import test from 'node:test';
import assert from 'node:assert/strict';
import {stockCardsView} from '../public/stock-cards-view.js';
import {inventoryView} from '../public/inventory-view.js';
import {matchingStockCategories} from '../public/stock-category-search.js';
import {categoryMappingFields,changedCategoryMappings} from '../public/stock-category-editor.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {stockCardViewForRole} from '../public/customer-modules.js';
import {productWorkspaceShell,stockCardWorkspaceTabs,stockCardListings} from '../public/product-workspace-view.js';

test('Yalnız sunucunun etkinleştirdiği kanallar için değişen kategori kodları gönderilir',()=>{
 const category={terms:{channels:{n11:{categoryId:'00055'}}}};
 const allowed=[{id:'n11',label:'n11',categoryMapping:true},{id:'amazontr',label:'Amazon',categoryMapping:true}];
 const others=[{id:'other',label:'Other'},{id:'hidden',label:'Hidden',categoryMapping:false}];
 const channels=[...allowed,...others];
 assert.equal(categoryMappingFields(category,others),'');
 const html=categoryMappingFields(category,channels);
 assert.match(html,/name="category-n11"[^>]*value="00055"/);
 assert.match(html,/name="category-amazontr"/);
 assert.doesNotMatch(html,/commission|shippingCents|category-other|category-hidden/);
 const values=new Map([['category-n11','00055'],['category-amazontr',''],['category-hidden','99']]);
 assert.equal(changedCategoryMappings(category,channels,values),null);
 values.set('category-amazontr',' SINK ');
 values.set('category-n11','');
 assert.deepEqual(changedCategoryMappings(category,channels,values),{channels:{n11:{categoryId:''},amazontr:{categoryId:'SINK'}}});
});

test('Ürün sayısı ve stok modeli yeni sonuçlar beklenirken yerinde kalır',()=>{
 const data={settings:{mode:'horoz',marketplaceManagement:true},total:751};
 for(const admin of [true,false]){
  const model={admin,section:'cards',data};
  const render=admin?stockCardsView:inventoryView;
  const summary=html=>html.match(/<div class="inventory-total">[\s\S]*?<\/div>/)?.[0];
  const ready=summary(render(model));
  assert.match(ready,/<strong>751<\/strong> ürün/);
  assert.match(ready,/Canlı stok \+ manuel işlem \+ pazaryeri yönetimi/);
  assert.equal(summary(render({...model,loading:true})),ready);
  assert.match(summary(render({...model,data:null,loading:true})),/<strong>—<\/strong> ürün<\/span><small><\/small>/);
  assert.match(summary(render({...model,data:{...data,total:0}})),/<strong>0<\/strong> ürün/);
 }
});

test('İlk yüklemede mağazanın gerçek stok başlıkları ve kısayolları yerlerini korur',()=>{
 const settings={mode:'horoz',marketplaceStockReadOnly:true};
 const model={admin:true,section:'cards',loading:true,layout:{settings,newProductWorkflow:true}};
 const pending=stockCardsView(model);
 const loaded=stockCardsView({...model,loading:false,data:{...model.layout,items:[],total:198}});
 const headings=html=>html.match(/<thead role="rowgroup">[\s\S]*?<\/thead>/)?.[0];
 assert.equal(headings(pending),headings(loaded));
 assert.match(headings(pending),/>Stok<\/th>/);
 assert.doesNotMatch(headings(pending),/Toplam stok|Pazaryeri stoğu/);
 assert.doesNotMatch(pending+loaded,/data-manual-add|data-stock-listing-create|stock-cards-tabbar/);
 const menu=changes=>stockCardsView({...model,section:'menu',...changes});
 assert.equal(menu(),menu({loading:false,data:{...model.layout,items:[],total:198}}));
 assert.match(menu(),/data-manual-add="card"[^>]*>.*?Stok Kartı Ekle/);
 assert.match(menu(),/data-manual-add="product"[^>]*>.*?Yeni Ürün Aç/);
 assert.match(menu(),/data-stock-listing-create[^>]*>.*?Yeni Pazaryeri İlanı/);
 assert.equal(menu({data:{settings,items:[],total:198}}),menu());
 assert.doesNotMatch(menu({data:{settings,items:[],newProductWorkflow:false}}),/data-manual-add|data-stock-listing-create/);
 assert.doesNotMatch(menu({admin:false}),/data-manual-add|data-stock-listing-create/);
});

test('Her rol tek Stok Yönetimi menüsü görür ve eski ürün bağlantısı doğru ekrana gider',()=>{
 const names={inventory:'Ürünler',stockCards:'Stok Yönetimi'};
 const admin={user:{role:'admin'},view:'stockCards'};
 const client={user:{role:'client'},view:'inventory'};
 assert.match(workspaceNavigation(names,admin),/data-nav="stockCards"[^>]*aria-current="page"/);
 assert.doesNotMatch(workspaceNavigation(names,admin),/data-nav="inventory"/);
 assert.match(workspaceNavigation(names,client),/data-nav="inventory"[^>]*aria-current="page"/);
 assert.match(workspaceNavigation(names,client),/data-workspace-menu-default="Stok Yönetimi"/);
 assert.doesNotMatch(workspaceNavigation(names,client),/data-nav="stockCards"/);
 assert.equal(stockCardViewForRole(admin,'inventory'),'stockCards');
 assert.equal(stockCardViewForRole(client,'stockCards'),'inventory');
 assert.match(workspaceNavigation(names,{...admin,data:{workspaceAccess:{pages:{inventory:'hidden'}}}}),/<button[^>]*data-nav="stockCards"[^>]*\bdisabled\b/);
 assert.doesNotMatch(workspaceNavigation(names,{...client,data:{workspaceAccess:{pages:{inventory:'hidden'}}}}),/data-nav="inventory"/);
});

test('Mağaza kategorisi araması alt dallarda Türkçe karakterlerle ve kısmi terimlerle eşleşir',()=>{
 const categories=[
  {id:'sink',name:'Eviyeler',path:'Mutfak / Eviyeler',active:true},
  {id:'home',name:'Ev Aletleri',path:'Beyaz Eşya / Ev Aletleri',active:true},
  {id:'other',name:'Eviye Aksesuarları',path:'Ev ve Yaşam / Eviye Aksesuarları',active:false},
  {id:'steel',name:'Çelik Eviyeler',path:'Mutfak / Çelik Eviyeler',active:true},
  {id:'shoe',name:'Ev Ayakkabısı',path:'Ayakkabı / Ev Ayakkabısı',active:true}
 ];
 assert.deepEqual(matchingStockCategories(categories,'Eviye').map(item=>item.id),['sink','steel']);
 assert.deepEqual(matchingStockCategories(categories,'ÇELİK eviye').map(item=>item.id),['steel']);
 assert.deepEqual(matchingStockCategories(categories,'Ev').map(item=>item.id),['sink','home','shoe','steel']);
 assert.deepEqual(matchingStockCategories(categories,'mutfak eviye').map(item=>item.id),['sink','steel']);
});

test('Kategori listesi gerçek sayıları ve ürün filtresi bağlantılarını güvenli metinle gösterir',()=>{
 const html=stockCardsView({section:'categories',categoryOptions:[{value:'washing_machines',label:'<Çamaşır Makineleri>',count:12}]});
 assert.match(html,/scope="rowgroup"[^>]*>Beyaz Eşya/);
 assert.match(html,/&lt;Çamaşır Makineleri&gt;/);
 assert.match(html,/<td>12<\/td>/);
 assert.match(html,/data-stock-cards-category="washing_machines"/);
 assert.doesNotMatch(html,/<Çamaşır/);
});

test('Stok ayarları mağazanın mevcut durumunu gösterir ve yazma denetimi oluşturmaz',()=>{
 const html=stockCardsView({section:'settings',data:{settings:{mode:'store'},sync:{enabled:true},marketplaceManagement:false}});
 assert.match(html,/Yalnız manuel stok/);
 assert.match(html,/Stok aktarımı<\/th><td><span class="stock-setting-state is-enabled">Etkin/);
 assert.match(html,/Pazaryeri stok ve fiyat yönetimi<\/th><td><span class="stock-setting-state">Kapalı/);
 assert.doesNotMatch(html,/<input|type="submit"/);
});

test('Stok kartı Genel sekmesinde açılır ve kayıtlı ilan durumlarını gösterir',()=>{
 const item={title:'Örnek ürün',sku:'P1'};
 const card=productWorkspaceShell(item,{tabs:stockCardWorkspaceTabs,initialTab:'information'});
 assert.match(card,/data-product-tab="information"[^>]*aria-selected="true"/);
 assert.match(card,/data-product-tab="media"/);
 assert.match(card,/data-product-tab="category"/);
 assert.match(card,/data-product-tab="listings"/);
 assert.doesNotMatch(productWorkspaceShell(item),/data-product-tab="(?:media|listings)"/);
 const listings=stockCardListings([{provider:'n11',sku:'P1',saleActive:false}]);
 assert.match(listings,/P1/);
 assert.match(listings,/Satışa kapalı/);
 const filtered=stockCardListings([
  {provider:'n11',sku:'P1',quantity:5,health:'current'},
  {provider:'idefix',sku:'P2',quantity:0,health:'current'},
  {provider:'idefix',sku:'ESKİ',quantity:9,health:'current',catalogPresent:false}
 ],[],'idefix');
 assert.match(filtered,/<option value="idefix" selected>/);
 assert.match(filtered,/data-card-listing-provider="n11" hidden/);
 assert.match(filtered,/data-card-listing-provider="idefix"\s*><th[\s\S]*?<td>P2<\/td><td>0<\/td>/);
 assert.doesNotMatch(filtered,/ESKİ/);
});

test('Mağaza kategorisi yolu, durumu, düzenleme ve filtre işlemleri gösterilir',()=>{
 const id='abc';
 const html=stockCardsView({admin:true,section:'categories',categoryOptions:[],managedCategories:[{id,path:'Ana / Alt',count:4,active:false}]});
 assert.match(html,/Ana \/ Alt/);
 assert.doesNotMatch(html,/stock-cards-tabbar|data-stock-cards-section/);
 assert.equal((html.match(/data-stock-category-edit="abc"/g)??[]).length,1);
 assert.match(html,/data-stock-category-filter="abc"/);
 assert.match(html,/data-stock-channel-template="abc"/);
 assert.match(html,/<td>Pasif<\/td>/);
});

test('Ürün Ekle tek giriş altında hızlı ve detaylı seçenekleri sunar ve yetkiler korunur',()=>{
 const model={admin:true,section:'menu',data:{settings:{mode:'both'},items:[],newProductWorkflow:true}};
 const html=stockCardsView(model);
 assert.equal((html.match(/<summary[^>]*><span>Ürün Ekle<\/span>/g)||[]).length,1);
 assert.match(html,/<details class="stock-add-product"><summary.*?<\/summary>.*?data-manual-add="card".*?Hızlı · Stok Kartı Ekle.*?data-manual-add="product".*?Detaylı · Yeni Ürün Aç.*?<\/details>/);
 const legacy=stockCardsView({...model,data:{...model.data,newProductWorkflow:false}});
 assert.match(legacy,/data-manual-add="legacy".*?Detaylı · Stok Kartı Ekle/);
 assert.doesNotMatch(legacy,/data-manual-add="product"/);
 assert.equal((stockCardsView({...model,busy:true}).match(/data-manual-add="[^"]+" disabled/g)||[]).length,2);
 assert.doesNotMatch(stockCardsView({...model,admin:false}),/stock-add-product|Ürün Ekle/);
 assert.match(html,/Stok Kartları.*?data-manual-add="card"[^>]*>.*?Stok Kartı Ekle/);
 assert.match(html,/data-manual-add="product"[^>]*>.*?Yeni Ürün Aç/);
 assert.match(html,/data-stock-listing-create[^>]*>.*?Yeni Pazaryeri İlanı/);
 assert.equal((html.match(/data-manual-add/g)||[]).length,2);
 assert.doesNotMatch(html,/data-inventory-search|<table/);
 for(const section of ['cards','categories','settings']){
  assert.equal(html.split('data-stock-cards-section="'+section+'"').length,2);
  const page=stockCardsView({...model,section});
  assert.doesNotMatch(page,/stock-menu|data-stock-cards-section|data-stock-category-shortcut|data-supplier-xml-preview|data-stock-history-all|data-stock-listing-create/);
 }
 assert.doesNotMatch(html,/data-stock-category-shortcut|Kategoriye göre ürünler|data-stock-category-edit|Kanal şablonları/);
 assert.match(html,/Kategori Yönetimi/);
 assert.deepEqual([...html.matchAll(/data-manual-add="(.*?)"|data-supplier-xml-preview|data-stock-cards-section="cards"/g)].map(m=>m[1]||m[0]),['data-stock-cards-section="cards"','data-supplier-xml-preview','card','product']);
 const empty=admin=>stockCardsView({section:'categories',admin,categoryOptions:[]});
 assert.match(empty(true),/data-stock-category-edit="">Kategori oluştur/);
 assert.doesNotMatch(empty(false),/data-stock-category-edit=""/);
 assert.equal((html.match(/data-supplier-xml-preview/g)||[]).length,1);
 assert.equal((html.match(/data-stock-history-all/g)||[]).length,1);
 assert.doesNotMatch(stockCardsView({...model,admin:false}),/data-supplier-xml-preview|data-stock-category-shortcut|data-manual-add|data-stock-listing-create/);
 assert.match(stockCardsView({...model,data:{...model.data,newProductWorkflow:false}}),/data-manual-add[^>]*>.*?Stok Kartı Ekle/);
 assert.doesNotMatch(stockCardsView({...model,data:{settings:{mode:'marketplace'},items:[]}}),/data-manual-add/);
});
