import test from 'node:test';
import assert from 'node:assert/strict';
import {pricePreview} from '../public/competitor-price-preview.js';
import {replyAssistantEnabled} from '../public/assistant-settings.js';
test('limits price preview to protected bounds',()=>{
 const values={cost:'70',commission:'10',expense:'10',margin:'10',floor:'0'};
 assert.deepEqual(pricePreview(9000,values),{suggested:10000,profit:1000});
 assert.equal(pricePreview(10500,values).suggested,10500);
 assert.equal(pricePreview(9000,{...values,floor:'110'}).suggested,11000);
 assert.equal(pricePreview(9000,{...values,commission:'90'}),null);
 assert.equal(pricePreview(null,values),null);
});
test('local reply preferences isolate users and stores',()=>{
 globalThis.localStorage={getItem:key=>key==='omnigo.reply.4.5'?'off':null};
 try{
  assert.equal(replyAssistantEnabled({user:{id:4},company:5}),false);
  assert.equal(replyAssistantEnabled({user:{id:4},company:6}),true);
  assert.equal(replyAssistantEnabled({user:{id:3},company:5}),true);
 }finally{delete globalThis.localStorage;}
});
