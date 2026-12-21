import test from 'node:test';
import assert from 'node:assert/strict';
import {attributeSelection,bindCategoryFields,listingColor,readAttributeOptions,verifiedAttributeOption} from '../public/listing-store-category-fields.js';

test('compact channel forms keep both server-provided manual preferences visible',()=>{
 for(const provider of ['n11','pttavm']){
  const controls=['stockOnly','priceOnly','unrelated'].map(field=>{
   const label={hidden:false,textContent:field};
   return {name:'seller.'+field,closest:()=>label};
  });
  bindCategoryFields({querySelectorAll:()=>controls,querySelector:()=>null,elements:{namedItem:()=>null}},{company:1,provider});
  assert.deepEqual(controls.map(control=>control.closest('label').hidden),[false,false,true]);
 }
});

const options=[{id:'01',label:'Krom'},{id:'02',label:'Siyah'}];

test('A verified finish is mapped only to an exact color option or an explicit custom color field',()=>{
 assert.equal(listingColor({label:'Web Color'},'Krom',options),'01');
 assert.equal(listingColor({label:'Renk',custom:true},'Inox',[]),'Inox');
 assert.equal(listingColor({label:'Renk'},'Inox',options),'');
 assert.equal(listingColor({label:'Kaplama'},'Krom',options),'');
 assert.equal(listingColor({label:'Renk'},'Krom',[...options,options[0]]),'');
});

test('Observed category values must match one current marketplace code, without coercing display text',()=>{
 assert.equal(verifiedAttributeOption(options,'01'),'01');
 assert.equal(verifiedAttributeOption(options,'1'),'');
 assert.equal(verifiedAttributeOption(options,'Krom'),'');
 assert.equal(verifiedAttributeOption([...options,options[0]],'01'),'');
 assert.equal(verifiedAttributeOption([], '02'),'');
 assert.equal(verifiedAttributeOption([{id:740,label:'Çelik'}],'740'),'740');
});

test('attribute selection preserves marketplace codes and keeps unknown draft values for review',()=>{
 assert.equal(attributeSelection({options},'01').value,'01');
 const unknown=attributeSelection({options},'Krom');
 assert.equal(unknown.value,'');
 assert.equal(unknown.stale,true);
 assert.equal(attributeSelection({options},'').stale,false);
 assert.equal(attributeSelection({options:[],remoteOptions:true},'0007').value,'0007');
});

test('custom entries preserve exact user text and empty free-text fields stay editable',()=>{
 const custom=attributeSelection({options,custom:true},'Kırmızı, beyaz');
 assert.equal(custom.value,'__custom');
 assert.equal(custom.customValue,'Kırmızı, beyaz');
 assert.equal(custom.stale,false);
 assert.equal(attributeSelection({options,custom:true},'02').value,'02');
 assert.equal(attributeSelection({options:[],custom:true},'').value,'__custom');
});

test('multi-selection retains each original code once and never accepts a partial match',()=>{
 const result=attributeSelection({options,multiple:true},'02, 01, 02');
 assert.equal(result.multiple,true);
 assert.deepEqual(result.ids,['02','01']);
 const stale=attributeSelection({options,multiple:true},'02,99');
 assert.equal(stale.stale,true);
 assert.deepEqual(stale.ids,[]);
 const remote=attributeSelection({options:[],multiple:true,remoteOptions:true},'09, 10');
 assert.deepEqual(remote.ids,['09','10']);
});

test('remote attribute search receives later pages and deduplicates codes without a ten-item cap',async()=>{
 const first=Array.from({length:100},(_,i)=>({id:String(i),label:'Renk '+i}));
 const pages=[{items:first,nextPage:1},{items:[first[99],{id:'100',label:'Son renk'}],nextPage:null}];
 const progress=[];
 const all=await readAttributeOptions(async page=>pages[page],()=>true,rows=>progress.push(rows.length));
 assert.deepEqual(progress,[100]);
 assert.equal(all.length,101);
 assert.equal(all.at(-1).label,'Son renk');
});

test('a changed category drops late pages and invalid page cursors cannot loop',async()=>{
 let current=true;
 const stale=await readAttributeOptions(async()=>{current=false;return {items:options,nextPage:1};},
  ()=>current,()=>assert.fail('stale values reached the picker'));
 assert.deepEqual(stale,[]);
 for(const nextPage of [0,1.3,1001,'1']){
  await assert.rejects(readAttributeOptions(async()=>({items:options,nextPage}),()=>true,()=>{}),/doğrulanamadı/);
 }
});
