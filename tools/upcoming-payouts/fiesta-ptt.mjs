import { readFile, writeFile } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const portal = 'https://yonetim.omnigoglobal.com';
const seller = 'https://merchant.pttavm.com';
const endpoint = '/api/payments/upcoming-panel';
const identity = 'Fiesta Ankastre';
class TaskError extends Error {}

export async function syncFiesta(api, read, checkOnly=false) {
  const config = await api(endpoint);
  const source = config.storeSources?.fiesta?.pttavm;
  if (source?.identity !== identity || typeof source.connection !== 'string' || !source.connection)
    throw new TaskError('connection');
  if ((await read('pttavmIdentity')).ok !== true) throw new TaskError('seller');
  const result = await read('pttavm');
  if (result.ok !== true || !Array.isArray(result.rows) || result.rows.length > 120 ||
      !Number.isSafeInteger(result.observedAt) || Math.abs(Date.now()/1000-result.observedAt)>120)
    throw new TaskError('payments');
  const rows = result.rows.map(({date,amountCents})=>{
    if (!/^\d{4}-\d\d-\d\d$/.test(date) || !Number.isSafeInteger(amountCents)) throw new TaskError('format');
    return {date,amountCents};
  });
  if ((await read('pttavmIdentity')).ok !== true) throw new TaskError('seller');
  if (checkOnly) return {status:"checked",count:rows.length};
  const response = await api(endpoint,{provider:'pttavm',store:'fiesta',identity,
    connection:source.connection,rows,observedAt:result.observedAt});
  if (response.accepted !== true) throw new TaskError('not-accepted');
  return {status:'updated',count:response.count};
}

async function run(directory) {
  const {chromium} = await import('playwright-core');
  const scripts = await Promise.all(['panel-format.js','panel-reader.js'].map(
    file=>readFile(new URL('./browser/'+file,import.meta.url),'utf8')));
  const context = await chromium.launchPersistentContext(join(directory,'profile'),{
    channel:'msedge',headless:true,chromiumSandbox:true,acceptDownloads:false,
    args:['--disable-background-mode','--no-first-run','--no-default-browser-check']
  });
  try {
    const api = async (path,data)=>{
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
    };
    if (process.argv.includes('--health')) {
      const report=await api('/api/admin/connection-health?company=4');
      const item=report.items?.find(row=>Number(row.companyId)===4 && row.channel==='PTT AVM');
      const payout=item?.services?.payouts;
      if (!item?.active || item.healthGrace?.payouts?.issue || payout?.status!=='probe' ||
          payout.readVerified!==true || !(Date.parse(payout.lastSuccessAt)>Date.now()-3600000))
        throw new TaskError('health');
      return {status:'verified',lastSuccessAt:payout.lastSuccessAt,count:payout.count};
    }
    const page=await context.newPage();
    let failed=false;
    const relevant=request=>['xhr','fetch'].includes(request.resourceType()) &&
      /(^|\.)pttavm\.com$/.test(new URL(request.url()).hostname);
    page.on('requestfailed',request=>{if(relevant(request))failed=true;});
    page.on('response',response=>{if(relevant(response.request())&&response.status()>=400)failed=true;});
    const read=async kind=>{
      const url=seller+(kind==='pttavm' ? '/accounting/payoff/future-payments' : '/');
      const res=await page.goto(url,{waitUntil:'domcontentloaded',timeout:30000});
      if (!res?.ok() || new URL(page.url()).origin!==seller) throw new TaskError('seller-login');
      await page.evaluate(scripts.join('\n'));
      const result=await page.evaluate(([reader,name])=>globalThis.omnigoReadPayouts(reader,name),[kind,identity]);
      const current=new URL(page.url());
      if (current.origin+current.pathname!==url) throw new TaskError('seller-login');
      if (failed) throw new TaskError('seller-request');
      return result;
    };
    return await syncFiesta(api,read,process.argv.includes('--check'));
  } finally {
    await context.close();
  }
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href===import.meta.url) {
  const directory=join(process.env.LOCALAPPDATA,'Omnigo','FiestaPtt');
  let result;
  try {
    result=await run(directory);
  } catch (error) {
    result={status:error instanceof TaskError ? error.message : 'unavailable'};
    process.exitCode=1;
  }
  try {
    await writeFile(join(directory,'status.json'),JSON.stringify({...result,checkedAt:new Date().toISOString()}));
  } catch {
    process.exitCode=1;
  }
}
