import test from 'node:test';
import assert from 'node:assert/strict';
import {amazonListingDefaults,listingSourceDefaults,originCountries,verifiedOrigin} from '../public/listing-card-defaults.js';
import {exactMarketplaceBrand} from '../public/listing-store-category-fields.js';
import {directDraftFields} from '../public/direct-listing-publication.js';

test('A marketplace brand code requires one exact live result in a complete response',()=>{
 const row={id:'target-72',name:'Örnek Marka'};
 const result={complete:true,source:'marketplace',brands:[row,{id:'another',name:'Örnek Marka A.Ş.'}]};
 assert.equal(exactMarketplaceBrand(result,' ÖRNEK  marka '),row);
 for(const delta of [{source:'catalog'},{complete:false},{brands:[row,{...row,id:'other'}]}])
  assert.equal(exactMarketplaceBrand({...result,...delta},row.name),null);
 assert.equal(exactMarketplaceBrand(result,'Örnek'),null);
});

test('Origin suggestions use only unambiguous supported labels and identifiers',()=>{
 assert.ok(originCountries().length>200);
 assert.equal(verifiedOrigin(['Almanya','DE']),'DE');
 assert.equal(verifiedOrigin(['TR','Türkiye']),'TR');
 assert.equal(verifiedOrigin(['IN']),'IN');
 assert.equal(verifiedOrigin(['IT','İtalya']),'IT');
 for(const list of [['Türkiye','DE'],['Üretim'],['XX'],[],['DE','?']])assert.equal(verifiedOrigin(list),'');
});

test('Amazon keeps saved answers and never guesses safety, browse node, or conflicting origins',()=>{
 const fields=['brand','bullet_point','country_of_origin','recommended_browse_nodes','supplier_declared_dg_hz_regulation'].map(id=>({id}));
 fields[2].options=[{id:'DE',label:'Almanya'},{id:'TR',label:'Türkiye'}];
 const item={brand:'Örnek',sourceOrigin:'DE',sourceFeatures:new Map([['öne çıkan özellik','Döküm gövde']])};
 const saved={};
 amazonListingDefaults(fields,item,saved);
 assert.deepEqual(saved,{brand:'Örnek',bullet_point:'Döküm gövde',country_of_origin:'DE'});
 const conflicting={bullet_point:'Kayıtlı'};
 amazonListingDefaults(fields,{...item,brandConflict:true,manualDetails:{origin:'TR'}},conflicting);
 assert.deepEqual(conflicting,{bullet_point:'Kayıtlı'});
});

test('Çiçeksepeti uses the saved code, then the valid card barcode or the one verified GTIN when the card is blank',()=>{
 const request={source:'hepsiburada',target:'ciceksepeti'};
 const channels=[{id:request.source,label:'Hepsiburada'},{id:request.target,direct:true}];
 function value(barcode,sellerBarcode,verifiedGtin='4006381333931'){
  const item={barcode},draft={publicationDraft:{sellerBarcode}};
  const {card,defaults}=listingSourceDefaults({request,channels,source:{...request,verifiedGtin},item,draft,imageLimit:5});
  const html=directDraftFields(channels[1],card,true,defaults);
  assert.equal(item.barcode,barcode);
  assert.match(html,/data-direct-search role="combobox"/);
  return html.match(/name="directSellerBarcode"[^>]*value="([^"]*)"/)?.[1];
 }
 assert.equal(value('5901234123457','TARGET-1'),'TARGET-1');
 assert.equal(value('5901234123457'),'5901234123457');
 assert.equal(value(''),'4006381333931');
 assert.equal(value('','', 'HBC000000'), '');
 assert.equal(value('invalid'), '');
});
