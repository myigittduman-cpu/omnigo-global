import {setTimeout as wait} from 'node:timers/promises';
import {lstat,readFile} from 'node:fs/promises';
import {isAbsolute,join} from 'node:path';
import {pathToFileURL} from 'node:url';
import {requestPortal,requestReport,ReportError,checkStatus,loginVisible,panelFailure} from './payout-session.mjs';

const endpoint='https://yonetim.omnigoglobal.com/api/idefix-panel-worker';
const panel='https://satici.idefix.com/finance/future-estimated-payments';
const stores=['fiesta','terzioglu','vizyona'];
class WorkerError extends Error {}
function requireValue(value,code){if(!value)throw new WorkerError(code);}

// The three timers fire together. Spread scheduled reads, never manual checks.
export function scheduleDelay(store){
 requireValue(stores.includes(store),'store');
 return stores.indexOf(store)*7000;
}

// Leave five seconds before the service timeout. Never replay a lost receipt.
export function receiptWindow(elapsed){
 return Math.max(0,Math.min(90000,175000-Math.ceil(elapsed)));
}

export function workerApi(token,request=fetch,elapsed=()=>performance.now()){
 requireValue(typeof token==='string'&&/^[a-f0-9]{64}$/.test(token),'credential');
 return async payload=>{
  try{
   const options={method:'POST',redirect:'error',
    headers:{'Content-Type':'application/json','Accept':'application/json','X-Omnigo-Idefix':token}};
   const config=payload.mode==='config';
   const timeout=receiptWindow(elapsed());
   if(!config&&timeout<5000)throw new Error();
   const response=config?await requestPortal(request,endpoint,payload,options)
    :await request(endpoint,{...options,body:JSON.stringify(payload),signal:AbortSignal.timeout(timeout)});
   if(!response.ok)throw new Error();
   return await response.json();
  }catch(error){
   if(payload?.mode!=='config'&&error?.name==='TimeoutError')throw new WorkerError('portal-receipt-timeout');
   throw new WorkerError('portal');
  }
 };
}

async function configuration(store,api){
 requireValue(stores.includes(store),'store');
 const source=await api({mode:'config'});
 requireValue(source?.store===store&&typeof source.identity==='string'&&/^[1-9]\d{0,19}$/.test(source.identity)
  &&typeof source.connection==='string'&&/^\d+:\d+$/.test(source.connection),'scope');
 return source;
}

