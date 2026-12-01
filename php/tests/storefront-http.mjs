import test from 'node:test';
import assert from 'node:assert/strict';
import {spawn,spawnSync} from 'node:child_process';
import {mkdtempSync,writeFileSync,readFileSync,rmSync,realpathSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join,resolve,sep,basename} from 'node:path';
import {createServer} from 'node:net';
import {once} from 'node:events';
const root=resolve(import.meta.dirname,'../..'),php=process.env.PHP_BINARY;
if(!php)throw Error('PHP_BINARY belirtilmeli.');
const literal=value=>"'"+value.replaceAll('\\','/').replaceAll("'","\\'")+"'";

test('HTTP: e-ticaret pilotu rol, mağaza, CSRF, sürüm ve deneme siparişi sınırlarını korur',async()=>{
 const folder=mkdtempSync(join(tmpdir(),'omnigo-storefront-http-'));
 const probe=createServer().listen(0,'127.0.0.1');await once(probe,'listening');const port=probe.address().port;await new Promise(r=>probe.close(r));
 const origin='http://127.0.0.1:'+port,password='Only-Synthetic-Page-Test-2026!',config=join(folder,'config.php');
 writeFileSync(config,`<?php return ['origin'=>${literal(origin)},'database'=>['dsn'=>${literal('sqlite:'+join(folder,'test.sqlite'))}]];`);
 const fixture=join(folder,'seed.php');
 writeFileSync(fixture,`<?php require ${literal(join(root,'php/bootstrap.php'))};require ${literal(join(root,'php/tests/support/http-fixture-schema.php'))};$config=require ${literal(config)};$db=new \\Omnigo\\Database($config['database']);$db->pdo->exec(file_get_contents(${literal(join(root,'php/tests/schema.sqlite.sql'))}));installHttpFixtureSchema($db);\\Omnigo\\StorefrontSchema::install($db);$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'TERZİOĞLU SHOP'),(4,'FIESTA ANKASTRE')");$hash=\\Omnigo\\Security::hashPassword(${literal(password)});foreach([[1,'yigit.duman@omnigoglobal.com','Yiğit Duman','admin',null],[2,'other@example.test','Diğer Yönetici','admin',null],[3,'client@example.test','Örnek Müşteri','client',1],[4,'second@example.test','İkinci Müşteri','client',2]] as $user)$db->run('INSERT INTO users(id,email,name,password,role,company_id) VALUES(?,?,?,?,?,?)',[$user[0],$user[1],$user[2],$hash,$user[3],$user[4]]);`);
 const imagePath=join(folder,'sample.png');
 const seeded=spawnSync(php,[fixture],{encoding:'utf8',windowsHide:true});assert.equal(seeded.status,0,seeded.stderr);
 const imageSeed=spawnSync(php,['-r',`$image=imagecreatetruecolor(4,4);imagepng($image,${literal(imagePath)});imagedestroy($image);`],{encoding:'utf8',windowsHide:true});assert.equal(imageSeed.status,0,imageSeed.stderr);
 const server=spawn(php,['-d','extension=fileinfo','-S',`127.0.0.1:${port}`,'-t',join(root,'public'),join(root,'php/tests/router.php')],{windowsHide:true,env:{...process.env,OMNIGO_CONFIG:config},stdio:'ignore'});
 const request=async(path,method='GET',data,auth={},extra={})=>{
  const response=await fetch(origin+'/api'+path,{method,headers:{'Content-Type':'application/json',...(auth.cookie?{Cookie:auth.cookie}:{}),...(auth.csrf?{'X-CSRF-Token':auth.csrf}:{}),...extra},...(data===undefined?{}:{body:JSON.stringify(data)})});
  return {status:response.status,data:await response.json(),cookie:response.headers.get('set-cookie')?.split(';')[0]};
 };
 try{
  let ready=false;for(let i=0;i<40;i++){try{await request('/status');ready=true;break;}catch{await new Promise(r=>setTimeout(r,100));}}assert.ok(ready);
  const login=async email=>{const r=await request('/login','POST',{email,password});assert.equal(r.status,200,JSON.stringify(r.data));return {cookie:r.cookie,csrf:r.data.csrf};};
  const owner=await login('yigit.duman@omnigoglobal.com'),other=await login('other@example.test'),client=await login('client@example.test'),second=await login('second@example.test');
  const route='/storefront?company=2';
  assert.equal((await request(route)).status,401);
  for(const auth of [client,second]){
   assert.equal((await request(route,'GET',undefined,auth)).status,403);
   assert.equal((await request(route,'PUT',{version:0,site:{}},auth)).status,403);
   assert.equal((await request('/storefront/test-orders?company=2','POST',{},auth)).status,403);
  }
  for(const company of [1,4])assert.equal((await request('/storefront?company='+company,'GET',undefined,owner)).status,404);
  const initial=await request(route,'GET',undefined,owner);assert.equal(initial.status,200);assert.equal(initial.data.version,0);assert.equal(initial.data.salesEnabled,false);
  const body={version:0,site:{...initial.data.site,brand:'Yerel pilot',products:[]}};
  assert.equal((await request(route,'PUT',body,{cookie:owner.cookie})).status,403);
  assert.equal((await request(route,'PUT',body,owner,{Origin:'https://other.example.test'})).status,403);
  const saved=await request(route,'PUT',body,owner);assert.equal(saved.status,200,JSON.stringify(saved.data));assert.equal(saved.data.version,1);
  assert.equal((await request(route,'GET',undefined,other)).data.site.brand,'Yerel pilot');
  assert.equal((await request(route,'PUT',body,owner)).status,409);
  assert.equal((await request('/storefront/products?company=2&query[]=x','GET',undefined,owner)).status,400);
  assert.equal((await request('/storefront/test-orders?company=2','POST',{version:1,requestId:'a'.repeat(32),lines:[]},owner)).status,400);
  assert.equal((await request('/storefront?company=1','GET',undefined,owner)).status,404);
  const image={bytes:readFileSync(imagePath).toString('base64')};
  const mediaRoute='/storefront/media?company=2';
  assert.equal((await request(mediaRoute,'POST',image,{cookie:owner.cookie})).status,403);
  for(const auth of [client,second])assert.equal((await request(mediaRoute,'POST',image,auth)).status,403);
  assert.equal((await request('/storefront/media?company=1','POST',image,owner)).status,404);
  const uploaded=await request(mediaRoute,'POST',image,owner);assert.equal(uploaded.status,201,JSON.stringify(uploaded.data));
  const withImage=await request(route,'PUT',{version:1,site:{...saved.data.site,images:{banner:uploaded.data.key,logo:null,gallery:[]}}},owner);assert.equal(withImage.status,200,JSON.stringify(withImage.data));
  assert.equal((await request(route,'GET',undefined,owner)).data.site.images.banner,uploaded.data.key);
  const imageUrl=origin+uploaded.data.url;
  assert.equal((await fetch(imageUrl)).status,401);
  const shown=await fetch(imageUrl,{headers:{Cookie:owner.cookie}});assert.equal(shown.status,200);assert.equal(shown.headers.get('content-type'),'image/webp');assert.ok((await shown.arrayBuffer()).byteLength>0);
  assert.equal((await fetch(imageUrl,{headers:{Cookie:second.cookie}})).status,403);
  const frameUrl=origin+'/api/storefront/frame?company=2';
  assert.equal((await fetch(frameUrl)).status,401);
  assert.equal((await fetch(frameUrl,{headers:{Cookie:second.cookie}})).status,403);
  assert.equal((await fetch(origin+'/api/storefront/frame?company=1',{headers:{Cookie:owner.cookie}})).status,404);
  const frame=await fetch(frameUrl,{headers:{Cookie:owner.cookie}});assert.equal(frame.status,200);assert.match(frame.headers.get('content-type'),/text\/html/);assert.match(frame.headers.get('content-security-policy'),/frame-ancestors 'self'/);assert.match(await frame.text(),/storefront-frame.js/);

 }finally{
  server.kill();await once(server,'exit').catch(()=>{});
  const actual=realpathSync(folder),base=realpathSync(tmpdir());
  if(!actual.startsWith(base+sep)||!basename(actual).startsWith('omnigo-storefront-http-'))throw Error('Geçici test yolu doğrulanamadı.');
  rmSync(folder,{recursive:true,force:true,maxRetries:8,retryDelay:100});
 }
});
