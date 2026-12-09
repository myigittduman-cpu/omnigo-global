import test from 'node:test';
import assert from 'node:assert/strict';
import {cardAttribute,offerDefaults} from '../public/listing-card-defaults.js';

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
