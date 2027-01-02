import test from 'node:test';
import assert from 'node:assert/strict';
import {observePageHeights,syncTablePageHeights} from '../public/table-page-height.js';
import {observeTables} from '../public/table-presentation.js';

const sizeProperty='--pagination-frame-height';

function events(){
 const handlers=new Map();
 return {
  addEventListener(type,fn){handlers.set(type,fn);},
  removeEventListener(type,fn){if(handlers.get(type)===fn)handlers.delete(type);},
  emit(type,target){handlers.get(type)?.({target});},
 };
}

// Elements match only the selectors used by the particular control in these fixtures.
function element(parent,...selectors){
 const attributes=new Map(),properties=new Map();
 return {
  parent,isConnected:true,height:0,
  matches(selector){return selector.split(',').some(part=>selectors.includes(part.trim()));},
  closest(selector){return this.matches(selector)?this:this.parent?.closest(selector)??null;},
  contains(child){for(let node=child;node;node=node.parent)if(node===this)return true;return false;},
  style:{setProperty:(key,value)=>properties.set(key,value),removeProperty:key=>properties.delete(key)},
  setAttribute:(key,value)=>attributes.set(key,value),removeAttribute:key=>attributes.delete(key),hasAttribute:key=>attributes.has(key),
  getBoundingClientRect(){return {height:this.height};},
  get reservedSize(){return properties.get(sizeProperty);},
 };
}

function screen(){
 const view={...events(),innerWidth:1200,innerHeight:820},doc={defaultView:view};
 const root={...element(null),...events(),ownerDocument:doc};
 return {root,doc,view,controller:observePageHeights(root)};
}

function orderList(parent,initialHeight){
 const scope=element(parent,'[data-orders]'),button=element(scope,'button[data-orders-page]');
 let frame;
 function replaceFrame(height){
  if(frame)frame.isConnected=false;
  frame=height===null?null:element(scope);
  if(frame)frame.height=height;
  return frame;
 }
 scope.querySelector=selector=>selector==='.orders-table-wrap'?frame:null;
 return {scope,button,frame:replaceFrame(initialHeight),replaceFrame};
}

test('Saat ve bildirim metni değişince tablo tekrar ölçülmez, tablo yenilenince yükseklik korunur',()=>{
 const view={...events(),innerWidth:1200,innerHeight:820},doc={defaultView:view};
 const root={...element(null),...events(),ownerDocument:doc,querySelectorAll:()=>[]};
 const list=orderList(root,400),previous=globalThis.MutationObserver;
 let emit;
 globalThis.MutationObserver=class{
  constructor(callback){emit=callback;}
  observe(){}
  disconnect(){}
 };
 try{
  const disconnect=observeTables(root);
  root.emit('click',list.button);
  const next=list.replaceFrame(200);
  const textChange={target:root,addedNodes:[{nodeType:3}],removedNodes:[{nodeType:3}]};
  emit(Array.from({length:60},()=>textChange));
  assert.equal(next.reservedSize,undefined);
  emit([{target:root,addedNodes:[],removedNodes:[{nodeType:1}]}]);
  assert.equal(next.reservedSize,'400px');
  disconnect();
 }finally{globalThis.MutationObserver=previous;}
});

test('Sayfalama ilk görünür yüksekliği korur; tekrarlar ve yenilenen tablo bu ölçüyü büyütmez',()=>{
 const {root,doc,controller}=screen(),list=orderList(root,412.5);
 assert.equal(list.frame.reservedSize,undefined);
 root.emit('click',list.button);
 assert.equal(list.frame.reservedSize,'412.5px');
 list.frame.height=800;
 root.emit('click',list.button);
 assert.equal(list.frame.reservedSize,'412.5px');
 // A loading/error view may temporarily remove the table before the retry succeeds.
 list.replaceFrame(null);syncTablePageHeights(doc);
 const lastPage=list.replaceFrame(86);syncTablePageHeights(doc);
 assert.equal(lastPage.reservedSize,'412.5px');
 root.emit('click',list.button);controller.sync();
 assert.equal(lastPage.reservedSize,'412.5px');
 controller.disconnect();
 assert.equal(lastPage.reservedSize,undefined);
 root.emit('click',list.button);
 assert.equal(lastPage.reservedSize,undefined);
});

