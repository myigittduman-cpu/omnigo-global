import test from 'node:test';
import assert from 'node:assert/strict';
import {customerCan,customerPageVisible,shopifyPageVisible} from '../public/customer-access.js';
import {adminCanOpenHiddenPage,adminWorkspaceMenuAvailable} from '../public/admin-hidden-menus.js';
import {workspaceFocusCategory} from '../public/workspace-focus-model.js';
import {workspaceMenuLabelGroups} from '../public/workspace-menu-labels.js';
import {workspaceMenuTracks} from '../public/workspace-menu-columns.js';
import {clientPages,workspaceNavigation} from '../public/workspace-navigation.js';
import {portalNavigation} from '../public/portal-navigation.js';
import {icon} from '../public/ui.js';

const names={fileCenter:'Dosya Merkezi',orders:'Siparişler',inbox:'Pazaryeri Soruları',shopify:'Shopify'};
const workspace=role=>({
 company:2,user:{role,companyId:role==='client'?2:null},view:'shopify',
 data:{company:{id:2},shopifyAvailable:true,workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}
});
function managementLinks(markup){
 const group=markup.match(/<section[^>]*data-menu-group="management"[\s\S]*?<\/section>/)?.[0]??'';
 return [...group.matchAll(/data-nav="([^"]+)"/g)].map(match=>match[1]);
}

test('Shopify yönetim menüsünde Dosya Merkezi yanında ve yalnız bir kez yer alır',()=>{
 const state=workspace('admin');
 const html=workspaceNavigation(names,state);
 assert.deepEqual(managementLinks(html),['overview','fileCenter','shopify']);
 assert.equal(html.match(/data-nav="shopify"/g)?.length,1);
 assert.match(html,/data-nav="shopify"[^>]*aria-current="page"/);
 assert.ok(html.split('data-nav="shopify"')[1].split('</button>')[0].includes(icon('store')));
 assert.equal(workspaceFocusCategory('shopify'),'management');
 assert.equal(adminWorkspaceMenuAvailable(state,'shopify'),true);
 assert.equal(adminCanOpenHiddenPage(state,'shopify'),true);
 assert.equal(workspaceMenuLabelGroups.some(group=>group.items.some(([key])=>key==='shopify')),false);
 for(const mobile of [true,false])assert.doesNotMatch(portalNavigation(names,state,{mobile}),/data-nav="shopify"/);
});

test('Yetkili müşterinin Shopify bağlantısı diğer menü ve işlem izinlerini değiştirmez',()=>{
 const state=workspace('client');
 assert.ok(clientPages.includes('shopify'));
 assert.equal(customerPageVisible(state,'shopify'),true);
 assert.equal(customerCan(state,'shopify','export'),false);
 assert.equal(customerCan(state,'shopify','edit'),false);
 assert.equal(adminCanOpenHiddenPage(state,'shopify'),false);
 assert.deepEqual(managementLinks(workspaceNavigation(names,state)),['shopify']);
 assert.match(workspaceNavigation(names,state),/data-menu-group="operations"[\s\S]*?data-nav="orders"/);
 for(const mobile of [true,false])assert.doesNotMatch(portalNavigation(names,state,{mobile}),/data-nav="shopify"/);
});

test('Mağaza değişiminde eski izin taşınmaz ve sunucu izni olmadan Shopify açılamaz',()=>{
 for(const role of ['admin','client']){
  const state=workspace(role);
  for(const invalid of [
   {...state,data:null},{...state,data:{}},{...state,data:{shopifyAvailable:false}},
   {...state,data:{shopifyAvailable:'true'}},{...state,demo:true},{...state,company:null},
   {...state,company:3},{...state,user:{role:'client',companyId:3}},{...state,user:{role:'guest'}}
  ]){
   assert.equal(shopifyPageVisible(invalid),false);
   assert.equal(customerPageVisible(invalid,'shopify'),false);
   assert.equal(adminCanOpenHiddenPage(invalid,'shopify'),false);
   assert.doesNotMatch(workspaceNavigation(names,invalid),/data-nav="shopify"/);
  }
 }
});

test('Uzun soru başlığı dar ekranda kelimelerden bölünür, dikey ayrımlar aynı hizada kalır',()=>{
 const strip=(width,...sizes)=>({width,gap:6,widths:sizes.map(([preferred,minimum=preferred])=>({preferred,minimum}))});
 const management=strip(550,[100,70],[120,80],[90],[170,100],[70]);
 const operations=strip(550,[100,70],[120,80],[80],[85],[90],[80]);
 const [first,second]=workspaceMenuTracks([management,operations]);
 assert.deepEqual(first.slice(0,4),second.slice(0,4));
 assert.equal(first[2],90);
 assert.equal(first[4],70);
 assert.ok(first[3]>=100&&first[3]<170);
 assert.ok(second.reduce((sum,n)=>sum+n,0)+30<=550);
 assert.deepEqual(workspaceMenuTracks([strip(162,[120],[100],[80])]),[[60,50,40]]);
});
