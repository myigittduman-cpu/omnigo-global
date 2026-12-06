import test from 'node:test';import assert from 'node:assert/strict';import {createHmac} from 'node:crypto';
import {request as httpRequest} from 'node:http';
import {startCommerceFixture} from './support/commerce-fixture.mjs';
test('Test bağlantıları HTTP: yönetici, şirket, CSRF, maskeli anahtarlar ve varsayılan kapalı sınırı',async()=>{
 const f=await startCommerceFixture();try{
  const {request}=f,admin=await f.login('admin'),client=await f.login('client'),route='/commerce/connections?company=2';
  assert.equal((await request(route)).status,401);assert.equal((await request(route,{auth:client})).status,403);
  let r=await request(route,{auth:admin});assert.equal(r.status,200);assert.equal((await r.json()).items.length,3);
  const body={provider:'iyzico',mode:'test',version:0,apiKey:'synthetic-api-key',secretKey:'synthetic-private-key'};
  assert.equal((await request(route,{method:'PUT',body,auth:{cookie:admin.cookie}})).status,403);
  assert.equal((await request(route,{method:'PUT',body,auth:admin,headers:{Origin:'https://evil.example.test'}})).status,403);
  r=await request(route,{method:'PUT',body,auth:admin});assert.equal(r.status,200,await r.clone().text());assert.equal((await r.json()).configured,true);
  const saved=await (await request(route,{auth:admin})).text();assert.ok(!saved.includes('synthetic-api-key')&&!saved.includes('synthetic-private-key'));
  assert.equal((await request(route,{method:'PUT',body,auth:admin})).status,409);
  assert.equal((await request(route,{method:'PUT',body:{...body,version:1,mode:'live'},auth:admin})).status,409);
  assert.equal((await request('/commerce/jobs?company=3&key='+f.job,{auth:admin})).status,404);
  assert.equal((await request('/commerce/oauth/start?company=2',{method:'POST',body:{},auth:client})).status,403);
  const stockPreview='/commerce/parasut/stock-preview?company=2';
  assert.equal((await request(stockPreview,{method:'POST',body:{},auth:client})).status,403);
  assert.equal((await request(stockPreview,{method:'POST',body:{},auth:admin})).status,409);
  for(const company of [1,4])assert.equal((await request('/commerce/checkout?company='+company,{method:'POST',body:{provider:'paytr'},auth:admin})).status,404);
  await f.configure(false);assert.equal((await request(route,{auth:admin})).status,404);
  const check='/commerce/parasut/connection-check?company=2';
  const callback={action:'complete',mode:'live',code:'synthetic-code',state:'wrong'};
  assert.equal((await request(check,{method:'POST',body:callback})).status,401);
  assert.equal((await request(check,{method:'POST',body:callback,auth:client})).status,403);
  assert.equal((await request(check,{method:'POST',body:callback,auth:{cookie:admin.cookie}})).status,403);
  assert.equal((await request(check,{method:'POST',body:callback,auth:admin})).status,400);

 }finally{await f.close();}
});
test('Ödeme bildirimleri HTTP: oturumsuz imza doğrulama, Host, biçim, yinelenen bildirim ve sahte dönüş',async()=>{
 const f=await startCommerceFixture();try{
  const {request}=f,admin=await f.login('admin'),route='/commerce/callback/paytr',oid='OG'+f.job;
  const values={merchant_oid:oid,status:'success',total_amount:'12000',test_mode:'1',hash:createHmac('sha256','synthetic-key').update(oid+'synthetic-salt'+'success12000').digest('base64')};
  const send=(v,headers={})=>request(route,{method:'POST',body:new URLSearchParams(v).toString(),raw:true,headers:{'Content-Type':'application/x-www-form-urlencoded',...headers}});
  assert.equal((await request(route)).status,405);assert.equal((await request(route,{method:'POST',body:values})).status,415);
  const forgedHost=await new Promise((resolve,reject)=>{const r=httpRequest(f.base+'/api'+route,{method:'POST',headers:{Host:'evil.example.test','Content-Type':'application/x-www-form-urlencoded'}},response=>{response.resume();response.on('end',()=>resolve(response.statusCode));});r.on('error',reject);r.end(new URLSearchParams(values).toString());});assert.equal(forgedHost,403);
  assert.equal((await send({...values,hash:'tampered'})).status,403);
  assert.equal((await send({...values,test_mode:'0'})).status,409);
  let r=await send(values,{Origin:'https://www.paytr.com','Sec-Fetch-Site':'cross-site'});assert.equal(r.status,200);assert.equal(await r.text(),'OK');
  assert.equal(await (await send(values)).text(),'OK');assert.equal((await (await request('/commerce/jobs?company=2&key='+f.job,{auth:admin})).json()).result.paymentStatus,'test_paid');
  assert.equal((await request('/commerce/callback/iyzico?job='+f.job,{method:'POST',body:'token=fake',raw:true,headers:{'Content-Type':'application/x-www-form-urlencoded'}})).status,404);
  assert.equal((await request('/commerce/callback/paytr',{method:'POST',body:'x='+('x'.repeat(17000)),raw:true,headers:{'Content-Type':'application/x-www-form-urlencoded'}})).status,413);
  assert.equal((await request('/commerce/callback/unknown',{method:'POST',body:values})).status,401);
 }finally{await f.close();}
});
