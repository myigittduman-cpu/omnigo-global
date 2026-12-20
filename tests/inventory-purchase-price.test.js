import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {displayMoneyAmount,parseMoneyAmount} from '../public/money-value.js';

function fixture(){
 const writes=[],saved=[],prompts=[];
 let choice=false,decision='save',failed=false;
 const amount={value:'₺12,00',focus(){},select(){},setCustomValidity(){},reportValidity(){}};
 const elements=Object.assign([amount],{purchasePriceCents:amount});
 const form={dataset:{},elements,isConnected:true,replaceWith(){this.isConnected=false;},addEventListener(){},contains:()=>false};
 const button={replaceWith(){},focus(){}};
 const document={createElement:()=>form};
 const source=readFileSync(new URL('../public/inventory-purchase-price.js',import.meta.url),'utf8').replace(/^import .*;\r?\n/gm,'').replaceAll('export ','');
 const api=async(path,method,payload)=>{writes.push({path,method,payload});if(failed)throw new Error('Conflict');return payload;};
 const confirm=async options=>{prompts.push(options);return decision==='stay'?false:options[decision]();};
 const open=Function('document','api','esc','parseMoneyAmount','displayMoneyAmount','enhanceMoneyInputs','grossPurchasePrice','choosePurchasePriceScope','confirmPendingChanges',source+';return openInventoryPurchasePrice;')(
  document,api,x=>x,parseMoneyAmount,displayMoneyAmount,()=>{},()=>1200,async()=>choice,confirm);
 open({key:'test-key',sku:'SKU',title:'Test',purchasePriceVersion:2},{button,current:()=>true,endpoint:path=>path,onSaved:result=>saved.push(result)});
 return {form,amount,writes,saved,prompts,decide:next=>decision=next,scope:value=>choice=value,fail:value=>failed=value};
}

test('Inline cost keeps the previous price on cancel and discards only after confirmation',async()=>{
 const f=fixture();
 assert.equal(await f.form.confirmLeaveInlineEdit(),true);assert.equal(f.prompts.length,0);
 f.amount.value='14,00';
 f.decide('stay');
 assert.equal(await f.form.confirmLeaveInlineEdit(),false);
 assert.equal(f.form.isConnected,true);assert.equal(f.form.canLeaveInlineEdit(),false);
 f.decide('discard');
 assert.equal(await f.form.confirmLeaveInlineEdit(),true);
 assert.equal(f.form.isConnected,false);assert.equal(f.writes.length,0);
});

test('Leaving preserves the price scope choice, validation and idempotency on retry',async()=>{
 const f=fixture();
 f.amount.value='invalid';
 await assert.rejects(f.form.confirmLeaveInlineEdit());
 assert.equal(f.writes.length,0);
 f.amount.value='14,00';f.scope(null);
 assert.equal(await f.form.confirmLeaveInlineEdit(),false);
 assert.equal(f.writes.length,0);assert.equal(f.form.isConnected,true);
 f.scope(false);f.fail(true);
 await assert.rejects(f.form.confirmLeaveInlineEdit(),/Conflict/);
 assert.equal(f.amount.disabled,false);assert.equal(f.form.isConnected,true);assert.equal(f.saved.length,0);
 f.fail(false);
 assert.equal(await f.form.confirmLeaveInlineEdit(),true);
 assert.equal(f.writes.length,2);assert.deepEqual(f.writes[0],f.writes[1]);
 assert.equal(f.writes[0].path,'/purchase-price');assert.equal(f.writes[0].method,'POST');
 assert.equal(f.saved[0].amountCents,1400);assert.equal(f.saved[0].applyToPastOrders,false);
 assert.equal(f.form.isConnected,false);
});
