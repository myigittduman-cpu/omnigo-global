import {once} from 'node:events';
import {chmod,lstat} from 'node:fs/promises';
import {createConnection,createServer} from 'node:net';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
import {pathToFileURL} from 'node:url';
import {clearStaleSocket,serveRequest} from './ptt-session.mjs';

const unavailable={ok:false};
const reasons=new Set(['seller-login','wrong-seller','seller-401','seller-403','seller-429','seller-5xx',
 'seller-network','seller-timeout','invalid-report','panel-route','panel-unavailable']);
export class ReportError extends Error {
 constructor(reason){super(reasons.has(reason)?reason:'panel-unavailable');}
}
export function checkStatus(status){
 if([401,403,429].includes(status))throw new ReportError('seller-'+status);
 if(status>=500&&status<600)throw new ReportError('seller-5xx');
}
export async function loginVisible(page){
 try{
  if(/(?:^|[/#])(?:login|sign-in|signin|giris|otp|two-factor)(?:[/#?]|$)/i.test(new URL(page.url()).pathname))return true;
  return await page.locator('input[type=password]:visible,input[autocomplete=one-time-code]:visible').first().isVisible();
 }catch{return false;}
}
export async function panelFailure(page,error){
 if(error instanceof ReportError)return error;
 if(await loginVisible(page))return new ReportError('seller-login');
 if(error?.name==='TimeoutError')return new ReportError('seller-timeout');
 if(/net::ERR_(?:CONNECTION_|TIMED_OUT|NETWORK_|NAME_NOT_RESOLVED|INTERNET_DISCONNECTED)|Execution context was destroyed|navigation is interrupted/i.test(error?.message))
  return new ReportError('seller-network');
 return new ReportError('panel-unavailable');
}

// Never repeat a submission. The same verified browser and seller are used for both reads.
export async function readWithRetry(read,timeoutMs=110000){
 const deadline=Date.now()+Math.min(110000,timeoutMs);
 let timer;
 const timeout=new Promise((_,reject)=>{
  timer=setTimeout(()=>reject(new ReportError('seller-timeout')),Math.max(0,deadline-Date.now()));
 });
 try{
  try{return await Promise.race([timeout,read()]);}
  catch(error){
   if(!(error instanceof ReportError)||!['seller-timeout','seller-5xx','seller-network'].includes(error.message)
    ||deadline-Date.now()<15000)throw error;
   await delay(1500);
   return await Promise.race([timeout,read()]);
  }
 }finally{clearTimeout(timer);}
}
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
  catch(error){return error instanceof ReportError&&reasons.has(error.message)?{ok:false,reason:error.message}:unavailable;}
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
 return recoverPanelRead(timeout=>readSocket(path,identity,timeout));
}

// Give the seller site time to finish its own session renewal. Never retry a
// login challenge, an access denial, an invalid seller, or a portal submission.
export async function recoverPanelRead(read,sleep=delay,now=Date.now){
 const deadline=now()+130000;
 try{return await read(130000);}
 catch(error){
  if(!(error instanceof ReportError)||error.message!=='seller-401'||deadline-now()<40000)throw error;
  await sleep(6000);
  const remaining=deadline-now();
  if(remaining<30000)throw error;
  return read(remaining);
 }
}

async function readSocket(path,identity,timeout){
 const socket=createConnection(path);
 const timer=setTimeout(()=>socket.destroy(new Error('session timeout')),timeout);
 try{
  await once(socket,'connect');
  socket.write(JSON.stringify({identity})+'\n');
  let text='';
  for await(const chunk of socket){
   text+=chunk.toString('utf8');
   if(text.length>16384)throw new Error('oversized report');
  }
  const reply=JSON.parse(text);
  if(reply?.ok!==true)throw new ReportError(reply?.reason);
  if(!resultForWire(reply).ok)throw new ReportError('invalid-report');
  return {rows:reply.rows,observedAt:reply.observedAt};
 }finally{clearTimeout(timer);socket.destroy();}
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
 const recover=process.env.OMNIGO_VAULT==='1'
  ?(await import('./vault-browser.mjs')).sessionRecovery(home,cicek?'cicek':'idefix')
  :null;
 const clients=new Set();
 let finish;
 const ended=new Promise(resolve=>{finish=resolve;});
 const shutdown=()=>finish(true);
 const lost=()=>finish(false);
 let draining=false;
 const handle=sessionReader(async identity=>{
  if(draining)throw new ReportError('seller-timeout');
  const watchdog=setTimeout(lost,120000);
  // Retain the lock and watchdog if an in-flight read outlives the reply deadline.
  let inFlight=false;
  try{return await readWithRetry(async()=>{
   inFlight=true;
   try{
    const read=()=>session.read(identity);
    return await (recover?recover(session.context.pages()[0],read):read());
   }finally{inFlight=false;}
  });}
  finally{if(inFlight)draining=true;else clearTimeout(watchdog);}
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

// Retry only the read-only configuration lookup. A lost receipt must never replay a report.
export async function requestPortal(request,url,payload,options,sleep=delay){
 const config=payload.mode==='config'&&Object.keys(payload).length===1;
 const body=JSON.stringify(payload);
 for(let attempt=0;;attempt++){
  let response;
  try{
   response=await request(url,{...options,body,signal:AbortSignal.timeout(20000)});
  }catch(error){
   const transient=error?.name==='TimeoutError'||['ECONNRESET','EAI_AGAIN','ETIMEDOUT','UND_ERR_CONNECT_TIMEOUT','UND_ERR_SOCKET'].includes(error?.cause?.code);
   if(!config||attempt||!transient)throw error;
  }
  if(response){
   if(!config||attempt||![502,503,504].includes(response.status)||response.headers?.has('retry-after'))return response;
   await response.body?.cancel();
  }
  await sleep(1800);
 }
}
