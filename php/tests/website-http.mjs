import test from 'node:test';import assert from 'node:assert/strict';
import fs from 'node:fs/promises';import path from 'node:path';import os from 'node:os';
import {spawn,spawnSync} from 'node:child_process';import {createServer} from 'node:net';import {once} from 'node:events';
const root=path.resolve(import.meta.dirname,'../..'),php=process.env.PHP_BINARY;
const literal=s=>"'"+s.replaceAll('\\','/').replaceAll("'","\\'")+"'";
test('Bağımsız site HTTP: müşteri sınırı, CSRF, biçim kaydı, özel taslak ve anonim yayın; bakım yalnız yöneticide',async()=>{
 assert.ok(php,'PHP_BINARY belirtilmeli.');const dir=await fs.mkdtemp(path.join(os.tmpdir(),'omnigo-website-http-'));
 const probe=createServer();probe.listen(0,'127.0.0.1');await once(probe,'listening');const port=probe.address().port;await new Promise(r=>probe.close(r));
 const base='http://127.0.0.1:'+port,config=dir+'/config.php',password='Only-Synthetic-Website-2026!';let server;
 try{
  await fs.writeFile(config,`<?php return ['origin'=>${literal(base)},'database'=>['dsn'=>${literal('sqlite:'+dir+'/db.sqlite')}]];`);
  await fs.writeFile(dir+'/seed.php',`<?php require ${literal(root+'/php/bootstrap.php')};require ${literal(root+'/php/tests/support/http-fixture-schema.php')};$db=new \\Omnigo\\Database((require ${literal(config)})['database']);$db->pdo->exec(file_get_contents(${literal(root+'/php/tests/schema.sqlite.sql')}));installHttpFixtureSchema($db);\\Omnigo\\WebsiteSchema::install($db);$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'TERZİOĞLU SHOP'),(3,'Başka müşteri'),(4,'FIESTA ANKASTRE')");$h=\\Omnigo\\Security::hashPassword(${literal(password)});$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici',?,'admin',NULL),(2,'client@example.test','Müşteri',?,'client',2),(3,'other@example.test','Diğer',?,'client',3)",[$h,$h,$h]);foreach([1,2,3,4] as $id)$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$id,'{}']);`);
  const seeded=spawnSync(php,[dir+'/seed.php'],{windowsHide:true,encoding:'utf8'});assert.equal(seeded.status,0,seeded.stderr);
  server=spawn(php,['-S','127.0.0.1:'+port,'-t',root+'/public',root+'/php/tests/router.php'],{windowsHide:true,env:{...process.env,OMNIGO_CONFIG:config,OMNIGO_WEBSITE_MANAGEMENT:'1'},stdio:'ignore'});
  const request=(route,{method='GET',body,auth={},headers={}}={})=>fetch(base+'/api'+route,{method,headers:{'Content-Type':'application/json',...(auth.cookie?{Cookie:auth.cookie}:{}),...(auth.csrf?{'X-CSRF-Token':auth.csrf}:{}),...headers},...(body?{body:JSON.stringify(body)}:{})});
  let ready=false;for(let i=0;i<40;i++){try{await request('/status');ready=true;break;}catch{await new Promise(r=>setTimeout(r,100));}}assert.ok(ready);
  const login=async role=>{const r=await request('/login',{method:'POST',body:{email:role+'@example.test',password}});assert.equal(r.status,200);return {cookie:r.headers.get('set-cookie').split(';')[0],csrf:(await r.json()).csrf};};
  const admin=await login('admin'),client=await login('client'),other=await login('other'),list='/websites?company=2';
  const healthAction={method:'POST',body:{action:'disk'}};
  assert.equal((await request('/system-health',{...healthAction,auth:client})).status,403);
  assert.equal((await request('/system-health',{...healthAction,auth:{cookie:admin.cookie}})).status,403);
  assert.equal((await request('/system-health',{...healthAction,body:{action:'unknown'},auth:admin})).status,400);
  assert.equal((await request(list)).status,401);assert.equal((await request(list,{auth:other})).status,403);
  assert.equal((await request(list,{method:'POST',body:{},auth:{cookie:client.cookie}})).status,403);
  for(const id of [1,4])assert.equal((await request('/websites?company='+id,{method:'POST',body:{},auth:admin})).status,404);
  const created=await request(list,{method:'POST',body:{},auth:client});assert.equal(created.status,201);const draft=await created.json(),route=list+'&site='+draft.key;
  const report='/websites/orders?company=2&site='+draft.key+'&summary=1';
  assert.equal((await request(report)).status,401);
  assert.equal((await request(report,{auth:other})).status,403);
  assert.deepEqual(await (await request(report,{auth:client})).json(),{statuses:{}});
  assert.equal(draft.site.brand,'');assert.deepEqual(draft.site.catalog,[]);
  assert.equal((await request('/websites?company=3&site='+draft.key,{auth:other})).status,404);
  const site=draft.site;site.brand='Bağımsız marka';site.heroTitle='Başlık';site.richText={heroTitle:[{align:'center',list:'none',indent:0,runs:[{text:'Başlık',font:'Georgia',size:32,color:'#d7b873',underline:true}]}]};
  const saved=await request(route,{method:'PUT',body:{version:1,site},auth:client});assert.equal(saved.status,200,await saved.clone().text());const value=await saved.json();assert.equal(value.site.richText.heroTitle[0].runs[0].underline,true);
  assert.equal((await request(route,{method:'PUT',body:{version:2,site},auth:client,headers:{Origin:'https://other.example.test'}})).status,403);
  const pub='/website-public?site='+draft.key;assert.equal((await request(pub)).status,404);
  assert.equal((await request('/websites/publish?company=2&site='+draft.key,{method:'POST',body:{version:2},auth:client})).status,200);
  const published=await (await request(pub)).json();assert.equal(published.site.richText.heroTitle[0].runs[0].font,'Georgia');assert.equal('company' in published,false);assert.equal('domainToken' in published,false);
  site.heroTitle='Yeni taslak';delete site.richText.heroTitle;
  assert.equal((await request(route,{method:'PUT',body:{version:2,site},auth:client})).status,200);assert.equal((await (await request(pub)).json()).site.heroTitle,'Başlık');
  assert.equal((await request('/system-health',{auth:client})).status,403);assert.equal((await request('/system-health',{auth:admin})).status,200);
  assert.equal((await request('/websites/unpublish?company=2&site='+draft.key,{method:'POST',body:{version:3},auth:client})).status,200);assert.equal((await request(pub)).status,404);
 }finally{
  if(server&&server.exitCode===null){server.kill();await once(server,'exit');}
  assert.ok(path.basename(dir).startsWith('omnigo-website-http-')&&path.dirname(dir)===os.tmpdir());await fs.rm(dir,{recursive:true,force:true,maxRetries:5,retryDelay:100});
 }
});
