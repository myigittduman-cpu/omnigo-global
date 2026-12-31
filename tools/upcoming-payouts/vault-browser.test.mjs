import assert from 'node:assert/strict';
import test from 'node:test';
import {vaultBrowser} from './vault-browser.mjs';
import {sessionRuntime} from './ptt-session.mjs';

const uid=1024;
function source(name='omnigo-fiesta-ptt'){
 const owner=name==='omnigo-fiesta-ptt'?'omnigo-ptt':name;
 const runtime='/run/omnigo-vault-'+owner;
 return {OMNIGO_VAULT:'1',HOME:'/var/lib/'+name,DISPLAY:':104',XAUTHORITY:'/tmp/xvfb-run.abc123/Xauthority',
  DBUS_SESSION_BUS_ADDRESS:'unix:path='+runtime+'/bus',GNOME_KEYRING_CONTROL:runtime+'/keyring',
  LD_LIBRARY_PATH:'/opt/omnigo/panel-vault/lib',XDG_RUNTIME_DIR:runtime,
  CREDENTIALS_DIRECTORY:'/run/credentials',UNRELATED:'excluded',PATH:'/tmp'};
}
const inspect=async path=>({uid,mode:0o700,isDirectory:()=>!path.endsWith('/bus')&&!path.endsWith('/Xauthority'),
 isSocket:()=>path.endsWith('/bus'),isFile:()=>path.endsWith('/Xauthority')});
const env=source();
const {options}=sessionRuntime('linux',uid,{...env,OMNIGO_PTT_STORE:'fiesta'});

test('Vault profiles are private per account, preserving launch settings and allowing only browser variables',async()=>{
 for(const name of ['omnigo-fiesta-ptt','omnigo-vizyona-ptt','omnigo-terzioglu-ptt','og-rpt-fiesta',
  'og-fin-vizyona','og-fin-fiesta','og-fin-terzioglu']){
  const input=source(name);
  const headless=name.startsWith('og-fin-');
  if(headless){delete input.DISPLAY;delete input.XAUTHORITY;}
  const original={...options,headless,env:input};
  const {profile,options:result}=await vaultBrowser(input.HOME,original,uid,input,inspect);
  assert.equal(profile,input.HOME+'/secure-profile');
  assert.equal(result.headless,headless);
  assert.equal(result.chromiumSandbox,true);
  assert.deepEqual(result.viewport,options.viewport);
  assert.deepEqual(result.ignoreDefaultArgs,['--password-store=basic','--use-mock-keychain']);
  assert.deepEqual(result.args,[...options.args.filter(arg=>arg!=='--disable-save-password-bubble'),'--password-store=gnome-libsecret']);
  assert.ok(original.args.includes('--disable-save-password-bubble'));
  const {OMNIGO_VAULT,CREDENTIALS_DIRECTORY,UNRELATED,...allowed}=input;
  assert.deepEqual(result.env,{...allowed,PATH:'/usr/local/bin:/usr/bin:/bin',LANG:'C.UTF-8'});
 }
});

test('Vault refuses incorrect identities, unsupported bus endpoints and conflicting password switches',async()=>{
 const run=(change={},id=uid,opts=options)=>vaultBrowser(env.HOME,opts,id,{...env,...change},inspect);
 for(const patch of [{OMNIGO_VAULT:'0'},{HOME:'/tmp'},{DISPLAY:'host:0'},{XAUTHORITY:undefined},
  {LD_LIBRARY_PATH:'/tmp'},{DBUS_SESSION_BUS_ADDRESS:'tcp:host=localhost'},
  {DBUS_SESSION_BUS_ADDRESS:env.DBUS_SESSION_BUS_ADDRESS+';unix:path=/tmp/bus'},
  {GNOME_KEYRING_CONTROL:'/tmp/keyring'},{XDG_RUNTIME_DIR:'/tmp'},{...source('og-fin-fiesta'),HOME:env.HOME}]){
  await assert.rejects(run(patch),/vault unavailable/);
 }
 await assert.rejects(run({},0),/vault unavailable/);
 await assert.rejects(run({},uid,{args:['--password-store=basic']}),/vault unavailable/);
 await run({DBUS_SESSION_BUS_ADDRESS:env.DBUS_SESSION_BUS_ADDRESS+',guid='+'a'.repeat(32)});
});

