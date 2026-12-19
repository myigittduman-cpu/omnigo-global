import test from 'node:test';
import assert from 'node:assert/strict';
import {stockCardsView} from '../public/stock-cards-view.js';
import {inventoryView} from '../public/inventory-view.js';
import {matchingStockCategories} from '../public/stock-category-search.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {stockCardViewForRole} from '../public/customer-modules.js';
import {productWorkspaceShell,stockCardWorkspaceTabs,stockCardListings} from '../public/product-workspace-view.js';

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
 const shortcuts=html=>html.match(/<nav aria-label="Stok kartları bölümleri">[\s\S]*?<\/nav>/)?.[0];
 assert.equal(shortcuts(pending),shortcuts(loaded));
 assert.match(pending,/data-manual-add="card" >Stok Kartı Ekle/);
 assert.match(pending,/data-manual-add="product" >Yeni Ürün Aç/);
 assert.match(pending,/data-stock-listing-create >Yeni Pazaryeri İlanı/);
 assert.match(loaded,/data-manual-add="card" >Stok Kartı Ekle/);
 assert.equal(shortcuts(stockCardsView({...model,data:{settings,items:[],total:198}})),shortcuts(loaded));
 assert.doesNotMatch(stockCardsView({...model,data:{settings,items:[],newProductWorkflow:false}}),/data-manual-add|data-stock-listing-create/);
 assert.doesNotMatch(stockCardsView({...model,admin:false}),/data-manual-add|data-stock-listing-create/);
});

test('Her rol tek Stok Kartları menüsü görür ve eski ürün bağlantısı doğru ekrana gider',()=>{
 const names={inventory:'Ürünler',stockCards:'Stok Kartları'};
 const admin={user:{role:'admin'},view:'stockCards'};
 const client={user:{role:'client'},view:'inventory'};
 assert.match(workspaceNavigation(names,admin),/data-nav="stockCards"[^>]*aria-current="page"/);
 assert.doesNotMatch(workspaceNavigation(names,admin),/data-nav="inventory"/);
 assert.match(workspaceNavigation(names,client),/data-nav="inventory"[^>]*aria-current="page"/);
 assert.match(workspaceNavigation(names,client),/data-workspace-menu-default="Stok Kartları"/);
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
 assert.match(html,/Stok aktarımı<\/th><td>Etkin/);
 assert.match(html,/Pazaryeri stok ve fiyat yönetimi<\/th><td>Kapalı/);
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
 assert.match(html,/class="stock-cards-sections stock-cards-tabbar workspace-control-panel".*data-stock-cards-section="settings".*data-stock-category-edit=""/s);
 assert.equal((html.match(/data-stock-category-edit=""/g)??[]).length,1);
 assert.match(html,/data-stock-category-filter="abc"/);
 assert.match(html,/<td>Pasif<\/td>/);
});

test('Yeni Ürün Aç ürün kartları sekmesinin sağında tek kez görünür ve yetkiler korunur',()=>{
 const model={admin:true,section:'cards',data:{settings:{mode:'both'},items:[],newProductWorkflow:true}};
 const html=stockCardsView(model);
 assert.match(html,/Ürün Kartları<\/button><button[^>]+data-manual-add="card"[^>]*>Stok Kartı Ekle<\/button>/);
 assert.match(html,/data-manual-add="product"[^>]*>Yeni Ürün Aç<\/button>/);
 assert.match(html,/data-stock-listing-create[^>]*>Yeni Pazaryeri İlanı<\/button>/);
 assert.equal((html.match(/data-manual-add/g)||[]).length,2);
 for(const section of ['cards','categories','settings']){
  const layout=stockCardsView({...model,section});
  assert.match(layout,/data-stock-category-shortcut="products"/);
  assert.match(layout,/data-stock-category-shortcut="edit"/);
  assert.match(layout,/data-stock-category-shortcut="templates"/);
  assert.equal((layout.match(/data-supplier-xml-preview/g)||[]).length,1);
  assert.equal((layout.match(/data-stock-history-all/g)||[]).length,1);
 }
 assert.doesNotMatch(stockCardsView({...model,admin:false}),/data-supplier-xml-preview|data-stock-category-shortcut/);
 assert.doesNotMatch(stockCardsView({...model,admin:false}),/data-manual-add|data-stock-listing-create/);
 assert.match(stockCardsView({...model,data:{...model.data,newProductWorkflow:false}}),/data-manual-add[^>]*>Stok Kartı Ekle<\/button>/);
 assert.doesNotMatch(stockCardsView({...model,data:{settings:{mode:'marketplace'},items:[]}}),/data-manual-add/);
});
