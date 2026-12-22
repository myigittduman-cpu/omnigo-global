import test from 'node:test';
import assert from 'node:assert/strict';
import {UPDATE_STORAGE_KEY,readPendingUpdate,rememberUpdate,releaseAtLeast,requiredWindowsUpdate,requiredWebUpdate} from '../public/web-update-state.js';
import {updateWorkInProgress} from '../public/web-update.js';
test('Güncelleme yalnız geçerli, güncel sürüm bilgisini taşır; eski veya bozuk metadata açılışı engellemez',()=>{
 const values=new Map(),storage={getItem:key=>values.get(key)||null,setItem:(key,value)=>values.set(key,value)};
 rememberUpdate(storage,'0.9.271',1000);assert.deepEqual(readPendingUpdate(storage,2000),{version:'0.9.271',createdAt:1000});
 assert.equal(readPendingUpdate(storage,901000),null);assert.equal(readPendingUpdate(storage,999),null);
 assert.throws(()=>rememberUpdate(storage,'https://example.invalid',1000));
 assert.deepEqual(Object.keys(JSON.parse(values.get(UPDATE_STORAGE_KEY))).sort(),['createdAt','version']);
 values.set(UPDATE_STORAGE_KEY,'invalid');assert.equal(readPendingUpdate(storage),null);
 assert.equal(readPendingUpdate({getItem(){throw Error('Storage unavailable');}}),null);
});
test('Logo karesi taşınabilir, alan yetersizse güncelleme bilgisi korunur',()=>{
 const values=new Map();
 const logo={png:'data:image/png;base64,AAAA',angle:128};
 const storage={getItem:key=>values.get(key),setItem:(key,value)=>values.set(key,value)};
 rememberUpdate(storage,'0.9.826',1000,logo);
 assert.deepEqual(readPendingUpdate(storage,2000)?.logo,logo);
 const limited={getItem:storage.getItem,setItem(key,value){
  if(value.includes('"logo"'))throw Error('Storage quota');
  values.set(key,value);
 }};
 rememberUpdate(limited,'0.9.826',1500,logo);
 assert.deepEqual(readPendingUpdate(limited,2000),{version:'0.9.826',createdAt:1500});
});
test('Eksik sürüm başarı sayılmaz; yeni ara sürüm de hedef güncellemeyi karşılar',()=>{
 assert.equal(releaseAtLeast('0.9.271','0.9.271'),true);assert.equal(releaseAtLeast('0.10.0','0.9.271'),true);
 assert.equal(releaseAtLeast('0.9.270','0.9.271'),false);assert.equal(releaseAtLeast(undefined,'0.9.271'),false);
});
test('Windows zorunlu güncellemesi eski yönetici ve müşteri sürümlerini kapsar',()=>{
 const release={version:'0.9.809',requiredWindows:{admin:'0.2.73',client:'0.2.73'}};
 for(const audience of ['admin','client','fiesta']){
  assert.equal(requiredWindowsUpdate(release,audience,'0.2.72'),'0.2.73');
  assert.equal(requiredWindowsUpdate(release,audience,'0.2.73'),null);
  assert.equal(requiredWindowsUpdate(release,audience,'0.2.74'),null);
  assert.equal(requiredWindowsUpdate(release,audience,'invalid'),null);
 }
 assert.equal(requiredWindowsUpdate(release,'other','0.2.72'),null);
 assert.equal(requiredWindowsUpdate({version:'0.9.808'},'admin','0.2.72'),null);
 const protectedRollout={...release,version:'0.9.829',requiredWindows:{admin:'0.2.75',client:'0.2.75'},requiredWindowsLegacyClientFrom:'0.2.74',requiredWeb:'0.9.829'};
 assert.equal(requiredWindowsUpdate(protectedRollout,'client','0.2.73','legacy'),null);
 assert.equal(requiredWindowsUpdate(protectedRollout,'client','0.2.74','legacy'),'0.2.75');
 assert.equal(requiredWindowsUpdate(protectedRollout,'client','0.2.74','store'),null);
 assert.equal(requiredWebUpdate(protectedRollout,null),'0.9.829');
 assert.equal(requiredWebUpdate(protectedRollout,'0.9.829'),null);
});
test('Güncelleme penceresi aktif form, dosya yükleme veya sevkiyat taslağını yarıda kesmez',()=>{
 const original=globalThis.document;let dialogs=[],forms=[],shipment=null;
 globalThis.document={querySelectorAll:selector=>selector==='dialog[open]'?dialogs:forms,querySelector:()=>shipment};
 try{
  assert.equal(updateWorkInProgress(),false);
  dialogs=[{id:'dialog'}];assert.equal(updateWorkInProgress(),true);
  dialogs=[{id:'webUpdateDialog'}];assert.equal(updateWorkInProgress(),false);
  shipment={shipmentUpdateBlocked:()=>true};assert.equal(updateWorkInProgress(),true);shipment=null;
  shipment={workspaceTabsBusy:check=>check([{elements:[{type:'text',value:'Taslak',defaultValue:''}]}])};
  assert.equal(updateWorkInProgress(),true);shipment=null;
  forms=[{elements:[{type:'text',value:'Taslak',defaultValue:''}]}];assert.equal(updateWorkInProgress(),true);
  forms=[{id:'loginForm',elements:[{name:'email',type:'text',value:'auto',defaultValue:''},{name:'rememberEmail',type:'checkbox',checked:true,defaultChecked:false}]}];
  assert.equal(updateWorkInProgress(),true);
  assert.equal(updateWorkInProgress({loginBehindModal:true}),false);
  forms[0].elements.push({type:'submit',disabled:true});
  assert.equal(updateWorkInProgress({loginBehindModal:true}),true);
  forms=[{id:'editor',elements:[{type:'text',name:'email',value:'draft',defaultValue:''}]}];
  assert.equal(updateWorkInProgress({loginBehindModal:true}),true);
  forms=[{elements:[{type:'file',files:[{}]}]}];assert.equal(updateWorkInProgress(),true);
  forms=[{elements:[{type:'text',value:'Aynı',defaultValue:'Aynı'}]}];assert.equal(updateWorkInProgress(),false);
 }finally{globalThis.document=original;}
});

test('Mobile launch checks use the current document even with missing or shared storage',()=>{
 const release={version:'0.9.929',requiredWeb:'0.9.929'};
 assert.equal(requiredWebUpdate(release,null,release.version),null);
 assert.equal(requiredWebUpdate(release,'0.9.928',release.version),null);
 assert.equal(requiredWebUpdate(release,release.version,'0.9.928'),release.version);
 assert.equal(requiredWebUpdate(release,null,undefined),release.version);
});

test('Standalone launch reads the release before login and removes only the reload marker',async()=>{
 const {runInNewContext}=await import('node:vm');
 const {readFile}=await import('node:fs/promises');
 const source=await readFile(new URL('../public/web-update-bootstrap.js',import.meta.url),'utf8');
 const window={},requests=[];
 let cleaned;
 runInNewContext(source,{window,URL,AbortSignal,navigator:{standalone:true,userAgent:'iPhone'},
  location:{href:'https://example.test/?view=orders&ogWebUpdate=123#list'},
  history:{replaceState:(_,title,url)=>{cleaned=url;}},
  fetch:async(url,options)=>{requests.push([url,options.cache]);return {ok:true,json:async()=>({version:'1.2.3'})};}});
 assert.equal(await window.__omnigoMobileLaunch,'1.2.3');
 assert.deepEqual(requests,[['/version.json','no-store']]);
 assert.equal(cleaned,'https://example.test/?view=orders#list');
});