test('Pazaryeri sorularında kısa son sayfaya önceki sayfanın yüksekliği taşınmaz',()=>{
 const {root,controller}=screen(),scope=element(root,'[data-marketplace-questions]');
 const button=element(scope,'button[data-inbox-page]');
 const full=element(scope),last=element(scope);
 full.height=1100;last.height=180;
 let frame=full;
 scope.querySelector=selector=>selector==='.inbox-list-scroll'?frame:null;
 root.emit('click',button);
 frame=last;full.isConnected=false;
 controller.sync();
 assert.equal(full.reservedSize,undefined);
 assert.equal(last.reservedSize,undefined);
 controller.disconnect();
});

test('Hakediş döneminde az kayıt varsa önceki dönemin yüksekliği boşluk olarak kalmaz',()=>{
 const {root,doc,controller}=screen(),scope=element(root,'[data-reporting="payments"]');
 const navigation=element(scope,'[data-page-height="content"]');
 const button=element(navigation,'button[data-upcoming-page]');
 let frame=element(scope);frame.height=1500;
 scope.querySelector=selector=>selector==='.upcoming-payments-table-frame'?frame:null;
 root.emit('click',button);
 assert.equal(frame.reservedSize,undefined);
 frame.isConnected=false;
 frame=element(scope);frame.height=430;
 syncTablePageHeights(doc);
 assert.equal(frame.reservedSize,undefined);
 controller.disconnect();
});

test('Filtre ve form sıfırlamaları yalnızca ilgili listeyi etkiler; devre dışı veya görünmeyen liste kilitlenmez',()=>{
 const {root,controller}=screen(),first=orderList(root,0),second=orderList(root,180);
 root.emit('click',first.button);
 assert.equal(first.frame.reservedSize,undefined);
 first.frame.height=322;
 root.emit('click',element(first.scope,'button[data-orders-page]',':disabled'));
 assert.equal(first.frame.reservedSize,undefined);
 root.emit('click',first.button);root.emit('click',second.button);
 root.emit('change',element(first.frame,'select'));
 assert.equal(first.frame.reservedSize,'322px');
 root.emit('change',element(first.scope,'select'));
 assert.equal(first.frame.reservedSize,undefined);
 assert.equal(second.frame.reservedSize,'180px');
 first.frame.height=201;
 root.emit('click',first.button);
 assert.equal(first.frame.reservedSize,'201px');
 root.emit('submit',element(second.scope,'form'));
 assert.equal(second.frame.reservedSize,undefined);
 first.scope.isConnected=false;controller.sync();
 assert.equal(first.frame.reservedSize,undefined);
 controller.disconnect();
});

test('Arama metni yazılırken tablo yüksekliği sabit kalır; yalnız gönderimde sıfırlanır',()=>{
 const {root,controller}=screen(),page=orderList(root,570);
 root.emit('click',page.button);
 root.emit('input',element(page.scope,'input[type="search"]','input[name="query"]'));
 assert.equal(page.frame.reservedSize,'570px');
 root.emit('submit',element(page.scope,'form'));
 assert.equal(page.frame.reservedSize,undefined);controller.disconnect();
});

test('Mobil adres çubuğunun yüksekliği ana listeyi etkilemez; pencereyi kapatma ve genişlik değişimi ölçüyü kaldırır',()=>{
 const {root,view,controller}=screen(),page=orderList(root,570);
 const dialog=element(page.scope,'dialog'),inner=orderList(dialog,250);
 root.emit('click',page.button);root.emit('click',inner.button);
 root.emit('change',element(inner.scope,'select'));
 assert.equal(page.frame.reservedSize,'570px');
 assert.equal(inner.frame.reservedSize,undefined);
 root.emit('click',inner.button);
 view.innerHeight=740;view.emit('resize');
 assert.equal(inner.frame.reservedSize,undefined);
 assert.equal(page.frame.reservedSize,'570px');
 root.emit('click',inner.button);root.emit('close',dialog);
 assert.equal(inner.frame.reservedSize,undefined);
 assert.equal(page.frame.reservedSize,'570px');
 view.innerWidth=745;view.emit('resize');
 assert.equal(page.frame.reservedSize,undefined);
 controller.disconnect();
});
