import { lstat, readFile, writeFile } from 'node:fs/promises';
import { join, resolve, win32 } from 'node:path';
import { pathToFileURL } from 'node:url';
import { setTimeout as delay } from 'node:timers/promises';
import { createConnection } from 'node:net';

const portal = 'https://yonetim.omnigoglobal.com';
const seller = 'https://merchant.pttavm.com';
const endpoint = '/api/payments/upcoming-panel';
const identities = Object.freeze({fiesta:'Fiesta Ankastre',vizyona:'Vizyona',terzioglu:'Terzioğlu Shop'});
class TaskError extends Error {}

export function storeIdentity(store) {
  if (typeof store!=='string'||!Object.hasOwn(identities,store)) throw new TaskError('worker-store');
  return identities[store];
}

export function taskRuntime(platform, localAppData, uid, store='fiesta') {
  const options = {
    headless:true, chromiumSandbox:true, acceptDownloads:false,
    args:['--disable-background-mode','--no-first-run','--no-default-browser-check']
  };
  if (platform==='win32' && localAppData && win32.isAbsolute(localAppData)) {
    return {store:'fiesta',directory:win32.join(localAppData,'Omnigo','FiestaPtt'),options:{...options,channel:'msedge'}};
  }
  if (platform==='linux' && Number.isSafeInteger(uid) && uid>0) {
    storeIdentity(store);
    return {store,directory:'/var/lib/omnigo-'+store+'-ptt',options:{...options,channel:'chrome'}};
  }
  throw new TaskError('runtime');
}

// Never create an empty server profile in place of the separately authenticated one.
export async function checkServerProfile(directory, uid, inspect=lstat) {
  try {
    for (const location of [directory,join(directory,'profile'),join(directory,'profile','Default')]) {
      const entry=await inspect(location);
      if (!entry.isDirectory() || entry.uid!==uid || (entry.mode & 0o077)!==0) throw new TaskError('profile');
    }
  } catch {
    throw new TaskError('profile');
  }
}

export async function syncFiesta(api, read, checkOnly=false, store='fiesta') {
  const identity = storeIdentity(store);
  const config = await api(endpoint);
  const source = config.storeSources?.[store]?.pttavm;
  if (source?.identity !== identity || typeof source.connection !== 'string' || !source.connection)
    throw new TaskError('connection');
  if ((await read('pttavmIdentity',identity)).ok !== true) throw new TaskError('seller');
  const result = await read('pttavm',identity);
  if (result.ok !== true || !Array.isArray(result.rows) || result.rows.length > 120 ||
      !Number.isSafeInteger(result.observedAt) || Math.abs(Date.now()/1000-result.observedAt)>120)
    throw new TaskError('payments');
  const rows = result.rows.map(({date,amountCents})=>{
    if (!/^\d{4}-\d\d-\d\d$/.test(date) || !Number.isSafeInteger(amountCents)) throw new TaskError('format');
    return {date,amountCents};
  });
  if ((await read('pttavmIdentity',identity)).ok !== true) throw new TaskError('seller');
  if (checkOnly) return {status:"checked",count:rows.length};
  const response = await api(endpoint,{provider:'pttavm',store,identity,
    connection:source.connection,rows,observedAt:result.observedAt});
  if (response.accepted !== true) throw new TaskError('not-accepted');
  return {status:'updated',count:response.count};
}

export async function readSellerPage(page, scripts, kind, identity=identities.fiesta, server=false) {
  const url=seller+(kind==='pttavm' ? '/accounting/payoff/future-payments' : '/');
  const onExpectedPage=()=>{
    const current=new URL(page.url());
    return current.origin+current.pathname===url;
  };
  const res=await page.goto(url,{waitUntil:'domcontentloaded',timeout:30000});
  if (server && [403,429].includes(res?.status?.())) throw Object.assign(new TaskError('seller-request'),{retryable:false});
  if (!onExpectedPage()) throw new TaskError('seller-login');
  if (server && res?.status?.()>=500) throw new TaskError('seller-request');
  if (!res?.ok()) throw new TaskError('seller-login');
  try {
    await page.evaluate(scripts.join('\n'));
    const read=()=>page.evaluate(([reader,name])=>globalThis.omnigoReadPayouts(reader,name),[kind,identity]);
    const result=await read();
    await page.waitForLoadState('networkidle',{timeout:5000});
    if (!onExpectedPage()) throw new TaskError('seller-login');
    // A slow schedule request can replace the temporary empty state during network idle.
    // Confirm it on the same authenticated page before replacing any saved payments.
    if (kind==='pttavm' && result?.ok===true && Array.isArray(result.rows) && result.rows.length===0) {
      const confirmed=await read();
      if (!onExpectedPage()) throw new TaskError('seller-login');
      return confirmed;
    }
    return result;
  } catch (error) {
    // An expired SPA session can navigate away while the reader waits for the table.
    if (!onExpectedPage()) throw new TaskError('seller-login');
    throw error;
  }
}

