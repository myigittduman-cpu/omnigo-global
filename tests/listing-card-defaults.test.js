import test from 'node:test';
import assert from 'node:assert/strict';
import {cardAttribute,listingSourceDefaults,offerDefaults} from '../public/listing-card-defaults.js';
import {publicationImageLimit} from '../public/new-product-publication.js';
import {listingEditorDefaults,pttavmDraftDefaults,validChannelBarcode,validN11Barcode} from '../public/inventory-product-configuration.js';
import {bindCategoryFields,exactMarketplaceCategory} from '../public/listing-store-category-fields.js';
import {sellerFields,sellerValues} from '../public/listing-draft-details.js';
import {publicationFields} from '../public/trendyol-publication.js';

function editorFixture(id='hepsiburada'){
 const item={key:'card',sku:'SELLER-1',barcode:'4006381333931',title:'Kayıtlı başlık'};
 const channel={id,label:id,direct:['amazontr','mediamarkt','teknosa'].includes(id)};
 const data={brand:'Örnek',brandId:'77',categoryId:'42',categoryName:'Eviye',description:'Kaynak açıklama',
  vatRate:20,quantity:3,priceCents:10000,attributes:[{name:'color',value:'silver'}],
  images:Array.from({length:13},(_,i)=>'https://example.org/'+i+'.jpg')};
 return {item,channel,detailed:true,listingDefaults:{[id]:data},hepsiburada:{
  matchesCard:true,barcode:item.barcode,prefill:{...data,brandId:'Örnek'}
 }};
}

test('Hepsiburada fills only missing fields for the verified card and leaves offer terms and identity untouched',()=>{
 const input=editorFixture();
 const before=structuredClone(input);
 const {item,draft}=listingEditorDefaults(input);
 assert.deepEqual(input,before);
 assert.equal(item.brand,'Örnek');
 assert.equal(item.sku,input.item.sku);
 assert.equal(item.barcode,input.item.barcode);
 assert.equal(draft.categoryId,'42');
 assert.equal(draft.brandId,'Örnek');
 assert.equal(draft.description,'Kaynak açıklama');
 assert.equal(draft.vatRate,20);
 assert.equal(draft.quantity,null);
 assert.equal(draft.priceCents,null);
 assert.deepEqual(draft.attributes,input.hepsiburada.prefill.attributes);
 assert.deepEqual(draft.submissionFields.images,input.hepsiburada.prefill.images.slice(0,8));
 const blank=listingEditorDefaults({...input,draft:{quantity:null,priceCents:null},product:{profile:{quantity:2,prices:{hepsiburada:900}}}});
 assert.equal(blank.draft.quantity,null);
 assert.equal(blank.draft.priceCents,null);
 for(const change of [{matchesCard:false},{barcode:'5901234123457'},{prefill:null}]){
  assert.equal(listingEditorDefaults({...input,hepsiburada:{...input.hepsiburada,...change}}).draft,undefined);
 }
});

test('Hepsiburada uses verified terms for a new form and requires the original barcode for shared data',()=>{
 const input=editorFixture();
 input.listingDefaults.hepsiburadaTerms={quantity:1,priceCents:125000};
 const {draft}=listingEditorDefaults(input);
 assert.equal(draft.quantity,1);
 assert.equal(draft.priceCents,125000);
 input.listingDefaults.newHepsiburada={barcode:input.item.barcode,brand:'Örnek',categoryName:'Eviye',description:'Açıklama'};
 input.hepsiburada={matchesCard:false};
 assert.equal(listingEditorDefaults(input).draft,undefined);
 input.hepsiburada={};
 const added=listingEditorDefaults(input);
 assert.equal(added.draft.brandId,'Örnek');
 assert.equal(added.item.listingDefaults.categoryName,'Eviye');
 assert.equal(added.draft.categoryId,'');
 input.item.barcode='5901234123457';
 assert.equal(listingEditorDefaults(input).draft,undefined);
});

