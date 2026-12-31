import {lstat,writeFile,unlink} from 'node:fs/promises';

const approvedHome=/^\/var\/lib\/(?:omnigo-(?:fiesta|terzioglu|vizyona)-ptt|og-fin-(?:fiesta|terzioglu|vizyona)|og-rpt-fiesta)$/;

function requireVault(condition){
 if(!condition)throw new Error('vault unavailable');
}

// The managed browser must never inherit worker credentials or use an unverified profile.
export async function vaultBrowser(home,options,uid=process.getuid?.(),source=process.env,inspect=lstat){
 const {HOME,DBUS_SESSION_BUS_ADDRESS,XDG_RUNTIME_DIR,GNOME_KEYRING_CONTROL,LD_LIBRARY_PATH,DISPLAY,XAUTHORITY}=source;
 requireVault(source.OMNIGO_VAULT==='1'&&Number.isSafeInteger(uid)&&uid>0&&HOME===home&&approvedHome.test(home));
 const profile=home+'/secure-profile';
 const runtime=XDG_RUNTIME_DIR;
 const owner=home==='/var/lib/omnigo-fiesta-ptt'?'omnigo-ptt':home.slice('/var/lib/'.length);
 requireVault(runtime==='/run/omnigo-vault-'+owner&&GNOME_KEYRING_CONTROL===runtime+'/keyring');
 const bus=runtime+'/bus';
 const address='unix:path='+bus;
 requireVault(DBUS_SESSION_BUS_ADDRESS===address||
  (DBUS_SESSION_BUS_ADDRESS?.startsWith(address+',guid=')&&/^[a-f0-9]{32}$/.test(DBUS_SESSION_BUS_ADDRESS.slice(address.length+6))));
 requireVault(LD_LIBRARY_PATH==='/opt/omnigo/panel-vault/lib');
 const env={HOME,DBUS_SESSION_BUS_ADDRESS,XDG_RUNTIME_DIR,GNOME_KEYRING_CONTROL,LD_LIBRARY_PATH,
  PATH:'/usr/local/bin:/usr/bin:/bin',LANG:'C.UTF-8'};
 try{
  for(const dir of [home,profile,profile+'/Default',runtime,GNOME_KEYRING_CONTROL]){
   const entry=await inspect(dir);
   requireVault(entry.isDirectory()&&entry.uid===uid&&(entry.mode&0o777)===0o700);
  }
  const socket=await inspect(bus);
  // dbus-daemon may set 0777 on the socket. Its 0700 parent is mandatory.
  requireVault(socket.isSocket()&&socket.uid===uid);
  if(!options.headless||DISPLAY||XAUTHORITY){
   requireVault(/^:\d+(?:\.\d+)?$/.test(DISPLAY)&&/^\/tmp\/xvfb-run\.[a-zA-Z0-9]+\/Xauthority$/.test(XAUTHORITY));
   const authority=await inspect(XAUTHORITY);
   requireVault(authority.isFile()&&authority.uid===uid&&(authority.mode&0o077)===0);
   Object.assign(env,{DISPLAY,XAUTHORITY});
  }
 }catch{throw new Error('vault unavailable');}
 const args=(options.args??[]).filter(arg=>arg!=='--disable-save-password-bubble');
 requireVault(!args.some(arg=>arg.startsWith('--password-store')||arg==='--use-mock-keychain'));
 return {profile,options:{...options,env,args:[...args,'--password-store=gnome-libsecret'],
  ignoreDefaultArgs:['--password-store=basic','--use-mock-keychain']}};
}

// Only the browser may supply a saved account. No password or cookie is read by the worker.
const loginOrigins = new Map([
 ['idefix','https://satici.idefix.com'],
 ['cicek','https://seller.ciceksepeti.com'],
 ['ptt','https://merchant.pttavm.com']
]);

export async function savedLoginButton(page,provider){
 const origin=loginOrigins.get(provider);
 if(!origin||new URL(page.url()).origin!==origin)return null;
 const idefixLogin=provider==='idefix'&&new URL(page.url()).pathname==='/auth/login';
 const challenge='input[autocomplete="one-time-code"],input[name*="otp" i],input[name*="captcha" i],iframe[src*="captcha" i],iframe[src*="challenge" i],[data-sitekey]';
 const login=page.locator('form:visible').filter({has:page.locator('input[type="password"]:visible')});
 await login.first().waitFor({state:'visible',timeout:3500});
 if(await login.count()!==1)return null;
 if(await page.locator(challenge).count()){
  if(idefixLogin)console.warn('seller-verification-required');
  return null;
 }
 const pass=login.locator('input[type="password"]:visible:enabled:-webkit-autofill');
 const user=login.locator('input:is([autocomplete="username"],[type="email"],[type="text"],[type="tel"]):visible:enabled:-webkit-autofill');
 try{await pass.first().waitFor({state:'visible',timeout:idefixLogin?5000:2500});}
 catch(error){
  if(idefixLogin&&error.name==='TimeoutError')console.warn('seller-autofill-unavailable');
  throw error;
 }
 if(await pass.count()!==1||await user.count()!==1)return null;
 // The seller login now says "Devam et". Do not allow generic continue buttons on any other page.
 const name=idefixLogin?/^(g[iİ]r[iİ]ş(?: yap)?|oturum aç|sign in|log in|devam et)$/iu
                       :/^(g[iİ]r[iİ]ş(?: yap)?|oturum aç|sign in|log in)$/iu;
 const button=login.getByRole('button',{name});
 if(await button.count()!==1||!await button.isEnabled())return null;
 if(!await button.evaluate((b,{expected,idefixLogin})=>b.form && b.type==='submit' && !b.hasAttribute('formaction')
   && !b.hasAttribute('formmethod')
   && (!idefixLogin||(location.pathname==='/auth/login'&&b.form.querySelectorAll('input[type=email]').length===1
     && b.form.querySelectorAll('button[type=submit]').length===1))
   && (!b.form.hasAttribute('method')||b.form.method==='post')
   && (!b.form.hasAttribute('action')||b.form.method==='post')
   && new URL(b.form.action).origin===expected && location.origin===expected,{expected:origin,idefixLogin}))return null;
 if(await page.locator(challenge).count())return null;
 return button;
}

// One automatic submission per verified session. The latch survives process restarts.
export function sessionRecovery(home,provider,{find=savedLoginButton,clock=Date.now,wait=ms=>new Promise(resolve=>setTimeout(resolve,ms))}={}){
 const latch=home+'/seller-login-pending';
 let nextAttempt=0;
 return async function recover(page,read){
  let result;
  try{result=await read();}
  catch(error){
   if(!['seller-login','seller-401'].includes(error?.message)||clock()<nextAttempt)throw error;
   nextAttempt=clock()+3600000;
   try{
    const button=await find(page,provider);
    if(!button)throw error;
    await writeFile(latch,'pending\n',{flag:'wx',mode:0o600});
    await button.click({timeout:3000});
    await wait(3500);
    if(new URL(page.url()).origin!==loginOrigins.get(provider)||
       await page.locator('input[type="password"]:visible,input[autocomplete="one-time-code"]:visible,iframe[src*="captcha" i]').count())throw error;
   }catch{throw error;}
   result=await read();
  }
  if(result?.ok===true||Array.isArray(result?.rows)){
   nextAttempt=0;
   await unlink(latch).catch(error=>{if(error.code!=='ENOENT')console.error('session-latch-unavailable');});
  }
  return result;
 };
}
