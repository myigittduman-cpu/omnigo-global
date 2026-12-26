import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {spawn,spawnSync} from 'node:child_process';
import {createServer} from 'node:net';
import {once} from 'node:events';

const root=path.resolve(import.meta.dirname,'../../..');
const literal=value=>"'"+value.replaceAll('\\','/').replaceAll("'","\\'")+"'";

export async function startDeliveryTrackingFixture({trackingOnly=false}={}){
 const php=process.env.PHP_BINARY;if(!php)throw new Error('PHP_BINARY belirtilmeli.');
 const dir=await fs.mkdtemp(path.join(os.tmpdir(),'omnigo-delivery-tracking-'));
 const runtime=path.join(dir,'php'),config=path.join(dir,'config.php');let server;
 const probe=createServer();probe.listen(0,'127.0.0.1');await once(probe,'listening');
 const port=probe.address().port;await new Promise(resolve=>probe.close(resolve));
 const base='http://127.0.0.1:'+port;
 const configure=role=>fs.writeFile(config,`<?php return ['origin'=>${literal(base)},'tracking_origin'=>${literal(base)},'portal_role'=>${literal(role)},'database'=>['dsn'=>${literal('sqlite:'+dir+'/database.sqlite')}]];`);
 const close=async()=>{
  if(server&&server.exitCode===null){server.kill();await once(server,'exit');}
  if(path.dirname(dir)===os.tmpdir()&&path.basename(dir).startsWith('omnigo-delivery-tracking-'))await fs.rm(dir,{recursive:true,force:true,maxRetries:5,retryDelay:100});
 };
 try{
  await fs.mkdir(path.join(runtime,'public'),{recursive:true});await fs.mkdir(path.join(runtime,'storage'));
  await fs.cp(path.join(root,'php/src'),path.join(runtime,'src'),{recursive:true});
  await fs.copyFile(path.join(root,'php/bootstrap.php'),path.join(runtime,'bootstrap.php'));
  await fs.copyFile(path.join(root,trackingOnly?'php/tracking-public/api.php':'php/public/api.php'),path.join(runtime,'public/api.php'));
  await configure('admin');
  await fs.writeFile(path.join(dir,'seed.php'),`<?php
   require ${literal(runtime+'/bootstrap.php')};
   $db=new \\Omnigo\\Database((require ${literal(config)})['database']);
   $db->pdo->exec(file_get_contents(${literal(root+'/php/tests/schema.sqlite.sql')}));
   \\Omnigo\\DeliverySchema::install($db);\\Omnigo\\ShipmentSchema::install($db);
   foreach([1=>'00123456',2=>'00223456',4=>'00423456'] as $company=>$code){
    $db->run("INSERT INTO companies VALUES($company,'Örnek mağaza')");
    $key=str_repeat('z',32);file_put_contents(${literal(runtime+'/storage/backup.key')},$key);
    $cipher=\\Omnigo\\DeliveryCipher::withKey($key);
    $value=['provider'=>'n11','externalId'=>'order:101','orderNumber'=>'PRIVATE-ORDER','city'=>'Ankara','district'=>'Çankaya',
     'buyerName'=>'Gizli İsim','recipientName'=>'Gizli Alıcı','phone'=>'05000000000','address'=>'Gizli Adres','active'=>true,
     'createdAt'=>'2026-12-02T00:00:00Z','status'=>'Sevkiyat bekliyor','products'=>[['sku'=>'PRIVATE-SKU','title'=>'Test ürünü','quantity'=>1]],
     'details'=>['recipientName'=>'Gizli Alıcı','identityNumber'=>'12345678901','products'=>[['sku'=>'PRIVATE-SKU','title'=>'Test ürünü','quantity'=>1,'lineId'=>'line1','status'=>'Picking']]]];
    $payload=$cipher->seal($company,'order:n11:order:101',$value);
    $db->run('INSERT INTO delivery_orders(company_id,provider,external_id,city,active,payload,source_hash,version,updated) VALUES(?,?,?,?,?,?,?,?,?)',[$company,'n11','order:101','Ankara',1,$payload,str_repeat('a',64),1,gmdate('c')]);
    $value['id']=$db->insertId();
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,'sync_n11',json_encode(['returnRequests'=>['items'=>[]]]),gmdate('c')]);
    (new \\Omnigo\\DeliveryTrackingCodes($db,fn()=>$code))->attach($company,[$value]);
   }`);
  const seeded=spawnSync(php,[dir+'/seed.php'],{encoding:'utf8',windowsHide:true});if(seeded.status!==0)throw new Error(seeded.stderr);
  await fs.writeFile(path.join(dir,'router.php'),`<?php $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);if(str_starts_with($path,'/api/')){require ${literal(runtime+'/public/api.php')};return true;}return false;`);
  server=spawn(php,['-S','127.0.0.1:'+port,'-t',root+'/public',dir+'/router.php'],{env:{...process.env,OMNIGO_CONFIG:config,OMNIGO_TRACKING_PORTAL_ROOT:runtime},windowsHide:true,stdio:'ignore'});
  const request=(route,{method='GET',body,headers={},raw=false}={})=>fetch(base+'/api'+route,{method,headers:{'Content-Type':'application/json',...headers},...(body!==undefined?{body:raw?body:JSON.stringify(body)}:{})});
  let ready=false;for(let attempt=0;attempt<40;attempt++){try{await fetch(base+'/delivery-tracking.html');ready=true;break;}catch{await new Promise(resolve=>setTimeout(resolve,100));}}
  if(!ready)throw new Error('Teslimat takip test sunucusu açılamadı.');
  return {base,dir,request,configure,close};
 }catch(error){await close();throw error;}
}