test('Existing draft values, zeroes, category-specific answers, gallery and shipping settings take precedence',()=>{
 const input=editorFixture('pazarama');
 const source=input.listingDefaults.pazarama;
 source.shippingTemplate='new';
 source.submissionFields={desi:5,sellerBarcode:'DO-NOT-REPLACE'};
 source.attributes.push({name:'finish',value:'matte'});
 input.draft={title:'Özel başlık',brandId:'123',categoryId:'42',description:'Manuel açıklama',vatRate:0,
  quantity:0,priceCents:0,attributes:[{name:'color',value:'blue'}],shippingTemplate:'old',
  submissionFields:{images:['gallery:chosen'],desi:3},sellerFields:{barcode:'my-code'}};
 const before=structuredClone(input);
 const {draft}=listingEditorDefaults(input);
 assert.deepEqual(draft,{...input.draft,attributes:[...input.draft.attributes,source.attributes[1]]});
 assert.deepEqual(input,before);
 input.draft.categoryId='other';
 assert.deepEqual(listingEditorDefaults(input).draft,input.draft);
});

test('Automatic channel suggestions are isolated, keep card and profile defaults, and never populate an unrelated channel',()=>{
 for(const id of ['idefix','pttavm','pazarama','trendyol']){
  const input=editorFixture(id);
  const source=input.listingDefaults[id];
  source.values={preparingDay:0};
  input.draft={vatRate:null,brandId:'',categoryId:'',description:'',submissionFields:{images:[]}};
  const {draft,item}=listingEditorDefaults(input);
  assert.equal(item.listingDefaults,source);
  assert.equal(draft.quantity,3);
  assert.equal(draft.priceCents,10000);
  assert.equal(draft.vatRate,20);
  assert.equal(draft.submissionFields.preparingDay,0);
  assert.deepEqual(draft.submissionFields.images,source.images.slice(0,8));
  input.product={images:['local'],profile:{prices:{[id]:12100},quantity:1,vatRate:0}};
  const {draft:profile}=listingEditorDefaults(input);
  assert.equal(profile.vatRate,0);
  assert.equal(profile.priceCents,12100);
  assert.equal(profile.quantity,1);
  assert.deepEqual(profile.submissionFields.images,['gallery:local']);
  for(const update of [{detailed:false},{listingDefaults:{}},{item:{...input.item,removed:true}}]){
   assert.equal(listingEditorDefaults({...input,...update}).draft,input.draft);
  }
 }
 for(const id of ['n11','koctas','ciceksepeti'])assert.equal(listingEditorDefaults(editorFixture(id)).draft,undefined);
});

test('Direct editors get channel-specific media and fields only for the matching category',()=>{
 for(const id of ['amazontr','mediamarkt','teknosa']){
  const input=editorFixture(id);
  input.listingDefaults[id].publicationDraft={fields:{size:'XL',color:'silver'},condition:'new',leadTime:2};
  input.draft={publicationDraft:{fields:{size:'S'},leadTime:0}};
  const {draft,item}=listingEditorDefaults(input);
  assert.equal(item.brand,'Örnek');
  assert.deepEqual(draft.publicationDraft.fields,{color:'silver',size:'S'});
  assert.equal(draft.publicationDraft.leadTime,0);
  assert.equal(draft.publicationDraft.condition,'new');
  assert.equal(draft.publicationDraft.images.length,id==='amazontr'?9:12);
  input.draft.categoryId='other';
  assert.deepEqual(listingEditorDefaults(input).draft.publicationDraft.fields,{size:'S'});
 }
});