// Each attempt owns its page and request events. The only retry budget is shared
// across both identity checks and the schedule read, never the portal write.
export function sellerReader(context, scripts, platform=process.platform, wait=delay, recover=null) {
  const server=platform==='linux';
  const backoff=server ? [2000,6000,12000] : [0];
  let retries=0;
  const relevant=request=>['xhr','fetch'].includes(request.resourceType()) &&
    /(^|\.)pttavm\.com$/.test(new URL(request.url()).hostname);
  return async (kind,identity)=>{
    for (;;) {
      const page=await context.newPage();
      const pending=new Set();
      let failed=false, rejected=false;
      try {
        page.on('request',request=>{if (relevant(request)) pending.add(request);});
        page.on('requestfinished',request=>pending.delete(request));
        page.on('requestfailed',request=>{if (relevant(request)) failed=true;});
        page.on('response',response=>{
          if (!relevant(response.request()) || response.status()<400) return;
          failed=true;
          if (response.status()<500) rejected=true;
        });
        const read=()=>readSellerPage(page,scripts,kind,identity,server);
        const result=server&&recover&&kind==='pttavmIdentity'?await recover(page,read):await read();
        if (failed || pending.size) throw new TaskError('seller-request');
        return result;
      } catch (error) {
        if (error instanceof TaskError && (error.message==='seller-login'||error.retryable===false)) throw error;
        const transient=server && /net::ERR_(CONNECTION_RESET|CONNECTION_CLOSED|TIMED_OUT|NETWORK_CHANGED|NAME_NOT_RESOLVED)\b/.test(error.message);
        if (!failed && !transient && error.name!=='TimeoutError' && !(error instanceof TaskError)) throw error;
        if (rejected || retries>=backoff.length) throw new TaskError('seller-request');
      } finally {
        await page.close();
      }
      const pause=backoff[retries++];
      if (pause) await wait(pause);
    }
  };
}

export function workerApi(token, request=fetch, store='fiesta', wait=delay) {
  const identity=storeIdentity(store);
  if (!/^[a-f0-9]{64}$/.test(token)) throw new TaskError('worker-credential');
  return async (path,data,deadline=Infinity)=>{
    if (path!==endpoint || (data!==undefined && (data?.store!==store ||
        data.identity!==identity || data.provider!=='pttavm'))) throw new TaskError('worker-scope');
    const send=async body=>{
      const timeout=Math.min(body.mode ? 20000 : 28000,deadline-Date.now());
      if(timeout<1000)throw new Error('budget');
      const response=await request(portal+'/api/workers/fiesta-ptt',{
        method:'POST',redirect:'error',credentials:'omit',signal:AbortSignal.timeout(timeout),
        headers:{'Content-Type':'application/json','X-Omnigo-Fiesta-Ptt':token},
        body:JSON.stringify(body)
      });
      if (!response.ok && response.status>=500) throw new Error('temporary');
      if (!response.ok) throw new TaskError('worker-portal');
      return response.json();
    };
    let payload;
    try {
      payload=await send(data??{mode:'config'});
      if (data && typeof payload?.accepted!=='boolean') throw new Error('missing receipt');
    } catch(error) {
      if(error instanceof TaskError)throw error;
      // Never replay a payout write after a lost response.
      const query=data ? {mode:'receipt',connection:data.connection,observedAt:data.observedAt,rows:data.rows} : {mode:'config'};
      const delays=data ? [2000,6000,12000,20000] : [2000,6000];
      for(const ms of delays){
        if(Date.now()+ms+1000>deadline)break;
        await wait(ms);
        try {
          payload=await send(query);
          if(!data || payload?.accepted===true)break;
        } catch(readError) {
          if(readError instanceof TaskError)throw readError;
        }
      }
      if(data && payload?.accepted!==true)throw new TaskError('write-unconfirmed');
      if(!data && !payload)throw new TaskError('worker-config-unavailable');
    }
    if (data) return payload;
    if (payload?.identity!==identity || (payload.store!==undefined && payload.store!==store))
      throw new TaskError('connection');
    return {storeSources:{[store]:{pttavm:payload}}};
  };
}

