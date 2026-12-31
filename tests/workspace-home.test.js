import {readFile} from 'node:fs/promises';
import test from 'node:test';
import assert from 'node:assert/strict';
import {workspaceNavigation} from '../public/workspace-navigation.js';


const state={
 company:2,user:{id:1,role:'admin'},view:'overview',companies:[{id:2,name:'Fiesta Ankastre'}],
 data:{company:{id:2,name:'Fiesta Ankastre'},marketplaceQuestionsPending:4,
  workspaceAccess:{pages:{inventory:'shown'},grants:{inventory:{view:true,viewMarketplaceStocks:true}}},
  inventoryLayout:{marketplaceChannels:['n11','Hepsiburada'],newProductWorkflow:true,settings:{mode:'marketplace'}},
  operationShortcuts:{mailboxes:['example@example.test'],marketplaces:[
   {name:'n11',url:'https://so.n11.com/'},{name:'Pazarama',url:'https://example.test/off'}
  ]}
 }
};
const render=value=>workspaceNavigation({},value,false,true);

test('Only the current Fiesta administrator sees the invoice workspace next to profit estimates',()=>{
 const fiesta={...state,company:4,companies:[{id:4,name:'FIESTA ANKASTRE'}],data:{...state.data,company:{id:4,name:'FIESTA ANKASTRE'}}};
 const list=ids(render(fiesta));
 assert.ok(list.includes('parasutInvoices'));
 assert.equal(list.indexOf('parasutInvoices')+1,list.indexOf('profitEstimate'));
 for(const other of [state,{...fiesta,demo:true},{...fiesta,user:{id:3,role:'client'}},{...fiesta,data:state.data}]){
  assert.doesNotMatch(render(other),/data-parasut-invoices/);
 }
});

const ids=html=>[...html.matchAll(/data-home-item="([^"]+)"/g)].map(m=>m[1]);
const pageIds=html=>ids(html).filter(id=>!['profitEstimate','competitorAnalysis'].includes(id));
const legacyIds=html=>[...html.matchAll(/<button [^>]*(?:data-nav="([^"]+)"|aria-controls="workspace-shortcuts-([^"]+)")[^>]*>/g)].map(m=>m[1]||m[2]);
const full={...state,data:{...state.data,shopifyAvailable:true}};

