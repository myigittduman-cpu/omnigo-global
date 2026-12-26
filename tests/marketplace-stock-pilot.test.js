import {broadcastListingValues,listingQueueState} from '../public/marketplace-listing-editor.js';
import test from 'node:test';
import assert from 'node:assert/strict';
import {canUseMarketplaceStockPilot} from '../public/marketplace-stock-pilot.js';
import {customerCan,customerPageVisible} from '../public/customer-access.js';
import {adminCanOpenHiddenPage} from '../public/admin-hidden-menus.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {stockListingPages,stockListingRows,stockProviderOptions} from '../public/marketplace-stock-list-view.js';
import {changedListingValues} from '../public/marketplace-listing-edits.js';
import {listingTransferLines,listingEditorLines,listingOverviewLines,listingTransferStatus} from '../public/marketplace-listing-editor-view.js';

test('Kayıtlı kanal tercihleri yalnız kısıtlanan alanı kapatır, çakışma taslağa yönlendirir',()=>{
 const row={provider:'Hepsiburada',state:'waiting',quantity:5,priceCents:12345,hasListing:true};
 for(const [blocked,allowed] of [['priceCents','quantity'],['quantity','priceCents']]){
  const html=listingEditorLines([{...row,manualBlocks:{[blocked]:true}}]);
  assert.ok(!html.includes('data-listing-field="'+blocked+'"'));
  assert.ok(html.includes('data-listing-field="'+allowed+'"'));
 }
 const both=[{...row,manualBlocks:{quantity:true,priceCents:true}}];
 assert.doesNotMatch(listingEditorLines(both),/data-listing-field=/);
 for(const html of [listingEditorLines(both),listingOverviewLines(both)])
  assert.match(html,/İki tercih de seçili.*Yeni Pazaryeri İlanı.*taslağı kaydedin/);
});
import {stockSettingsReports} from '../public/marketplace-stock-settings.js';
import {stockChangeBody,stockRecheckState} from '../public/marketplace-stock-list-action.js';
import {blockedTransferRows,transferProgressRows,transferProgressPanel} from '../public/marketplace-transfer-progress.js';

test('Gönderim ekranı ürünün ilanlarını ve seçilen kanalları gösterir',()=>{
 const lines=[
  {provider:'n11',state:'succeeded'},
  {provider:'PTT AVM',state:'failed',details:[{kind:'price',message:'Fiyat doğrulanamadı.'}]},
  {provider:'İdefix',state:'skipped',hasListing:true},
  {provider:'Koçtaş',state:'skipped'},
  {provider:'Pazarama',state:'unverified'},
  {provider:'Teknosa',state:'unconnected'}
 ];
 const result=transferProgressRows({lines,changes:{Pazarama:{quantity:0}}});
 assert.deepEqual(result.map(line=>line.provider),['n11','PTT AVM','İdefix','Pazarama']);
 assert.equal(result[1].details[0].message,'Fiyat doğrulanamadı.');
 const blocked=blockedTransferRows({lines,changes:{Pazarama:{quantity:0}}},[
  {provider:'idefix',state:'approval_required',hasListing:true},{provider:'Koçtaş',state:'missing'},
  {provider:'Amazon Türkiye',state:'unconnected'}
 ]);
 assert.deepEqual(blocked.map(line=>line.provider),['idefix','Koçtaş','PTT AVM','Pazarama']);
});

test('Fiyat ve stok özeti yalnız kayıtlı alanları gösterir',()=>{
 const html=listingOverviewLines([{provider:'PTT AVM',state:'waiting',hasListing:true,priceCents:125550,quantity:0}],99600);
 assert.match(html,/1\.255,50/);
 assert.match(html,/996,00/);
 assert.match(html,/<td>0<\/td>/);
 assert.doesNotMatch(html,/<input|<button|Gönderim kullanılamıyor/);
});

