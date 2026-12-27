import {watch,lstatSync} from 'node:fs';
import {pathToFileURL} from 'node:url';

export function observe(home,emit,fail){
 const marker='seller-login-pending';
 const pending=()=>{
  try{return lstatSync(home+'/'+marker).isFile();}
  catch(error){if(error.code==='ENOENT')return false;throw error;}
 };
 let previous=pending();
 const watcher=watch(home,(event,name)=>{
  if(name!==marker)return;
  try{
   const current=pending();
   if(previous===current)return;
   previous=current;
   emit(current?'attempt-started':'marker-cleared');
  }catch{fail();}
 });
 watcher.on('error',fail);
 emit(previous?'watching-pending':'watching');
 return watcher;
}

if(process.argv[1]&&import.meta.url===pathToFileURL(process.argv[1]).href){
 const fail=()=>{console.error('watch-unavailable');process.exit(1);};
 try{
  const home=process.env.HOME;
  if(!/^\/var\/lib\/og-fin-[a-z0-9][a-z0-9-]*$/.test(home)||!process.getuid())fail();
  const info=lstatSync(home);
  if(!info.isDirectory()||info.uid!==process.getuid()||(info.mode&0o077))fail();
  observe(home,code=>console.log(code),fail);
 }catch{fail();}
}
