import test from 'node:test';
import assert from 'node:assert/strict';
import {bindDirectCategories,directDraftFields} from '../public/direct-listing-publication.js';

const sink={id:'SINK',path:'Lavabo (SINK)'},chair={id:'CHAIR',path:'Sandalye (CHAIR)'};
const tick=()=>new Promise(resolve=>setImmediate(resolve));

function fixture(t,run,saved='',isAmazon=true,{listingDefaults,open=true,shipping}={}){
 const controller=new AbortController(),changes=[];
 const priorDocument=globalThis.document;
 t.after(()=>{controller.abort();globalThis.document=priorDocument;});
 const control=()=>Object.assign(new EventTarget(),{
  dataset:{},attributes:{},setAttribute(key,value){this.attributes[key]=value;},
  removeAttribute(key){delete this.attributes[key];},scrollIntoView(){},matches:()=>false
 });
 globalThis.document={createElement:control};
 const categoryId=Object.assign(control(),{value:saved});
 const details=Object.assign(control(),{open});
 const title=Object.assign(control(),{value:'Siyah granit eviye'});
 const popup=Object.assign(control(),{hidden:true}),summary=control(),count=control();
 const list=Object.assign(control(),{id:'results',children:[],replaceChildren(...rows){this.children=rows;},
  append(...items){this.children.push(...items);},contains(row){return this.children.includes(row);}});
 const group={querySelector:key=>({'.stock-category-suggestions':popup,'[role=listbox]':list,'[role=status]':summary,'[data-option-count]':count})[key]};
 const search=Object.assign(control(),{value:'',closest:()=>group,select(){},setCustomValidity(text){this.issue=text;}});
 const fields={title,categoryId};
 if(shipping)for(const [name,maxLength] of Object.entries({directCondition:30,directLogistic:50,directLeadTime:-1})){
  const list={children:[],replaceChildren(...rows){this.children=rows;}};
  fields[name]=Object.assign(control(),{name,maxLength,value:String(shipping[name]??''),list});
 }
 const warning=Object.assign(control(),{hidden:true});
 const form={elements:{namedItem:name=>fields[name]},closest:()=>null,querySelector:key=>key==='[data-seller-conflict]'?warning:null};
 bindDirectCategories({form,details,categoryId,search,run,alive:()=>true,signal:controller.signal,isAmazon,listingDefaults,
  onSelect:()=>changes.push(categoryId.value)});
 if(open)search.dispatchEvent(new Event('focus'));
 return {search,categoryId,popup,summary,changes,controller,details,list,count,fields,warning,
  toggle(value){details.open=value;details.dispatchEvent(new Event('toggle'));},
  choices:()=>list.children.map(row=>row.textContent),
  type(text){search.value=text;search.dispatchEvent(new Event('input'));},
  key(key){return search.dispatchEvent(Object.assign(new Event('keydown',{cancelable:true}),{key}));}};
}

test('Each direct channel has one editable category path in both listing forms',()=>{
 for(const id of ['amazontr','ciceksepeti','teknosa','mediamarkt'])for(const detailed of [true,false]){
  const form=directDraftFields({id},{},detailed);
  assert.match(form,/Pazaryeri kategori yolu/);
  assert.equal(form.match(/data-direct-search/g).length,1);
  assert.doesNotMatch(form,/data-direct-category[ >]|Kategori ara|data-direct-dialog/);
 }
});

test('Seller code choices are scoped to separate MediaMarkt and Teknosa forms',()=>{
 const html=['mediamarkt','teknosa'].map(id=>directDraftFields({id},{listingDefaults:{}},true)).join('');
 const ids=Array.from(html.matchAll(/<input name="direct(?:Condition|Logistic)"[^>]+ list="([^"]+)"/g),row=>row[1]);
 assert.equal(new Set(ids).size,4);
 for(const id of ids)assert.ok(html.includes('<datalist id="'+id+'"></datalist>'));
 assert.doesNotMatch(directDraftFields({id:'amazontr'},{},true),/<datalist/);
});

test('Seller defaults load once for the open listing, preserve zero, and select only its confirmed category',async t=>{
 const reads=[];
 const run=async action=>{
  reads.push(action);
  return action==='seller-defaults'?{categoryId:'SINK',categoryName:'Lavabo',condition:'11',logisticClass:'L',leadTime:3,
   conditions:[{code:'11',label:'Yeni'},{code:'11',label:'Yeni'}],logistics:[{code:'L',label:'Büyük'}]}:{items:[sink,chair]};
 };
 const ui=fixture(t,run,'',false,{open:false,listingDefaults:{},shipping:{directLeadTime:0}});
 const other=fixture(t,run,'',true,{open:false,listingDefaults:{}});
 await tick();
 assert.deepEqual(reads,[]);
 ui.toggle(true);await tick();
 assert.deepEqual(ui.changes,['SINK']);
 assert.equal(ui.search.value,sink.path);
 assert.equal(ui.fields.directCondition.value,'11');
 assert.equal(ui.fields.directLogistic.value,'L');
 assert.equal(ui.fields.directLeadTime.value,'0');
 assert.deepEqual(ui.fields.directCondition.list.children.map(row=>[row.value,row.label]),[['11','Yeni']]);
 assert.equal(ui.fields.directLogistic.list.children[0].label,'Büyük');
 ui.toggle(false);ui.toggle(true);await tick();
 assert.equal(reads.filter(action=>action==='seller-defaults').length,1);
 assert.deepEqual(other.changes,[]);
 assert.deepEqual(ui.changes,['SINK']);
});