test('home features Shopify and retains only the seller panel toggle',()=>{
 const html=render(full);
 assert.deepEqual(ids(html),['overview','fileCenter','orders','inbox','returns','stockCards','shipments','mailboxes','shopify','financeProfitability','analytics','payments','profitEstimate','competitorAnalysis','support','connections']);
 assert.deepEqual(legacyIds(workspaceNavigation({},full)).filter(id=>id!=='marketplaces').sort(),pageIds(html).sort());
 assert.match(html,/data-home-item="shopify" data-nav="shopify" data-home-featured/);
 assert.match(html,/class="home-sellers" data-workspace-shortcut-toggle[^>]*aria-controls="workspace-shortcuts-marketplaces"/);
 assert.deepEqual([...html.matchAll(/data-menu-group="([^"]+)"/g)].map(m=>m[1]),['management','operations','finance','system']);
 assert.doesNotMatch(html,/data-home-group=|data-home-stock=|\sstyle\s*=/i);
 assert.match(html,/data-question-count[^>]*>4</);
});

test('profit estimate opens from Finance for administrators of the selected store only',()=>{
 for(const id of [1,2,3,99]){
  const company={id,name:'Store '+id};
  const value={...full,company:id,companies:[company],data:{...full.data,company}};
  const html=render(value);
  assert.equal(html.match(/data-profit-estimate/g)?.length,1);
  assert.match(html.split('data-menu-group="finance"')[1].split('</section>')[0],/data-home-item="profitEstimate" data-profit-estimate[^>]*>.*Tahmini Kâr/);
  assert.doesNotMatch(render({...value,demo:true}),/data-profit-estimate/);
  assert.doesNotMatch(render({...value,company:id+1}),/data-profit-estimate/);
  for(const storeRole of ['store_manager','store_admin','accounting_logistics']){
   const user={id:23,role:'client',storeRole,companyId:id};
   assert.doesNotMatch(workspaceNavigation({payments:'Hakedişlerim',analytics:'Analiz ve Raporlar'},{...value,user},false,true),/data-profit-estimate|Tahmini Kâr/);
  }
 }
});

test('Vizyona admin home places shipments and deliveries first without reordering the fixed menu',()=>{
 const company={id:1,name:'VİZYONA'};
 const value={company:1,user:{id:2,role:'admin'},companies:[company],data:{company,
  workspaceAccess:{cityProductsAvailable:true,pages:{cityProducts:'shown'},grants:{cityProducts:{view:true}}}}};
 const operations=items=>items.filter(id=>['shipments','deliveries','stockCards','returns','cityProducts'].includes(id));
 assert.deepEqual(operations(ids(render(value))),['shipments','deliveries','stockCards','returns','cityProducts']);
 assert.deepEqual(operations(legacyIds(workspaceNavigation({},value))),['returns','stockCards','deliveries','shipments','cityProducts']);
});

test('store-specific logistics links and personal page visibility match the original directory',()=>{
 const company={id:3,name:'Terzioğlu Shop'};
 const value={...full,company:3,companies:[company],data:{...full.data,company}};
 assert.deepEqual(legacyIds(workspaceNavigation({},value)).filter(id=>id!=='marketplaces').sort(),pageIds(render(value)).sort());
 assert(ids(render(value)).includes('deliveries'));assert(!ids(render(value)).includes('cityProducts'));
 const names={overview:'Genel bakış',inventory:'Stok Kartları',orders:'Siparişler',shopify:'Shopify'};
 const client={...value,user:{id:7,role:'client',companyId:3},data:{...value.data,workspaceAccess:{pages:{overview:'shown',inventory:'hidden',orders:'hidden'},grants:{overview:{view:true}}},operationShortcuts:null,shopifyAvailable:false}};
 const html=workspaceNavigation(names,client,false,true);
 assert.deepEqual(ids(html),legacyIds(workspaceNavigation(names,client)));
 assert(ids(html).includes('overview'));assert(!ids(html).some(id=>['inventory','orders','shopify','stockCards'].includes(id)));
});

test('product logos require a matching store, a connected catalogue and inventory access',()=>{
 const html=render(full);
 assert.deepEqual([...html.matchAll(/data-home-market="([^"]+)"/g)].map(m=>m[1]),['Hepsiburada','n11']);
 assert.match(html,/https:\/\/so\.n11\.com/);assert.doesNotMatch(html,/example\.test\/off/);
 assert.match(html,/example@example\.test/);
 const wrong=render({...full,company:5});
 assert.doesNotMatch(wrong,/data-home-market=|so\.n11\.com|example@example\.test/);
 assert.equal(render({...state,user:{role:'guest'}}),'');
 const user={id:8,role:'client',companyId:2};
 const client={...state,user,data:{...state.data,inventoryLayout:{},workspaceAccess:{pages:{inventory:'hidden'},grants:{}}}};
 const limited=workspaceNavigation({},client,false,true);
 assert.doesNotMatch(limited,/data-home-market=/);assert.match(limited,/class="home-sellers"/);assert.match(limited,/so\.n11\.com/);
});

test('home preserves original positions without both cards and keeps the logo strip',()=>{
 const noShopify={...state,data:{...state.data,shopifyAvailable:false}};
 const noMarkets={...full,data:{...full.data,operationShortcuts:null}};
 assert.deepEqual(pageIds(render(noShopify)),legacyIds(workspaceNavigation({},noShopify)).filter(id=>id!=='marketplaces'));
 assert.doesNotMatch(render(noShopify),/data-home-featured/);
 assert.match(render(noMarkets),/data-home-item="shopify" data-nav="shopify" data-home-featured/);
 assert.equal(render(noShopify).split('class="home-markets"')[1],render(full).split('class="home-markets"')[1]);
});

test('both roles keep the featured card in operations above the system row',()=>{
 for(const role of ['admin','client']){
  const user={id:1,role,companyId:2};
  for(const shopifyAvailable of [true,false]){
   const value={...full,user,data:{...full.data,shopifyAvailable}};
   const html=workspaceNavigation({overview:'Genel bakış',shopify:'Shopify',inventory:'Stok Kartları',support:'Destek',connections:'Bağlantı kontrolü'},value,false,true);
   const group=id=>html.split('data-menu-group="'+id+'"')[1]?.split('</section>')[0]||'';
   assert.ok(!ids(group('management')).includes('shopify'));
   assert.equal(group('operations').includes('data-home-featured'),shopifyAvailable);
   assert.ok(!ids(html).includes('marketplaces'));
   assert.equal(ids(html).includes('shopify'),shopifyAvailable);
   assert.doesNotMatch(html,/data-aligned-home/);
  }
 }
});

test('store overview uses the requested directory without cross-store controls or new action grants',()=>{
 const items=['overview','fileCenter','orders','inbox','returns','inventory','shipments','mailboxes','shopify','financeProfitability','analytics','payments','support','connections'];
 const names=Object.fromEntries([...items,'cityProducts','deliveries'].map(k=>[k,k]));
 const pages=Object.fromEntries(Object.keys(names).map(k=>[k,'shown']));
 const grants=Object.fromEntries(Object.keys(names).map(k=>[k,{view:true,viewCancelledRecords:true}]));
 for(const id of [2,4]){
  const user={role:'client',id:10,companyId:id};
  const data={...full.data,company:{id},workspaceAccess:{pages,grants,storeOverview:true,overviewLayout:'tabs'}};
  const show=(overrides={})=>workspaceNavigation(names,{company:id,user,data,...overrides},false,true);
  const html=show();
  assert.deepEqual(ids(html),items);
  assert.match(html,/Stok Yönetimi/);
  assert.match(html,/Kargo Fişleri/);
  assert.doesNotMatch(html,/data-nav="(?:customers|users|settings|deliveries|cityProducts)"/);
  assert.deepEqual(ids(show({data:{...data,operationShortcuts:null,shopifyAvailable:false}})),items);
  assert.doesNotMatch(show({user:{...user,companyId:1}}),/data-nav="inbox"/);
  assert.doesNotMatch(show({data:{...data,workspaceAccess:{pages,grants}}}),/data-nav="inbox"/);
 }
});

import {homeMarketplacePrices} from '../public/home-marketplace-products.js';
import {customerCan} from '../public/customer-access.js';
import {stockCardsView} from '../public/stock-cards-view.js';

test('Vizyona clients open stock cards and categories directly and see connected channels without prices',()=>{
 for(const storeRole of ['accounting_logistics','store_manager','store_admin']){
  const client=structuredClone(state);
  client.user={role:'client',id:3,companyId:2};
  const access=client.data.workspaceAccess;
  Object.assign(access,{storeRole,vizyonaClient:true});
  Object.assign(access.grants.inventory,{viewMarketplaceStocks:false,viewSales:true,editStock:true,editPurchasePrice:true,recordStoreSale:true});
  for(const page of ['inbox','returns','financeProfitability']){
   access.pages[page]='shown';
   access.grants[page]={view:true,viewCancelledRecords:true};
   assert.equal(customerCan(client,page),false);
  }
  const home=workspaceNavigation({inventory:'Stok Yönetimi'},client,false,true);
  assert.match(home,/data-inventory-entry="cards"/);
  assert.match(home,/data-inventory-entry="categories"/);
  assert.doesNotMatch(home,/data-nav="inventory"|Stok Yönetimi/);
  assert.match(home,/data-home-market="n11"/);
  for(const action of ['editStock','editPurchasePrice','recordStoreSale'])assert.equal(customerCan(client,'inventory',action),false);
  assert.equal(customerCan(client,'inventory','viewSales'),true);
  assert.equal(homeMarketplacePrices(client,{showPrices:true}),false);
  access.vizyonaClient=false;
  assert.equal(homeMarketplacePrices(client,{showPrices:true}),true);
  assert.doesNotMatch(workspaceNavigation({inventory:'Stok Yönetimi'},client,false,true),/data-inventory-entry|data-home-market=/);
 }
 const model={section:'categories',categoryOptions:[],managedCategories:[{id:1,path:'Test'}]};
 assert.match(stockCardsView(model),/data-stock-category-filter/);
 assert.doesNotMatch(stockCardsView(model),/data-stock-category-edit|data-stock-channel-template/);
 assert.match(stockCardsView({...model,admin:true}),/data-stock-category-edit/);
});

test('Vizyona home prioritizes only enabled shipment and delivery actions',()=>{
 const client=structuredClone(state);
 client.user={role:'client',companyId:2,id:8};
 client.data.company.name=client.companies[0].name='VİZYONA';
 client.data.workspaceAccess.vizyonaClient=true;
 for(const ids of [['shipments','deliveries'],['deliveries'],['shipments'],[]]){
  for(const id of ['overview','shipments','deliveries']){
   client.data.workspaceAccess.pages[id]='shown';
   client.data.workspaceAccess.grants[id]={view:id==='overview'||ids.includes(id)};
  }
  const html=workspaceNavigation(Object.fromEntries([...ids,'overview','inventory'].reverse().map(id=>[id,id])),client,false,true);
  assert.match(html,/home-sections vizyona-home/);
  assert.deepEqual([...html.matchAll(/data-nav="(shipments|deliveries)"/g)].map(match=>match[1]),ids);
  assert.equal(html.includes('vizyona-priority'),!!ids.length);
  assert.equal(html.includes('Şehir Dışı Sevkiyatlar'),ids.includes('shipments'));
  assert.equal(html.includes('Teslimatlar'),ids.includes('deliveries'));
  assert.ok(html.indexOf('vizyona-tools')>html.indexOf('vizyona-priority'));
  assert.ok(html.indexOf('home-markets')>html.indexOf('vizyona-tools'));
 }
 assert.doesNotMatch(render(state),/vizyona-home/);
});

import {calendarToday} from '../public/calendar-date.js';
test('Vizyona daily totals precede markets, with amounts and order links independently restricted',()=>{
 const client=structuredClone(state);
 client.user={role:'client',companyId:2,id:10};
 client.data.workspaceAccess.vizyonaClient=true;
 client.data.homeDay={date:calendarToday(),showAmounts:true,channels:[{channel:'n11',orders:2,turnoverCents:800,grossCents:1000,cancelCents:200}]};
 const html=render(client);
 assert.match(html,/Toplam Ciro/);
 assert.ok(html.indexOf('home-daily')<html.indexOf('home-markets'));
 assert.doesNotMatch(html,/data-nav="orders"|data-daily-orders|10,00|İptal|İade/);
 client.data.workspaceAccess.storeRole='accounting_logistics';
 const logistics=render(client);
 assert.match(logistics,/Günün özeti/);
 assert.doesNotMatch(logistics,/Toplam Ciro|8,00|₺/);
});

test('shared home follows the available width even on ultrawide displays',async()=>{
 const css=await readFile(new URL('../public/workspace-home.css',import.meta.url),'utf8');
 const hub=css.match(/html body #app \.workspace>\[data-home-hub\]\s*\{([^}]+)\}/)?.[1]??'';
 assert.match(hub,/;width:100%;/);
 assert.match(hub,/;max-width:none;/);
});

test('Vizyona priority scenes are local assets scoped to their own actions',async()=>{
 const base=new URL('../public/',import.meta.url);
 const css=await readFile(new URL('workspace-home.css',base),'utf8');
 for(const id of ['shipments','deliveries']){
  const asset='assets/home-vizyona-'+id+'.svg';
  const rules=css.split('}').filter(rule=>rule.includes(asset));
  assert.equal(rules.length,1);
  assert.ok(rules[0].includes('.vizyona-home .vizyona-priority [data-home-item='+id+']'));
  const scene=await readFile(new URL(asset,base),'utf8');
  assert.match(scene,/<svg[^>]+viewBox=["']0 0 420 230["']/);
  assert.doesNotMatch(scene,/<(?:script|foreignObject)\b|href=["'](?:http|data:)/i);
 }
});

test('Vizyona current month is independent of historical selection and never mixes turnover and counts',()=>{
 const client=structuredClone(state);
 client.user={role:'client',companyId:2,id:10};
 client.month='2020-01';
 client.data.workspaceAccess.vizyonaClient=true;
 client.data.homeMonth={month:calendarToday().slice(0,7),showAmounts:true,channels:[
  {channel:'n11',orders:1,turnoverCents:7500,cancelCents:500,returnCents:400},
  {channel:'Trendyol',orders:4,turnoverCents:2500}
 ]};
 const chart=render(client);
 assert.match(chart,/Bu Ay · Satış dağılımı/);
 assert.match(chart,/data-end="0.75"/);
 assert.match(chart,/100,00/);
 assert.doesNotMatch(chart,/İptal|İade|cancelCents|returnCents/);
 client.data.workspaceAccess.storeRole='accounting_logistics';
 const counts=render(client);
 assert.match(counts,/data-end="0.2"/);
 assert.match(counts,/Sipariş dağılımı/);
 assert.doesNotMatch(counts,/Ciro|₺|100,00|0\.75/);
 client.data.homeMonth.channels[0].orders=null;
 assert.match(render(client),/Veri bekleniyor/);
 client.data.homeMonth.month='2020-01';
 assert.doesNotMatch(render(client),/data-sales-segment/);
});

test('one sales card per selected store follows menu groups and respects amount visibility',()=>{
 for(const role of ['admin','client']){
  const view=structuredClone(state);
  view.user={role,id:12,companyId:2};
  view.data.homeMonth={month:calendarToday().slice(0,7),showAmounts:true,channels:[{channel:'n11',orders:3,turnoverCents:98765}]};
  const html=render(view);
  assert.equal(html.match(/class="home-sales-summary"/g)?.length,1);
  assert.equal(html.match(/class="home-daily-rim"/g)?.length,1);
  assert.doesNotMatch(html,/stroke-dasharray|stroke-dashoffset/);
  assert.ok(html.indexOf('home-sections')<html.indexOf('home-sales-summary'));
  assert.match(html,/987,65/);
  view.data.sensitiveVisibility={turnover:false};
  assert.doesNotMatch(render(view),/987,65/);
  view.company=33;
  assert.doesNotMatch(render(view),/home-sales-summary|987,65/);
 }
});