test('Missing, unsafe, foreign or symlinked paths fail without falling back to the old profile',async()=>{
 for(const path of [env.HOME,env.HOME+'/secure-profile',env.HOME+'/secure-profile/Default',env.XDG_RUNTIME_DIR,
  env.GNOME_KEYRING_CONTROL,env.XDG_RUNTIME_DIR+'/bus',env.XAUTHORITY]){
  for(const unsafe of [{uid:1},{isSocket:()=>false,isFile:()=>false,isDirectory:()=>false},null,
   ...(path.endsWith('/bus')?[]:[{mode:0o755}])]){
   const fake=async name=>{
    if(name!==path)return inspect(name);
    if(!unsafe)throw new Error('private detail');
    return {...await inspect(name),...unsafe};
   };
   await assert.rejects(vaultBrowser(env.HOME,options,uid,env,fake),{message:'vault unavailable'});
  }
 }
});

test('Idefix continue is only a submit on the exact autofilled seller login without a challenge',async()=>{
 const {savedLoginButton}=await import('./vault-browser.mjs');
 const origin='https://satici.idefix.com';
 const run=async({path='/auth/login',host=origin,label='Devam et',challenge=false,autofill=true,action=host,emails=1,buttons=1}={})=>{
  const present=n=>({count:async()=>n,first:()=>({waitFor:async()=>{}})});
  const form={action,method:'post',hasAttribute:()=>true,querySelectorAll:selector=>({length:selector.includes('email')?emails:buttons})};
  const button={...present(1),isEnabled:async()=>true,
   evaluate:async(fn,arg)=>fn({type:'submit',form,hasAttribute:()=>false},arg)};
  const login={...present(1),locator:s=>present(s.includes(':-webkit-autofill')&&autofill?1:0),
   getByRole:(_,opts)=>opts.name.test(label)?button:present(0)};
  const page={url:()=>host+path,locator:s=>s.startsWith('form')?{filter:()=>login}:present(challenge?1:0)};
  const previous=globalThis.location;
  try{
   globalThis.location=new URL(page.url());
   return (await savedLoginButton(page,'idefix'))===button;
  }finally{
   if(previous===undefined)delete globalThis.location;
   else globalThis.location=previous;
  }
 };
 assert.equal(await run(),true);
 assert.equal(await run({label:'Giriş yap'}),true);
 for(const options of [{host:'https://example.org'},{path:'/auth/reset'},{challenge:true},{autofill:false},
  {action:'https://example.org'},{emails:0},{buttons:2},{label:'Onayla'}])assert.equal(await run(options),false);
});

test('A verified profile can recover once and never repeats a failed saved login',async()=>{
 const {sessionRecovery,savedLoginButton}=await import('./vault-browser.mjs');
 const {mkdtemp,rm}=await import('node:fs/promises');
 const {tmpdir}=await import('node:os');
 const home=await mkdtemp(tmpdir()+'/og-session-');
 try{
  const page={url:()=> 'https://satici.idefix.com/login',locator:()=>({count:async()=>0})};
  assert.equal(await savedLoginButton(page,'ptt'),null);
  let clicks=0;
  const settings={find:async()=>({click:async()=>{clicks++;}}),wait:async()=>{}};
  const login=async()=>{throw new Error('seller-login');};
  const recover=sessionRecovery(home,'idefix',settings);
  for(const reason of ['wrong-seller','seller-403','seller-429','invalid-report']){
   await assert.rejects(recover(page,async()=>{throw new Error(reason);}),{message:reason});
  }
  assert.equal(clicks,0);
  await assert.rejects(recover(page,login),/seller-login/);
  await assert.rejects(sessionRecovery(home,'idefix',settings)(page,login),/seller-login/);
  assert.equal(clicks,1);
  await recover(page,async()=>({rows:[]}));
  let calls=0;
  assert.deepEqual(await recover(page,async()=>++calls===1?login():{rows:[]}),{rows:[]});
  assert.equal(clicks,2);
  await assert.rejects(recover({...page,locator:()=>({count:async()=>1})},login),/seller-login/);
  assert.equal(clicks,3);
  await assert.rejects(recover(page,login),/seller-login/);
  assert.equal(clicks,3);
 }finally{await rm(home,{recursive:true,force:true});}
});
