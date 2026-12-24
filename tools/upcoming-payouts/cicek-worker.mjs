import {readFile,lstat,writeFile,rename,unlink} from 'node:fs/promises';
import {randomUUID} from 'node:crypto';
import {pathToFileURL} from 'node:url';
import {parseReport} from './cicek-report.mjs';
import {requestReport,ReportError,checkStatus,loginVisible,panelFailure} from './payout-session.mjs';

const origin='https://seller.ciceksepeti.com';
const report=origin+'/finansal-bilgiler/hakedis-raporlari';
const api='https://seller-web.ciceksepeti.com/order/api/v1/';
const day=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Istanbul'}).format(new Date());
class Failure extends Error {}
function ensure(value,error){if(!value)throw new Failure(error);}
export function verifyBranch(branch,id){
 if(branch?.isActive!==true||branch.isBlocked!==false||!Number.isSafeInteger(branch.id)||String(branch.id)!==id)throw new ReportError('wrong-seller');
}
export function validateReport({headers,rows,empty},data,today){
 ensure(data?.hasNextPage===false&&Array.isArray(data.allowance)&&rows.length===data.allowance.length,'incomplete');
 if(!rows.length)ensure(empty&&data.totalOrderCount===0&&/^0(?:[,.]00)?$/.test(String(data.totalAllowance)),'missing');
 else ensure(!empty&&Number.isSafeInteger(data.totalOrderCount)&&data.totalOrderCount>0,'missing');
 return parseReport({headers,rows,today});
}
export async function readReport(page,id){
 try{return await readVerifiedReport(page,id);}
 catch(error){
  if(error instanceof Failure||error instanceof SyntaxError)throw new ReportError('invalid-report');
  throw await panelFailure(page,error);
 }
}
async function readVerifiedReport(page,id){
 const waitFor=async path=>{
  const response=await page.waitForResponse(r=>r.url().split('?')[0]===api+path&&r.request().method()!=='OPTIONS',{timeout:24000});
  checkStatus(response.status());
  ensure(response.status()===200,'panel');
  return response;
 };
 const goto=async()=>{
  const response=await page.goto(report,{waitUntil:'domcontentloaded',timeout:22000});
  checkStatus(response?.status());
  if(await loginVisible(page))throw new ReportError('seller-login');
  if(page.url().split('?')[0]!==report)throw new ReportError('panel-route');
 };
 const [account]=await Promise.all([waitFor('accounts'),goto()]);
 verifyBranch((await account.json()).branch,id);
 await page.waitForFunction(()=>[...document.querySelectorAll('button')].some(e=>e.innerText.trim()==='Hak Ediş Raporu'&&e.getClientRects().length&&!e.disabled),undefined,{timeout:18000});
 ensure(page.url().split('?')[0]===report,'seller');
 const [response]=await Promise.all([waitFor('reports/allowance'),page.evaluate(()=>[...document.querySelectorAll('button')].find(e=>e.innerText.trim()==='Hak Ediş Raporu'&&e.getClientRects().length).click())]);
 const data=await response.json();
 const query=new URL(response.url()).searchParams,today=day();
 ensure(query.get('Page')==='1'&&query.get('dateType')==='2'&&query.get('endDate')===today.replaceAll('-','/')&&query.get('startDate')<query.get('endDate')&&/^\d{4}\/\d{2}\/\d{2}$/.test(query.get('startDate')),'period');
 ensure(Array.isArray(data.allowance)&&!data.hasNextPage,'incomplete');
 await page.waitForFunction(n=>[...document.querySelectorAll('table')].some(t=>t.innerText.includes('Planlanan Ödeme Tarihi')&&t.querySelectorAll('tbody tr').length===n&&(n||document.body.innerText.includes('Sonuç bulunamadı'))),data.allowance.length,{timeout:18000});
 const table=await page.evaluate(()=>{
  const tables=[...document.querySelectorAll('table')].filter(t=>t.getClientRects().length&&t.innerText.includes('Planlanan Ödeme Tarihi'));
  if(tables.length!==1)return null;
  const cells=r=>[...r.cells].map(c=>c.innerText.trim());
  return {headers:cells(tables[0].tHead.rows[0]),rows:[...tables[0].querySelectorAll('tbody tr')].map(cells),empty:document.body.innerText.includes('Sonuç bulunamadı')};
 });
 ensure(table&&page.url().split('?')[0]===report,'panel');
 try{return validateReport(table,data,today);}catch{throw new ReportError('invalid-report');}
}
async function main(){
 const {HOME,CREDENTIALS_DIRECTORY}=process.env;
 ensure(process.getuid?.()>0&&HOME==='/var/lib/og-rpt-fiesta','runtime');
 const key=(await readFile(CREDENTIALS_DIRECTORY+'/cicek-token','utf8')).trim();
 ensure(/^[a-f0-9]{64}$/.test(key),'config');
 const send=async payload=>{
  const response=await fetch('https://yonetim.omnigoglobal.com/api/cicek-panel-worker',{method:'POST',redirect:'error',headers:{'Content-Type':'application/json','X-Omnigo-Cicek':key},body:JSON.stringify(payload),signal:AbortSignal.timeout(20000)});
  ensure(response.ok,'portal');
  return response.json();
 };
 const {identity,store,connection}=await send({mode:'config'});
 ensure(store==='fiesta'&&typeof identity==='string'&&/^[1-9]\d*$/.test(identity)&&/^direct:\d+$/.test(connection),'scope');
 const args=process.argv.slice(2);
 ensure(!args.length||(args.length===1&&['--config','--check'].includes(args[0])),'arguments');
 if(args[0]==='--config'){console.log('config OK');return;}
 const {rows,observedAt}=await requestReport(HOME,identity);
 ensure(Array.isArray(rows)&&Number.isSafeInteger(observedAt),'report');
 if(args[0]==='--check'){console.log('checked',rows.length);return;}
 const receipt=await send({store,identity,connection,observedAt,rows});
 ensure(receipt.accepted===true&&receipt.count===rows.length,'receipt');
 console.log('received',rows.length);
}
export async function openCicekSession(chromium,HOME){
 const {DISPLAY,XAUTHORITY}=process.env;
 ensure(process.getuid?.()>0&&HOME==='/var/lib/og-rpt-fiesta','runtime');
 if(process.env.OMNIGO_VAULT==='1'){
  const {vaultBrowser}=await import('./vault-browser.mjs');
  const launch=await vaultBrowser(HOME,{headless:false,viewport:null,args:['--window-position=0,0','--window-size=1320,676'],chromiumSandbox:true,executablePath:'/usr/bin/google-chrome-stable',
   locale:'tr-TR',timezoneId:'Europe/Istanbul',acceptDownloads:false});
  const context=await chromium.launchPersistentContext(launch.profile,launch.options);
  try{
   const page=context.pages()[0]??await context.newPage();
   // Open the official page in the tab used for subsequent verified reads.
   try{await page.goto(report,{waitUntil:'domcontentloaded',timeout:22000});}
   catch{if(page.isClosed())throw new ReportError('seller-login');console.error('seller-navigation');}
   let busy=false;
   return {context,close:async()=>context.close(),read:async identity=>{
    ensure(!busy,'busy');
    busy=true;
    try{
     const rows=await readReport(page,identity);
     return {rows,observedAt:Math.floor(Date.now()/1000)};
    }finally{busy=false;}
   }};
  }catch(error){await context.close();throw error;}
 }
 const file=HOME+'/panel.json';
 let info=await lstat(file);
 const checkProfile=current=>{
  ensure(current.isFile()&&current.uid===process.getuid()&&!(current.mode&0o077)
   &&current.dev===info.dev&&current.ino===info.ino,'profile');
 };
 checkProfile(info);
 const browser=await chromium.launch({headless:false,chromiumSandbox:true,executablePath:'/usr/bin/google-chrome-stable',env:{HOME,DISPLAY,XAUTHORITY,PATH:'/usr/local/bin:/usr/bin:/bin',LANG:'C.UTF-8'}});
 try{
  const context=await browser.newContext({locale:'tr-TR',timezoneId:'Europe/Istanbul',storageState:file,acceptDownloads:false});
  const page=await context.newPage();
  let busy=false;
  return {context,close:async()=>browser.close(),read:async identity=>{
   ensure(!busy,'busy');
   busy=true;
   try{
    checkProfile(await lstat(file));
    const rows=await readReport(page,identity);
    const observedAt=Math.floor(Date.now()/1000);
    const state=await context.storageState();
    state.cookies=state.cookies.filter(c=>/^(?:seller\.)?ciceksepeti\.com$/.test(c.domain.replace(/^\./,'')));
    state.origins=state.origins.filter(o=>o.origin===origin);
    const tmp=file+'.'+randomUUID();
    await writeFile(tmp,JSON.stringify(state),{mode:0o600,flag:'wx'});
    try{
     const next=await lstat(tmp);
     checkProfile(await lstat(file));
     await rename(tmp,file);
     info=next;
    }catch(error){
     await unlink(tmp).catch(()=>{});
     throw error;
    }
    return {rows,observedAt};
   }finally{busy=false;}
  }};
 }catch(error){await browser.close();throw error;}
}
if(process.argv[1]&&import.meta.url===pathToFileURL(process.argv[1]).href){
 process.umask(0o077);
 main().catch(e=>{console.error(e instanceof Failure||e instanceof ReportError?e.message:'report-unavailable');process.exitCode=1;});
}