test('Manual input, cleared shipping terms and a category choice win against late seller options',async t=>{
 const seller=Promise.withResolvers();
 const ui=fixture(t,async action=>action==='seller-defaults'?seller.promise:{items:[sink,chair]},'',false,
  {listingDefaults:{},shipping:{directCondition:'new',directLeadTime:2}});
 await tick();
 ui.type('sandalye');ui.key('Enter');
 ui.fields.directLogistic.value='M';
 ui.fields.directLogistic.dispatchEvent(new Event('input'));
 ui.fields.directLeadTime.value='';
 ui.fields.directLeadTime.dispatchEvent(new Event('change'));
 seller.resolve({categoryId:'SINK',condition:'11',logisticClass:'L',leadTime:5,logistics:[{code:'L',label:'Büyük'}]});
 await tick();
 assert.deepEqual(ui.changes,['CHAIR']);
 assert.equal(ui.search.value,chair.path);
 assert.equal(ui.fields.directCondition.value,'new');
 assert.equal(ui.fields.directLogistic.value,'M');
 assert.equal(ui.fields.directLogistic.list.children[0].label,'Büyük');
 assert.equal(ui.fields.directLeadTime.value,'');
});

test('Only an exact unique name in the full directory can replace a missing seller category code',async t=>{
 const categories=[{id:'1',path:'Mutfak / Eviye'},{id:'2',path:'Bahçe / Eviye'}];
 for(const [name,id] of [['Mutfak › Eviye','1'],['Eviye',''],['Evi',''],['','']]){
  const ui=fixture(t,async(action,params)=>action==='seller-defaults'?{}:{items:params?[categories[0]]:categories},
   '',true,{listingDefaults:{categoryName:name}});
  await tick();
  assert.equal(ui.categoryId.value,id);
  if(!id){
   ui.type('bahçe');ui.key('Enter');
   assert.equal(ui.categoryId.value,'2');
  }
 }
});

test('A conflicting Amazon barcode is visible even when the card category matches the directory',async t=>{
 const ui=fixture(t,async action=>action==='seller-defaults'?{conflictBarcode:'5901234123457'}:{items:[sink]},'',true,
  {listingDefaults:{categoryName:sink.path}});
 await tick();
 assert.deepEqual(ui.changes,[]);
 assert.equal(ui.warning.hidden,false);
 assert.match(ui.warning.textContent,/5901234123457/);
});

test('Missing settings, failed lookups, inactive forms and existing values never force a new selection',async t=>{
 const reads=[];
 const run=async action=>{
  if(action==='seller-defaults'){reads.push(action);throw Error('offline');}
  return {items:[sink]};
 };
 fixture(t,run,'',true);
 fixture(t,run,'SINK',true,{listingDefaults:{}});
 fixture(t,run,'SINK',false,{listingDefaults:{},shipping:{directCondition:'11',directLogistic:'L',directLeadTime:0}});
 const ui=fixture(t,run,'',true,{listingDefaults:{}});
 await tick();
 assert.deepEqual(reads,['seller-defaults']);
 assert.deepEqual(ui.changes,[]);
 ui.type('lavabo');ui.key('Enter');
 assert.equal(ui.categoryId.value,'SINK');
 const seller=Promise.withResolvers();
 const old=fixture(t,async action=>action==='seller-defaults'?seller.promise:{items:[]},'',false,{listingDefaults:{},shipping:{}});
 old.toggle(false);
 seller.resolve({categoryId:'SINK',condition:'11',leadTime:0});await tick();
 assert.deepEqual(old.changes,[]);
 assert.equal(old.fields.directCondition.value,'');
 old.toggle(true);await tick();
 assert.deepEqual(old.changes,['SINK']);
 assert.equal(old.fields.directLeadTime.value,'0');
});

test('Çiçeksepeti filters the directory locally and Enter never submits the listing form',async t=>{
 const request=Promise.withResolvers(),reads=[];
 const ui=fixture(t,async(action,params)=>{reads.push([action,params]);return request.promise;},'',false);
 ui.type('cicek');
 assert.equal(ui.key('Enter'),false);
 request.resolve({items:[{id:'112',path:'Ev / Çiçeklik'},chair]});await tick();
 assert.deepEqual(ui.choices(),['Ev / Çiçeklik']);
 assert.equal(ui.key('Enter'),false);
 assert.equal(ui.categoryId.value,'112');
 assert.equal(ui.search.value,'Ev / Çiçeklik');
 ui.type('geçersiz');
 assert.equal(ui.key('Enter'),false);
 assert.equal(ui.categoryId.value,'');
 assert.equal(ui.popup.hidden,true);
 assert.deepEqual(reads,[['categories',undefined]]);
});

