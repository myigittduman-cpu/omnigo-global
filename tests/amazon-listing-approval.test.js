import test from 'node:test';
import assert from 'node:assert/strict';
import {bindAmazonPublication} from '../public/direct-listing-publication.js';

const item={sku:'FA-12',barcode:'8421152151167',brand:'Teka',title:'Karttaki eviye'};
const input={quantity:3,priceCents:149999,brand:item.brand,version:4};
const match={...item,...input,title:'Amazon katalog eviye',status:'valid',asin:'B000012345',fingerprint:'1'.repeat(64)};
const full={status:'valid',fingerprint:'2'.repeat(64),submissionId:'listing-preview-1'};
const state={ready:false,amazonOfferAvailable:true,amazonListingPreviewAvailable:true};

function fixture(t,{reply=match,confirm=()=>true,card=item,available=state}={}){
 const previous=globalThis.document,controller=new AbortController();
 t.after(()=>{controller.abort();globalThis.document=previous;});
 const requests=[],prompts=[],brand={},button={},note={},preview={},submit={},result={};
 const nodes={'[data-amazon-offer-brand]':brand,'[data-amazon-offer-preview]':button,'[data-amazon-offer-result]':note};
 const panel={querySelector:key=>nodes[key]};
 globalThis.document={createElement:tag=>{assert.equal(tag,'fieldset');return panel;}};
 const elements=[{name:'quantity',value:'3'},{name:'price',value:'1.499,99'},{name:'title',value:'Kaydedilmemiş başlık'}];
 elements.namedItem=name=>elements.find(field=>field.name===name);
 const form=Object.assign(new EventTarget(),{elements});
 const details=Object.assign(new EventTarget(),{open:true});
 let version=4;
 const amazon=bindAmazonPublication({form,details,actions:{prepend:value=>assert.equal(value,panel)},item:card,
  preview,submit,result,detailed:true,alive:()=>true,signal:controller.signal,version:()=>version,refresh(){},
  async request(data){
   requests.push(data);
   return data.action==='amazon-offer-preview'?reply:{state:'queued'};
  },
  async confirm(text,options){prompts.push({text,options});return confirm();}
 });
 amazon.update(available);
 return {amazon,form,details,brand,button,note,panel,submit,preview,result,prompts,requests,controller,
  advance:()=>version++,edit:()=>form.dispatchEvent(new Event('input'))};
}

test('Amazon offer-only path uses displayed terms with separate availability, explicit review and no draft update',async t=>{
 const f=fixture(t);
 assert.equal(f.submit.disabled,true);
 assert.equal(f.panel.hidden,false);
 assert.equal(f.brand.readOnly,true);
 await Promise.all([f.button.onclick(),f.button.onclick()]);
 assert.deepEqual(f.requests,[{action:'amazon-offer-preview',...input},
  {action:'amazon-offer-submit',...input,confirmed:true,asin:match.asin,fingerprint:match.fingerprint}]);
 assert.equal(f.prompts.length,1);
 assert.equal(f.prompts[0].options.scope,item.title);
 for(const value of [match.title,match.asin,item.sku,item.barcode,'3 adet','1.499,99 ₺'])assert.ok(f.prompts[0].text.includes(value));
 assert.equal(f.form.elements[2].value,'Kaydedilmemiş başlık');
 assert.equal(f.panel.hidden,true);
});

test('Missing availability, existing jobs and invalid quantities cannot start an Amazon offer',async t=>{
 const f=fixture(t,{available:{ready:true}});
 assert.equal(f.panel.hidden,true);
 await f.button.onclick();
 f.amazon.update({...state,job:{state:'waiting'}});
 await f.button.onclick();
 f.amazon.update(state);
 f.form.elements[0].value='0';
 await f.button.onclick();
 assert.equal(f.requests.length,0);
 assert.equal(f.submit.disabled,true);
});

test('Cancellation, stale terms, changed version, closed dialog and expired context never submit an offer',async t=>{
 for(const change of [()=>false,f=>{f.form.elements[1].value='1';},f=>f.advance(),f=>f.edit(),
  f=>{f.details.open=false;},f=>f.controller.abort(),f=>f.amazon.update(null)]){
  const f=fixture(t,{confirm:()=>change(f)!==false});
  await f.button.onclick();
  assert.equal(f.prompts.length,1);
  assert.deepEqual(f.requests,[{action:'amazon-offer-preview',...input}]);
 }
});

test('Offer preview must return the original seller identity, brand, terms, ASIN, title and fingerprint',async t=>{
 for(const bad of [{sku:'OTHER'},{barcode:'8421152151160'},{status:'invalid'},{brand:'Other'},{quantity:2},
  {priceCents:149998},{title:''},{asin:'invalid'},{fingerprint:'missing'}]){
  const f=fixture(t,{reply:{...match,...bad}});
  await f.button.onclick();
  assert.equal(f.prompts.length,0);
  assert.equal(f.requests.length,1);
  assert.match(f.note.textContent,/doğrulanamadı/);
 }
});

test('Full listing proof is bound to the exact revision and separate from the offer-only workflow',t=>{
 const f=fixture(t);
 assert.equal(f.preview.hidden,false);
 assert.equal(f.submit.disabled,true);
 const validate=()=>{
  assert.deepEqual(f.amazon.start('preview'),{});
  f.amazon.review(full,f.amazon.snapshot());
  f.amazon.finish();
  assert.equal(f.submit.disabled,false);
 };
 validate();
 f.edit();
 assert.equal(f.submit.disabled,true);
 validate();
 f.advance();
 assert.equal(f.amazon.start('submit'),null);
 validate();
 assert.deepEqual(f.amazon.start('submit'),{fingerprint:full.fingerprint,submissionId:full.submissionId});
 assert.equal(f.amazon.start('submit'),null);
 f.amazon.finish();
 assert.equal(f.submit.disabled,true);
 assert.equal(f.requests.length,0);
});

test('Full listing preview requires fresh valid proof and keeps existing authorized route available',t=>{
 const f=fixture(t);
 const stamp=f.amazon.snapshot();
 f.form.elements[2].value='Başka ürün';
 assert.throws(()=>f.amazon.review(full,stamp),/değişti/);
 assert.throws(()=>f.amazon.review({...full,submissionId:''},f.amazon.snapshot()),/doğrulama/);
 f.amazon.review({status:'invalid'},f.amazon.snapshot());
 f.amazon.finish();
 assert.equal(f.submit.disabled,true);
 f.amazon.update({ready:true});
 assert.deepEqual(f.amazon.start('submit'),{});
});
