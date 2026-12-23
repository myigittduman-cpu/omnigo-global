import {once} from 'node:events';
import {chmod,lstat} from 'node:fs/promises';
import {createConnection,createServer} from 'node:net';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {pathToFileURL} from 'node:url';
import {clearStaleSocket,serveRequest} from './ptt-session.mjs';

const unavailable={ok:false};
const socketPath=home=>join(home,'payout-reader.sock');
function identityValid(value){
 return typeof value==='string'&&/^[1-9]\d{0,31}$/.test(value);
}
function resultForWire({rows,observedAt}={}){
 if(!Array.isArray(rows)||rows.length>181||!Number.isSafeInteger(observedAt)||observedAt<1||
    rows.some(row=>typeof row?.date!=='string'||!/^\d{4}-\d{2}-\d{2}$/.test(row.date)||
     !Number.isSafeInteger(row.amountCents)))return unavailable;
 return {ok:true,observedAt,rows:rows.map(({date,amountCents})=>({date,amountCents}))};
}
export function sessionReader(read){
 let busy=false;
 return async request=>{
  if(busy||!identityValid(request?.identity)||Object.keys(request).length!==1)return unavailable;
  busy=true;
  try{return resultForWire(await read(request.identity));}
  catch{return unavailable;}
  finally{busy=false;}
 };
}
async function endpoint(home){
 const path=socketPath(home);
 // A timer may fire during boot before Chromium has opened its profile.
 for(let i=0;i<50;i++){
  const info=await lstat(path).catch(error=>{if(error.code!=='ENOENT')throw error;});
  if(info?.isSocket()&&info.uid===process.getuid()&&(info.mode&0o077)===0)return path;
  if(info)break;
  await delay(500);
 }
 throw new Error('session unavailable');
}
export async function requestReport(home,identity){
 if(!identityValid(identity))throw new Error('invalid seller');
 const path=await endpoint(home);
 const socket=createConnection(path);
 socket.setTimeout(130000,()=>socket.destroy(new Error('session timeout')));
 try{
  await once(socket,'connect');
  socket.write(JSON.stringify({identity})+'\n');
  let text='';
  for await(const chunk of socket){
   text+=chunk.toString('utf8');
   if(text.length>16384)throw new Error('oversized report');
  }
  const reply=JSON.parse(text);
  if(reply?.ok!==true||!resultForWire(reply).ok)throw new Error('unverified report');
  return {rows:reply.rows,observedAt:reply.observedAt};
 }finally{socket.destroy();}
}
async function run(){
 process.umask(0o077);
 const home=process.env.HOME,uid=process.getuid?.();
 const cicek=home==='/var/lib/og-rpt-fiesta';
 if(!uid||process.platform!=='linux'||(!cicek&&!/^\/var\/lib\/og-fin-(fiesta|terzioglu|vizyona)$/.test(home)))throw new Error('scope');
 const info=await lstat(home);
 if(!info.isDirectory()||info.uid!==uid||(info.mode&0o077))throw new Error('home');
 const path=socketPath(home);
 await clearStaleSocket(path,uid);
 const {chromium}=await import('playwright-core');
 const open=cicek?(await import('./cicek-worker.mjs')).openCicekSession:(await import('./idefix-worker.mjs')).openIdefixSession;
 const session=await open(chromium,home);
 const clients=new Set();
 let finish;
 const ended=new Promise(resolve=>{finish=resolve;});
 const shutdown=()=>finish(true);
 const lost=()=>finish(false);
 const handle=sessionReader(async identity=>{
  const watchdog=setTimeout(lost,120000);
  try{return await session.read(identity);}
  finally{clearTimeout(watchdog);}
 });
 const server=createServer({allowHalfOpen:true},socket=>{
  clients.add(socket);
  socket.once('close',()=>clients.delete(socket));
  serveRequest(socket,handle);
 });
 server.maxConnections=4;
 process.once('SIGTERM',shutdown);
 process.once('SIGINT',shutdown);
 session.context.once('close',lost);
 for(const page of session.context.pages()){
  page.once('crash',lost);
  page.once('close',lost);
 }
 session.context.browser()?.once('disconnected',lost);
 try{
  server.listen(path);
  await once(server,'listening');
  await chmod(path,0o600);
  server.once('error',lost);
  if(!await ended)throw new Error('browser closed');
 }finally{
  if(server.listening)server.close();
  for(const socket of clients)socket.destroy();
  await session.close();
 }
}
if(process.argv[1]&&import.meta.url===pathToFileURL(process.argv[1]).href){
 run().catch(()=>{console.error('Payout session unavailable');process.exitCode=1;});
}
