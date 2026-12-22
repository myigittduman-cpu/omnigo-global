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

const ids=html=>[...html.matchAll(/data-home-item="([^"]+)"/g)].map(m=>m[1]);
const legacyIds=html=>[...html.matchAll(/<button [^>]*(?:data-nav="([^"]+)"|aria-controls="workspace-shortcuts-([^"]+)")[^>]*>/g)].map(m=>m[1]||m[2]);
const full={...state,data:{...state.data,shopifyAvailable:true}};

test('home features Shopify and retains only the seller panel toggle',()=>{
 const html=render(full);
 assert.deepEqual(ids(html),['overview','fileCenter','orders','inbox','returns','stockCards','shipments','mailboxes','shopify','financeProfitability','analytics','payments','support','connections']);
 assert.deepEqual(legacyIds(workspaceNavigation({},full)).filter(id=>id!=='marketplaces').sort(),ids(html).sort());
 assert.match(html,/data-home-item="shopify" data-nav="shopify" data-home-featured/);
 assert.match(html,/class="home-sellers" data-workspace-shortcut-toggle[^>]*aria-controls="workspace-shortcuts-marketplaces"/);
 assert.deepEqual([...html.matchAll(/data-menu-group="([^"]+)"/g)].map(m=>m[1]),['management','operations','finance','system']);
 assert.doesNotMatch(html,/data-home-group=|data-home-stock=|\sstyle\s*=/i);
 assert.match(html,/data-question-count[^>]*>4</);
});

test('store-specific logistics links and personal page visibility match the original directory',()=>{
 const company={id:3,name:'Terzioğlu Shop'};
 const value={...full,company:3,companies:[company],data:{...full.data,company}};
 assert.deepEqual(legacyIds(workspaceNavigation({},value)).filter(id=>id!=='marketplaces').sort(),ids(render(value)).sort());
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
 assert.deepEqual(ids(render(noShopify)),legacyIds(workspaceNavigation({},noShopify)).filter(id=>id!=='marketplaces'));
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
