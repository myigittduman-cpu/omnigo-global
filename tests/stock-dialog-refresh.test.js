import test from 'node:test';
import assert from 'node:assert/strict';
import {openMarketplaceStatus} from '../public/marketplace-status.js';
import {openStockListingProductPicker} from '../public/stock-listing-product-picker.js';
import {clearPageSnapshots} from '../public/workspace-page-cache.js';

const flush=()=>new Promise(resolve=>setImmediate(resolve));
const args={company:4,current:()=>true,endpoint:path=>'/inventory'+path+'&company=4'};

function fixture(t){
 const originals={window:globalThis.window,document:globalThis.document,MutationObserver:globalThis.MutationObserver,requestAnimationFrame:globalThis.requestAnimationFrame};
 const doc=new EventTarget(),calls=[];
 const node=children=>Object.assign(new EventTarget(),{
  isConnected:true,ownerDocument:doc,scrollTop:0,scrollLeft:0,dataset:{},innerHTML:'',
  querySelector:key=>children?.[key]??null,querySelectorAll:()=>[],contains:()=>false,
  getBoundingClientRect:()=>({top:0}),remove(){},replaceChildren(){this.innerHTML='';},
  setAttribute(key,value){this[key]=value;},removeAttribute(key){delete this[key];},focus(){doc.activeElement=this;},
 });
 const results=node(),query=node(),table=node(),detail=node(),close=node();
 const form={elements:{query,filter:{value:'active'}}};
 const picker=node({form,'[data-product-pick-results]':results,'[data-product-pick-pages]':node()});
 const pair=node({'[data-origin]':node(),'[data-destination]':node()});
 const list=node({form,'.listing-pair':pair,'.listing-counts':node(),'[data-listing-excel]':node(),'[data-export-feedback]':node(),'[data-comparison-table]':table,'.comparison-channels':node(),'.comparison-caption':node(),nav:node()});
 list.children=[form,table];
 const historyForm=node({'[data-reload]':node()});
 historyForm.elements={provider:{value:''}};
 const history=node({form:historyForm,'[data-results]':node(),nav:node(),'[role=status]':node()});
 history.hidden=true;
 const dialog=node({'[data-set-analysis]':node({div:node()}),'.stock-listing-product-picker':picker,'.close':close,'.dialog-body':node(),h2:node(),'.comparison-switch':node(),
  '[data-comparison-list]':list,'[data-comparison-detail]':detail,'[data-history]':history,'[data-changes]':node(),'[data-summary]':node()});
 history.closest=()=>dialog;
 dialog.showModal=()=>{dialog.open=true;};
 dialog.close=()=>{if(dialog.open){dialog.open=false;dialog.dispatchEvent(new Event('close'));}};
 Object.assign(doc,{activeElement:query,hidden:false,body:{append(){}},documentElement:{classList:{contains:()=>false}},
  createElement:()=>dialog,getElementById:id=>id==='dialog'?dialog:null});
 Object.assign(globalThis,{document:doc,window:new EventTarget(),MutationObserver:class{observe(){}disconnect(){}},requestAnimationFrame:fn=>fn()});
 t.after(()=>{dialog.close();Object.assign(globalThis,originals);clearPageSnapshots();});
 t.mock.timers.enable({apis:['setTimeout']});
 t.mock.method(globalThis,'fetch',(url,{signal})=>{
  const {promise,resolve}=Promise.withResolvers();
  calls.push({url,signal,respond:async data=>{resolve(Response.json(data));await flush();}});
  return promise;
 });
 async function change(company=4){
  clearPageSnapshots('/inventory?company='+company);
  t.mock.timers.tick(100);
  await flush();
 }
 return {dialog,form,query,results,table,detail,list,calls,change,picker,history,close};
}

test('İlan seçici aynı mağazanın yeni verisini alırken metni, sayfayı ve kaydırmayı korur',async t=>{
 const f=fixture(t);
 openStockListingProductPicker({...args,resume:{page:2,query:'AA',scroll:87,key:'a'}});
 await flush();
 await f.calls[0].respond({items:[{key:'a',title:'İlk ürün'}],page:2,total:30});
 assert.equal(f.results.scrollTop,87);
 f.query.value='Henüz aranmayan';
 await f.change(7);
 assert.equal(f.calls.length,1);
 await f.change();
 assert.equal(f.calls[1].url,f.calls[0].url);
 assert.match(f.results.innerHTML,/İlk ürün/);
 f.results.scrollTop=36;
 await f.change();
 assert.ok(f.calls[1].signal.aborted);
 await f.calls[2].respond({items:[{key:'b',title:'Güncel ürün'}],page:2,total:30});
 await f.calls[1].respond({items:[{key:'a',title:'Eski ürün'}],page:2,total:30});
 assert.match(f.results.innerHTML,/Güncel ürün/);
 assert.equal(f.results.scrollTop,36);
 assert.equal(f.query.value,'Henüz aranmayan');
 document.hidden=true;
 await f.change();
 assert.equal(f.calls.length,3);
 document.hidden=false;
 document.dispatchEvent(new Event('visibilitychange'));
 await flush();
 assert.equal(f.calls.length,4);
 f.dialog.close();
 assert.ok(f.calls[3].signal.aborted);
 await f.change();
 assert.equal(f.calls.length,4);
});

