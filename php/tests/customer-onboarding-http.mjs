import test from 'node:test';
import assert from 'node:assert/strict';
import {spawn,spawnSync} from 'node:child_process';
import {mkdtempSync,writeFileSync,readFileSync,rmSync,mkdirSync,cpSync} from 'node:fs';
import {randomBytes} from 'node:crypto';
import {tmpdir} from 'node:os';
import {resolve,join} from 'node:path';
import {createServer} from 'node:net';
import {once} from 'node:events';

const root=resolve(import.meta.dirname,'../..');
const php=process.env.PHP_BINARY;
if(!php)throw new Error('PHP_BINARY belirtilmeli.');
const phpLiteral=value=>"'"+value.replaceAll('\\','/').replaceAll("'","\\'")+"'";

test('PHP HTTP: firma izolasyonu, kurulum kilidi, CSRF, tutarlar, kayıt çakışması, kalıcılık',async()=>{
 const dir=mkdtempSync(join(tmpdir(),'omnigo-php-test-'));
 const runtime=join(dir,'php');mkdirSync(join(runtime,'storage'),{recursive:true});mkdirSync(join(runtime,'public'));mkdirSync(join(runtime,'tests'));
 cpSync(join(root,'php/src'),join(runtime,'src'),{recursive:true});cpSync(join(root,'php/bootstrap.php'),join(runtime,'bootstrap.php'));cpSync(join(root,'php/public/api.php'),join(runtime,'public/api.php'));cpSync(join(root,'php/tests/router.php'),join(runtime,'tests/router.php'));writeFileSync(join(runtime,'storage/backup.key'),randomBytes(32));
 const probe=createServer();probe.listen(0,'127.0.0.1');await once(probe,'listening');const port=probe.address().port;await new Promise(r=>probe.close(r));
 const base=`http://127.0.0.1:${port}`;
 const config=join(dir,'config.php'),db=join(dir,'test.sqlite');
 writeFileSync(config,`<?php return ['origin'=>${phpLiteral(base)},'database'=>['dsn'=>${phpLiteral('sqlite:'+db)}],'setup_token_hash'=>hash('sha256','test-setup-code')];`);
 const init=join(dir,'init.php');
 writeFileSync(init,`<?php require ${phpLiteral(join(runtime,'bootstrap.php'))}; $db=new \\Omnigo\\Database((require ${phpLiteral(config)})['database']); $db->pdo->exec(file_get_contents(${phpLiteral(join(root,'php/tests/schema.sqlite.sql'))})); \\Omnigo\\SupportSchema::migrate($db); \\Omnigo\\NotificationSchema::migrate($db); \\Omnigo\\DeliverySchema::install($db); \\Omnigo\\ShipmentSchema::install($db); \\Omnigo\\ClientSessionOperator::install($db);`);
 writeFileSync(init,readFileSync(init,'utf8')+` require ${phpLiteral(join(root,'php/tests/support/http-fixture-schema.php'))};installHttpFixtureSchema($db);`);
 let result=spawnSync(php,[init],{encoding:'utf8',windowsHide:true});assert.equal(result.status,0,result.stderr);
 const server=spawn(php,['-S',`127.0.0.1:${port}`,'-t',join(root,'deploy/portal/public'),join(runtime,'tests/router.php')],{windowsHide:true,env:{...process.env,OMNIGO_CONFIG:config},stdio:['ignore','pipe','pipe']});
 let logs='';server.stderr.on('data',x=>logs+=x);
 const request=async(path,method='GET',data,auth={})=>{
  const response=await fetch(base+'/api'+path,{method,headers:{'Content-Type':'application/json',...(auth.cookie?{Cookie:auth.cookie}:{}),...(auth.csrf?{'X-CSRF-Token':auth.csrf}:{}),...(auth.grant?{'X-Omnigo-Management-Grant':auth.grant}:{}),...(auth.operatorToken?{'X-Omnigo-Operator':auth.operatorToken}:{}),...(auth.origin?{Origin:auth.origin}:{})},...(data?{body:JSON.stringify(data)}:{})});
  return {status:response.status,data:await response.json(),cookie:response.headers.get('set-cookie')?.split(';')[0],header:response.headers};
 };
 try{
  let ready=false;for(let i=0;i<30;i++){try{await request('/status');ready=true;break;}catch{await new Promise(r=>setTimeout(r,100));}}assert.ok(ready,logs);
  const account={email:'admin@example.test',name:'Yönetici',password:'Strong-Test-1234',setupCode:'test-setup-code'};
  assert.equal((await request('/setup','POST',{...account,setupCode:'wrong'})).status,403);
  assert.equal((await request('/setup','POST',account)).status,201);
  assert.equal((await request('/setup','POST',account)).status,409);
  const login=await request('/login','POST',account);assert.equal(login.status,200,JSON.stringify(login));const admin={cookie:login.cookie,csrf:login.data.csrf};
  const gate=await request('/admin/marketplace-access?company=1','POST',{setup:true,password:'Local-Onboarding-Gate-2026!',confirmation:'Local-Onboarding-Gate-2026!'},admin);assert.equal(gate.status,200);admin.grant=gate.data.grant;
  assert.match(login.header.get('set-cookie'),/HttpOnly/i);assert.match(login.header.get('set-cookie'),/SameSite=Strict/i);
  assert.equal((await request('/companies','POST',{name:'İkinci firma'},{cookie:admin.cookie})).status,403);
  assert.equal((await request('/companies','POST',{name:'İkinci firma'},{...admin,origin:'https://attacker.test'})).status,403);
  assert.equal((await request('/companies','POST',{name:'Geçersiz kaynak',stockSourceModel:'unknown'},admin)).status,400);
  assert.equal((await request('/companies','POST',{name:'Omnigo Auto DNS Test 123456789abc'},admin)).status,400);
  const servicePreferences={price:'external',invoice:'accounting',shipping:'marketplace'};
  const second=await request('/companies','POST',{name:'İkinci firma',stockSourceModel:'parasut',servicePreferences},admin);assert.equal(second.status,201);
  const fresh={cookie:admin.cookie,csrf:admin.csrf},scope='?company='+second.data.id;
  for(const route of ['/admin/workspace-access'+scope,'/management/permission-template','/management/setup/customer'+scope,'/management/setup/marketplaces'+scope])assert.equal((await request(route,'GET',null,fresh)).status,200);
  for(const route of ['/management/permissions'+scope,'/management/customer'+scope,'/management/marketplaces'+scope])assert.equal((await request(route,'GET',null,fresh)).status,423);
  const guide=await request('/management/setup/customer'+scope,'GET',null,fresh);
  assert.deepEqual(Object.keys(guide.data.configuration).sort(),['inventory','version']);
  assert.equal(guide.data.profile.stockSourceModel,'parasut');
  assert.deepEqual(guide.data.profile.servicePreferences,servicePreferences);
  assert.deepEqual(guide.data.configuration.inventory,{mode:'marketplace'});
  assert.equal((await request('/management/setup/customer?company=1','GET',null,fresh)).data.profile.stockSourceModel,undefined);
  const clientAccount={email:'client@example.test',name:'Müşteri',username:'onboarding.client',password:'Strong-Client-1234',companyId:second.data.id};
  assert.equal((await request('/users','POST',clientAccount,admin)).status,201);
  const clientLogin=await request('/login','POST',clientAccount);
  const client={cookie:clientLogin.cookie,csrf:clientLogin.data.csrf};
  assert.equal((await request('/management/setup/customer'+scope,'GET',null,client)).status,403);
  for(const provider of ['koctas','hepsiburada','pazarama','n11','pttavm','idefix']){
   const route='/integrations/'+provider+'?company='+second.data.id;
   assert.equal((await request(route,'GET',null,client)).status,403);
   assert.equal((await request(route,'POST',{},client)).status,403);
   assert.equal((await request(route,'POST',{}, {cookie:admin.cookie})).status,403);
   const status=await request(route,'GET',null,admin);assert.equal(status.status,200);assert.equal(status.data.configured,false);
  }
  const route='/integrations/koctas?company='+second.data.id;
  const credentials={shopId:123,apiKey:'11111111-1111-1111-1111-111111111111',version:0};
  assert.equal((await request(route,'POST',credentials,admin)).status,200);
  const status=await request(route,'GET',null,admin);assert.equal(status.data.version,1);assert.equal(status.data.job.state,'pending');
  assert.equal((await request('/management/setup/marketplaces/koctas'+scope,'POST',{action:'edit',version:1,storeName:'Başka mağaza'},fresh)).status,409);
  assert.ok(!JSON.stringify(status.data).includes(credentials.apiKey));
  assert.equal((await request(route,'POST',credentials,admin)).status,409);
  assert.equal((await request(route,'POST',{action:'retry'},admin)).status,200);
  const first=await request('/integrations/koctas?company=1','GET',null,admin);assert.equal(first.data.configured,false);
  assert.equal((await request('/companies','POST',{name:'Yetkisiz'},client)).status,403);
  assert.equal((await request('/users','POST',{...clientAccount,email:'other@example.test'},client)).status,403);
  const company=second.data.id;
  const snapshot=await request('/workspace/revision?company='+company,'GET',null,client);
  assert.equal(snapshot.status,200);assert.equal(snapshot.data.company.name,'İkinci firma');
  for(const [path,method,data] of [['customer','PUT',{name:'Yetkisiz',version:0}],['logo','DELETE',{}],['stores/1','PUT',{storeName:'Yetkisiz',version:1}],['stores','GET',null]]){
   assert.equal((await request('/management/'+path+'?company='+company,method,data,client)).status,403);
  }
  assert.equal((await request('/workspace/revision?company=1','GET',null,client)).status,403);
  const profile={name:'Yeni firma adı',notes:'Yalnız yönetici',version:(await request('/management/customer?company='+company,'GET',null,admin)).data.profile.version};
  assert.equal((await request('/management/customer?company='+company,'PUT',profile,admin)).status,200);
  assert.equal((await request('/management/customer?company='+company,'PUT',profile,admin)).status,409);
  const updated=await request('/workspace/revision?company='+company,'GET',null,client);
  assert.notEqual(snapshot.data.revision,updated.data.revision);assert.equal(updated.data.company.name,'Yeni firma adı');assert.equal(updated.data.company.brandingVersion,profile.version+1);assert.ok(!JSON.stringify(updated.data).includes('Yalnız yönetici'));
  const stores=await request('/management/stores?company='+company,'GET',null,admin);assert.equal(stores.status,200);assert.deepEqual(stores.data.items.map(item=>item.name),['Hepsiburada','n11','idefix','PTT AVM','Pazarama','Koçtaş','Trendyol'],'Yönetim kataloğu isteğe bağlı Trendyol tanımını içerir; henüz etkinleştirilmemişse müşteri özetinde görünmez');
  const store=stores.data.items[0],storePath='/management/stores/'+store.id+'?company='+company;
  assert.equal((await request(storePath,'PUT',{storeName:'Yeni mağaza',version:store.version},{cookie:admin.cookie})).status,403);
  assert.equal((await request(storePath,'PUT',{storeName:'Yeni mağaza',version:store.version},admin)).status,200);
  const dashboard=await request('/dashboard?company='+company+'&month='+new Date().toISOString().slice(0,7),'GET',null,client);
  assert.equal(dashboard.status,200,JSON.stringify(dashboard.data));assert.equal(dashboard.data.company.name,'Yeni firma adı');assert.equal(dashboard.data.channels.find(item=>item.id===store.id).storeName,'Yeni mağaza');
  assert.deepEqual(dashboard.data.modules,{shipments:true,deliveries:true});
  const minimal=await request('/companies','POST',{name:'Standart müşteri',modules:{shipments:false,deliveries:false}},admin);assert.equal(minimal.status,201);
  const minimalId=minimal.data.id,month=new Date().toISOString().slice(0,7);
  const clean=await request('/dashboard?company='+minimalId+'&month='+month,'GET',null,admin);assert.equal(clean.status,200);assert.deepEqual(clean.data.modules,{shipments:false,deliveries:false});
  for(const kind of ['payments','tasks','reports'])assert.deepEqual(clean.data[kind],[]);
  if(month>='2027-01'){
   assert.deepEqual(clean.data.sales.map(row=>row.channel),clean.data.channels.map(channel=>channel.name));
   for(const row of clean.data.sales){
    assert.equal(row.partial,true);
    for(const key of ['orders','grossCents','returnCents','cancelCents','policyRevenueCents'])assert.equal(row[key],null);
   }
  }else assert.deepEqual(clean.data.sales,[]);
  assert.ok((await request('/companies','GET',null,admin)).data.some(row=>row.id===minimalId));
  assert.equal(clean.data.channels.length,6);assert.ok(clean.data.channels.every(channel=>channel.storeName===''&&channel.connection==='not_connected'));
  assert.equal((await request('/shipments?company='+minimalId,'GET',null,admin)).status,403);
  assert.equal((await request('/admin/delivery/orders?company='+minimalId,'GET',null,admin)).status,403);
  assert.equal((await request('/management/customer?company='+minimalId,'PUT',{name:'Standart güncel',version:1,modules:{shipments:true,deliveries:true}},admin)).status,200);
  assert.deepEqual((await request('/dashboard?company='+minimalId+'&month='+month,'GET',null,admin)).data.modules,{shipments:false,deliveries:false});
  const minimalAccount={email:'minimal@example.test',name:'Standart kullanıcı',username:'onboarding.minimal',password:'Strong-Client-1234',companyId:minimalId};
  assert.equal((await request('/users','POST',minimalAccount,admin)).status,201);const minimalLogin=await request('/login','POST',minimalAccount);const minimalClient={cookie:minimalLogin.cookie,csrf:minimalLogin.data.csrf};
  assert.equal((await request('/shipments?company='+minimalId,'GET',null,minimalClient)).status,403);
  assert.deepEqual((await request('/dashboard?company='+minimalId+'&month='+month,'GET',null,minimalClient)).data.modules,{shipments:false,deliveries:false});
  assert.equal((await request('/companies','POST',{name:'Hatalı',modules:{shipments:'false',deliveries:true}},admin)).status,400);
  for(const fulfillment of ['own','carrier']){
   const own=fulfillment==='own';
   const initialPolicy=(await request('/management/permission-template','GET',null,fresh)).data.configuration;
   initialPolicy.pages.cityProducts=own?'all_roles':'admin';
   initialPolicy.defaults.cityProducts.view=own;
   initialPolicy.pages.payments='admin';
   initialPolicy.defaults.payments.view=false;
   const creation={name:'Fulfillment '+fulfillment,marketplaces:[],stockSourceModel:'marketplace',
    servicePreferences:{fulfillment,shipping:own?'manual':'marketplace',price:'external',invoice:'manual'},
    setupOptions:{live:['orders','inventory','shipments','payments',...(own?['deliveries','cityProducts']:[])],manual:['support']},initialPolicy};
   const invalid=await request('/companies','POST',{...creation,servicePreferences:{...creation.servicePreferences,shipping:own?'carrier':'manual'}},admin);
   assert.equal(invalid.status,400);
   const response=await request('/companies','POST',creation,admin);
   assert.equal(response.status,201,JSON.stringify(response.data));
   const companyId=response.data.id;
   const profile=(await request('/management/setup/customer?company='+companyId,'GET',null,fresh)).data.profile;
   assert.equal(profile.servicePreferences.fulfillment,fulfillment);

   const account={...minimalAccount,name:'Store '+fulfillment,username:'model.'+fulfillment,email:fulfillment+'@example.test',companyId};
   assert.equal((await request('/users','POST',account,admin)).status,201);
   const session=await request('/login','POST',account);
   const store={cookie:session.cookie,csrf:session.data.csrf};
   const dashboard=await request('/dashboard?company='+companyId+'&month='+month,'GET',null,store);
   assert.equal(dashboard.status,200);
   assert.equal(dashboard.data.company.fulfillment,fulfillment);
   assert.equal(dashboard.data.modules.deliveries,own);
   assert.equal(dashboard.data.workspaceAccess.grants.payments.view,false);
   assert.equal(dashboard.data.workspaceAccess.grants.cityProducts.view,own);
   assert.equal(dashboard.data.workspaceAccess.grants.shipments.view,true);
   assert.equal(dashboard.data.workspaceAccess.grants.deliveries.view,own);

   assert.equal((await request('/management/setup/customer?company='+companyId,'GET',null,store)).status,403);
   assert.equal((await request('/workspace/revision?company='+minimalId,'GET',null,store)).status,403);
  }
  const marketPath='/management/setup/marketplaces'+scope;
  const definitions=async()=>(await request(marketPath,'GET',null,fresh)).data.directConnections;
  const channel=async()=>(await definitions()).find(item=>item.provider==='ciceksepeti');
  const change=async input=>(await request('/management/setup/marketplaces/ciceksepeti'+scope,'POST',input,fresh)).status;
  assert.equal((await definitions()).some(item=>item.provider==='teknosa'),false);
  const create={action:'add',storeName:'Test',version:(await channel()).version};
  assert.equal(await change({...create,apiKey:'invalid'}),400);
  assert.equal(await change(create),200);
  assert.equal(await change(create),409);
  assert.equal(await change({action:'hide',version:(await channel()).version}),400);
  assert.equal(await change({...create,action:'edit',storeName:'Test 2',version:(await channel()).version}),200);
  assert.equal((await channel()).storeName,'Test 2');
  assert.equal(await change({action:'delete',unconfiguredOnly:true,version:(await channel()).version}),200);
  assert.equal((await channel()).selected,false);
  const marketVersion=async()=>(await request(marketPath,'GET',null,fresh)).data.items.find(item=>item.provider==='trendyol').version;
  assert.equal((await request('/management/setup/marketplaces/trendyol'+scope,'POST',{action:'add',version:await marketVersion(),storeName:'Yerel test'},fresh)).status,200);
  assert.equal((await request('/management/setup/marketplaces/trendyol'+scope,'POST',{action:'delete',version:await marketVersion()},fresh)).status,200);
 }finally{server.kill();await once(server,'close');rmSync(dir,{recursive:true,force:true});}
});
