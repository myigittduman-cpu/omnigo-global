import test from 'node:test';
import assert from 'node:assert/strict';
import {parseSmartRule,smartOverview} from '../public/smart-price.js';

const input={strategy:'below',intervalMinutes:'60',maxChanges:'3',enabled:'on',costCents:'175,05',expenseCents:'0',commissionBps:'9.99',marginBps:'12',floorCents:'220',ceilingCents:'250',differenceCents:'0,01',maxDropBps:'3'};
test('Simulation inputs preserve kuruş and basis points without floating-point drift',()=>{
 const parsed=parseSmartRule(input);
 assert.equal(parsed.costCents,17505);assert.equal(parsed.differenceCents,1);assert.equal(parsed.commissionBps,999);
 assert.equal(parsed.maxDropBps,300);assert.equal(parsed.enabled,true);
 assert.equal(parseSmartRule({...input,strategy:'fixed',enabled:undefined}).differenceCents,0);
 for(const patch of [{maxChanges:'1.5'},{costCents:''},{costCents:'1e4'},{maxDropBps:'101'},{commissionBps:'88'},{floorCents:'250.01'},{strategy:'send'},{intervalMinutes:'0'},{expenseCents:'-1'},{differenceCents:'0'},{costCents:'0.001'}])
  assert.throws(()=>parseSmartRule({...input,...patch}));
});
test('Simulation overview escapes untrusted text and enforces read-only expiry',()=>{
 const row={name:'<x>',sku:'123',listingKey:'a'.repeat(64),rule:parseSmartRule(input),history:[{status:'blocked',reason:'<unsafe>'}]};
 const model={provider:'Trendyol',items:[row],paused:false};
 const view=smartOverview(model,[row]);
 assert.match(view,/data-smart-action="run"/);
 assert.doesNotMatch(view,/<x>|<unsafe>|option value="aaaa/);
 assert.match(view,/&lt;unsafe&gt;/);
 assert.doesNotMatch(smartOverview({...model,paused:true},[]),/data-smart-action="run"/);
 assert.doesNotMatch(smartOverview({...model,endsAt:1},[]),/data-smart-new|data-smart-action="(pause|resume|run)"/);
});