test('Category matching accepts an exact path or single exact leaf, never an ambiguous or partial match',()=>{
 const first={id:1,path:'Mutfak › Eviye'},second={id:'2',label:'Bahçe › Eviye'};
 assert.equal(exactMarketplaceCategory([first],' EVİYE '),first);
 assert.equal(exactMarketplaceCategory([first,second],'Eviye'),null);
 assert.equal(exactMarketplaceCategory([first,second],'Mutfak > Eviye'),first);
 assert.equal(exactMarketplaceCategory([first],'Başka › Eviye'),null);
 assert.equal(exactMarketplaceCategory([first],'Evi'),null);
 assert.equal(exactMarketplaceCategory([first],''),null);
});

test('Async category and brand lookups respect manual edits, focus, closure and all pages',async t=>{
 const wait=()=>new Promise(resolve=>setImmediate(resolve));
 for(const scenario of ['exact','ambiguous','incomplete','focused','edited','closed','typing']){
  const controller=new AbortController(),document={activeElement:null};
  const element=()=>Object.assign(new EventTarget(),{
   ownerDocument:document,value:'',dataset:{},matches:()=>false,contains:()=>false,
   closest:()=>({}),replaceChildren(){},click(){if(!this.disabled)this.onclick?.();}
  });
  const details=Object.assign(element(),{open:true,querySelector:()=>({textContent:'Pazarama'})});
  const fields={categoryId:element(),brandId:element(),attributes:element()};
  const nodes=Object.fromEntries(['[data-category-rules]','[data-category-dialog]','[data-category-fields]',
   '[data-brand-dialog]','[data-brand-match]','[data-path-display]','[role=alert]'].map(k=>[k,element()]));
  const form={ownerDocument:document,elements:{namedItem:k=>fields[k]},querySelector:k=>nodes[k],closest:()=>details};
  const pending=Promise.withResolvers(),calls=[];
  const fetch=t.mock.method(globalThis,'fetch',async(path,options)=>{
   const {pathname,searchParams}=new URL(path,'https://example.org');
   calls.push(options.method);
   if(searchParams.get('action')==='category-fields'){
    if(scenario==='typing'){fields.attributes.value='note: mine';fields.attributes.dispatchEvent(new Event('input'));}
    return Response.json({notice:'Ready'});
   }
   await pending.promise;
   if(pathname.endsWith('/listing-brands'))return Response.json({complete:true,source:'marketplace',brands:[{id:'42',name:'Örnek'}]});
   if(searchParams.get('page')==='0')return Response.json({items:[{id:'123',label:'Mutfak › Eviye'}],nextPage:1});
   return Response.json({items:scenario==='ambiguous'?[{id:'789',label:'Dış Mekân › Eviye'}]:[],complete:scenario!=='incomplete'});
  });
  try{
   const item={key:'fixture',brand:'Örnek',listingDefaults:{categoryName:'Eviye'}};
   bindCategoryFields(form,{item,company:4,provider:'pazarama',alive:()=>true,signal:controller.signal,detailed:true});
   await wait();
   if(scenario==='focused')for(const field of [fields.categoryId,fields.brandId])field.dispatchEvent(new Event('focus'));
   if(scenario==='edited')for(const field of [fields.categoryId,fields.brandId]){
    field.value='manual';field.dispatchEvent(new Event('input'));
   }
   if(scenario==='closed')details.open=false;
   pending.resolve();
   await wait();
   const untouched=['exact','ambiguous','incomplete','typing'].includes(scenario);
   const manual=scenario==='edited'?'manual':'';
   assert.equal(fields.brandId.value,untouched?'42':manual,scenario);
   assert.equal(fields.categoryId.value,['exact','typing'].includes(scenario)?'123':manual,scenario);
   assert.equal(fields.attributes.value,scenario==='typing'?'note: mine':'',scenario);
   assert.ok(calls.length>=2&&calls.every(method=>method==='GET'));
   if(scenario==='exact')assert.equal(nodes['[data-category-fields]'].dataset.ready,'true');
  }finally{controller.abort();fetch.mock.restore();}
 }
});

