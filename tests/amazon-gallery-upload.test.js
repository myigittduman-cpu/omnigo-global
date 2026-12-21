import test from 'node:test';
import assert from 'node:assert/strict';
import {listingImageFolders,mountListingGalleryPicker,publicationImageLimit} from '../public/new-product-publication.js';
import {imageDescription,listingImageField,mergeGallerySelection} from '../public/listing-image-selection.js';

const url='https://example.test/cover.jpg';
const id=n=>n.toString(16).padStart(48,'0');
const picture=n=>({id:id(n),url:'/gallery/'+n});
const file=name=>new File(['fixture'],name,{type:'image/jpeg'});
const original=url+'\ngallery:'+id(1);
const originalDocument=globalThis.document;

function fixture(t,{channel='amazontr',count=1,contentVersion=7,fail=0,abort=false,extra=false,folderSelectionEnabled=false}={}){
 t.after(()=>{if(originalDocument===undefined)delete globalThis.document;else globalThis.document=originalDocument;});
 const mounted={},controller=new AbortController(),calls=[],updates=[],names=new Map(),busy=[];
 const editor={inert:false},status={},section={append:el=>{mounted.status=el;},querySelector:()=>status};
 const trigger={closest:selector=>selector==='.product-channel-content'?editor:section,
  after(button,input){Object.assign(mounted,{button,input});}};
 const controls={},doc={getElementById:()=>null,documentElement:{classList:{contains:()=>false}},body:{append(){}},
  createElement:tag=>({ownerDocument:doc,setAttribute(){},addEventListener(){},showModal(){this.open=true;},close(){this.open=false;},
   webkitdirectory:false,cloneNode:()=>({}),after:(pick,folder)=>Object.assign(mounted,{pick,folder}),
   querySelector:key=>controls[key]??={},querySelectorAll:()=>mounted.checked.map(value=>({value}))})};
 globalThis.document=doc;
 let currentVersion=7,events=0;
 const field={value:original,matches:()=>false,dispatchEvent:event=>{assert.equal(event.type,'input');assert.ok(event.bubbles);events++;}};
 const path='/inventory/product-content?company=8&productKey=sample';
 const content={version:contentVersion,images:Array.from({length:count},(_,i)=>picture(i+1))};
 mountListingGalleryPicker(trigger,{company:8,item:{key:'sample'},imageField:field,names,onBusy:value=>busy.push(value),folderSelectionEnabled,
  channel:{id:channel,direct:['teknosa','mediamarkt','amazontr','ciceksepeti'].includes(channel)},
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
 return {field,trigger,mounted,calls,updates,controls,editor,names,busy,events:()=>events,
  async select(...files){mounted.input.files=files;await mounted.input.onchange();}};
}

test('Folder import keeps variant paths separate, uses natural order and ignores invalid files',()=>{
 const local=(path,name)=>Object.assign(file(name),{webkitRelativePath:path+'/'+name});
 const black=local('Set/Siyah','10.jpg'),first=local('Set/Siyah','2.jpg'),white=local('Set/Beyaz','2.jpg');
 const folders=listingImageFolders([black,white,first,new File(['bad'],'wrong.gif',{type:'image/gif'}),
  {name:'empty',type:'image/png',size:0},{name:'large',type:'image/png',size:5242881}]);
 assert.deepEqual(folders.map(({name,images})=>[name,images.map(image=>image.name)]),
  [['Set/Beyaz',['2.jpg']],['Set/Siyah',['2.jpg','10.jpg']]]);
 assert.equal(folders[0].images[0],white);
 assert.equal(folders[1].images[0],first);
});

test('Folder preview requires the store feature and explicit confirmation of the unchanged draft',async t=>{
 const originalBitmap=globalThis.createImageBitmap;
 t.after(()=>{if(originalBitmap===undefined)delete globalThis.createImageBitmap;else globalThis.createImageBitmap=originalBitmap;});
 globalThis.createImageBitmap=async()=>({width:100,height:50,close(){}});
 assert.equal(fixture(t).mounted.folder,undefined);
 for(const scenario of ['cancel','stale','full','upload']){
  const x=fixture(t,{channel:'ciceksepeti',folderSelectionEnabled:true,count:scenario==='full'?12:1});
  const input={nextElementSibling:{}},canvas={width:108,height:108,getContext:()=>({drawImage(){}})};
  const row={querySelector:key=>key==='input'?input:canvas};
  x.controls['.new-product-gallery']={querySelectorAll:key=>key==='label'?[row]:[input]};
  x.controls['[data-folder]']={value:'0'};
  assert.equal(x.mounted.folder.webkitdirectory,true);
  x.mounted.folder.files=[file('01.jpg')];
  await x.mounted.folder.onchange();
  assert.equal(x.calls.length,0);
  if(scenario==='full'){
   assert.match(x.mounted.status.textContent,/yer kalmadı/);
   continue;
  }
  assert.equal(input.disabled,false);
  assert.equal(x.controls['[data-upload]'].disabled,true);
  input.checked=true;input.onchange();
  assert.equal(x.calls.length,0);
  if(scenario==='stale')x.field.value=url;
  if(scenario==='cancel')x.controls['[data-close]'].onclick();
  await x.controls['[data-upload]'].onclick();
  assert.equal(x.calls.length,scenario==='upload'?1:0);
  if(scenario==='upload')assert.equal(x.field.value,original+'\ngallery:'+id(2));
 }
});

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

test('Standard and direct channels can upload without replacing the ordered draft or exceeding channel limits',async t=>{
 for(const [channel,cap] of [['mediamarkt',12],['teknosa',12],['ciceksepeti',5],['amazontr',9],
  ['hepsiburada',8],['pttavm',8],['pazarama',8],['idefix',8],['trendyol',8],['n11',10]]){
  const x=fixture(t,{channel}),name='şarj & ön.jpg';
  assert.equal(x.mounted.input.multiple,true);
  assert.equal(publicationImageLimit({id:channel,direct:cap===12||cap===5||cap===9}),cap);
  await x.select(file(name));
  assert.equal(x.field.value,original+'\ngallery:'+id(2));
  assert.equal(x.names.get(id(2)),name);
  assert.deepEqual(x.busy,[true,false]);
  x.field.value=Array(cap).fill(url).join('\n');
  await x.select(file(name));
  assert.equal(x.calls.length,1);
  assert.match(x.mounted.status.textContent,new RegExp('en fazla '+cap+' görsel'));
 }
});

test('Selection preserves cover, existing URLs, original ids and order',()=>{
 const a='gallery:'+id(1),b='gallery:'+id(2),c='gallery:'+id(3);
 assert.deepEqual(mergeGallerySelection([b,url,a],[a,b,c]),[b,url,a,c]);
 assert.deepEqual(mergeGallerySelection([b,url,a],[c]),[url,c]);
 assert.match(listingImageField('images',[url,a],{required:true}),/textarea hidden name="images"[^>]+ required>/);
 assert.match(listingImageField('directImages',['</textarea><script>']),/&lt;script&gt;/);
});

test('Private gallery ids and URL credentials never become display labels or arbitrary image requests',()=>{
 const name='seçilen fotoğraf.jpg',image=id(2),company=9,key='x';
 const local=imageDescription('gallery:'+image,{company,key,names:new Map([[image,name]])});
 assert.equal(local.name,name);
 assert.equal(local.preview,'/api/inventory/gallery-image?company=9&productKey=x&image='+image);
 assert.equal(imageDescription('gallery:'+image,{gallery:[id(1),image]}).name,'Galeri görseli 2');
 assert.deepEqual(imageDescription('https://example.test/img/%C3%B6n.jpg?token=private'),{name:'ön.jpg',preview:null});
 assert.equal(imageDescription('https://img.pzrmcdn.com/a.jpg').preview,'https://img.pzrmcdn.com/a.jpg');
 assert.equal(imageDescription('javascript:bad').preview,null);
 assert.equal(imageDescription('https://user@img.pzrmcdn.com/private.jpg').preview,null);
});
