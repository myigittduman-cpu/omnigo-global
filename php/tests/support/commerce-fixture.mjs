import fs from 'node:fs/promises';import os from 'node:os';import path from 'node:path';
import {spawn,spawnSync} from 'node:child_process';import {createServer} from 'node:net';import {once} from 'node:events';
const root=path.resolve(import.meta.dirname,'../../..');
const literal=s=>"'"+s.replaceAll('\\','/').replaceAll("'","\\'")+"'";
export async function startCommerceFixture({parasutLoopbackPort}={}){
 const php=process.env.PHP_BINARY;if(!php)throw Error('PHP_BINARY belirtilmeli.');const dir=await fs.mkdtemp(path.join(os.tmpdir(),'omnigo-commerce-http-'));
 const probe=createServer();probe.listen(parasutLoopbackPort??0,'127.0.0.1');await once(probe,'listening');const port=probe.address().port;await new Promise(r=>probe.close(r));
 const base='http://'+(parasutLoopbackPort?'localhost':'127.0.0.1')+':'+port,password='Synthetic-Commerce-2026!',config=dir+'/config.php';let server;
 const redirect=parasutLoopbackPort?base+'/commerce-setup.html':'https://portal.example.test/commerce-setup.html?company=2';
 const portalRole=parasutLoopbackPort?"'portal_role'=>'admin',":'';
 const configure=enabled=>fs.writeFile(config,`<?php return ['origin'=>${literal(base)},${portalRole}'database'=>['dsn'=>${literal('sqlite:'+dir+'/db.sqlite')}],'commerce'=>['enabled'=>${enabled?'true':'false'},'key_path'=>${literal(dir+'/key')},'parasut_redirect'=>${literal(redirect)}]];`);
 const close=async()=>{if(server&&server.exitCode===null){server.kill();await once(server,'exit');}if(path.basename(dir).startsWith('omnigo-commerce-http-')&&path.dirname(dir)===os.tmpdir())await fs.rm(dir,{recursive:true,force:true,maxRetries:5,retryDelay:100});};
 try{
  await configure(true);
  await fs.writeFile(dir+'/seed.php',`<?php require ${literal(root+'/php/bootstrap.php')};require ${literal(root+'/php/tests/support/http-fixture-schema.php')};$db=new \\Omnigo\\Database((require ${literal(config)})['database']);$db->pdo->exec(file_get_contents(${literal(root+'/php/tests/schema.sqlite.sql')}));installHttpFixtureSchema($db);\\Omnigo\\CommerceSchema::install($db);\\Omnigo\\WebsiteSchema::install($db);$db->run("INSERT INTO companies VALUES(1,'Korunan A'),(2,'Pilot'),(3,'Diğer mağaza'),(4,'Korunan B')");$h=\\Omnigo\\Security::hashPassword(${literal(password)});$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici',?,'admin',NULL),(2,'client@example.test','Müşteri',?,'client',2)",[$h,$h]);foreach([1,2,3,4] as $id)$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$id,'{}']);$key=random_bytes(32);file_put_contents(${literal(dir+'/key')},$key);$cipher=\\Omnigo\\DeliveryCipher::withKey($key);$q=new \\Omnigo\\CommerceQueue($db,$cipher);$c=['mode'=>'test','merchantId'=>'12345','merchantKey'=>'synthetic-key','merchantSalt'=>'synthetic-salt'];(new \\Omnigo\\CommerceConnections($db,$cipher))->write(2,'paytr',$c,1);$job=$q->enqueue(2,'paytr','checkout',str_repeat('c',64),['amountCents'=>12000,'configuration'=>$c]);$row=$q->claim();$q->complete($row,['token'=>'synthetic-token','paymentStatus'=>'awaiting','testMode'=>true]);file_put_contents(${literal(dir+'/job')},$job['key']);`);
  const seeded=spawnSync(php,[dir+'/seed.php'],{windowsHide:true,encoding:'utf8'});if(seeded.status!==0)throw Error(seeded.stderr);
  server=spawn(php,['-S','127.0.0.1:'+port,'-t',root+'/public',root+'/php/tests/router.php'],{windowsHide:true,env:{...process.env,OMNIGO_CONFIG:config},stdio:'ignore'});
  const request=(route,{method='GET',body,auth={},headers={},raw=false}={})=>fetch(base+'/api'+route,{method,headers:{'Content-Type':'application/json',...(auth.cookie?{Cookie:auth.cookie}:{}),...(auth.csrf?{'X-CSRF-Token':auth.csrf}:{}),...headers},...(body!==undefined?{body:raw?body:JSON.stringify(body)}:{})});
  let ready=false;for(let i=0;i<40;i++){try{await request('/status');ready=true;break;}catch{await new Promise(r=>setTimeout(r,100));}}if(!ready)throw Error('Test sunucusu açılamadı.');
  const login=async role=>{const r=await request('/login',{method:'POST',body:{email:role+'@example.test',password}});if(r.status!==200)throw Error('Test oturumu açılamadı.');return {cookie:r.headers.get('set-cookie').split(';')[0],csrf:(await r.json()).csrf};};
  return {base,dir,password,request,login,configure,close,job:(await fs.readFile(dir+'/job','utf8')).trim()};
 }catch(e){await close();throw e;}
}