test('Title suggestions are first but only a selected code enters the draft',async t=>{
 const ui=fixture(t,async (action,params)=>({items:params?.itemName?[sink]:[chair,sink]}));
 await tick();
 assert.deepEqual(ui.choices(),[sink.path,chair.path]);
 assert.equal(ui.categoryId.value,'');
 ui.key('ArrowDown');ui.key('Enter');
 assert.equal(ui.search.value,sink.path);
 assert.equal(ui.categoryId.value,'SINK');
 assert.equal(ui.popup.hidden,true);
 assert.deepEqual(ui.changes,['SINK']);
});

test('Replacing a saved category before the directory arrives filters the pending response',async t=>{
 const request=Promise.withResolvers();
 const ui=fixture(t,async()=>request.promise,'122',false);
 ui.type('banyo');
 request.resolve({items:[{id:'122',path:'Ev / Koltuk'},{id:'234',path:'Banyo / Lavabo'}]});await tick();
 assert.equal(ui.categoryId.value,'');
 assert.deepEqual(ui.choices(),['Banyo / Lavabo']);
 assert.equal(ui.key('Enter'),false);
 assert.equal(ui.categoryId.value,'234');
});

test('Typing invalidates the saved code and old features until the new type is picked',async t=>{
 const ui=fixture(t,async()=>({items:[chair,sink]}),'SINK');
 await tick();
 assert.equal(ui.search.value,sink.path);
 ui.type('sandalye');
 assert.equal(ui.categoryId.value,'');
 assert.ok(ui.search.issue);
 assert.deepEqual(ui.choices(),[chair.path]);
 const row=ui.list.children[0];
 ui.list.closest=()=>row;
 ui.list.dispatchEvent(new Event('click'));
 assert.equal(ui.categoryId.value,'CHAIR');
 assert.equal(ui.search.value,chair.path);
 assert.equal(ui.search.issue,'');
 assert.deepEqual(ui.changes,['','CHAIR']);
});

test('An old suggestion cannot overwrite a more recent query, blur or selection',async t=>{
 const old=Promise.withResolvers();
 const ui=fixture(t,async (action,params)=>params?.itemName?old.promise:{items:params?.keyword?[]:[chair,sink]});
 await tick();ui.type('sandalye');ui.key('Enter');await tick();
 assert.deepEqual(ui.choices(),[chair.path]);
 ui.key('Enter');
 old.resolve({items:[sink]});await tick();
 assert.equal(ui.search.value,chair.path);
 assert.equal(ui.categoryId.value,'CHAIR');
 ui.search.dispatchEvent(new Event('click'));ui.key('Escape');
 assert.equal(ui.popup.hidden,true);
 assert.equal(ui.categoryId.value,'CHAIR');
});

test('Recommendation failures leave the full marketplace directory usable',async t=>{
 const ui=fixture(t,async(action,params)=>{if(params?.itemName)throw Error('offline');return {items:[chair,sink]};});
 await tick();
 assert.deepEqual(ui.choices(),[chair.path,sink.path]);
 ui.type('sınk');ui.key('Enter');
 assert.equal(ui.categoryId.value,'SINK');
});

test('Closing a form invalidates incomplete suggestions',async t=>{
 const old=Promise.withResolvers();
 const ui=fixture(t,async()=>old.promise);
 ui.controller.abort();old.resolve({items:[chair,sink]});await tick();
 assert.equal(ui.popup.hidden,true);
 assert.equal(ui.categoryId.value,'');
 assert.deepEqual(ui.choices(),[]);
});

test('Suggestions load ten at a time while scrolling and the whole directory remains searchable',async t=>{
 const items=Array.from({length:94},(_,index)=>({id:'ABC'+index,path:'Ürün '+index}));
 const ui=fixture(t,async()=>({items}));
 await tick();
 assert.equal(ui.choices().length,10);
 assert.match(ui.count.textContent,/94 sonuç/);
 Object.assign(ui.popup,{scrollTop:200,clientHeight:200,scrollHeight:400});
 ui.popup.dispatchEvent(new Event('scroll'));
 assert.equal(ui.choices().length,20);
 assert.equal(ui.choices()[19],'Ürün 19');
 ui.type('ürün');
 assert.equal(ui.choices().length,10);
 ui.type('abc90');
 assert.deepEqual(ui.choices(),['Ürün 90']);
 ui.key('Enter');
 assert.equal(ui.categoryId.value,'ABC90');
});

test('Keyboard navigation reaches the last partial page without cutting off options',async t=>{
 const items=Array.from({length:23},(_,index)=>({id:'ABC'+index,path:'Ürün '+index}));
 const ui=fixture(t,async()=>({items}));
 await tick();
 for(let n=0;n<23;n++)ui.key('ArrowDown');
 assert.equal(ui.choices().length,23);
 assert.equal(ui.search.attributes['aria-activedescendant'],'results-22');
 ui.key('Enter');
 assert.equal(ui.categoryId.value,'ABC22');
 assert.equal(ui.search.value,'Ürün 22');
});
