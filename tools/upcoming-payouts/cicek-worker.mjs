import {readFile,lstat,writeFile,rename} from 'node:fs/promises';
import {pathToFileURL} from 'node:url';
import {parseReport} from './cicek-report.mjs';

const origin='https://seller.ciceksepeti.com';
const report=origin+'/finansal-bilgiler/hakedis-raporlari';
const api='https://seller-web.ciceksepeti.com/order/api/v1/';
const day=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Istanbul'}).format(new Date());
class Failure extends Error {}
function ensure(value,error){if(!value)throw new Failure(error);}
export function verifyBranch(branch,id){
 ensure(branch?.isActive===true&&branch.isBlocked===false&&Number.isSafeInteger(branch.id)&&String(branch.id)===id,'seller');
}
export function validateReport({headers,rows,empty},data,today){
 ensure(data?.hasNextPage===false&&Array.isArray(data.allowance)&&rows.length===data.allowance.length,'incomplete');
 if(!rows.length)ensure(empty&&data.totalOrderCount===0&&/^0(?:[,.]00)?$/.test(String(data.totalAllowance)),'missing');
 else ensure(!empty&&Number.isSafeInteger(data.totalOrderCount)&&data.totalOrderCount>0,'missing');
 return parseReport({headers,rows,today});
}
export async function readReport(page,id){
 const waitFor=path=>page.waitForResponse(r=>r.url().split('?')[0]===api+path&&r.status()===200,{timeout:35000});
 const [account]=await Promise.all([waitFor('accounts'),page.goto(report,{waitUntil:'domcontentloaded',timeout:30000})]);
 verifyBranch((await account.json()).branch,id);
 await page.waitForFunction(()=>[...document.querySelectorAll('button')].some(e=>e.innerText.trim()==='Hak Ediş Raporu'&&e.getClientRects().length&&!e.disabled));
 ensure(page.url().split('?')[0]===report,'seller');
 const [response]=await Promise.all([waitFor('reports/allowance'),page.evaluate(()=>[...document.querySelectorAll('button')].find(e=>e.innerText.trim()==='Hak Ediş Raporu'&&e.getClientRects().length).click())]);
 const data=await response.json();
 const query=new URL(response.url()).searchParams,today=day();
 ensure(query.get('Page')==='1'&&query.get('dateType')==='2'&&query.get('endDate')===today.replaceAll('-','/')&&query.get('startDate')<query.get('endDate')&&/^\d{4}\/\d{2}\/\d{2}$/.test(query.get('startDate')),'period');
 ensure(Array.isArray(data.allowance)&&!data.hasNextPage,'incomplete');
 await page.waitForFunction(n=>[...document.querySelectorAll('table')].some(t=>t.innerText.includes('Planlanan Ödeme Tarihi')&&t.querySelectorAll('tbody tr').length===n&&(n||document.body.innerText.includes('Sonuç bulunamadı'))),data.allowance.length);
 const table=await page.evaluate(()=>{
  const tables=[...document.querySelectorAll('table')].filter(t=>t.getClientRects().length&&t.innerText.includes('Planlanan Ödeme Tarihi'));
  if(tables.length!==1)return null;
  const cells=r=>[...r.cells].map(c=>c.innerText.trim());
  return {headers:cells(tables[0].tHead.rows[0]),rows:[...tables[0].querySelectorAll('tbody tr')].map(cells),empty:document.body.innerText.includes('Sonuç bulunamadı')};
 });
 ensure(table&&page.url().split('?')[0]===report,'panel');
 return validateReport(table,data,today);
}
async function main(){
 const {HOME,CREDENTIALS_DIRECTORY,DISPLAY,XAUTHORITY}=process.env;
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
 const file=HOME+'/panel.json';
 const info=await lstat(file);
 ensure(info.isFile()&&info.uid===process.getuid()&&!(info.mode&0o077),'profile');
 const {chromium}=await import('playwright-core');
 const browser=await chromium.launch({headless:false,chromiumSandbox:true,executablePath:'/usr/bin/google-chrome-stable',env:{HOME,DISPLAY,XAUTHORITY,PATH:'/usr/local/bin:/usr/bin:/bin',LANG:'C.UTF-8'}});
 try{
  const ctx=await browser.newContext({locale:'tr-TR',timezoneId:'Europe/Istanbul',storageState:file,acceptDownloads:false});
  const rows=await readReport(await ctx.newPage(),identity);
  if(args[0]==='--check'){console.log('checked',rows.length);return;}
  const receipt=await send({store,identity,connection,observedAt:Math.floor(Date.now()/1000),rows});
  ensure(receipt.accepted===true&&receipt.count===rows.length,'receipt');
  const state=await ctx.storageState();
  state.cookies=state.cookies.filter(c=>/^(?:seller\.)?ciceksepeti\.com$/.test(c.domain.replace(/^\./,'')));
  state.origins=state.origins.filter(o=>o.origin===origin);
  if((await lstat(file)).ino===info.ino){
   const tmp=file+'.'+process.pid;
   await writeFile(tmp,JSON.stringify(state),{mode:0o600,flag:'wx'});
   await rename(tmp,file);
  }
  console.log('received',rows.length);
 }finally{await browser.close();}
}
if(process.argv[1]&&import.meta.url===pathToFileURL(process.argv[1]).href){
 process.umask(0o077);
 main().catch(e=>{console.error(e instanceof Failure?e.message:'report-unavailable');process.exitCode=1;});
}