function listingFixture(){
 const request={source:'hepsiburada',target:'n11'};
 const channels=[{id:'hepsiburada',categoryId:'HB-1'},{id:'n11',categoryId:'42'},{id:'ciceksepeti',direct:true}];
 const item={title:'Kart',sku:'CARD-SKU',barcode:'4006381333931',model:'Z-4'};
 const source={...request,sku:'HB-0001',barcode:'999999',categoryId:'HB-1',brandId:'HB-2',brand:'Marka',model:'HB-Z',
  title:'İlan',description:'Ana açıklama',quantity:12,priceCents:45099,vatRate:20,
  images:Array.from({length:13},(_,index)=>'https://example.test/'+index+'.jpg'),
  attributes:{Renk:'Kırmızı',Malzeme:'Çelik',Barkod:'111111',SKU:'HB-0001','Katalog kodu':'ABC',Menşe:'TR'}};
 return {request,channels,item,source,imageLimit:publicationImageLimit(channels[1])};
}

test('targeted listing copies the approved source and keeps card and target identifiers isolated',()=>{
 const input=listingFixture(),before=structuredClone(input);
 const {card,defaults,from,target}=listingSourceDefaults(input);
 assert.deepEqual(input,before);
 assert.equal(from.id,'hepsiburada');assert.equal(target.id,'n11');
 assert.equal(card.sku,input.item.sku);assert.equal(card.barcode,input.item.barcode);
 assert.equal(card.model,'Z-4');assert.equal(card.brand,'Marka');
 assert.equal(defaults.categoryId,'42');assert.equal(defaults.brandId,undefined);
 assert.equal(defaults.title,'İlan');assert.equal(defaults.description,'Ana açıklama');
 assert.equal(defaults.priceCents,45099);assert.equal(defaults.quantity,12);assert.equal(defaults.vatRate,20);
 assert.deepEqual(defaults.submissionFields.images,input.source.images.slice(0,10));
 assert.deepEqual([...card.sourceFeatures.keys()],['renk','malzeme']);
});

test('source attributes use only a single exact target label and option, with manual resolution of conflicts',()=>{
 const input=listingFixture();
 const field={label:' RENK ',options:[{id:'C',label:'KIRMIZI'}]};
 const {card}=listingSourceDefaults(input);
 assert.equal(cardAttribute(field,card,'42'),'C');
 assert.equal(cardAttribute({...field,options:[...field.options,{id:'D',label:'Kırmızı'}]},card,'42'),'');
 assert.equal(cardAttribute({label:'Malzeme',custom:true},card,'42'),'Çelik');
 assert.equal(cardAttribute({label:'Malzeme türü',custom:true},card,'42'),'');
 assert.equal(cardAttribute({label:'Malzeme',custom:true,remoteOptions:true},card,'42'),'');
 input.source.attributes.RENK='Siyah';
 assert.equal(cardAttribute(field,listingSourceDefaults(input).card,'42'),'');
});

test('targeted defaults preserve a saved target draft, explicit zeros, shared quantity and channel gallery limits',()=>{
 const input=listingFixture();
 input.request.target=input.source.target='ciceksepeti';
 input.imageLimit=publicationImageLimit(input.channels[2]);
 assert.deepEqual(listingSourceDefaults(input).defaults.publicationDraft.images,input.source.images.slice(0,5));
 input.draft={title:'Kaydedilen',description:'',categoryId:'99',quantity:0,priceCents:50000,vatRate:0,publicationDraft:{images:['gallery:33'],fields:{color:'r'}}};
 const before=structuredClone(input);
 const {defaults}=listingSourceDefaults(input);
 assert.deepEqual(input,before);
 assert.deepEqual(defaults,{...input.draft,description:input.source.description});
 assert.equal(listingSourceDefaults({...input,profile:{quantity:7}}).defaults.quantity,7);
});