test('Düzenlenebilir ilanlar tabloda ve düzenleme pencerelerinde üste gelir',()=>{
 const lines=[
  {provider:'Hepsiburada',state:'missing',listingPresence:'missing'},
  {provider:'n11',state:'waiting',listingPresence:'present',quantity:0,priceCents:125550},
  {provider:'idefix',state:'approval_required',listingPresence:'present',quantity:2,priceCents:24900},
  {provider:'Pazarama',state:'waiting',listingPresence:'present',quantity:3},
  {provider:'Koçtaş',state:'unverified',listingPresence:'unverified'},
  {provider:'Trendyol',state:'unverified',listingPresence:'unmatched'},
  {provider:'Amazon Türkiye',state:'missing',listingPresence:'present',closed:true,quantity:1,priceCents:3159200},
 ];
 for(const html of [listingOverviewLines(lines,99600),listingEditorLines(lines,99600)]){
  const rows=[...html.matchAll(/<tr[^>]*>[\s\S]*?<\/tr>/g)].map(match=>match[0]);
  assert.match(rows[0],/n11[\s\S]*<td>0<\/td>/);
  assert.match(rows[1],/Pazarama[\s\S]*Fiyat bilgisi yok/);
  assert.match(rows[2],/idefix[\s\S]*249,00/);
  assert.match(rows[3],/Amazon Türkiye[\s\S]*Satışa kapalı/);
  assert.doesNotMatch(rows[3],/Pazaryerinde tanımlı değil|<input/);
  assert.match(rows.find(row=>row.includes('Koçtaş')),/Koçtaş[\s\S]*İlan doğrulanamadı/);
  const candidate=rows.find(row=>row.includes('Trendyol'));
  assert.match(candidate,/Eşleşme bekliyor/);
  assert.doesNotMatch(candidate,/Pazaryerinde tanımlı değil|<input/);
  assert.match(rows.find(row=>row.includes('Hepsiburada')),/Pazaryerinde tanımlı değil/);
  assert.ok(rows.findIndex(row=>row.includes('Amazon Türkiye'))<rows.findIndex(row=>row.includes('Hepsiburada')));
 }
});

test('Gönderim sonuçları istenen değeri gönderim durumundan ayrı gösterir',()=>{
 assert.match(transferProgressPanel,/İstenen değişiklik/);
 assert.doesNotMatch(transferProgressPanel,/Gönderilen değişiklik/);
});

test('Pending listing values keep confirmed values separate and do not mask other channels',()=>{
 const line={provider:'n11',state:'waiting',quantity:4,priceCents:800};
 const job=(state,change)=>({lines:[{provider:'n11',state}],changes:{n11:change},done:false});
 const jobs=[job('sending',{quantity:0}),job('waiting',{priceCents:950,quantity:null})];
 const view=listingQueueState(line,jobs);
 assert.deepEqual(view.values,{quantity:0,priceCents:950});
 assert.equal(view.status.state,'sending');
 assert.equal(line.quantity,4);
 assert.equal(listingQueueState(line,[job('skipped',{})]).started,false);
 assert.equal(listingQueueState(line,[{...jobs[0],done:true}]).values.quantity,4);
});

test('Mağaza bağlantı özetinde kaynak güncelliği ve işlem desteği ayrı gösterilir',()=>{
 const row=(provider,updatedAt,sourceState='verified')=>({provider,providerLabel:provider,updatedAt,stages:{connection:{status:'complete'}},currentCatalogSummary:{sourceState}});
 const rows=stockSettingsReports([row('n11','2026-11-20'),row('n11','2026-11-21','unverified'),row('pttavm','2026-11-21'),row('pazarama','2026-11-21')]);
 assert.equal((rows.match(/scope="row"/g)||[]).length,3);assert.match(rows,/Güncellik doğrulanamadı/);
 for(const label of ['Uygun ilanlarda stok gönderimi','Yalnız görüntüleme','Aktif satış durumu doğrulanamıyor'])assert.match(rows,new RegExp(label));
 assert.match(stockSettingsReports([]),/raporu bulunamadı/);
});

