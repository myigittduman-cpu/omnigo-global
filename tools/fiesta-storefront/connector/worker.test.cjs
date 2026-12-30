const {test}=require('node:test'),assert=require('node:assert/strict'),{DatabaseSync}=require('node:sqlite'),{readFileSync}=require('node:fs'),{generateKeyPairSync,randomBytes,sign,createHash}=require('node:crypto');
const {privateKey,publicKey}=generateKeyPairSync('rsa',{modulusLength:3072});
const secret=()=>randomBytes(24).toString('hex');
const origin='https://www.fiestaankastre.com',path='/admin/parasut',callback='/parasut-oauth-live.html';
const db=new DatabaseSync(':memory:');
const env={FIESTA_PARASUT_ID:secret(),FIESTA_PARASUT_SECRET:secret(),FIESTA_PARASUT_COMPANY:'999',FIESTA_DB:{prepare(sql){
 const stmt=db.prepare(sql);let v=[];
 return {bind(...args){v=args;return this},async run(){return {meta:stmt.run(...v)}},async first(){return stmt.get(...v)||null}}
}}};
const appReady=(async()=>{
 const source=readFileSync(process.env.FIESTA_WORKER_JS||'service.js','utf8').replace('%%PUBLIC_KEY%%',publicKey.export({type:'spki',format:'der'}).toString('base64'))+'\nexport default { fetch: service };';
 return (await import('data:text/javascript;base64,'+Buffer.from(source).toString('base64'))).default;
})();
async function route(endpoint,opts={}){return (await appReady).fetch(new Request(new URL(endpoint,origin),opts),env)}
const post=(part,cookie='')=>route(path+'/'+part,{method:'POST',headers:{Origin:origin,Cookie:cookie}});
const cookie=(r,name)=>r.headers.getSetCookie().find(x=>x.startsWith('__Host-fa-'+name+'=')).split(';')[0];
const message=(data,t=Math.floor(Date.now()/1000))=>{
 const body=JSON.stringify({company:4,...data}),nonce=secret();
 const sig=sign('sha256',Buffer.from(['fiesta-parasut-v1',t,nonce,body].join('\n')),privateKey).toString('base64');
 return {method:'POST',body,headers:{'X-Fiesta-Time':String(t),'X-Fiesta-Nonce':nonce,'X-Fiesta-Signature':sig,'Content-Type':'application/json','Content-Length':String(Buffer.byteLength(body))}}
};
const send=m=>route(path+'/kopru',m),call=x=>send(message(x));
const ref='OG-0000000000000000000000AB',issued='2025-01-01';
let token=secret(),refresh=secret(),used=0,gets=0,failure=0,pkce,notAllowed=0;
global.fetch=async(target,req)=>{
 const url=new URL(target);
 if(url.host==='id.parasut.com'&&req.method==='POST'&&url.pathname.endsWith('/token')){
   const input=new URLSearchParams(req.body);used++;
   if(input.has('code'))assert.equal(createHash('sha256').update(input.get('code_verifier')).digest('base64url'),pkce);
   else assert.equal(input.get('refresh_token'),refresh);
   token=secret();refresh=secret();
   return Response.json({access_token:token,refresh_token:refresh,expires_in:300,refresh_expires_in:0,scope:'openid offline_access',token_type:'Bearer'});
 }
 if(url.origin!=='https://api.parasut.com'||!url.pathname.startsWith('/v4/999/')||req.method!=='GET'){notAllowed++;throw Error('write or tenant')}
 gets++;assert.equal(req.headers.Authorization,'Bearer '+token);
 if(failure){const code=failure;failure=0;return new Response(null,{status:code})}
 const type=url.pathname.split('/').pop();
 const r={id:type==='warehouses'?'5':'11',type,attributes:{name:'Ana Depo',archived:false,inventory_tracking:true,code:'TEST',stock_count:'4.0',private:'forbidden'}};
 if(type==='123')return Response.json({data:{id:type,type:'sales_invoices',attributes:{order_no:ref,item_type:'invoice',archived:false,issue_date:issued,currency:'TRL',net_total:'3000.00',invoice_no:'FA123',private:'forbidden'}}});
 if(type==='inventory_levels')r.relationships={warehouse:{data:{type:'warehouses',id:'5'}},product:{data:{type:'products',id:'11'}}};
 return Response.json({included:[{type:'products',id:'11',attributes:{archived:true,code:'EX',name:'Archive',private:'forbidden'}}],data:[r],meta:{current_page:1,total_count:1,total_pages:1}});
};
let login='';
test('home, origin, CSRF, preview, callback, no live writes',async()=>{
 assert.equal((await route('https://example.org'+path)).status,404);
 assert.equal((await route(path+'/baglan',{method:'POST'})).status,403);
 assert.equal((await route(path)).status,200);
 const preview=await (await post('prova')).text();
 assert.equal((preview.match(/>Doğrulandı</g)||[]).length,6);
 assert.equal((await route(callback)).headers.get('location'),path+'?durum=oturum');
 assert.equal(used+gets,0);
});
test('unsigned, modified, stale and wrong company calls blocked, signed uninitialized',async()=>{
 assert.equal((await post('kopru')).status,403);
 const x=message({action:'status'});x.body=x.body.replace('status','levels');assert.equal((await send(x)).status,403);
 assert.equal((await send(message({action:'status'},10**9))).status,403);
 assert.equal((await call({action:'status',company:8})).status,403);
 assert.equal((await call({action:'status'})).status,409);
});
test('PKCE, validated authorization, encrypted persistence, opaque browser session',async()=>{
 const r=await post('baglan'),q=new URL(r.headers.get('location')).searchParams;
 pkce=q.get('code_challenge');assert(r.headers.get('location').includes('scope=openid%20offline_access'));
 const start={headers:{cookie:cookie(r,'oauth')}};
 assert.equal(q.get('redirect_uri'),origin+callback);
 assert.equal((await route(callback+'?state=x&code=y',start)).headers.get('location'),path+'?durum=oturum');
 assert.equal(used,0);
 const done=await route(callback+'?state='+q.get('state')+'&code=test',start);
 assert.equal(done.headers.get('location'),path+'?durum=bagli');
 login=cookie(done,'invoice');
 assert.equal(login.split('=')[1].length,43);
 const raw=JSON.stringify(db.prepare('SELECT * FROM fiesta_session').get());
 for(const s of [refresh,token,login.split('=')[1]])assert(!raw.includes(s));
 assert.match(await (await route(path,{headers:{cookie:login}})).text(),/Çevrimdışı erişim ve yenileme doğrulandı/);
 assert.equal(used,2);assert.equal(gets,3);
});
test('status, replay prevention, read-only fields and main warehouse quantity',async()=>{
 const m=message({action:'status'});
 assert.equal((await send(m)).status,200);assert.equal((await send(m)).status,409);
 assert.equal((await call({action:'write'})).status,400);
 for(const action of ['products','warehouses','levels']){
  const r=await call({action,page:1,id:'11'});assert.equal(r.status,200);
  const data=await r.json();assert(!JSON.stringify(data).includes('forbidden'));
  if(action==='levels')assert.deepEqual(data.data.rows[0],{product:'11',warehouse:'5',quantity:4});
 }
 assert.equal((await call({action:'levels',page:1,id:'../contacts'})).status,400);
 const main=await call({action:'mainLevels',page:1});
 assert.equal(main.status,200);
 assert.deepEqual((await main.json()).data.rows,[{id:'11',product:'11',warehouse:'5',quantity:4,card:{id:'11',name:'Archive',code:'EX',barcode:'',tracked:false,archived:true,unit:'',vat:null,purchaseCents:null,saleCents:null}}]);
});
test('401 refresh rotates once, 403 not retried, no leaked invoices, 1 cent rejected',async()=>{
 const input={action:'match',id:'123',issued,total:300000,approved:true,reference:ref,state:'paid'};
 failure=401;const r=await call(input);assert.equal(r.status,200);
 assert.deepEqual((await r.json()).data,{id:'123',date:issued,number:'FA123',total:300000});
 assert.equal(used,3);
 failure=403;assert.equal((await call(input)).status,403);assert.equal(used,3);
 assert.equal((await call({...input,total:299999})).status,422);
 assert.equal((await call({...input,approved:false})).status,400);
 assert.equal((await post('kapat',login)).status,303);assert.doesNotMatch(await (await route(path,{headers:{cookie:login}})).text(),/Satış faturasını doğrula/);assert.equal((await call({action:'status'})).status,200);
 assert.equal(notAllowed,0);
});
test('Fiesta mock: one contact and one estimate despite lost response, no conversion or stock',async()=>{
 const old=global.fetch;
 const input={action:'estimate',live:true,confirmed:true,source:'website',reference:ref,key:'12345678-1234-5234-a234-123456789012',date:issued,total:300000,
   buyer:{name:'Örnek Alıcı',address:'Örnek Mahallesi 42',kind:'person'},lines:[{id:'11',quantity:2,unit:'1250.0000',vat:20,gross:300000}]};
 const writes=[];let contact,offer,bad='',lose=true;
 global.fetch=async(target,opt)=>{
  const u=new URL(target),route=u.pathname.slice('/v4/999/'.length);
  assert(u.origin==='https://api.parasut.com'&&u.pathname.startsWith('/v4/999/'));assert.equal(opt.headers.Authorization,'Bearer '+token);
  if(opt.method==='POST'){
   const d=JSON.parse(opt.body).data;writes.push(route);
   if(route==='contacts'){contact={...d,id:'12'};return Response.json({data:contact})}
   assert.equal(route,'sales_invoices');assert.equal(d.attributes.item_type,'estimate');assert.equal(d.relationships.external_reference_key.data.attributes.key,input.key);
   offer={...d,id:'99'};if(lose){lose=false;throw Error('lost after commit')}
   return Response.json({data:offer});
  }
  assert.equal(opt.method,'GET');
  if(route==='contacts')return Response.json({data:contact?[contact]:[],meta:{total_pages:1}});
  if(route.endsWith('find_by_external_reference_key'))return offer?Response.json({data:offer}):new Response(null,{status:404});
  if(route==='products')return Response.json({meta:{total_pages:1,total_count:1},data:[{id:'12',type:'products',attributes:{name:'Sample',list_price:'230.435',currency:'TRL',buying_price:93,buying_currency:'USD'}}]});
  assert.equal(route,'sales_invoices/99');
  const detail={...offer.relationships.details.data[0],id:'108'};
  const data={...offer,attributes:{...offer.attributes,archived:bad==='archive',net_total:bad==='total'?'3000.01':'3000.00',item_type:bad==='kind'?'invoice':'estimate'},
   relationships:{...offer.relationships,details:{data:[{id:'108',type:'sales_invoice_details'}]}}};
  if(bad==='product')detail.relationships={product:{data:{type:'products',id:'17'}}};
  return Response.json({data,included:[contact,detail]});
 };
 try{
  for(const change of [{confirmed:false},{live:false},{reference:'TEST-321'},{total:12},{action:'verifyEstimate',id:'5'},{buyer:{}}])assert.equal((await call({...input,...change})).status,422);
  assert.deepEqual(writes,[]);
  assert.equal((await call(input)).status,503);
  const reply=await call(input);assert.equal(reply.status,200);
  assert.deepEqual((await reply.json()).data,{id:'99',key:input.key,kind:'estimate',total:input.total});
  const verify={...input,action:'verifyEstimate',id:'99'};
  assert.equal((await call(verify)).status,200);
  for(bad of ['archive','total','kind','product'])assert.equal((await call(verify)).status,422);
  assert.deepEqual(writes,['contacts','sales_invoices']);
  const row=(await (await call({action:'products',page:1})).json()).data.rows[0];
  assert.equal(row.saleCents,23044);assert.equal(row.purchaseCents,null);
 }finally{global.fetch=old;}
});

test('busy grant and ciphertext corruption fail closed',async()=>{
 db.exec('UPDATE fiesta_session SET until_ts=9999999999');assert.equal((await call({action:'status'})).status,409);
 db.exec("UPDATE fiesta_session SET until_ts=0,sealed='INVALID'");assert.equal((await call({action:'status'})).status,503);
 assert.equal(notAllowed,0);
})
