import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import os from 'node:os';
import {spawn,spawnSync} from 'node:child_process';
import {createServer} from 'node:net';
import {once} from 'node:events';
const root=path.resolve(import.meta.dirname,'../..'),php=process.env.PHP_BINARY;
const literal=s=>"'"+s.replaceAll('\\','/').replaceAll("'","\\'")+"'";
test('Site önizlemesi HTTP: özel medya, video aralıkları, tür ayrımı, rol ve mağaza sınırı',async()=>{
 assert.ok(php,'PHP_BINARY belirtilmeli.');const dir=await fs.mkdtemp(path.join(os.tmpdir(),'omnigo-site-http-'));
 const probe=createServer();probe.listen(0,'127.0.0.1');await once(probe,'listening');const port=probe.address().port;await new Promise(r=>probe.close(r));
 const base='http://127.0.0.1:'+port,config=dir+'/config.php',password='Only-Synthetic-Site-2026!';let server,logs='';
 try{
  await fs.writeFile(config,`<?php return ['origin'=>${literal(base)},'database'=>['dsn'=>${literal('sqlite:'+dir+'/db.sqlite')}]];`);
  await fs.writeFile(dir+'/seed.php',`<?php require ${literal(root+'/php/bootstrap.php')};require ${literal(root+'/php/tests/support/http-fixture-schema.php')};$db=new \\Omnigo\\Database((require ${literal(config)})['database']);$db->pdo->exec(file_get_contents(${literal(root+'/php/tests/schema.sqlite.sql')}));installHttpFixtureSchema($db);\\Omnigo\\StorefrontSchema::install($db);$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'TERZİOĞLU SHOP'),(4,'FIESTA ANKASTRE')");$h=\\Omnigo\\Security::hashPassword(${literal(password)});$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici',?,'admin',NULL),(2,'client@example.test','Müşteri',?,'client',2)",[$h,$h]);foreach([1,2,4] as $id)$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$id,'{}']);`);
  const seeded=spawnSync(php,[dir+'/seed.php'],{windowsHide:true,encoding:'utf8'});assert.equal(seeded.status,0,seeded.stderr);
  server=spawn(php,['-S','127.0.0.1:'+port,'-t',root+'/public',root+'/php/tests/router.php'],{windowsHide:true,env:{...process.env,OMNIGO_CONFIG:config},stdio:['ignore','ignore','pipe']});server.stderr.on('data',x=>logs+=x);
  const request=(route,{method='GET',body,auth={},headers={}}={})=>fetch(base+'/api'+route,{method,headers:{'Content-Type':'application/json',...(auth.cookie?{Cookie:auth.cookie}:{}),...(auth.csrf?{'X-CSRF-Token':auth.csrf}:{}),...headers},...(body?{body:JSON.stringify(body)}:{})});
  for(let i=0;i<40;i++){try{await request('/status');break;}catch{await new Promise(r=>setTimeout(r,100));}}
  const login=async role=>{const r=await request('/login',{method:'POST',body:{email:role+'@example.test',password}});assert.equal(r.status,200,logs);return {cookie:r.headers.get('set-cookie').split(';')[0],csrf:(await r.json()).csrf};};
  const admin=await login('admin'),client=await login('client'),route='/storefront?company=2';
  assert.equal((await request(route)).status,401);assert.equal((await request(route,{auth:client})).status,403);
  for(const company of [1,4])assert.equal((await request('/storefront?company='+company,{auth:admin})).status,404);
  const frame=await request('/storefront/frame?company=2',{auth:admin});assert.equal(frame.status,200);assert.match(frame.headers.get('content-security-policy'),/frame-ancestors 'self'/);assert.match(await frame.text(),/storefront-shop.css/);
  const atom=(type,body=Buffer.alloc(0))=>{const head=Buffer.alloc(8);head.writeUInt32BE(body.length+8);head.write(type,4);return Buffer.concat([head,body]);};
  const video=Buffer.concat([atom('ftyp',Buffer.from('isom0000isom')),atom('moov'),atom('mdat',Buffer.from('sample'))]);
  const mediaRoute='/storefront/media?company=2',body={kind:'video',bytes:video.toString('base64')};
  assert.equal((await request(mediaRoute,{method:'POST',body,auth:{cookie:admin.cookie}})).status,403);
  const uploaded=await request(mediaRoute,{method:'POST',body,auth:admin});assert.equal(uploaded.status,201);const asset=await uploaded.json();
  const full=await request('/storefront/media?company=2&key='+asset.key,{auth:admin});assert.equal(full.status,200);assert.equal(full.headers.get('content-type'),'video/mp4');assert.deepEqual(Buffer.from(await full.arrayBuffer()),video);
  const url='/storefront/media?company=2&key='+asset.key;
  for(const [range,start,end] of [['bytes=0-7',0,7],['bytes=8-',8,video.length-1],['bytes=-6',video.length-6,video.length-1]]){
   const r=await request(url,{auth:admin,headers:{Range:range}});assert.equal(r.status,206);assert.equal(r.headers.get('content-range'),`bytes ${start}-${end}/${video.length}`);assert.deepEqual(Buffer.from(await r.arrayBuffer()),video.subarray(start,end+1));
  }
  for(const range of ['bytes=9999-','bytes=5-3','bytes=0-2,4-7','bytes=-0'])assert.equal((await request(url,{auth:admin,headers:{Range:range}})).status,416);
  assert.equal((await request(url,{auth:client})).status,403);assert.equal((await request(url)).status,401);
  const data=await (await request(route,{auth:admin})).json();data.site.shop.layout='showcase';data.site.shop.heroVideoKey=asset.key;
  let saved=await request(route,{method:'PUT',body:{version:0,site:data.site},auth:admin});assert.equal(saved.status,200);assert.equal((await saved.json()).site.shop.heroVideoKey,asset.key);
  data.site.images.banner=asset.key;saved=await request(route,{method:'PUT',body:{version:1,site:data.site},auth:admin});assert.equal(saved.status,400,'Video görsel alanında kullanılamaz');
 }finally{
  if(server&&server.exitCode===null){server.kill();await once(server,'exit');}
  assert.ok(path.basename(dir).startsWith('omnigo-site-http-')&&path.dirname(dir)===os.tmpdir());await fs.rm(dir,{recursive:true,force:true,maxRetries:5,retryDelay:100});
 }
});
