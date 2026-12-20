import test from 'node:test';
import assert from 'node:assert/strict';
import {cardAttribute,listingSourceDefaults,offerDefaults} from '../public/listing-card-defaults.js';
import {publicationImageLimit} from '../public/new-product-publication.js';
import {pttavmDraftDefaults,validChannelBarcode,validN11Barcode} from '../public/inventory-product-configuration.js';
import {sellerFields,sellerValues} from '../public/listing-draft-details.js';
import {publicationFields} from '../public/trendyol-publication.js';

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
