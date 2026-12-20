import test from 'node:test';
import assert from 'node:assert/strict';
import {addDialogBack,bindManagementBack} from '../public/dialog-return.js';
import {watchDialogDrafts} from '../public/dialog-drafts.js';
import {openSettingsPageModal} from '../public/settings-page-modal.js';

function install(context,values){
 for(const [key,value] of Object.entries(values)){
  const previous=globalThis[key];
  globalThis[key]=value;
  context.after(()=>{if(previous===undefined)delete globalThis[key];else globalThis[key]=previous;});
 }
}
const tick=()=>new Promise(resolve=>setImmediate(resolve));
function workspace(context){
 const events=[],header={onclick:()=>events.push('close')};
 const dialog=Object.assign(new EventTarget(),{
  open:true,header,
  contains(node){return node===this.header;},
  querySelector(selector){
   if(selector==='.dialog-body')return {prepend(){}};
   return selector.includes('data-workspace-page-back')?this.header:null;
  },
  close(){this.open=false;events.push('close');this.dispatchEvent(new Event('close'));}
 });
 install(context,{document:{getElementById:()=>dialog,createElement:()=>({click(){return this.onclick();}})}});
 return {dialog,header,events};
}

test('Üst Geri, açık ayrıntı kapandıktan sonra kayıtlı dönüşü yalnız bir kez çalıştırır',async context=>{
 const {dialog,header,events}=workspace(context);
 addDialogBack(dialog,()=>events.push('parent'));
 dialog.addEventListener('omnigo-dialog-dismiss',event=>{event.preventDefault();events.push('detail');},{once:true});
 await header.onclick();
 assert.deepEqual(events,['detail']);
 assert.equal(dialog.open,true);
 await header.onclick();
 await tick();
 assert.deepEqual(events,['detail','close','parent']);
});

test('Taslak iptali ve onay sırasında değişen ekran önceki dönüşü engeller',async context=>{
 const {dialog,header,events}=workspace(context);
 let decision=false;
 watchDialogDrafts(dialog,'Ayarlar',{guard:{attach(){},dispose(){},canLeave:()=>decision}});
 const undo=bindManagementBack(dialog,()=>events.push('parent'));
 await header.onclick();
 decision=true;
 const leaving=header.onclick();
 dialog.header={};
 await leaving;
 assert.deepEqual(events,[]);
 undo();
 header.onclick();
 assert.deepEqual(events,['close']);
});

test('Yönetim ekranında özel adım dönüşü ve önceki düğme işlevi korunur',()=>{
 const header={onclick:()=>1},dialog={querySelector:selector=>selector==='.management-screen-back'?header:null};
 const undo=bindManagementBack(dialog,()=>2);
 assert.equal(header.onclick(),2);
 undo();
 assert.equal(header.onclick(),1);
});

test('Bağımsız ayarlar sayfasında Geri ve Escape önce bağlantı geçmişini izler',async context=>{
 const pages=[],header={},title={},location=new URL('https://example.test/privacy.html');
 const link={href:new URL('/support.html',location).href,isConnected:true,focus(){}};
 const body=Object.assign(new EventTarget(),{
  isConnected:true,closest:()=>null,querySelector:()=>null,querySelectorAll:()=>[]
 });
 const dialog=Object.assign(new EventTarget(),{
  querySelector:selector=>selector==='.close'?header:selector==='.settings-page-content'?body:title,
  setAttribute(){},showModal(){this.open=true;},close(){this.open=false;this.dispatchEvent(new Event('close'));},remove(){}
 });
 const document={body:{append(){}},createElement:()=>dialog,getElementById:()=>null,documentElement:{classList:{contains:()=>false}}};
 dialog.ownerDocument=document;
 install(context,{document,location,
  fetch:async path=>{pages.push(path);return {ok:true,text:async()=>''};},
  DOMParser:class{parseFromString(){return {querySelector:()=>({innerHTML:'',querySelectorAll:()=>[]})};}}
 });
 openSettingsPageModal(location,{user:{}});
 await tick();
 body.closest=()=>link;
 for(const back of [()=>header.onclick(),()=>dialog.dispatchEvent(new Event('cancel',{cancelable:true}))]){
  body.dispatchEvent(new Event('click',{cancelable:true}));
  await tick();
  await back();
  await tick();
  assert.equal(dialog.open,true);
 }
 assert.deepEqual(pages,['/privacy.html','/support.html','/privacy.html','/support.html','/privacy.html']);
 await header.onclick();
 assert.equal(dialog.open,false);
});
