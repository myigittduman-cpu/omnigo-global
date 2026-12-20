import test from 'node:test';
import assert from 'node:assert/strict';
import {bindAmazonTypes} from '../public/direct-listing-publication.js';

const sink={id:'SINK',path:'Lavabo (SINK)'},chair={id:'CHAIR',path:'Sandalye (CHAIR)'};
const tick=()=>new Promise(resolve=>setImmediate(resolve));
function fixture(t,run,saved=''){
 const controller=new AbortController();
 const priorDocument=globalThis.document,priorOption=globalThis.Option;
 t.after(()=>{controller.abort();globalThis.document=priorDocument;globalThis.Option=priorOption;});
 let action,summary;
 globalThis.document={createElement:()=>({append:(text,button)=>{summary=text;action=button;},setAttribute(){}})};
 globalThis.Option=class{constructor(text,value){this.textContent=text;this.value=value;}};
 const categoryId={value:saved},details=Object.assign(new EventTarget(),{open:true});
 const search={value:''},title=Object.assign(new EventTarget(),{value:'Siyah granit eviye'});
 const category=Object.assign(new EventTarget(),{closest:()=>({after(){}}),replaceChildren(...rows){this.options=rows;}});
 Object.defineProperty(category,'selectedOptions',{get:()=>category.options.filter(row=>row.value===category.value)});
 category.addEventListener('change',()=>{categoryId.value=category.value;});
 bindAmazonTypes({form:{elements:{namedItem:()=>title}},details,category,categoryId,search,run,alive:()=>true,signal:controller.signal});
 return {action,summary,category,categoryId,search,controller};
}

test('Amazon suggests the title match first, keeps all types and requires an explicit choice',async t=>{
 const ui=fixture(t,async (action,params)=>({items:params?.itemName?[sink]:[chair,sink]}));
 await tick();
 assert.deepEqual(ui.category.options.map(o=>o.value),['','SINK','CHAIR']);
 assert.equal(ui.categoryId.value,'');
 ui.action.onclick();
 assert.equal(ui.categoryId.value,'SINK');
});

test('Amazon preserves saved selection and ignores stale suggestions after a search',async t=>{
 const old=Promise.withResolvers();
 const ui=fixture(t,async (action,params)=>params?.itemName?old.promise:{items:params?.keyword?[]:[chair,sink]},'SINK');
 ui.search.value='sandalye';
 ui.search.onkeydown({key:'Enter',preventDefault(){}});
 await tick();
 old.resolve({items:[sink]});await tick();
 assert.equal(ui.category.value,'SINK');
 assert.equal(ui.category.options[1].value,'CHAIR');
 assert.equal(ui.action.hidden,true);
});

test('Amazon recommendation errors still leave the marketplace directory usable',async t=>{
 const ui=fixture(t,async (action,params)=>{if(params?.itemName)throw Error('offline');return {items:[chair,sink]};});
 await tick();
 assert.equal(ui.category.options.length,3);
 assert.equal(ui.action.textContent,'Yeniden dene');
});
