import test from 'node:test';import assert from 'node:assert/strict';
import fs from 'node:fs/promises';import path from 'node:path';import os from 'node:os';
import {randomBytes} from 'node:crypto';
import {spawn,spawnSync} from 'node:child_process';import {createServer} from 'node:net';import {once} from 'node:events';
const root=path.resolve(import.meta.dirname,'../..'),php=process.env.PHP_BINARY;
const literal=s=>"'"+s.replaceAll('\\','/').replaceAll("'","\\'")+"'";
test('Bağımsız site HTTP: müşteri sınırı, CSRF, biçim kaydı, özel taslak ve anonim yayın; bakım yalnız yöneticide',async()=>{
 assert.ok(php,'PHP_BINARY belirtilmeli.');const dir=await fs.mkdtemp(path.join(os.tmpdir(),'omnigo-website-http-'));
 const probe=createServer();probe.listen(0,'127.0.0.1');await once(probe,'listening');const port=probe.address().port;await new Promise(r=>probe.close(r));
 const base='http://127.0.0.1:'+port,config=dir+'/config.php',password='Only-Synthetic-Website-2026!';let server;
 try{
  await fs.writeFile(config,`<?php return ['origin'=>${literal(base)},'database'=>['dsn'=>${literal('sqlite:'+dir+'/db.sqlite')}]];`);
  await fs.writeFile(dir+'/seed.php',`<?php require ${literal(root+'/php/bootstrap.php')};require ${literal(root+'/php/tests/support/http-fixture-schema.php')};$db=new \\Omnigo\\Database((require ${literal(config)})['database']);$db->pdo->exec(file_get_contents(${literal(root+'/php/tests/schema.sqlite.sql')}));installHttpFixtureSchema($db);\\Omnigo\\WebsiteSchema::install($db);$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'TERZİOĞLU SHOP'),(3,'Başka müşteri'),(4,'FIESTA ANKASTRE')");$h=\\Omnigo\\Security::hashPassword(${literal(password)});$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici',?,'admin',NULL),(2,'client@example.test','Müşteri',?,'client',2),(3,'other@example.test','Diğer',?,'client',3),(4,'fiesta@example.test','Fiesta',?,'client',4)",[$h,$h,$h,$h]);\\Omnigo\\LoginIdentity::install($db);\\Omnigo\\LoginIdentity::save($db,4,'fiestaankastre');foreach([1,2,3,4] as $id)$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$id,$id===4?'{}':'{}']);`);
  const seeded=spawnSync(php,[dir+'/seed.php'],{windowsHide:true,encoding:'utf8'});assert.equal(seeded.status,0,seeded.stderr);
  const pilot='a'.repeat(32),product='b'.repeat(64),card='c'.repeat(64);
  const runtime=dir+'/php';
  await fs.mkdir(runtime+'/storage',{recursive:true});
  await fs.writeFile(runtime+'/storage/backup.key',randomBytes(32));
  await fs.writeFile(runtime+'/storage/website-management.json',JSON.stringify({enabled:'1',companies:'4',operator:'1',stockProjects:pilot}));
  await fs.cp(root+'/php/src',runtime+'/src',{recursive:true});
  for(const file of ['bootstrap.php','public/api.php','tests/router.php']){
   await fs.mkdir(path.dirname(runtime+'/'+file),{recursive:true});
   await fs.copyFile(root+'/php/'+file,runtime+'/'+file);
  }
  const sandboxEnv={...process.env,OMNIGO_CONFIG:config};
  for(const key of ['OMNIGO_WEBSITE_MANAGEMENT','OMNIGO_WEBSITE_OPERATOR_ID','OMNIGO_WEBSITE_ENROLLED_COMPANIES','OMNIGO_WEBSITE_STOCK_PROJECTS'])delete sandboxEnv[key];
  server=spawn(php,['-S','127.0.0.1:'+port,'-t',root+'/public',runtime+'/tests/router.php'],{windowsHide:true,env:sandboxEnv,stdio:'ignore'});
  const request=(route,{method='GET',body,auth={},headers={}}={})=>fetch(base+'/api'+route,{method,headers:{'Content-Type':'application/json',...(auth.cookie?{Cookie:auth.cookie}:{}),...(auth.csrf?{'X-CSRF-Token':auth.csrf}:{}),...headers},...(body?{body:JSON.stringify(body)}:{})});
  let ready=false;for(let i=0;i<40;i++){try{await request('/status');ready=true;break;}catch{await new Promise(r=>setTimeout(r,100));}}assert.ok(ready);
  const login=async role=>{const r=await request('/login',{method:'POST',body:{email:role+'@example.test',password}});assert.equal(r.status,200);return {cookie:r.headers.get('set-cookie').split(';')[0],csrf:(await r.json()).csrf};};
  const admin=await login('admin'),client=await login('client'),other=await login('other'),list='/websites?company=2';
  const healthAction={method:'POST',body:{action:'disk'}};
  assert.equal((await request('/system-health',{...healthAction,auth:client})).status,403);
  assert.equal((await request('/system-health',{...healthAction,auth:{cookie:admin.cookie}})).status,403);
  assert.equal((await request('/system-health',{...healthAction,body:{action:'unknown'},auth:admin})).status,400);
  assert.equal((await request(list)).status,401);assert.equal((await request(list,{auth:other})).status,403);
  assert.equal((await request(list,{auth:client})).status,404);
  assert.equal((await request(list,{auth:admin})).status,404);
  assert.equal((await request('/websites?company=3',{auth:other})).status,404);
  assert.equal((await request('/storefront?company=2',{auth:admin})).status,404);
  assert.equal((await request(list,{method:'POST',body:{},auth:{cookie:client.cookie}})).status,403);
  assert.equal((await request('/websites?company=1',{method:'POST',body:{},auth:admin})).status,404);
  const fiestaLogin=await request('/login',{method:'POST',body:{loginType:'username',identifier:'fiestaankastre',password}});
  assert.equal(fiestaLogin.status,200);
  const fiestaBody=await fiestaLogin.json();
  const fiesta={cookie:fiestaLogin.headers.get('set-cookie').split(';')[0],csrf:fiestaBody.csrf};
  assert.equal(fiestaBody.user.companyId,4);
  assert.notEqual(fiestaBody.user.websiteOnly,true);
  assert.equal((await request('/websites?company=4',{auth:fiesta})).status,403);
  assert.equal((await request('/websites?company=4',{method:'POST',body:{},auth:fiesta})).status,403);
  assert.equal((await request('/me',{auth:fiesta})).status,200);
  const fiestaList='/websites?company=4';
  const fiestaCreated=await request(fiestaList,{method:'POST',body:{},auth:admin});
  assert.equal(fiestaCreated.status,201);
  const fiestaKey=(await fiestaCreated.json()).key;
  assert.deepEqual((await (await request(fiestaList,{auth:admin})).json()).items.map(site=>site.key),[fiestaKey]);
  assert.equal((await request(fiestaList+'&site='+fiestaKey,{auth:client})).status,403);
  assert.equal((await request(list,{auth:fiesta})).status,403);
  assert.equal((await request(fiestaList+'&site='+fiestaKey,{method:'PUT',body:{},auth:client})).status,403);
  assert.equal((await request('/websites/orders?company=4&site='+fiestaKey+'&summary=1',{auth:admin})).status,200);
  const localPhp=code=>{
   const result=spawnSync(php,['-r',`require ${literal(root+'/php/bootstrap.php')};$db=new \\Omnigo\\Database((require ${literal(config)})['database']);`+code],{windowsHide:true,encoding:'utf8'});
   assert.equal(result.status,0,result.stderr);
   return result.stdout.trim();
  };
  localPhp(`\\Omnigo\\InventorySchema::install($db);
   $site=\\Omnigo\\WebsiteModel::blank();$site['brand']='Fiesta test';$site['catalog']=[['key'=>'${product}','title'=>'Test ürünü','sku'=>'F-STOK','priceCents'=>12300]];
   $site['shop']['paymentMethods']=['cashOnDelivery'=>true];$site['checkout']=['enabled'=>true,'terms'=>'Test sipariş koşulları.'];
   $json=json_encode($site,JSON_THROW_ON_ERROR);
   $db->run('INSERT INTO website_projects(project_key,company_id,payload,published_payload,published_version,domain_token,created,updated) VALUES(?,4,?,?,1,?,?,?)',['${pilot}',$json,$json,str_repeat('d',48),gmdate('c'),gmdate('c')]);
   $db->run("UPDATE company_profiles SET payload=? WHERE company_id=4",['{"workspacePolicy":{"inventory":{"mode":"horoz"}}}']);
   $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(4,?,'Test ürünü','F-STOK','','',?)",['${card}',gmdate('c')]);
   $db->run('INSERT INTO inventory_shared_stock(company_id,product_key,adjustment,manual_quantity) VALUES(4,?,0,5)',['${card}']);`);
  const stock=()=>Number(localPhp("echo $db->one('SELECT manual_quantity+adjustment AS qty FROM inventory_shared_stock WHERE company_id=4')['qty'];"));
  const checkout='/website-public/orders?site='+pilot;
  const orders='/websites/orders?company=4&site='+pilot;
  const payload={version:1,requestId:'e'.repeat(32),method:'cashOnDelivery',accepted:true,lines:[{key:product,quantity:2}],buyer:{name:'Test Alıcı',phone:'05331112233',email:'test@example.test',city:'Ankara',district:'Çankaya',address:'Test Mahallesi 1'}};
  async function place(body){
   const response=await request(checkout,{method:'POST',body});
   assert.equal(response.status,201,await response.clone().text());
   return response.json();
  }
  const cancelled=await place(payload);
  const pilotSite=(await (await request(fiestaList,{auth:admin})).json()).items.find(site=>site.key===pilot);
  assert.equal(pilotSite.sharedStock,true);
  assert.equal(stock(),3);
  assert.equal((await place(payload)).key,cancelled.key);
  assert.equal(stock(),3);
  assert.equal((await request(orders,{auth:client})).status,403);
  assert.equal((await (await request(orders,{auth:admin})).json()).items[0].key,cancelled.key);
  async function update(order,status){
   const response=await request(orders+'&order='+order.key,{method:'PATCH',body:{status},auth:admin});
   assert.equal(response.status,200,await response.clone().text());
   assert.equal((await response.json()).status,status);
  }
  await update(cancelled,'cancelled');await update(cancelled,'cancelled');
  assert.equal(stock(),5);
  const returned=await place({...payload,requestId:'f'.repeat(32)});
  await update(returned,'paid');
  assert.equal(stock(),3);
  await update(returned,'returned');await update(returned,'returned');
  assert.equal(stock(),5);
  const created=await request(fiestaList,{method:'POST',body:{},auth:admin});assert.equal(created.status,201);const draft=await created.json(),route=fiestaList+'&site='+draft.key;
  const report='/websites/orders?company=4&site='+draft.key+'&summary=1';
  assert.equal((await request(report)).status,401);
  assert.equal((await request(report,{auth:other})).status,403);
  assert.deepEqual(await (await request(report,{auth:admin})).json(),{statuses:{}});
  assert.equal(draft.site.brand,'');assert.deepEqual(draft.site.catalog,[]);
  assert.equal((await request('/websites?company=3&site='+draft.key,{auth:other})).status,404);
  const site=draft.site;site.brand='Bağımsız marka';site.heroTitle='Başlık';site.richText={heroTitle:[{align:'center',list:'none',indent:0,runs:[{text:'Başlık',font:'Georgia',size:32,color:'#d7b873',underline:true}]}]};
  const saved=await request(route,{method:'PUT',body:{version:1,site},auth:admin});assert.equal(saved.status,200,await saved.clone().text());const value=await saved.json();assert.equal(value.site.richText.heroTitle[0].runs[0].underline,true);
  assert.equal((await request(route,{method:'PUT',body:{version:2,site},auth:admin,headers:{Origin:'https://other.example.test'}})).status,403);
  const pub='/website-public?site='+draft.key;assert.equal((await request(pub)).status,404);
  assert.equal((await request('/websites/publish?company=4&site='+draft.key,{method:'POST',body:{version:2},auth:admin})).status,200);
  const published=await (await request(pub)).json();assert.equal(published.site.richText.heroTitle[0].runs[0].font,'Georgia');assert.equal('company' in published,false);assert.equal('domainToken' in published,false);
  site.heroTitle='Yeni taslak';delete site.richText.heroTitle;
  assert.equal((await request(route,{method:'PUT',body:{version:2,site},auth:admin})).status,200);assert.equal((await (await request(pub)).json()).site.heroTitle,'Başlık');
  assert.equal((await request('/system-health',{auth:client})).status,403);assert.equal((await request('/system-health',{auth:admin})).status,200);
  assert.equal((await request('/websites/unpublish?company=4&site='+draft.key,{method:'POST',body:{version:3},auth:admin})).status,200);assert.equal((await request(pub)).status,404);
 }finally{
  if(server&&server.exitCode===null){server.kill();await once(server,'exit');}
  assert.ok(path.basename(dir).startsWith('omnigo-website-http-')&&path.dirname(dir)===os.tmpdir());await fs.rm(dir,{recursive:true,force:true,maxRetries:5,retryDelay:100});
 }
});
