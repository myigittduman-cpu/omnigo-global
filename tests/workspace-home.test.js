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

test('home swaps both visible cards with their original navigation targets',()=>{
 const html=render(full);
 assert.deepEqual(ids(html),['overview','fileCenter','orders','inbox','marketplaces','returns','stockCards','shipments','mailboxes','shopify','financeProfitability','analytics','payments','support','connections']);
 assert.deepEqual(legacyIds(workspaceNavigation({},full)).sort(),ids(html).sort());
 assert.match(html,/data-home-item="shopify" data-nav="shopify" data-home-featured/);
 assert.match(html,/data-home-item="marketplaces" data-workspace-shortcut-toggle[^>]*aria-controls="workspace-shortcuts-marketplaces"/);
 assert.deepEqual([...html.matchAll(/data-menu-group="([^"]+)"/g)].map(m=>m[1]),['management','operations','finance','system']);
 assert.doesNotMatch(html,/data-home-group=|data-home-stock=|\sstyle\s*=/i);
 assert.match(html,/data-question-count[^>]*>4</);
});

test('store-specific logistics links and personal page visibility match the original directory',()=>{
 const company={id:3,name:'Terzioğlu Shop'};
 const value={...full,company:3,companies:[company],data:{...full.data,company}};
 assert.deepEqual(legacyIds(workspaceNavigation({},value)).sort(),ids(render(value)).sort());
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
 assert.doesNotMatch(limited,/data-home-market=/);assert.match(limited,/so\.n11\.com/);
});

test('home preserves original positions without both cards and keeps the logo strip',()=>{
 const noShopify={...state,data:{...state.data,shopifyAvailable:false}};
 const noMarkets={...full,data:{...full.data,operationShortcuts:null}};
 for(const value of [noShopify,noMarkets])assert.deepEqual(ids(render(value)),legacyIds(workspaceNavigation({},value)));
 assert.ok(!ids(render(noShopify)).includes('shopify'));
 assert.match(render(noShopify),/data-menu-group="operations"[^]*data-home-item="marketplaces"[^>]*data-home-featured/);
 assert.equal(render(noShopify).split('class="home-markets"')[1],render(full).split('class="home-markets"')[1]);
});
