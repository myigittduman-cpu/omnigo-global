import { once } from 'node:events';
import { chmod, lstat, readFile, unlink } from 'node:fs/promises';
import { createConnection, createServer } from 'node:net';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { checkServerProfile, sellerReader, storeIdentity, taskRuntime } from './fiesta-ptt.mjs';

const invalid={ok:false,message:'invalid'};
const unavailable={ok:false,message:'seller-request'};
const verify='pttavmIdentity';
const payments='pttavm';

export function sessionRuntime(platform,uid,{HOME,OMNIGO_PTT_STORE:store,DISPLAY}) {
  if (platform!=='linux' || !store || !/^:\d+(?:\.\d+)?$/.test(DISPLAY)) throw new Error('runtime');
  const runtime=taskRuntime(platform,undefined,uid,store);
  if (HOME!==runtime.directory) throw new Error('home');
  return {...runtime,options:{
    ...runtime.options,headless:false,locale:'tr-TR',timezoneId:'Europe/Istanbul',
    viewport:{width:1280,height:820},handleSIGTERM:false,handleSIGINT:false,
    args:[...runtime.options.args,'--window-position=0,0','--lang=tr','--disable-sync',
      '--disable-save-password-bubble']
  }};
}

function cleanResult(kind,result) {
  if (result?.ok!==true || !Number.isSafeInteger(result.observedAt)) return unavailable;
  const {rows,observedAt}=result;
  if (kind===verify) return rows===null ? {ok:true,rows:null,observedAt} : unavailable;
  if (!Array.isArray(rows) || rows.length>120 || rows.some(row=>
    typeof row?.date!=='string' || !/^\d{4}-\d{2}-\d{2}$/.test(row.date) ||
    !Number.isSafeInteger(row.amountCents))) return unavailable;
  return {ok:true,observedAt,rows:rows.map(({date,amountCents})=>({date,amountCents}))};
}

// Keep one retry budget for the identity, payout list and final identity read.
export function sessionReader(store,createRead) {
  const identity=storeIdentity(store);
  let busy=false,read,step=0;
  return async request=>{
    if (request?.identity!==identity || Object.keys(request).length!==2 ||
        ![verify,payments].includes(request.kind)) return invalid;
    if (busy) return unavailable;
    const {kind}=request;
    if (kind===payments && step!==1) return invalid;
    busy=true;
    try {
      if (kind===verify && step!==2) {
        read=createRead();
        step=0;
      }
      const result=cleanResult(kind,await read(kind,identity));
      step=result.ok ? (step+1)%3 : 0;
      return result;
    } catch (error) {
      step=0;
      return error?.message==='seller-login' ? {ok:false,message:'seller-login'} : unavailable;
    } finally {
      if (!step) read=undefined;
      busy=false;
    }
  };
}

export async function clearStaleSocket(path,uid) {
  const entry=await lstat(path).catch(error=>{
    if (error.code!=='ENOENT') throw error;
  });
  if (!entry) return;
  if (!entry.isSocket() || entry.uid!==uid) throw new Error('unsafe socket');
  const probe=createConnection(path);
  try {
    await once(probe,'connect');
    throw new Error('already running');
  } catch (error) {
    if (error.code!=='ECONNREFUSED') throw error;
  } finally {
    probe.destroy();
  }
  const current=await lstat(path);
  if (current.dev!==entry.dev || current.ino!==entry.ino) throw new Error('socket changed');
  await unlink(path);
}

export function serveRequest(socket,handle) {
  let pending=Buffer.alloc(0),finished=false;
  socket.on('error',()=>socket.destroy());
  socket.setTimeout(5000,()=>socket.destroy());
  const reply=response=>{
    if (!socket.destroyed) {
      socket.setTimeout(5000);
      socket.end(JSON.stringify(response)+'\n');
    }
  };
  socket.on('data',chunk=>{
    if (finished) return;
    if (pending.length+chunk.length>512) {
      finished=true;
      return reply(invalid);
    }
    pending=Buffer.concat([pending,chunk]);
    const newline=pending.indexOf(10);
    if (newline<0) return;
    finished=true;
    if (newline!==pending.length-1) return reply(invalid);
    socket.setTimeout(0);
    try {
      handle(JSON.parse(pending.toString('utf8'))).then(reply,()=>reply(unavailable));
    } catch {
      reply(invalid);
    }
  });
}

async function run() {
  process.umask(0o077);
  const uid=process.getuid?.();
  const {directory,options,store}=sessionRuntime(process.platform,uid,process.env);
  let launch={profile:join(directory,'profile'),options};
  if(process.env.OMNIGO_VAULT==='1'){
    const {vaultBrowser}=await import('./vault-browser.mjs');
    launch=await vaultBrowser(directory,options,uid);
  }else{
    await checkServerProfile(directory,uid);
  }
  const path=join(directory,'reader.sock');
  const scripts=await Promise.all(['panel-format.js','panel-reader.js'].map(
    name=>readFile(new URL('./browser/'+name,import.meta.url),'utf8')));
  const {chromium}=await import('playwright-core');
  const context=await chromium.launchPersistentContext(launch.profile,launch.options);
  const recover=process.env.OMNIGO_VAULT==='1'
    ?(await import('./vault-browser.mjs')).sessionRecovery(directory,'ptt')
    :null;
  const read=sessionReader(store,()=>sellerReader(context,scripts,'linux',undefined,recover));
  const clients=new Set();
  const server=createServer({allowHalfOpen:true},socket=>{
    clients.add(socket);
    socket.once('close',()=>clients.delete(socket));
    serveRequest(socket,read);
  });
  server.maxConnections=4;
  let stop;
  const stopped=new Promise(done=>{stop=done;});
  const shutdown=()=>stop('shutdown');
  process.once('SIGTERM',shutdown);
  process.once('SIGINT',shutdown);
  context.once('close',()=>stop('closed'));
  try {
    await clearStaleSocket(path,uid);
    const page=context.pages()[0] ?? await context.newPage();
    await page.goto('https://merchant.pttavm.com/',{waitUntil:'domcontentloaded',timeout:30000});
    server.listen(path);
    await once(server,'listening');
    await chmod(path,0o600);
    server.once('error',()=>stop('error'));
    if (await stopped!=='shutdown') throw new Error('session ended');
  } finally {
    if (server.listening) server.close();
    for (const socket of clients) socket.destroy();
    await context.close();
    process.off('SIGTERM',shutdown);
    process.off('SIGINT',shutdown);
  }
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href===import.meta.url) {
  run().catch(()=>{
    console.error('PTT session unavailable');
    process.exitCode=1;
  });
}