test('Pazaryeri karşılaştırmasında eski cevap gösterilmez ve açık detay kart birleşimini izler',async t=>{
 const f=fixture(t);
 const data=(key,name)=>({items:[{key,name}],providers:[],total:1,cardCount:1,page:0,pageSize:10,provider:''});
 openMarketplaceStatus(args);
 await flush();
 f.query.value='AA';
 f.form.onsubmit({preventDefault(){}});
 await f.change();
 assert.match(f.calls[1].url,/query=AA&filter=active/);
 await f.calls[1].respond(data('a','Eski ürün'));
 assert.doesNotMatch(f.table.innerHTML,/Eski ürün/);
 assert.equal(f.calls[2].url,f.calls[1].url);
 await f.calls[2].respond(data('a','Kart A'));
 assert.match(f.table.innerHTML,/Kart A/);
 const row={dataset:{comparisonRow:'a'},querySelector:()=>null};
 f.list.onclick({target:{closest:selector=>selector==='button'?{hasAttribute:()=>false}:row}});
 await f.change();
 assert.ok(f.calls[3].signal.aborted);
 assert.match(f.calls[4].url,/key=a&resolveAlias=1/);
 await f.calls[4].respond({...data('b','Birleşen kart'),resolvedKey:'b'});
 await f.calls[3].respond(data('a','Eski ürün'));
 assert.match(f.detail.innerHTML,/Birleşen kart/);
 await f.change();
 assert.match(f.calls[5].url,/key=b&resolveAlias=1/);
 f.dialog.close();
 assert.ok(f.calls[5].signal.aborted);
});

test('Geri, geçmişten ürüne ve ardından karşılaştırmada aynı satıra döner',async t=>{
 const f=fixture(t);
 const data={items:[{key:'a',name:'Kart A'}],providers:[],total:1,cardCount:1,page:0,pageSize:10,provider:''};
 openMarketplaceStatus(args);
 await flush();
 await f.calls[0].respond(data);
 const button={dataset:{comparisonProduct:'a'},hasAttribute:()=>false,focus(){document.activeElement=this;}};
 const row={dataset:{comparisonRow:'a'},querySelector:()=>button};
 f.dialog.scrollTop=172;
 f.list.onclick({target:{closest:selector=>selector==='button'?button:row}});
 await flush();
 await f.calls[1].respond(data);
 f.dialog.scrollTop=36;
 f.dialog.querySelector('[data-changes]').onclick();
 await flush();
 assert.equal(f.history.hidden,false);
 assert.match(f.calls[2].url,/marketplace-changes\?.*key=a/);
 f.close.onclick();
 assert.ok(f.calls[2].signal.aborted);
 assert.ok(f.dialog.open&&f.history.hidden&&f.list.hidden&&!f.detail.hidden);
 assert.equal(f.dialog.scrollTop,36);
 await flush();
 assert.match(f.calls[3].url,/marketplace-status\?key=a/);
 f.close.onclick();
 assert.ok(f.calls[3].signal.aborted);
 assert.ok(f.dialog.open&&!f.list.hidden&&f.detail.hidden&&!f.table.inert);
 assert.equal(f.dialog.scrollTop,172);
 assert.equal(document.activeElement,button);
 await flush();
 assert.equal(f.calls[4].url,f.calls[0].url);
 f.close.onclick();
 assert.ok(!f.dialog.open&&f.calls[4].signal.aborted);
});

test('Bildirimden açılan geçmişte Geri araya ürün veya tablo koymadan pencereyi kapatır',async t=>{
 const f=fixture(t);
 const key='a'.repeat(64);
 openMarketplaceStatus({...args,notice:{auditId:1,productKey:key,provider:'n11'}});
 await flush();
 await f.calls[0].respond({providers:[{name:'n11'}],items:[{key,name:'Kart A'}]});
 assert.match(f.calls[1].url,/marketplace-changes\?.*auditId=1/);
 assert.ok(f.list.hidden&&!f.history.hidden);
 f.close.onclick();
 assert.ok(!f.dialog.open&&f.calls[1].signal.aborted);
 await flush();
 assert.equal(f.calls.length,2);
});

test('İlan ekranından geri dönünce önceki sayfa, arama taslağı ve konum birlikte korunur',async t=>{
 const f=fixture(t);
 let restore;
 openStockListingProductPicker({...args,resume:{query:'AA',page:2},onSelect:(_,back)=>{restore=back;}});
 const data={items:[{key:'a',title:'Kart A'}],page:2,total:30};
 await flush();
 await f.calls[0].respond(data);
 f.query.value='Başka arama';
 f.results.scrollTop=84;
 f.picker.onclick({target:{closest:()=>({hasAttribute:()=>false,dataset:{productPick:'0'}})}});
 assert.equal(f.dialog.open,false);
 f.results.scrollTop=0;
 restore();
 await flush();
 assert.equal(f.calls[1].url,f.calls[0].url);
 await f.calls[1].respond(data);
 assert.equal(f.query.value,'Başka arama');
 assert.equal(f.results.scrollTop,84);
});
