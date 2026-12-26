import test from 'node:test';
import assert from 'node:assert/strict';
import {request as httpRequest} from 'node:http';
import {startDeliveryTrackingFixture} from './support/delivery-tracking-fixture.mjs';

test('Ayrı takip alanı yalnız teslimat sorgular; giriş ve mağaza API alanları açılmaz',async()=>{
 const f=await startDeliveryTrackingFixture({trackingOnly:true});try{
  const response=await f.request('/delivery-tracking',{method:'POST',body:{code:'00123456'}});
  assert.equal(response.status,200,await response.clone().text());assert.equal((await response.json()).code,'00123456');
  for(const path of ['/status','/me','/admin/users','/admin/delivery/orders','/companies','/login'])assert.equal((await f.request(path)).status,404,path);
  assert.equal((await f.request('/delivery-tracking')).status,405);
  assert.equal((await f.request('/delivery-tracking',{method:'POST',body:{code:'00123456'},headers:{Origin:'https://other.example.test'}})).status,403);
 }finally{await f.close();}
});

test('Takip HTTP: iki portal, oturumsuz izinli alanlar, yöntem, kaynak ve boyut sınırları',async()=>{
 const f=await startDeliveryTrackingFixture();try{
  for(const role of ['admin','client']){
   await f.configure(role);
   const response=await f.request('/delivery-tracking',{method:'POST',body:{code:'00123456'}});
   assert.equal(response.status,200,await response.clone().text());
   const value=await response.json();assert.deepEqual(Object.keys(value),['code','status','statusLabel','checkedAt']);
   assert.equal(value.code,'00123456');assert.equal(value.status,'pending');
   assert.equal(response.headers.get('cache-control'),'no-store');
   assert.ok(!JSON.stringify(value).includes('PRIVATE')&&!JSON.stringify(value).includes('Gizli'));
  }
  assert.equal((await f.request('/delivery-tracking?code=00123456')).status,405);
  assert.equal((await f.request('/admin/delivery/pdf-data',{method:'POST',body:{}})).status,401);
  for(const code of [12345678,'0012345','00123456\n','99999999'])assert.equal((await f.request('/delivery-tracking',{method:'POST',body:{code}})).status,404);
  assert.equal((await f.request('/delivery-tracking',{method:'POST',body:{code:'00123456'},headers:{Origin:'https://evil.example.test'}})).status,403);
  assert.equal((await f.request('/delivery-tracking',{method:'POST',body:{code:'00123456'},headers:{'Sec-Fetch-Site':'cross-site'}})).status,403);
  assert.equal((await f.request('/delivery-tracking',{method:'POST',body:'x'.repeat(1025),raw:true})).status,413);
  assert.equal((await f.request('/delivery-tracking',{method:'POST',body:'00123456',raw:true,headers:{'Content-Type':'text/plain'}})).status,415);
  const wrongHost=await new Promise((resolve,reject)=>{
   const request=httpRequest(f.base+'/api/delivery-tracking',{method:'POST',headers:{Host:'evil.example.test','Content-Type':'application/json'}},response=>{response.resume();response.on('end',()=>resolve(response.statusCode));});
   request.on('error',reject);request.end(JSON.stringify({code:'00123456'}));
  });assert.equal(wrongHost,403);
 }finally{await f.close();}
});

test('Takip HTTP: kod tahminini sınırlayan IP bütçesi iki portalda ortak kalır',async()=>{
 const f=await startDeliveryTrackingFixture();try{
  for(let attempt=0;attempt<10;attempt++){
   if(attempt===5)await f.configure('client');
   assert.equal((await f.request('/delivery-tracking',{method:'POST',body:{code:'99999999'}})).status,404);
  }
  const response=await f.request('/delivery-tracking',{method:'POST',body:{code:'00123456'}});
  assert.equal(response.status,429);assert.equal(response.headers.get('retry-after'),'900');
  assert.match((await response.json()).error,/Çok fazla sorgulama/);
 }finally{await f.close();}
});

test('Store tracking rejects foreign codes and unknown stores',async()=>{
 const f=await startDeliveryTrackingFixture({trackingOnly:true});
 try{
  const stores={vizyona:'00123456',terzioglushop:'00223456',fiestaankastre:'00423456'};
  for(const [owner,code] of Object.entries(stores)){
   for(const slug of Object.keys(stores)){
    const response=await f.request('/delivery-tracking/'+slug,{method:'POST',body:{code,company_id:1}});
    if(owner!==slug){assert.equal(response.status,404);continue;}
    assert.equal(response.status,200);
    assert.equal(response.headers.get('cache-control'),'no-store');
    const result=await response.json();
    assert.deepEqual(result.summary,{recipient:{name:'G*** A***',phone:'*********00',address:'Giz********',identity:'*********01'},products:[{title:'Test ürünü',quantity:1}]});
    assert.doesNotMatch(JSON.stringify(result),/PRIVATE|Gizli|Alıcı|05000000000|12345678901/);
   }
  }
  assert.equal((await f.request('/delivery-tracking/unknown',{method:'POST',body:{code:stores.vizyona}})).status,404);
 }finally{await f.close();}
});
