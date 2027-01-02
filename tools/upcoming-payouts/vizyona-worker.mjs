import {readFile} from 'node:fs/promises';
import {join} from 'node:path';
import {pathToFileURL} from 'node:url';
import {checkStatus,loginVisible,panelFailure,ReportError,requestPortal} from './payout-session.mjs';
import {vaultBrowser} from './vault-browser.mjs';

const portal = 'https://yonetim.omnigoglobal.com/api/vizyona-payout-worker';
const locations = {
  n11:'https://so.n11.com/settlement/futureSettlement',
  koctas:'https://satisortagim.koctas.com.tr/pazaryerisatici/odeme-ve-finans/odemeler/gelecek-odemelerim',
};
const reportErrors = new Map([
  ['Koçtaş gelecek ödemeler ekranı yüklenemedi.','koctas-report-not-ready'],
  ['Koçtaş mağazasını doğrulayın.','wrong-seller'],
  ['Koçtaş net ödeme sütunu bulunamadı.','koctas-report-columns'],
  ['Koçtaş ödeme listesi tamamlanmadı.','koctas-report-incomplete'],
  ['Tarih biçimi değişti.','report-date-format'],
  ['Ödeme tarihi geçersiz.','report-date-invalid'],
  ['Net ödeme tutarı okunamadı.','report-amount-format'],
  ['Net ödeme tutarı geçersiz.','report-amount-invalid'],
  ['Pazaryeri aynı ödeme tarihini birden fazla gösterdi.','report-duplicate-date'],
]);

export async function readPanel(page,provider,identity,scripts) {
  const target = locations[provider];
  const matches = () => {
    const url = new URL(page.url());
    return url.origin+url.pathname===target;
  };
  try {
    const reply = await page.goto(target,{waitUntil:'domcontentloaded',timeout:30000});
    checkStatus(reply?.status());
    if (await loginVisible(page)) throw new ReportError('seller-login');
    if (!matches() || !reply?.ok()) throw new ReportError('panel-route');
    await page.evaluate(scripts);
    const result = await page.evaluate(({provider,identity})=>globalThis.omnigoReadPayouts(provider,identity),{provider,identity});
    if (await loginVisible(page)) throw new ReportError('seller-login');
    if (result?.ok===false) console.warn(reportErrors.get(result.message)??'report-validation');
    if (!matches() || result?.ok!==true || !Array.isArray(result.rows) || result.rows.length>120
        || !Number.isSafeInteger(result.observedAt)) throw new ReportError('invalid-report');
    return {rows:result.rows,observedAt:result.observedAt};
  } catch (error) {
    throw await panelFailure(page,error);
  }
}

export async function synchronize(provider,api,read) {
  if (!Object.hasOwn(locations,provider)) throw new Error('provider');
  const config = await api({mode:'config'});
  if (config?.provider!==provider || typeof config.identity!=='string' || !config.identity.trim()
      || !/^\d+:\d+$/.test(config.connection??'')) throw new Error('scope');
  const {rows,observedAt} = await read(config.identity);
  const receipt = await api({identity:config.identity,connection:config.connection,rows,observedAt});
  const count = rows.filter(row=>row.amountCents>0).length;
  if (receipt?.accepted!==true || receipt.count!==count) throw new Error('receipt');
  return count;
}

async function run() {
  const {HOME,OMNIGO_PAYOUT_PROVIDER:provider,OMNIGO_WORKER_CREDENTIALS:dir} = process.env;
  if (!Object.hasOwn(locations,provider) || HOME!==`/var/lib/og-pay-vizyona-${provider}` || !dir?.startsWith('/run/credentials/')) {
    throw new Error('scope');
  }
  const token = (await readFile(join(dir,'payout-token'),'utf8')).trim();
  if (!/^[a-f0-9]{64}$/.test(token)) throw new Error('credential');
  const api = async payload => {
    const response = await requestPortal(fetch,portal,payload,{method:'POST',redirect:'error',
      headers:{'Content-Type':'application/json','Accept':'application/json','X-Omnigo-Vizyona-Payout':token}});
    if (!response.ok) throw new Error('portal-'+response.status);
    return response.json();
  };
  const scripts = (await Promise.all(['panel-format.js','panel-reader.js'].map(file=>
    readFile(new URL('./browser/'+file,import.meta.url),'utf8')))).join('\n');
  const launch = await vaultBrowser(HOME,{executablePath:'/usr/bin/google-chrome-stable',
    headless:true,locale:'tr-TR',timezoneId:'Europe/Istanbul',chromiumSandbox:true,acceptDownloads:false});
  const {chromium} = await import('playwright-core');
  const context = await chromium.launchPersistentContext(launch.profile,launch.options);
  try {
    const page = context.pages()[0] ?? await context.newPage();
    const count = await synchronize(provider,api,identity=>readPanel(page,provider,identity,scripts));
    console.log(`updated ${provider} ${count}`);
  } finally {
    await context.close();
  }
}

if (process.argv[1] && import.meta.url===pathToFileURL(process.argv[1]).href) {
  process.umask(0o077);
  run().catch(error=>{
    const safe = ['scope','provider','receipt','credential'].includes(error?.message)||/^portal-\d{3}$/.test(error?.message);
    console.error(error instanceof ReportError||safe ? error.message : 'runtime');
    process.exitCode=1;
  });
}
