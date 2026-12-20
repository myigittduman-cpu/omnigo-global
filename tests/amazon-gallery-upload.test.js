import test from 'node:test';
import assert from 'node:assert/strict';
import {mountListingGalleryPicker,publicationImageLimit} from '../public/new-product-publication.js';

const url='https://example.test/cover.jpg';
const id=n=>n.toString(16).padStart(48,'0');
const picture=n=>({id:id(n),url:'/gallery/'+n});
const file=name=>new File(['fixture'],name,{type:'image/jpeg'});
const original=url+'\ngallery:'+id(1);
const originalDocument=globalThis.document;

function fixture(t,{channel='amazontr',count=1,contentVersion=7,fail=0,abort=false,extra=false}={}){
 t.after(()=>{if(originalDocument===undefined)delete globalThis.document;else globalThis.document=originalDocument;});
 const mounted={},controller=new AbortController(),calls=[],updates=[];
 const editor={inert:false},status={},section={append:el=>{mounted.status=el;},querySelector:()=>status};
 const trigger={closest:selector=>selector==='.product-channel-content'?editor:section,
  after(button,input){Object.assign(mounted,{button,input});}};
 const controls={},doc={getElementById:()=>null,documentElement:{classList:{contains:()=>false}},body:{append(){}},
  createElement:tag=>({ownerDocument:doc,setAttribute(){},addEventListener(){},showModal(){},close(){},
   querySelector:key=>controls[key]??={},querySelectorAll:()=>mounted.checked.map(value=>({value}))})};
 globalThis.document=doc;
 let currentVersion=7,events=0;
 const field={value:original,matches:()=>false,dispatchEvent:event=>{assert.equal(event.type,'input');assert.ok(event.bubbles);events++;}};
 const path='/inventory/product-content?company=8&productKey=sample';
 const content={version:contentVersion,images:Array.from({length:count},(_,i)=>picture(i+1))};
 mountListingGalleryPicker(trigger,{company:8,item:{key:'sample'},imageField:field,channel:{id:channel,direct:true},
  signal:controller.signal,current:()=>true,version:()=>currentVersion,
  onVersion(version,images){updates.push([version,images.length]);currentVersion=version;},
  async read(endpoint,method){assert.equal(endpoint,path);assert.equal(method,'GET');return structuredClone(content);},
  async send(endpoint,body,{signal}){
   assert.equal(endpoint,path);assert.equal(signal,controller.signal);
   calls.push([body.get('version'),body.get('image').name,body.get('uploadId')]);
   if(calls.length===fail)throw new Error('Yükleme kesildi.');
   if(abort)controller.abort();
   content.version++;
   content.images.push(picture(content.images.length+1));
   if(extra)content.images.push(picture(content.images.length+1));
   return structuredClone(content);
  }});
 return {field,trigger,mounted,calls,updates,controls,editor,events:()=>events,
  async select(...files){mounted.input.files=files;await mounted.input.onchange();}};
}

test('Amazon appends uploads to the ordered draft and keeps server versions in sync',async t=>{
 const x=fixture(t);
 assert.equal(x.mounted.button.textContent,'Bilgisayardan yükle');
 assert.equal(x.mounted.input.multiple,true);
 await x.select(file('a.jpg'),file('b.jpg'));
 assert.deepEqual(x.calls.map(x=>x.slice(0,2)),[['7','a.jpg'],['8','b.jpg']]);
 assert.match(x.calls[0][2],/^[a-f0-9-]{36}$/);
 assert.notEqual(x.calls[0][2],x.calls[1][2]);
 assert.deepEqual(x.updates,[[8,2],[9,3]]);
 assert.equal(x.field.value,original+'\ngallery:'+id(2)+'\ngallery:'+id(3));
 assert.equal(x.events(),2);
 assert.equal(x.editor.inert,false);
 x.mounted.checked=[id(1),id(3)];
 await x.trigger.onclick();
 x.controls['[data-use]'].onclick();
 assert.equal(x.field.value,original+'\ngallery:'+id(3));
});

test('A partial failure retains successful photos and can resume from the latest version',async t=>{
 const x=fixture(t,{fail:2});
 await x.select(file('a.jpg'),file('b.jpg'),file('c.jpg'));
 assert.equal(x.field.value,original+'\ngallery:'+id(2));
 assert.equal(x.calls.length,2);
 assert.match(x.mounted.status.textContent,/1 görsel eklendi.*Yükleme kesildi/);
 assert.equal(x.mounted.button.disabled,false);
 await x.select(file('b.jpg'));
 assert.equal(x.calls.at(-1)[0],'8');
 assert.deepEqual(x.updates,[[8,2],[9,3]]);
});

test('Gallery capacity, Amazon limit, file type and stale versions prevent upload',async t=>{
 for(const options of [{count:12},{contentVersion:9},{limit:true},{wrongType:true}]){
  const x=fixture(t,options);
  if(options.limit)x.field.value=Array(9).fill(url).join('\n');
  await x.select(options.wrongType?new File(['image'],'x.gif',{type:'image/gif'}):file('photo.jpg'));
  assert.equal(x.calls.length,0);
  assert.ok(x.mounted.status.textContent);
 }
});

test('Uncertain responses and closed screens never append the wrong image',async t=>{
 for(const options of [{extra:true},{abort:true}]){
  const x=fixture(t,options);
  await x.select(file('a.jpg'),file('b.jpg'));
  assert.equal(x.calls.length,1);
  assert.equal(x.field.value,original);
  assert.equal(x.updates.length,0);
 }
});

test('Other providers retain their original controls and limits',t=>{
 for(const [channel,cap] of [['mediamarkt',12],['teknosa',12],['ciceksepeti',5]]){
  assert.equal(fixture(t,{channel}).mounted.button,undefined);
  assert.equal(publicationImageLimit({id:channel,direct:true}),cap);
 }
 assert.equal(publicationImageLimit({id:'amazontr',direct:true}),9);
});