test('Eski Hepsiburada işi okunur, belirsiz stok için yalnız pilot işlerinde tekrar kontrol görünür',()=>{
 assert.deepEqual(stockRecheckState({requestId:'pilot:hepsiburada:123',state:'uncertain'}),{available:true,note:''});
 assert.equal(stockRecheckState({requestId:'pilot:n11:123',state:'queued'}).available,false);
 assert.equal(stockRecheckState({requestId:'old-id',state:'succeeded'}).note,'');
 const legacy=stockRecheckState({requestId:'4df3cd7c-e13f-43d9-8182-69253e49e2d8',state:'uncertain'});
 assert.equal(legacy.available,false);assert.match(legacy.note,/Stok Yönetimi > Hareketler/);
});

const companies=[{id:1,name:'Diğer'},{id:2,name:'Pilot',marketplaceStockPilot:true}];
const state=(company,role)=>({company,user:{id:5,role},companies,view:'marketplaceStocks'});
const names={inventory:'Stok Yönetimi',marketplaceStocks:'Pazaryeri Stokları',shipments:'Şehir Dışı Sevkiyatlar'};
for(const [company,role,expected] of [[1,'admin',false],[2,'admin',false],[2,'client',false],[1,'client',false],[0,'admin',false]]){
 test(role+' için mağaza '+company+' pilot menü ve doğrudan gezinme',()=>{
  const scope=state(company,role);
  assert.equal(canUseMarketplaceStockPilot(scope),expected);
  assert.equal(customerPageVisible(scope,'marketplaceStocks'),expected);
  assert.equal(adminCanOpenHiddenPage(scope,'marketplaceStocks'),expected);
  assert.equal(customerCan(scope,'marketplaceStocks','export'),false);
  const html=workspaceNavigation(names,scope);
  assert.equal(html.includes('data-nav="marketplaceStocks"'),expected);
  if(expected)assert.deepEqual([...html.matchAll(/data-nav="([^"]+)"/g)].map(m=>m[1]),['inventory','marketplaceStocks','shipments']);
 });
}
test('Sunucu tarafından verilmemiş veya metin olarak yazılmış bayrak menüyü açmaz',()=>{
 const scope=state(2,'admin');scope.companies=[{id:2,marketplaceStockPilot:'true'}];
 assert.equal(canUseMarketplaceStockPilot(scope),false);
});
test('Stok miktarı bilinmeyenle sıfırı ayırır ve yalnız doğrulanmış hedef için işlem gösterir',()=>{
 const product={key:'s',sku:'X & Y',title:'<etiket>',provider:'n11',observedAt:'2026-11-21T06:15:00Z'};
 assert.match(stockListingRows([{...product,quantity:0}]),/<td>0<\/td>/);
 const unknown=stockListingRows([{...product,quantity:null}]);
 assert.match(unknown,/>—<\/span>/);assert.match(unknown,/&lt;etiket&gt;/);
 assert.match(unknown,/data-listing-copy="X &amp; Y"/);
 assert.match(unknown,/data-listing-copy="&lt;etiket&gt;"/);
 assert.match(unknown,/data-listing-edit>Düzenle/);
});
test('Filtre seçimi ve numaralı 15’li sayfalar korunur',()=>{
 assert.match(stockProviderOptions(['Trendyol','n11'],'n11'),/value="n11" selected/);
 assert.doesNotMatch(stockProviderOptions(['Trendyol','n11'],'Koçtaş'),/Koçtaş/);
 assert.doesNotMatch(stockProviderOptions([],'Trendyol'),/Trendyol/);
 const single=stockListingPages({page:0,total:15,pageSize:15});
 assert.doesNotMatch(single,/data-stock-list-page/);
 assert.match(single,/data-table-size[\s\S]*value="15" selected[\s\S]*value="20"[\s\S]*value="50"[\s\S]*value="100"/);
 assert.match(stockListingPages({page:1,total:16,pageSize:15}),/data-stock-list-page="1"[^>]+aria-current="page"/);
});
test('Dört pazaryeri tek stok kartında, farklı değerler düzenleme penceresinde',()=>{
 const row=stockListingRows([{key:'card',cardKey:'card',providers:['Hepsiburada','n11','PTT AVM','Trendyol'],
  title:'Ortak ürün',sku:'ABC',writeTarget:{key:'offer'},mixedQuantity:true,mixedPrice:true}]);
 assert.equal((row.match(/<tr /g)||[]).length,1);
 assert.equal((row.match(/role="listitem"/g)||[]).length,4);
 assert.match(row,/data-listing-edit>Düzenle/);
 assert.equal((row.match(/>—<\/span>/g)||[]).length,2);
 assert.doesNotMatch(row,/Farklı/);
 const single=stockListingRows([{key:'card',providers:['Hepsiburada'],title:'Tek ilan',sku:'ABC',quantity:1,writeTarget:{key:'offer'}}]);
 assert.match(single,/<img[^>]+alt="Hepsiburada"/);
 assert.match(single,/<td>1<\/td>/);
 assert.doesNotMatch(single,/>Hepsiburada</);
 assert.doesNotMatch(row,/data-results/);
 const result=listingTransferLines([{provider:'Hepsiburada',state:'succeeded'},{provider:'n11',state:'missing'}]);
 assert.equal((result.match(/class="listing-transfer-line"/g)||[]).length,2);
 assert.match(result,/data-state="succeeded"[\s\S]+?listing-success/);
 assert.doesNotMatch(result,/listing-failure/);
 assert.match(listingTransferStatus({state:'missing'},{started:true}),/listing-failure/);
 const editors=listingTransferLines([{provider:'n11',state:'waiting',quantity:0,priceCents:84500}],35500);
 assert.match(editors,/data-listing-field="quantity"[^>]+value="0"/);
 assert.equal((editors.match(/data-listing-field=/g)||[]).length,2);
});
test('Gönderim yalnız değişen alanları alır ve sıfır stok geçerlidir',()=>{
 const field=(name,value,defaultValue)=>({dataset:{listingField:name},value,defaultValue});
 const row=(channel,fields)=>({dataset:{channel},querySelectorAll:()=>fields});
 assert.deepEqual(changedListingValues([
  row('Hepsiburada',[field('priceCents','19,9','19,90'),field('quantity','0','1')]),
  row('n11',[field('priceCents','123,45',''),field('quantity','','5')]),
  row('idefix',[]),
 ]),[{provider:'Hepsiburada',quantity:0},{provider:'n11',priceCents:12345}]);
 assert.throws(()=>changedListingValues([row('n11',[field('quantity','-1','')])]),/n11/);
});

test('Tek hedefin tutarlı istek kimliği, sıfır dahil geçerli stok ve kaynak miktarı',()=>{
 const target={key:'a',productKey:'b',provider:'Trendyol',quantity:8};
 const req=stockChangeBody(target,'0','request-123');
 assert.deepEqual(req,{requestId:'request-123',productKey:'b',listingKey:'a',provider:'Trendyol',sourceQuantity:8,quantity:0,confirmed:true});
 assert.deepEqual(stockChangeBody(target,'0','request-123'),req);
 assert.equal(stockChangeBody({...target,provider:'Hepsiburada',identityToken:'abc'},'2','hb').identityToken,'abc');
 for(const raw of ['','  ','x','-1','1.5','1e2','8','100000001'])assert.equal(stockChangeBody(target,raw,'id'),null);
 assert.equal(stockChangeBody({...target,quantity:null},'1','id'),null);
});

test('ürün bazlı stok ve satış fiyatı aynı pazaryerinin canlı alanlarıdır',()=>{const view=listingEditorLines([{provider:'n11',state:'waiting',quantity:0,priceCents:12345},{provider:'PTT AVM',state:'ineligible',quantity:5}]);assert.equal((view.match(/data-listing-field=/g)||[]).length,2);assert.match(view,/data-listing-save="quantity"/);assert.match(view,/data-listing-save="priceCents"/);assert.doesNotMatch(view,/data-product-local-price|yalnız Omnigo|İlan güncellemeye uygun değil|Gönderim kullanılamıyor/);});

test('Yeni sağlayıcılar Ürünler kartında açılır; İdefix onay beklerken düzenlenmez',()=>{
 const html=listingEditorLines([{provider:'PTT AVM',state:'waiting',quantity:0,priceCents:12345},{provider:'Koçtaş',state:'waiting',quantity:5,priceCents:23456},{provider:'idefix',state:'approval_required',quantity:5,priceCents:34567}]);
 assert.equal((html.match(/data-listing-field=/g)||[]).length,4);
 assert.match(html,/name="quantity-PTT AVM"/);assert.match(html,/name="priceCents-Koçtaş"/);
 assert.doesNotMatch(html,/name="(?:quantity|priceCents)-idefix"/);
 assert.doesNotMatch(html,/Stage testi ve eş zamanlı bağlantı onayı bekleniyor/);
});

test('Amazon, Çiçeksepeti ve MediaMarkt stok kartında API durumuyla görünür',()=>{
 const html=listingEditorLines([{provider:'Amazon Türkiye',state:'waiting',quantity:2,priceCents:149900},{provider:'Çiçeksepeti',state:'unverified'}]);
 assert.match(html,/data-channel="Amazon Türkiye" data-state="waiting"[\s\S]+?name="priceCents-Amazon Türkiye"[\s\S]+?name="quantity-Amazon Türkiye"/);
 assert.match(html,/data-channel="Çiçeksepeti" data-state="unverified"/);
 assert.doesNotMatch(html,/data-channel="MediaMarkt Türkiye"/);
 assert.doesNotMatch(html,/name="(?:priceCents|quantity)-(?:Çiçeksepeti|MediaMarkt Türkiye)"/);
 assert.doesNotMatch(listingEditorLines([]),/data-channel=/);
 for(const render of [listingEditorLines,listingTransferLines]){
  const names=['Hepsiburada','n11','idefix','PTT AVM','Pazarama'];
  for(const extra of ['Koçtaş','Trendyol']){
   const rows=render([...names,extra].map(provider=>({provider,state:'unconnected'})));
   assert.deepEqual([...rows.matchAll(/data-channel="([^"]+)"/g)].map(match=>match[1]),[...names,extra]);
  }
 }
});

test('Fiesta broadcasts only changed fields across eligible channels and isolates Shopify',()=>{
 const row=(channel,quantity='5',price='100,00',saleClosed='false')=>({
  dataset:{channel,saleClosed},querySelectorAll:()=>[
   {dataset:{listingField:'quantity'},value:quantity,defaultValue:'5'},
   {dataset:{listingField:'priceCents'},value:price,defaultValue:'100,00'}
  ]});
 const skip=[row('Shopify','8','75,00'),row('Koçtaş','3','40,00','true'),{dataset:{channel:'idefix'},querySelectorAll:()=>[]}];
 assert.deepEqual(broadcastListingValues(skip),[]);
 assert.deepEqual(broadcastListingValues([row('n11','0'),row('Teknosa'),...skip]),[
  {provider:'n11',quantity:0},{provider:'Teknosa',quantity:0}]);
 assert.deepEqual(broadcastListingValues([row('n11','5','₺1.200,55'),row('Trendyol'),...skip]),[
  {provider:'n11',priceCents:120055},{provider:'Trendyol',priceCents:120055}]);
 assert.throws(()=>broadcastListingValues([row('n11','0'),row('Trendyol','6')]),/Farklı/);
 const offers=[{provider:'Teknosa',state:'waiting'},{provider:'Shopify',state:'waiting'}];
 const html=listingEditorLines(offers);
 assert.match(html,/data-channel="Teknosa"/);
 assert.doesNotMatch(html,/data-channel="Shopify"/);
 assert.doesNotMatch(listingOverviewLines(offers),/Shopify/i);
 const job={lines:offers.map(line=>({...line,state:'failed'}))};
 for(const rows of [transferProgressRows(job,offers),blockedTransferRows(job,offers)]){
  assert.deepEqual(rows.map(row=>row.provider),['Teknosa']);
 }
});
