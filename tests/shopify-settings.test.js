import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {shopifySettings,bindShopifySettings} from '../public/shopify-settings.js';
import {workspaceOperationShortcuts,operationShortcutPanels} from '../public/workspace-operation-shortcuts.js';
import {marketplaceSettingsView} from '../public/customer-marketplace-view.js';
import {bindTableSync} from '../public/settings-table-sync.js';
import {mutationPrompt} from '../public/action-confirmation.js';
import {shopifyPageVisible} from '../public/customer-access.js';
import {workspaceToken,sameWorkspace} from '../public/workspace-context.js';

const shopUrl='https://test-store.myshopify.com/admin';
const workspace=role=>({
 user:{id:8,role,companyId:2},company:2,companies:[{id:2,name:'Mağaza'}],view:'shopify',
 data:{shopifyAvailable:true,company:{id:2},operationShortcuts:{mailboxes:[],marketplaces:[
  {name:'Shopify',url:shopUrl},{name:'n11',url:'https://so.n11.com/selleroffice/'}
 ]}}
});

test('Shopify bağlantısı yalnızca kendi sayfasında ve yetkili hesaplarda açılır',()=>{
 for(const role of ['admin','client']){
  const state=workspace(role);
  const panels=operationShortcutPanels(workspaceOperationShortcuts(state));
  assert.doesNotMatch(panels,/shopify/i);
  assert.match(panels,/n11/);
  const controls=shopifySettings(state);
  assert.ok(controls.includes(shopUrl));
  assert.match(controls,/target="_blank" rel="noopener noreferrer"/);
  assert.equal(controls.includes('data-shopify-settings'),role==='admin');
  state.data.operationShortcuts.marketplaces[0].url='https://test-store.myshopify.com.invalid/admin';
  assert.doesNotMatch(shopifySettings(state),/data-shopify-admin-link/);
  state.data.operationShortcuts=null;
  assert.equal(shopifySettings(state).includes('data-shopify-settings'),role==='admin');
  state.data.shopifyAvailable=false;
  assert.equal(shopifySettings(state),'');
 }
 const state=workspace('admin');
 assert.equal(shopifySettings({...state,company:3}),'');
 assert.equal(shopifySettings({...state,demo:true}),'');
});

test('Mağaza bağlantısı masaüstü uygulamasındaki güvenli açma yolunu kullanır',()=>{
 const opened=[];
 const link={href:shopUrl,dataset:{},ownerDocument:{defaultView:{
  __OMNIGO_DESKTOP__:true,__OMNIGO_OPEN_WORKSPACE_LOGIN__:async url=>opened.push(url)
 }},addEventListener(type,fn){this[type]=fn;}};
 bindShopifySettings({querySelector:selector=>selector==='[data-shopify-admin-link]'?link:null},workspace('client'));
 const event={target:{closest:()=>link},preventDefault(){this.defaultPrevented=true;}};
 link.click(event);
 assert.deepEqual(opened,[shopUrl]);
 assert.equal(event.defaultPrevented,true);
});

test('Genel pazaryeri ayarları Shopify kartını göstermez ve diğer sağlayıcıları korur',()=>{
 const item={name:'Shopify',provider:'shopify',selected:true,configured:true};
 const view=marketplaceSettingsView([item,{name:'n11',provider:'n11'}],[item,{name:'Teknosa',provider:'teknosa'}]);
 assert.doesNotMatch(view,/shopify/i);
 assert.match(view,/data-marketplace="n11"/);
 assert.match(view,/data-marketplace="teknosa"/);
 const path='/management/marketplaces/shopify?company=2';
 for(const action of ['add','edit','hide','show','disconnect','delete','start']){
  assert.match(mutationPrompt(path,'POST',{action}),/Shopify/);
 }
 assert.doesNotMatch(mutationPrompt(path,'POST',{action:'start'}),/stok/i);
});

test('Veri aktarımı seçenekleri ve durumları yalnız genel pazaryerlerini içerir',async t=>{
 const stage={status:'ready'};
 const transfers=['Shopify','Teknosa'].map(name=>({name,provider:name.toLowerCase(),configured:true,orders:stage,stock:stage}));
 t.mock.method(globalThis,'fetch',async()=>Response.json({directTransfers:transfers,tables:[{key:'orders',providers:['n11']}]}));
 const status={},list={querySelector:()=>null},error={};
 const root={
  isConnected:true,addEventListener(){},setAttribute(){},
  querySelector:key=>({'[data-sync-run]':status,'[data-sync-tables]':list,'[data-sync-error]':error,'[data-sync-refresh]':{}})[key]
 };
 const dispose=bindTableSync({querySelector:()=>root},{id:2},()=>true,()=> 'Siparişler');
 t.after(dispose);
 await new Promise(resolve=>setImmediate(resolve));
 assert.equal(error.textContent,'');
 for(const block of [status,list]){
  assert.match(block.innerHTML,/Teknosa/);
  assert.doesNotMatch(block.innerHTML,/Shopify/i);
 }
});

function editorFixture(){
 const state=workspace('admin');
 const control=()=>({isConnected:true,addEventListener(type,fn){this[type]=fn;}});
 const button=control(),panel=control(),calls=[];
 const root={querySelector:key=>key==='[data-shopify-settings]'?button:null};
 const options={canLeave:true,granted:true,refreshed:0};
 const deps={
  shopifyPageVisible,sameWorkspace,workspaceToken,
  canLeaveDialogDrafts:async()=>options.canLeave,
  ensureMarketplaceAccess:async(_,company)=>{calls.push(company.id);return options.granted;},
  finishAccessCover(){},toast:message=>calls.push(message),
  api:async(path,method,body)=>{
   calls.push([path,method,body]);
   if(method==='GET')return {directConnections:[{provider:'amazontr'},{provider:'shopify',version:4}]};
  },
  openMarketEditor:async editor=>{options.editor=editor;return panel;}
 };
 const source=readFileSync(new URL('../public/shopify-settings.js',import.meta.url),'utf8')
  .replace(/^import .*;\r?\n/gm,'').replaceAll('export ','');
 const bind=Function(...Object.keys(deps),source+'\nreturn bindShopifySettings;')(...Object.values(deps));
 bind(root,state,{onSave:()=>options.refreshed++});
 return {state,options,button,panel,calls};
}

test('Mağaza ayarları kaydedilmemiş işlemleri, yönetici erişimini ve mağaza kapsamını korur',async()=>{
 const {state,options,button,panel,calls}=editorFixture();
 options.canLeave=false;
 await button.click();
 assert.deepEqual(calls,[]);
 options.canLeave=true;
 options.granted=false;
 await button.click();
 assert.deepEqual(calls,[2]);
 options.granted=true;
 await button.click();
 assert.deepEqual(calls.at(-1),['/management/marketplaces?company=2','GET',undefined]);
 assert.equal(options.editor.item.provider,'shopify');
 assert.equal(options.editor.direct,true);
 options.editor.onSaved({version:5});
 await options.editor.change('hide');
 assert.deepEqual(calls.at(-1),['/management/marketplaces/shopify?company=2','POST',{action:'hide',version:5}]);
 await panel.close();
 assert.equal(options.refreshed,1);
 state.company=3;
 assert.equal(options.editor.current(),false);
 const previous=calls.length;
 await button.click();
 assert.equal(calls.length,previous);
});