export async function synchronize(store,api,read,checkOnly=false){
 const {identity,connection}=await configuration(store,api);
 const result=await read(identity);
 const now=Math.floor(Date.now()/1000);
 requireValue(result?.ok===true&&Array.isArray(result.rows)&&result.rows.length>0&&result.rows.length<=120
  &&Number.isSafeInteger(result.observedAt)&&result.observedAt<=now+30&&result.observedAt>=now-120,'unverified');
 const first=Date.parse(new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Istanbul'}).format(new Date()));
 const seen=new Set();
 const rows=result.rows.map(row=>{
  const date=row?.date,amountCents=row?.amountCents;
  const day=typeof date==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(date)?Date.parse(date):NaN;
  requireValue(day>=first&&day<=first+180*86400000&&new Date(day).toISOString().slice(0,10)===date&&!seen.has(date)
   &&Number.isSafeInteger(amountCents)&&amountCents>=0&&amountCents<=100000000000,'unverified');
  seen.add(date);
  return {date,amountCents};
 }).filter(row=>row.amountCents>0);
 requireValue(rows.length>0,'unverified');
 if(checkOnly)return {status:'checked',count:rows.length};
 const receipt=await api({store,identity,connection,observedAt:result.observedAt,rows});
 requireValue(receipt?.accepted===true&&receipt.count===rows.length,'receipt');
 return {status:'updated',count:rows.length};
}

export async function readPanel(page,identity){
 try{
  const scripts=await Promise.all(['panel-format.js','panel-reader.js'].map(file=>readFile(new URL('./browser/'+file,import.meta.url),'utf8')));
  const response=await page.goto(panel,{waitUntil:'domcontentloaded',timeout:30000});
  const matches=()=>{const url=new URL(page.url());return url.origin+url.pathname===panel;};
  checkStatus(response?.status?.());
  if(await loginVisible(page))throw new ReportError('seller-login');
  if(!matches()||!response?.ok())throw new ReportError('panel-route');
  await page.evaluate(scripts.join('\n'));
  const result=await page.evaluate(expected=>globalThis.omnigoReadPayouts('idefix',expected),identity);
  const verified=await page.evaluate(expected=>{
   const links=[...document.querySelectorAll('a[href^="https://www.idefix.com/satici/"]')].filter(el=>el.getClientRects().length);
   return links.length===1 ? links[0].pathname.endsWith('-'+expected) : null;
  },identity);
  if(await loginVisible(page))throw new ReportError('seller-login');
  if(!matches())throw new ReportError('panel-route');
  if(verified===false)throw new ReportError('wrong-seller');
  if(verified!==true||result?.ok!==true)throw new ReportError('invalid-report');
  return result;
 }catch(error){throw await panelFailure(page,error);}
}

async function main(){
 const {HOME,OMNIGO_STORE:store,CREDENTIALS_DIRECTORY:dir}=process.env;
 const uid=process.getuid?.();
 requireValue(process.platform==='linux'&&uid>0&&stores.includes(store)&&isAbsolute(HOME??'')&&isAbsolute(dir??''),'runtime');
 const args=process.argv.slice(2);
 requireValue(!args.length||(args.length===1&&['--config','--check'].includes(args[0])),'arguments');
 const api=workerApi((await readFile(join(dir,'idefix-token'),'utf8')).trim());
 if(args[0]==='--config'){
  await configuration(store,api);
  console.log('config OK');
  return;
 }
 if(!args.length)await wait(scheduleDelay(store));
 const result=await synchronize(store,api,async identity=>({ok:true,...await requestReport(HOME,identity)}),args[0]==='--check');
 console.log(JSON.stringify(result));
}

export async function openIdefixSession(chromium,HOME){
 const uid=process.getuid?.();
 requireValue(process.platform==='linux'&&uid>0&&isAbsolute(HOME??''),'runtime');
 const options={
  executablePath:'/usr/bin/google-chrome-stable',headless:true,locale:'tr-TR',timezoneId:'Europe/Istanbul',
  chromiumSandbox:true,acceptDownloads:false,env:{HOME,PATH:'/usr/local/bin:/usr/bin:/bin',LANG:'C.UTF-8'}
 };
 let launch={profile:join(HOME,'profile'),options};
 if(process.env.OMNIGO_VAULT==='1'){
  const {vaultBrowser}=await import('./vault-browser.mjs');
  launch=await vaultBrowser(HOME,options,uid);
 }else{
  for(const folder of [HOME,launch.profile,join(launch.profile,'Default')]){
   const entry=await lstat(folder);
   requireValue(entry.isDirectory()&&entry.uid===uid&&(entry.mode&0o077)===0,'profile');
  }
 }
 const context=await chromium.launchPersistentContext(launch.profile,launch.options);
 try{
  const page=context.pages()[0]??await context.newPage();
  return {context,close:async()=>context.close(),read:async identity=>{
   const result=await readPanel(page,identity);
   if(!Array.isArray(result.rows)||!result.rows.length||!Number.isSafeInteger(result.observedAt))throw new ReportError('invalid-report');
   return {rows:result.rows,observedAt:result.observedAt};
  }};
 }catch(error){
  await context.close();
  throw error;
 }
}

if(process.argv[1]&&import.meta.url===pathToFileURL(process.argv[1]).href){
 process.umask(0o077);
 main().catch(error=>{
  console.error(error instanceof WorkerError||error instanceof ReportError?error.message:'runtime');
  process.exitCode=1;
 });
}
