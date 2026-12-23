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
test('undercuts only by valid amounts while honoring floor and rounded margin',()=>{
 const values={cost:'70',commission:'10',expense:'10',margin:'10',floor:'0'};
 const preview=(rule,difference)=>pricePreview(12000,{...values,rule,difference})?.suggested;
 assert.equal(preview('equal'),12000);
 assert.equal(preview('one'),11900);
 assert.equal(preview('ten'),11000);
 assert.equal(preview('custom','9,35'),11065);
 assert.equal(preview('custom','90'),10000);
 for(const invalid of ['-1','0','120','0.001','',undefined])assert.equal(preview('custom',invalid),undefined);
 assert.equal(preview('unrecognized'),undefined);
 assert.equal(pricePreview(12000,{...values,rule:'ten',floor:'116'}).suggested,11600);
 const rounded=pricePreview(1,{...values,cost:'0.01',expense:'0'});
 assert.deepEqual(rounded,{suggested:3,profit:1});
 for(const rate of ['0.01','13.91','50','89.99']){
  const {suggested,profit}=pricePreview(100,{...values,commission:rate,cost:'19.18'});
  assert.ok(profit>=Math.ceil(suggested/10));
 }
});
test('local reply preferences isolate users and stores',()=>{
 globalThis.localStorage={getItem:key=>key==='omnigo.reply.4.5'?'off':null};
 try{
  assert.equal(replyAssistantEnabled({user:{id:4},company:5}),false);
  assert.equal(replyAssistantEnabled({user:{id:4},company:6}),true);
  assert.equal(replyAssistantEnabled({user:{id:3},company:5}),true);
 }finally{delete globalThis.localStorage;}
});
