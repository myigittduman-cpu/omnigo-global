import {lstat} from 'node:fs/promises';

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
