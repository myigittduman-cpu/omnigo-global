import test from 'node:test';
import assert from 'node:assert/strict';
import {inventoryRowActions} from '../public/inventory-row-actions.js';
import {inventorySalesDetails} from '../public/inventory-sales-details.js';
import {persistentInventoryErrors,inventoryErrorSources} from '../public/inventory-retry-state.js';
import {productMarketplaces} from '../public/product-marketplaces.js';
import {marketplaceStockSaleLabel} from '../public/inventory-stock-details.js';

test('Silme satırda tekrarlanmaz; mağaza satışı yalnız sayımdan sonra açılır',()=>{
 const item={key:'one',storeQuantity:null,marketplaceStocks:[{}]};
 const html=inventoryRowActions(item,true,{store:true,online:true});
 assert.equal((html.match(/<button/g)||[]).length,4);
 assert.doesNotMatch(html,/data-product-open/);
 assert.match(html,/data-stock-history="one"/);
 assert.match(html,/data-stock-sources="one"/);
 assert.doesNotMatch(html,/stock-remove|Tablodan sil/);
 assert.match(html,/data-store-sale="one" disabled/);
 assert.match(html,/data-stock-sales="one"/);
 assert.match(inventoryRowActions({...item,storeQuantity:0},true,{store:true,online:true}),/data-store-sale/);
 assert.doesNotMatch(inventoryRowActions({...item,storeQuantity:0},true,{store:true,online:true}),/data-store-sale="one" disabled/);
 assert.doesNotMatch(inventoryRowActions(item,false,{store:true,online:true}),/data-stock-edit|data-store-sale/);
});
test('Satış ayrıntısı pazaryerlerini ve gerçek adetleri korur',()=>{
 const html=inventorySalesDetails({title:'<Ürün>',storeSales:7,listedOn:['n11','PTT AVM'],markets:[{provider:'n11',gross:12,cancelled:2,returned:1,net:9,averageInvoiceCents:123456}]});
 assert.match(html,/&lt;Ürün&gt;/);assert.match(html,/PTT AVM/);
 assert.match(html,/<td>12<\/td><td>2<\/td><td>1<\/td><td>9<\/td>/);
 assert.match(html,/1\.234,56/);
 assert.match(html,/<th scope="row">Mağaza<\/th><td>7<\/td><td>—<\/td><td>—<\/td><td>7<\/td>/);
});

test('Stok kartı logoları güncel ilanların satış durumunu kullanır',()=>{
 const providers=['Amazon Türkiye','n11','idefix','Koçtaş','PTT AVM'];
 const amazon={provider:'Amazon Türkiye',saleActive:false,quantity:0};
 const listings=[amazon,{provider:'n11',saleActive:false},{provider:'n11',saleActive:true,quantity:0},
  {provider:'idefix',saleActive:null},{provider:'Koçtaş',saleActive:true,catalogPresent:false}];
 const html=productMarketplaces(providers,listings);
 assert.match(html,/class="listing-sale-closed" title="Amazon Türkiye · Satışa kapalı"/);
 assert.match(html,/alt="Amazon Türkiye · Satışa kapalı"[\s\S]*?<span class="marketplace-sale-closed-mark" aria-hidden="true">×<\/span>/);
 assert.equal((html.match(/marketplace-sale-closed-mark/g)||[]).length,2);
 assert.match(html,/class="listing-sale-closed" title="n11 · Stok yok"/);
 assert.match(html,/role="listitem" title="idefix · Doğrulama bekliyor"/);
 assert.doesNotMatch(html,/Koçtaş|PTT AVM/);
 const updated=productMarketplaces(providers,[{...amazon,saleActive:true,quantity:9},...listings.slice(1),{provider:'n11',saleActive:true,quantity:2}]);
 assert.match(updated,/role="listitem" title="n11 · Satışa açık"/);
 assert.equal(marketplaceStockSaleLabel({health:'current',saleActive:true,quantity:0}),'Stok yok');
 assert.equal(marketplaceStockSaleLabel({health:'stale',saleActive:true,quantity:1}),'Doğrulama bekliyor');
 assert.equal(marketplaceStockSaleLabel({health:'current',saleActive:true,quantity:null}),'Doğrulama bekliyor');
 assert.match(updated,/role="listitem" title="Amazon Türkiye · Satışa açık"/);
 assert.doesNotMatch(updated,/listing-sale-closed|marketplace-sale-closed-mark/);
});
test('Stok kartı menüsü aynı işlemleri ve rol sınırlarını korur',()=>{
 const item={key:'one',title:'Örnek <kart>',storeQuantity:0,manual:true,marketplaceStocks:[{}],marketplaceStockTargets:[{}]};
 const opts={store:true,online:true};
 const standard=inventoryRowActions(item,true,opts);
 const compact=inventoryRowActions(item,true,{...opts,actionMenu:true});
 const actionNames=html=>[...html.matchAll(/data-([a-z-]+)="one"/g)].map(match=>match[1]);
 assert.deepEqual(actionNames(compact),actionNames(standard));
 assert.doesNotMatch(compact,/data-product-open/);
 assert.match(compact,/<details name="stock-card-actions"[^>]*>\s*<summary[^>]*Örnek &lt;kart&gt; işlemleri/);
 assert.doesNotMatch(standard,/<details/);
 const limited=inventoryRowActions(item,false,{...opts,actionMenu:true,capabilities:{viewMovements:true,viewSales:false,viewMarketplaceStocks:false,recordStoreSale:false}});
 assert.deepEqual(actionNames(limited),['stock-history']);
});
test('Geçici hata gizli kalır; kesintili denemede beş dakika sonra gösterilir ve başarılı aktarımda kapanır',()=>{
 const failed={provider:'n11',state:'retry',error:'timeout',lastSuccess:'old'};
 let result=persistentInventoryErrors({},[failed],0);assert.equal(result.visible,false);
 result=persistentInventoryErrors(result.state,[{...failed,state:'running',error:null}],299999);assert.equal(result.visible,false);
 result=persistentInventoryErrors(result.state,[failed],300000);assert.equal(result.visible,true);
 result=persistentInventoryErrors(result.state,[{...failed,state:'complete',error:null,lastSuccess:'new'}],300001);
 assert.equal(result.visible,false);assert.deepEqual(result.state,{});
});

test('Stok hesaplama işi de aynı gecikme ve iyileşme kuralına uyar',()=>{
 const sources=inventoryErrorSources({progress:{providers:[{provider:'n11',state:'complete'}]},sync:{error:'Geçici kesinti',lastSuccess:'old'}});
 let result=persistentInventoryErrors({},sources,0);assert.equal(result.visible,false);
 result=persistentInventoryErrors(result.state,sources,300000);assert.equal(result.visible,true);
 result=persistentInventoryErrors(result.state,inventoryErrorSources({sync:{error:null,lastSuccess:'new'}}),300001);
 assert.equal(result.visible,false);
});
