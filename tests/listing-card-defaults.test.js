import test from 'node:test';
import assert from 'node:assert/strict';
import {cardAttribute,offerDefaults} from '../public/listing-card-defaults.js';
import {validN11Barcode} from '../public/inventory-product-configuration.js';
import {sellerFields} from '../public/listing-draft-details.js';
import {publicationFields} from '../public/trendyol-publication.js';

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
 for(const value of ['','SHOP_1.02-A','A'.repeat(40),'4006381333931'])assert.equal(validN11Barcode(value),true,value);
 for(const value of [null,123,'INVALID BARCODE','<sku>','A'.repeat(41),'4006381333932','00000000','123','.-'])assert.equal(validN11Barcode(value),false,String(value));
});

test('publication fields keep channel barcodes as text and allow clearing saved overrides',t=>{
 t.mock.method(globalThis,'FormData',function(entries){return new Map(entries);});
 for(const key of ['n11Barcode','trendyolBarcode']){
  const fields=publicationFields([[key,' 0012345678905 '],['preparingDay','2'],['images','gallery:1']]);
  assert.deepEqual(fields,{[key]:'0012345678905',preparingDay:2,images:['gallery:1']});
  assert.deepEqual(publicationFields([[key,'']]),{[key]:''});
 }
 assert.deepEqual(publicationFields([['n11Barcode','SHOP_1.02-A']]),{n11Barcode:'SHOP_1.02-A'});
});

test('channel EAN is editable and independent of read-only card identities',()=>{
 const card={sku:'ITEM-1',barcode:'SHOP_1.02-A'};
 const schema={sellerSku:{type:'text',label:'SKU'},barcode:{type:'text',label:'EAN',channelOnly:true}};
 const render=draft=>sellerFields(schema,draft,card,{hideVariants:true});
 assert.match(render(),/name="seller.barcode"[^>]*value=""/);
 const markup=render({sellerFields:{barcode:'4006381333931'}});
 assert.match(markup,/name="seller.sellerSku"[^>]*readonly value="ITEM-1"/);
 assert.match(markup,/name="seller.barcode"[^>]*value="4006381333931"/);
 assert.doesNotMatch(markup,/name="seller.barcode"[^>]*readonly/);
 assert.match(sellerFields({barcode:{type:'text',label:'Barkod'}},null,card,{hideVariants:true}),
  /name="seller.barcode"[^>]*readonly value="SHOP_1.02-A"/);
});
