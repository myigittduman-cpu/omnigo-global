import test from 'node:test';
import assert from 'node:assert/strict';
import {bindListingStock} from '../public/inventory-product-configuration.js';

function fixture(){
 const panel=new EventTarget(),controller=new AbortController();
 const notice={classList:{toggle(name,value){notice.warning=value;}}};
 const fields=['5','0',''].map(value=>Object.assign(new EventTarget(),{
  value,defaultValue:value,ownerDocument:{createElement:()=>({})},after(node){this.hint=node;}
 }));
 let item={key:'card',storeQuantity:5};
 bindListingStock(panel,{key:'card',stockSource:()=>item,fields,notice,signal:controller.signal,alive:()=>true});
 return {fields,notice,controller,update(next){
  item=next;
  panel.dispatchEvent(new Event('stock-listing-source'));
 }};
}

test('stock refresh preserves dirty, zero and blank quantities and their original defaults',()=>{
 const {fields,notice,update}=fixture();
 fields[0].value='3';
 update({key:'card',storeQuantity:0,quantity:8});
 assert.match(notice.textContent,/0 adet/);
 assert.equal(notice.warning,true);
 assert.deepEqual(fields.map(field=>[field.value,field.defaultValue,field.hint.hidden]),
  [['3','5',false],['0','0',true],['','',true]]);
 fields[0].value='0';
 fields[0].dispatchEvent(new Event('input'));
 assert.equal(notice.warning,false);
 assert.equal(fields[0].hint.hidden,true);
});

test('unavailable, removed, pending or replaced cards never supply a quantity and closed editors ignore updates',()=>{
 const {fields,notice,controller,update}=fixture();
 for(const source of [null,{key:'other',quantity:9},{key:'card',removed:true,quantity:9},
  {key:'card',pending:true,quantity:9},{key:'card',verifiedTotalQuantity:null,totalQuantity:9}]){
  update(source);
  assert.match(notice.textContent,/doğrulanamadı/);
  assert.ok(fields.every(field=>field.hint.hidden));
 }
 update({key:'card',quantity:4,storeQuantity:null});
 assert.match(notice.textContent,/4 adet/);
 controller.abort();
 update({key:'card',quantity:99});
 assert.match(notice.textContent,/4 adet/);
});
