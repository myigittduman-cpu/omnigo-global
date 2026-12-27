import test from 'node:test';
import assert from 'node:assert/strict';
import {operations,cargoLabels} from '../public/demo/operations.js';
import {access,inventory} from '../public/demo/workspace-data.js';
import {company,user,providers,shipmentRows,today} from '../public/demo/data.js';
import {exampleRows} from '../public/demo/assistant.js';
import {competitorTable} from '../public/competitor-analysis.js';
import {profitLeaders} from '../public/profit-leaders.js';
import {profitabilityRows} from '../public/profitability-table.js';
import {deliveryPackageLabels} from '../public/delivery-package-barcodes.js';
import {stockCardsView} from '../public/stock-cards-view.js';
import {marketplaceSummary,marketplaceMatrix,marketplaceDetail} from '../public/marketplace-status-view.js';
import {changesView} from '../public/marketplace-changes.js';
import {setProjection} from '../public/inventory-set-projection.js';

const read=(route,params={})=>operations(route,new URLSearchParams(params),{},'GET');
const state={company:company.id,user,data:{company,workspaceAccess:access,inventoryLayout:{marketplaceChannels:providers}}};

test('demo reads exclude writes, unrelated API calls and other companies',()=>{
 for(const route of ['/returns','/inbox/notifications','/finance/profitability','/inventory/categories']){
  assert.equal(read(route,{company:1}),undefined);
  assert.equal(operations(route,new URLSearchParams(),{company:1},'GET'),undefined);
  for(const method of ['POST','PUT','DELETE'])assert.equal(operations(route,new URLSearchParams(),{},method),undefined);
 }
 assert.equal(read('/inventory/commands'),undefined);
 assert.equal(read('/inventory/marketplace-products',{provider:'unknown'}),undefined);
});

test('demo questions have matching read-only conversations and provider filters',()=>{
 const waiting=read('/inbox/notifications');
 assert.equal(waiting.total,providers.length);
 assert.equal(waiting.waitingProviderCounts.koctas,1);
 const {items}=read('/inbox/notifications',{provider:'koctas',status:'answered',q:'kurulum'});
 assert.equal(items.length,1);
 const thread=read('/inbox/threads/'+items[0].threadId);
 assert.equal(thread.provider,'Koçtaş');
 assert.equal(thread.messages[1].body,items[0].replyBody);
 assert.equal(thread.replySupported,false);
 assert.equal(read('/inbox/threads/99999'),undefined);
});

test('demo returns and cancellations honor status, type and search filters',()=>{
 assert.equal(read('/returns',{search:'ORNEK-TALEP'}).total,1);
 assert.equal(read('/returns',{type:'all'}).total,2);
 assert.equal(read('/returns',{type:'cancellation',provider:'pazarama',status:'approved'}).total,1);
 assert.equal(read('/returns',{type:'return',provider:'pazarama'}).total,0);
});

test('demo categories and offer analysis render the same catalog and prices as the assistant',()=>{
 const categories=read('/inventory/categories').items;
 const {categories:categoryOptions}=inventory(new URLSearchParams());
 assert.deepEqual(categories.map(item=>item.id),categoryOptions.map(item=>item.value));
 const view=stockCardsView({section:'categories',categoryOptions,managedCategories:categories,admin:false});
 assert.doesNotMatch(view,/NaN|undefined/);
 for(const item of categories)assert.equal(item.count,inventory(new URLSearchParams({stockCategory:item.id})).total);
 for(const provider of providers){
  const data=read('/inventory/marketplace-products',{provider,pageSize:100});
  assert.deepEqual(data.items.map(row=>[row.sku,row.priceCents,row.competitorCents]),exampleRows(provider).map(row=>[row.sku,row.sale,row.offer]));
  for(const filter of ['won','lost','mine','other','priced']){
   assert.match(competitorTable(state,provider,data,Date.now(),filter),/<table>/);
  }
  assert.equal(read('/inventory/marketplace-products',{provider,query:data.items[0].sku}).total,1);
 }
});