test('missing or mismatched listing suggestions cannot silently open the wrong channel',()=>{
 const input=listingFixture();
 for(const source of [null,{}, {...input.source,target:'ciceksepeti'},{...input.source,source:'n11'}])
  assert.throws(()=>listingSourceDefaults({...input,source}),/doğrulanamadı/);
 assert.throws(()=>listingSourceDefaults({...input,item:{...input.item,removed:true}}),/doğrulanamadı/);
 assert.throws(()=>listingSourceDefaults({...input,channels:[input.channels[0]]}),/doğrulanamadı/);
});

test('marketplace choices inherit an unambiguous exact card value',()=>{
 const field={label:'Marka',options:[{id:'x',label:'Profilo'}]};
 assert.equal(cardAttribute(field,{brand:'PROFİLO'},'38'),'x');
 assert.equal(cardAttribute({...field,options:[...field.options,{id:'y',label:'Profilo'}]},{brand:'Profilo'},'38'),'');
 assert.equal(cardAttribute({label:'Ürün İsmi',custom:true,options:[]},{title:'Buzdolabı'},'4'),'Buzdolabı');
 assert.equal(cardAttribute({role:'SHOP_SKU',custom:true,options:[]},{sku:'TEST-2'},'5'),'TEST-2');
});

test('offer defaults preserve zero and isolate stale, ambiguous and other-channel listings',()=>{
 const channel={label:'n11'};
 const row={provider:'n11',sku:'X',quantity:0,offerPriceCents:100,health:'current'};
 const defaults=rows=>offerDefaults({sku:'Y',marketplaceStocks:rows},channel,true);
 assert.deepEqual(defaults([row]),{quantity:0,priceCents:100});
 assert.deepEqual(defaults([row,{...row,sku:'Z'}]),{quantity:null,priceCents:null});
 assert.deepEqual(defaults([{...row,health:'stale'},{...row,provider:'Koçtaş'}]),{quantity:null,priceCents:null});
 assert.deepEqual(offerDefaults({sku:'Y',marketplaceStocks:[row]},channel,false),{quantity:null,priceCents:null});
});

test('n11 washing machine dimensions use an exact cm match in the selected channel',()=>{
 const field={label:'Genişlik',custom:false,options:[{id:'w',label:'59.8 CM'}]};
 const card={manualDetails:{widthCm:'59,8'}};
 assert.equal(cardAttribute(field,card,'1000208','n11'),'w');
 assert.equal(cardAttribute(field,card,'1000208','idefix'),'');
 assert.equal(cardAttribute(field,card,'200','n11'),'');
});

test('n11 allows optional seller codes and valid GTINs without accepting invalid numeric barcodes',()=>{
 for(const value of ['','SHOP_1.02-A','A'.repeat(40),'4006381333931','01İ_2','çğıöşüÇĞİÖŞÜ','İ'.repeat(40)])
  assert.equal(validN11Barcode(value),true,value);
 for(const value of [null,123,'INVALID BARCODE','<sku>','A'.repeat(41),'4006381333932','00000000','123','.-',
  'İ'.repeat(41),'A\u0410','A\u0391','A\u212a','A\u0307','A\u200b','İ\n','\tİ','A\u0000B','A\u202e','Ａ1'])
  assert.equal(validN11Barcode(value),false,String(value));
});

test('PTT AVM and Pazarama accept an explicit seller barcode and only fall back to a valid card GTIN',()=>{
 const gtin='4006381333931';
 for(const value of ['A','Shop_1.02-A','a'.repeat(40),gtin])assert.equal(validChannelBarcode(value,''),true,value);
 for(const value of [null,123,'IN VALID','<sku>','Şube','a'.repeat(41),'4006381333932','00000000','123','.-','12-34.56'])
  assert.equal(validChannelBarcode(value,gtin),false,String(value));
 assert.equal(validChannelBarcode('',gtin),true);
 for(const value of ['','Shop_1.02-A','4006381333932',null])assert.equal(validChannelBarcode('',value),false);
});

