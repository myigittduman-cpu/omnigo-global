'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const host='www.fiestaankastre.com';
const root='https://'+host;
const secret='a'.repeat(64);
test('Only public events and same-site published paths are forwarded',async()=>{
  let calls=0,settings={robots:'User-agent: *',redirects:[{path:'/legacy',to:'/store'},{path:'/old',to:'//outside.invalid'}]};
  const api=vm.runInNewContext(fs.readFileSync(__dirname+'/public-actions.js','utf8')+'\n;({shopEvent,shopPublication})',{
    URL,Response,AbortSignal,festApi:'https://example.invalid',fetch:async (url,options)=>{
      calls++;
      return Response.json(options.method?{received:true,secret}:settings);
    }
  });
  assert.equal((await api.shopEvent({channel:'shop-account',kind:'reviews',consent:true})).status,422);
  assert.equal((await api.shopEvent({kind:'subscribers',consent:false})).status,422);
  assert.equal(calls,0);
  const reply=await api.shopEvent({kind:'reviews',consent:true});
  assert.deepEqual(await reply.json(),{received:true});
  const page=pathname=>api.shopPublication(new Request(root+pathname+'?term=query'),pathname);
  assert.equal(await page('/admin/login'),null);
  assert.equal(await page('/api'),null);
  assert.equal(await page('/old'),null);
  assert.equal((await page('/legacy')).headers.get('location'),root+'/store');
  assert.equal(await (await page('/robots.txt')).text(),settings.robots);
  assert.equal((await page('/llms.txt')).status,404);
});
const mockCalls=[];
const worker=vm.runInNewContext(fs.readFileSync(__dirname+'/edge.js','utf8')+'\nshopperAccount',{
    Headers,URL,Response,AbortSignal,privateHeaders:{'Cache-Control':'no-store'},loginSite:{host},festApi:'https://example.invalid',
    requestCookie:()=>secret,fetch:async (url,options)=>{
      mockCalls.push(options);
      return Response.json({token:secret,customer:{email:'user@example.invalid',name:'Test',phone:'',note:'Hidden',password:secret}});
    }});
function request(origin=root,action='login',remember){
  const body=JSON.stringify({action,remember,channel:'ignored'});
  return new Request(root+'/api/shop-account',{method:'POST',headers:{Origin:origin,'Content-Type':'application/json','Content-Length':String(body.length),Cookie:'admin=ignored'},body});
}
test('Reject cross origin',async()=>{
 assert.equal((await worker(request('https://example.invalid'))).status,403);
 assert.equal(mockCalls.length,0);
});
test('Only shopper cookie forwarded, only public customer fields returned',async()=>{
 const result=await worker(request());
 assert.equal(result.status,200);
 const cookie=result.headers.get('Set-Cookie');
 assert.match(cookie,/__Host-fiesta_customer=.*Secure; HttpOnly; SameSite=Lax; Path=\//);
 assert.deepEqual(Object.keys((await result.json()).customer),['name','email','phone']);
 assert(!mockCalls.at(-1).headers.Cookie);
 assert.equal(mockCalls.at(-1).headers['X-Shop-Session'],secret);
 assert.equal(JSON.parse(mockCalls.at(-1).body).channel,'shop-account');
});
test('Logout clears shopper cookie',async()=>{
 assert.match((await worker(request(root,'logout'))).headers.get('Set-Cookie'),/Max-Age=0$/);
});

test('Only explicit remembered login persists for the server lifetime',async()=>{
 for(const [action,remember] of [['login',undefined],['login',false],['login','true'],['register',true],['reset',true],['login',true]]){
   const response=await worker(request(root,action,remember));
   const cookie=response.headers.get('Set-Cookie');
   assert.equal(cookie.includes('Max-Age=604800'),action==='login'&&remember===true);
   if(remember!==true||action!=='login')assert.doesNotMatch(cookie,/max-age|expires/i);
   assert.equal(Object.hasOwn(JSON.parse(mockCalls.at(-1).body),'remember'),false);
   assert.doesNotMatch(await response.text(),/token|password/);
 }
});
