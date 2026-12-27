import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtemp,writeFile,unlink,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {once,EventEmitter} from 'node:events';
import {observe} from './idefix-monitor.mjs';
import {savedLoginButton} from './vault-browser.mjs';

test('Only recovery marker transitions are recorded',async()=>{
 const home=await mkdtemp(tmpdir()+'/og-check-');
 const bus=new EventEmitter();
 const seen=[];
 const watcher=observe(home,code=>{seen.push(code);bus.emit(code);},()=>assert.fail());
 try{
  await writeFile(home+'/other','ignored');
  const marker=home+'/seller-login-pending';
  for(const [code,operation] of [['attempt-started',()=>writeFile(marker,'')],['marker-cleared',()=>unlink(marker)]]){
   const done=once(bus,code,{signal:AbortSignal.timeout(3000)});
   await operation();
   await done;
  }
  assert.deepEqual(seen,['watching','attempt-started','marker-cleared']);
 }finally{watcher.close();await rm(home,{recursive:true,force:true});}
});

test('Turkish uppercase sign in is recognized without matching registration',async()=>{
 const form={first:()=>form,waitFor:async()=>{},filter:()=>form,count:async()=>1,locator:()=>form,
  getByRole:(_,options)=>{
   for(const label of ['GİRİŞ YAP','Giriş Yap','GİRİŞ'])assert.match(label,options.name);
   assert.doesNotMatch('Kayıt ol',options.name);
   return form;
  },isEnabled:async()=>true,evaluate:async()=>true};
 const page={url:()=> 'https://satici.idefix.com',locator:s=>s.includes('captcha')?{count:async()=>0}:form};
 assert.equal(await savedLoginButton(page,'idefix'),form);
});