test('Pazarama stores explicit seller barcodes separately from the product and publication fields',()=>{
 const card={sku:'SKU-2',barcode:'4006381333931'};
 const schema={barcode:{type:'text',label:'Kanal barkodu',channelOnly:true}};
 for(const value of ['Shop_1.02-A','']){
  const draft=sellerValues({querySelector:()=>({querySelectorAll:()=>[{name:'seller.barcode',value}]})});
  assert.deepEqual(draft,{sellerFields:{barcode:value}});
  assert.ok(sellerFields(schema,draft,card,{hideVariants:true}).includes('value="'+value+'"'));
  assert.equal(card.barcode,'4006381333931');
 }
});

test('PTT AVM defaults the brand from the card and keeps existing publication choices',()=>{
 const item={brand:'Example',manualDetails:{desi:'2,75'}};
 const draft={brandId:' ',sellerFields:{volume:'1,50',imageUrls:'https://example.org/1.png\nhttps://example.org/2.png'}};
 assert.deepEqual(pttavmDraftDefaults(item),{brandId:'Example',desi:'2.75',images:undefined});
 assert.deepEqual(pttavmDraftDefaults(item,draft),{brandId:'Example',desi:'1.50',images:['https://example.org/1.png','https://example.org/2.png']});
 assert.deepEqual(pttavmDraftDefaults(item,{...draft,submissionFields:{images:[]}}),pttavmDraftDefaults(item,draft));
 const existing={...draft,brandId:'Saved',submissionFields:{desi:0,images:['gallery:7']}};
 assert.deepEqual(pttavmDraftDefaults(item,existing),{brandId:'Saved',desi:0,images:['gallery:7']});
 assert.equal(pttavmDraftDefaults({},{}).brandId,'');
 assert.equal(pttavmDraftDefaults({},{sellerFields:{imageUrls:'http://example.org/image.png'}}).images,undefined);
});

test('publication fields keep channel barcodes as text and allow clearing saved overrides',t=>{
 t.mock.method(globalThis,'FormData',function(entries){return new Map(entries);});
 for(const key of ['n11Barcode','trendyolBarcode']){
  const fields=publicationFields([[key,' 0012345678905 '],['preparingDay','2'],['images','gallery:1']]);
  assert.deepEqual(fields,{[key]:'0012345678905',preparingDay:2,images:['gallery:1']});
  assert.deepEqual(publicationFields([[key,'']]),{[key]:''});
 }
 assert.deepEqual(publicationFields([['n11Barcode','SHOP_1.02-A']]),{n11Barcode:'SHOP_1.02-A'});
 const exact='00İğ.Ş_10-ı';
 assert.deepEqual(publicationFields([['n11Barcode',exact]]),{n11Barcode:exact});
 assert.equal(validN11Barcode(publicationFields([['n11Barcode',exact+'\t']]).n11Barcode),false);
});

test('channel EAN is editable and independent of read-only card identities',()=>{
 const card={sku:'ITEM-1',barcode:'SHOP_1.02-A'};
 const schema={sellerSku:{type:'text',label:'SKU'},barcode:{type:'text',label:'EAN',channelOnly:true}};
 const render=draft=>sellerFields(schema,draft,card,{hideVariants:true});
 assert.match(render(),/name="seller.barcode"[^>]*value=""/);
 assert.match(render({sellerFields:{barcode:'Shop-2.03_B'}}),/name="seller.barcode"[^>]*value="Shop-2.03_B"/);
 const markup=render({sellerFields:{barcode:'4006381333931'}});
 assert.match(markup,/name="seller.sellerSku"[^>]*readonly value="ITEM-1"/);
 assert.match(markup,/name="seller.barcode"[^>]*value="4006381333931"/);
 assert.doesNotMatch(markup,/name="seller.barcode"[^>]*readonly/);
 assert.match(sellerFields({barcode:{type:'text',label:'Barkod'}},null,card,{hideVariants:true}),
  /name="seller.barcode"[^>]*readonly value="SHOP_1.02-A"/);
});