test('demo comparison supports stock cards, query, presence, export and read-only product details',()=>{
 const path='/inventory/marketplace-status';
 const data=read(path,{provider:'',page:0,pageSize:10,query:'',filter:'all',company:company.id});
 assert.equal(data.total,inventory(new URLSearchParams()).total);
 assert.match(marketplaceSummary(data),/8 stok kartı/);
 assert.match(marketplaceMatrix(data),/data-comparison-product/);
 const [first]=data.items;
 const detail=read(path,{key:first.key,resolveAlias:1});
 assert.equal(detail.resolvedKey,first.key);
 assert.deepEqual(detail.items,[first]);
 assert.doesNotMatch(marketplaceDetail(detail,first,false),/data-create-market|NaN|undefined/);
 for(const provider of providers){
  const listing=read('/inventory/marketplace-products',{provider,query:first.sku}).items[0];
  const {items,providers:channels}=read(path,{provider,query:first.sku,filter:'active'});
  assert.equal(items.length,1);
  assert.equal(items[0].markets[provider].priceCents,listing.priceCents);
  assert.equal(items[0].markets[provider].quantity,listing.quantity);
  assert.equal(channels.find(item=>item.name===provider).activeCount,data.total);
 }
 const pair={provider:'n11',target:'Koçtaş',presence:'present'};
 const result=read(path,{...pair,export:'xlsx'});
 assert.equal(result.company,company.id);
 assert.equal(result.total,result.items.length);
 assert.equal(result.presenceCounts.present,data.total);
 assert.equal(read(path,{...pair,presence:'missing'}).total,0);
 assert.equal(read(path,{filter:'closed'}).total,0);
 assert.equal(read(path,{provider:'unconnected'}),undefined);
 assert.equal(read(path,{...pair,target:'n11'}),undefined);
});

test('demo comparison provides change history and set projections without enabling updates',()=>{
 const data=read('/inventory/set-analysis');
 assert.equal(data.canSave,false);
 const first=data.cards[0],second=data.cards[1];
 const result=setProjection([first,second],'n11');
 assert.equal(result.priceCents,first.markets.n11.priceCents+second.markets.n11.priceCents);
 assert.equal(result.quantity,Math.min(first.markets.n11.quantity,second.markets.n11.quantity));
 const changes=read('/inventory/marketplace-changes',{key:first.key,provider:'n11'});
 assert.equal(changes.total,1);
 assert.match(changesView(changes.items),/Stok adedi/);
 assert.equal(changes.items[0].changes[0].after,first.markets.n11.quantity);
 for(const route of ['/inventory/marketplace-stock','/inventory/set-analysis','/inventory/marketplace-status']){
  assert.equal(operations(route,new URLSearchParams(),{},'POST'),undefined);
 }
});

test('demo profitability supports paging, single-day filters and reconciled figures',()=>{
 const path='/finance/profitability',first=read(path),second=read(path,{page:2});
 assert.equal(first.page,1);
 assert.equal(second.page,2);
 assert.ok(!second.rows.some(row=>first.rows.some(other=>row.orderNumber===other.orderNumber)));
 assert.equal(read(path,{from:today(),to:today()}).total,providers.length);
 for(const channel of providers){
  const {rows}=read(path,{channel});
  assert.equal(profitabilityRows(rows).length,rows.length);
  assert.equal(profitLeaders(rows).included,rows.length);
  assert.deepEqual(rows.map(row=>row.afterDeductionsCents-row.purchaseCents),exampleRows(channel).map(item=>item.profit));
 }
});

test('demo cargo labels are consistent across filtered and combined shipments without modifying the source',()=>{
 const source=shipmentRows(today().slice(0,7),'Pazarama')[0];
 const [row,combined]=cargoLabels({items:[source,{...source,id:source.id+100}]}).items;
 assert.equal(source.shippingLabels,undefined);
 assert.deepEqual(combined.shippingLabels,row.shippingLabels);
 assert.match(deliveryPackageLabels(row)[0].value,/^DEMO-/);
});