export function sessionReader(directory, connect=createConnection) {
  return (kind,identity,deadline=Infinity)=>new Promise((resolve,reject)=>{
    const timeout=Math.min(105000,deadline-Date.now());
    if(timeout<1000)return reject(new TaskError('seller-budget'));
    const socket=connect(join(directory,'reader.sock'));
    let buffer='';
    const fail=(reason='session-unavailable')=>{
      reject(new TaskError(reason));
      socket.destroy();
    };
    socket.setEncoding('utf8');
    socket.setTimeout(timeout,()=>fail());
    socket.once('error',()=>fail());
    socket.once('close',()=>reject(new TaskError('session-closed')));
    socket.once('connect',()=>socket.write(JSON.stringify({kind,identity})+'\n'));
    socket.on('data',chunk=>{
      buffer+=chunk;
      if(buffer.length>24000)return fail();
      if(!buffer.includes('\n'))return;
      try {
        const result=JSON.parse(buffer);
        if(result?.ok!==true)return fail(['seller-login','seller-request'].includes(result?.message)?result.message:'seller');
        resolve(result);
        socket.destroy();
      } catch { fail(); }
    });
  });
}

// A browser session can finish renewing between scheduled observations.
// Bound recovery to the current timer slot. A submission is never replayed.
export async function scheduledRead(worker,read,store,wait=delay) {
  // systemd allows four minutes. Reserve time for one submission and its receipt.
  const end=Date.now()+230000;
  const readEnd=end-60000;
  let submitted=false;
  const api=(path,data)=>{
    if(Date.now()>=readEnd)throw new TaskError('seller-budget');
    if(data)submitted=true;
    return worker(path,data,data ? end : readEnd);
  };
  const observe=(kind,identity)=>read(kind,identity,readEnd);
  const waits=[20000,40000,50000];
  for(let attempt=0;;attempt++){
    try {
      return await syncFiesta(api,observe,false,store);
    } catch(error) {
      if(submitted || !(error instanceof TaskError) || error.message!=='seller-request' ||
          attempt>=waits.length || Date.now()+waits[attempt]+20000>readEnd)throw error;
      await wait(waits[attempt]);
    }
  }
}

async function run({directory,options,store}) {
  let worker;
  if (process.platform==='linux') {
    const location=process.env.CREDENTIALS_DIRECTORY;
    if (!location?.startsWith('/')) throw new TaskError('worker-credential');
    worker=workerApi((await readFile(join(location,'ptt-token'),'utf8')).trim(),fetch,store);
    if(process.env.OMNIGO_PTT_SESSION==='persistent'){
      const read=sessionReader(directory);
      if(process.argv.includes('--check'))return syncFiesta(worker,read,true,store);
      return scheduledRead(worker,read,store);
    }
  }
  const {chromium} = await import('playwright-core');
  const scripts = await Promise.all(['panel-format.js','panel-reader.js'].map(
    file=>readFile(new URL('./browser/'+file,import.meta.url),'utf8')));
  const context = await chromium.launchPersistentContext(join(directory,'profile'),options);
  try {
    const api = worker ?? (async (path,data)=>{
      const options={headers:{Accept:'application/json',Origin:portal,'Cache-Control':'no-cache'},maxRedirects:0,timeout:15000};
      if (data) {
        const session=await context.request.get(portal+'/api/me',options);
        if (!session.ok()) throw new TaskError('portal-login');
        const account=await session.json();
        if (account.user?.role!=='admin'||!account.csrf) throw new TaskError('portal-login');
        options.headers['X-CSRF-Token']=account.csrf;
        options.data=data;
      }
      const res=await context.request.fetch(portal+path,{...options,method:data?'POST':'GET'});
      if ([401,403].includes(res.status())) throw new TaskError('portal-login');
      if (!res.ok()) throw new TaskError('portal');
      return res.json();
    });
    if (process.argv.includes('--health')) {
      const report=await api('/api/admin/connection-health?company=4');
      const item=report.items?.find(row=>Number(row.companyId)===4 && row.channel==='PTT AVM');
      const payout=item?.services?.payouts;
      if (!item?.active || item.healthGrace?.payouts?.issue || payout?.status!=='probe' ||
          payout.readVerified!==true || !(Date.parse(payout.lastSuccessAt)>Date.now()-3600000))
        throw new TaskError('health');
      return {status:'verified',lastSuccessAt:payout.lastSuccessAt,count:payout.count};
    }
    return await syncFiesta(api,sellerReader(context,scripts),process.argv.includes('--check'),store);
  } finally {
    await context.close();
  }
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href===import.meta.url) {
  let result, directory;
  try {
    const uid=process.getuid?.();
    const runtime=taskRuntime(process.platform,process.env.LOCALAPPDATA,uid,process.env.OMNIGO_PTT_STORE);
    if (process.platform==='linux') {
      process.umask(0o077);
      await checkServerProfile(runtime.directory,uid);
    }
    directory=runtime.directory;
    result=await run(runtime);
  } catch (error) {
    result={status:error instanceof TaskError ? error.message : 'unavailable'};
    if (process.platform==='linux') console.error(result.status);
    process.exitCode=1;
  }
  if (directory) {
    try {
      await writeFile(join(directory,'status.json'),JSON.stringify({...result,checkedAt:new Date().toISOString()}),{mode:0o600});
    } catch {
      process.exitCode=1;
    }
  }
}
