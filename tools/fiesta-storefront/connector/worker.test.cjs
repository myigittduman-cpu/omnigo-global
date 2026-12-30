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
for(const kind of ['e_invoice','e_archive'])test('Fiesta isolated sales offer, confirmation and '+kind,async()=>{
 const old=global.fetch,einvoice=kind==='e_invoice';
 const input={action:'createOffer',live:true,confirmed:true,source:'website',reference:ref,key:'12345678-1234-5234-a234-12345678901'+(einvoice?'2':'3'),date:issued,total:300000,
   buyer:{name:'Örnek Alıcı '+kind,address:'Örnek Mahallesi 42',kind:'person'},lines:[{id:'11',quantity:2,unit:'1250.0000',vat:20,gross:300000}]};
 const writes=[],link=(type,id)=>({data:{type,id}}),meta={total_pages:1,total_count:1,current_page:1};
 let contact,offer,invoice,bad='',posted=false,amount=5,progress='running',moved=false,lose=einvoice;
 global.fetch=async(target,opt)=>{
  const u=new URL(target),route=u.pathname.slice('/v4/999/'.length);
  assert(u.origin==='https://api.parasut.com'&&u.pathname.startsWith('/v4/999/'));assert.equal(opt.headers.Authorization,'Bearer '+token);
  if(opt.method==='POST'){
   const d=JSON.parse(opt.body).data;writes.push(route);
   if(route==='contacts'){contact={...d,id:'12'};return Response.json({data:contact})}
   if(route==='sales_offers'){
    assert.equal(d.type,'sales_offers');assert.equal(d.relationships.details.data[0].type,'sales_offer_details');
    assert(!d.attributes.item_type);offer={...d,id:'99'};
    if(lose){lose=false;throw Error('lost after commit')}
    return Response.json({data:offer});
   }
   if(route==='sales_invoices'){
    assert.equal(d.attributes.item_type,'invoice');assert.equal(d.relationships.external_reference_key.data.attributes.key,input.key);
    assert.equal(d.relationships.sales_offer.data.id,'99');assert.equal(d.relationships.details.data[0].relationships.warehouse.data.id,'5');
    invoice={...d,id:'111'};return Response.json({data:invoice});
   }
   assert.equal(route,kind+'s');assert.equal(d.relationships[einvoice?'invoice':'sales_invoice'].data.id,'111');
   if(einvoice)assert.equal(d.attributes.to,'urn:mail:pk@test.invalid');
   else assert.equal(d.attributes.internet_sale.url,'https://test.invalid');
   posted=true;return Response.json({data:{type:'trackable_jobs',id:'task-12'}},{status:202});
  }
  assert.equal(opt.method,'GET');
  if(route==='contacts')return Response.json({data:contact?[contact]:[],meta});
  if(route==='sales_offers')return Response.json({data:[offer],meta});
  if(route==='sales_invoices/find_by_external_reference_key')return new Response(null,{status:404});
  if(route==='sales_offers/99'||route==='sales_invoices/111'){
   const record=route.endsWith('99')?offer:invoice;
   const detail={...record.relationships.details.data[0],id:'108'};
   const data={...record,attributes:{...record.attributes,archived:bad==='archive',net_total:bad==='total'?'3000.01':'3000.00',
    status:bad==='status'?'rejected':'waiting',invoice_no:posted?'FIS2026000000001':''},
    relationships:{...record.relationships,details:{data:[{type:detail.type,id:detail.id}]},sales_invoice:bad==='linked'?link('sales_invoices','77'):{data:null},
      active_e_document:posted?link(kind+'s','115'):{data:null}}};
   return Response.json({data,included:[contact,detail]});
  }
  if(route==='e_invoice_inbox_checks')return bad==='error'?new Response(null,{status:503}):Response.json({data:einvoice?[{attributes:{e_invoice_address:'urn:mail:pk@test.invalid'}}]:[]});
  if(route==='warehouses')return Response.json({data:[{type:'warehouses',id:'5',attributes:{name:'Ana Depo',archived:false}}],meta});
  if(route==='products/11/inventory_levels')return Response.json({data:[{type:'inventory_levels',id:'20',attributes:{stock_count:amount},
    relationships:{warehouse:link('warehouses','5'),product:link('products','11')}}],meta});
  if(route==='trackable_jobs/task-12')return Response.json({data:{id:'task-12',type:'trackable_jobs',attributes:{status:progress}}});
  if(route===kind+'s/115')return Response.json({data:{id:'115',type:kind+'s',attributes:{status:'successful'}}});
  if(route==='stock_movements')return Response.json({data:moved?[{type:'stock_movements',id:'222',attributes:{quantity:-2},
    relationships:{warehouse:link('warehouses','5'),product:link('products','11'),source:link('sales_invoice_details','108')}}]:[],meta});
  throw Error('Unexpected read');
 };
 const get=async body=>{const r=await call(body);assert.equal(r.status,200,body.action);return (await r.json()).data};
 try{
  for(const change of [{confirmed:false},{live:false},{reference:'TEST-321'},{total:12},{action:'estimate'},{action:'verifyEstimate',id:'5'},{action:'verifyOffer',id:'5'}])
   assert.notEqual((await call({...input,...change})).status,200);
  assert.deepEqual(writes,[]);
  if(lose)assert.notEqual((await call(input)).status,200);
  assert.equal((await get(input)).kind,'sales_offer');
  assert.equal((await get({...input,action:'verifyOffer',id:'99'})).id,'99');
  for(bad of ['archive','total','linked','status'])assert.notEqual((await call(input)).status,200);
  const prepare={...input,action:'prepareDocument',actor:'8',warehouse:'5',offer:'99',documentType:kind,
    options:{tax:'12345678901',city:'Kayseri',district:'Talas',scenario:'basic',shipping:'cargo',carrier:'Kargo',carrierTax:'1234567890',shipDate:issued,
      url:'https://test.invalid',platform:'Kart',payment:'KREDIKARTI/BANKAKARTI',paidOn:issued}};
  bad='error';assert.notEqual((await call(prepare)).status,200);bad='';
  assert.notEqual((await call({...prepare,documentType:einvoice?'e_archive':'e_invoice'})).status,200);
  const preview=await get(prepare);
  const issue={...prepare,action:'issueDocument',consent:'ISSUE_OFFICIAL',proof:preview.proof,dateOfIssue:preview.date};
  for(const c of [{actor:'9'},{consent:''},{proof:'bad'}])assert.notEqual((await call({...issue,...c})).status,200);
  amount=4;assert.notEqual((await call(issue)).status,200);amount=5;
  assert.deepEqual(writes,['contacts','sales_offers']);
  assert.equal((await get(issue)).state,'waiting');
  assert.notEqual((await call(issue)).status,200);
  const poll={...prepare,action:'checkDocument',dateOfIssue:preview.date};
  assert.equal((await get(poll)).state,'waiting');progress='done';
  assert.equal((await get(poll)).state,'stock_pending');moved=true;amount=3;
  const final=await get(poll);assert.equal(final.state,'issued');assert.equal(final.balances['11'],3);assert.equal(final.movements['11'],2);
  assert.deepEqual(writes,['contacts','sales_offers','sales_invoices',kind+'s']);
 }finally{global.fetch=old}
});

test('busy grant and ciphertext corruption fail closed',async()=>{
 db.exec('UPDATE fiesta_session SET until_ts=9999999999');assert.equal((await call({action:'status'})).status,409);
 db.exec("UPDATE fiesta_session SET until_ts=0,sealed='INVALID'");assert.equal((await call({action:'status'})).status,503);
 assert.equal(notAllowed,0);
})
