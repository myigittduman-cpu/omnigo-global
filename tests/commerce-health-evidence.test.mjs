import {test} from 'node:test';
import assert from 'node:assert/strict';
import {existsSync,readFileSync} from 'node:fs';

const temp=existsSync(new URL('repo.js',import.meta.url));
const root=new URL(temp?'../../repo/public/':'../public/',import.meta.url);
const providers=['parasut','paytr','iyzico'];
const checkedAt=1798634000;
const stock={state:'ready',active:495,archived:149,missing:11,held:true,checkedAt};
const pay={state:'ready',count:2,until:'2027-01-31',checkedAt};
const fixture=(parasut=stock,paytr=pay)=>{
 const evidence={parasut,paytr,iyzico:{state:'disabled'}};
 return {items:providers.map(provider=>({provider,evidence:evidence[provider],state:'verified',liveEnabled:true,lastSuccess:1,operation:'invoice'}))};
};

async function load(variant){
 if(!temp)return import(new URL('commerce-health-card.js',root));
 const source=readFileSync(new URL(variant+'.js',import.meta.url),'utf8')
  .replaceAll("from './","from '"+root.href);
 return import('data:text/javascript;base64,'+Buffer.from(source).toString('base64'));
}
for(const variant of temp?['repo','live']:['repo']){
 const mod=await load(variant);
 const split=variant==='repo';
 const cards=report=>split?mod.commerceHealthCards(report,'accounting')+mod.commerceHealthCards(report,'payments'):mod.commerceHealthCard(report);
 const details=report=>split?providers.map(provider=>mod.commerceHealthDetails(report,provider)).join(''):mod.commerceHealthDetails(report);
 test(variant+' preserves the provider layout and manual controls',()=>{
  const report=fixture();
  const html=cards(report);
  for(const token of ['<article','data-commerce-health-manual','data-commerce-health-refresh'])assert.equal(html.split(token).length-1,split?3:1);
  if(split){
   assert.doesNotMatch(mod.commerceHealthCards(report,'payments'),/parasut/);
   assert.doesNotMatch(mod.commerceHealthDetails(report,'parasut'),/PayTR|iyzico/);
   assert.doesNotMatch(mod.commerceHealthDetails(report,'paytr'),/Paraşüt|iyzico/);
   assert.equal(mod.commerceProviderName('parasut'),'Paraşüt');
   assert.equal(mod.commerceProviderName('__proto__'),null);
  }else assert.equal(mod.commerceHealthCard(null),'');
  assert.match(details(report),/satış, tahsilat veya fatura gönderimini doğrulamaz/);
 });
 test(variant+' separates warehouse readback and scheduled payouts from sales, billing and test results',()=>{
  for(const render of [cards,details]){
   const html=render(fixture());
   for(const value of ['Ana depo okundu','495 aktif','149 arşivli','Miktarı doğrulanamayan aktif kart · 11','Pazaryerlerine stok gönderimi kapalı','Resmî hakediş dökümü','Planlı hakediş · 2','31.01.2027','Devre dışı',new Date(checkedAt*1000).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'})])assert.ok(html.includes(value),value);
   assert.doesNotMatch(html,/Test işlemi doğrulandı|Canlı bağlantı|Son başarılı test|1970|Fatura|Test bağlantıları kapalı/);
   const clean=render(fixture({...stock,held:false,missing:0},{...pay,state:'no_records',count:0}));
   assert.match(clean,/Planlı hakediş yok/);
   assert.doesNotMatch(clean,/gönderimi kapalı|Miktarı doğrulanamayan|Planlı hakediş · 2/);
  }
 });
 test(variant+' distinguishes stale, mismatched, unavailable and malformed observations',()=>{
  for(const render of [cards,details]){
   const stale=render(fixture({...stock,state:'stale'},{...pay,state:'stale'}));
   assert.match(stale,/Depo verisi güncel değil/);
   assert.match(stale,/Döküm güncel değil/);
   assert.doesNotMatch(stale,/Ana depo okundu|Planlı hakediş yok|Planlı hakediş · 2/);
   const mismatch=render(fixture({...stock,state:'mismatch',differences:3},{state:'unavailable'}));
   assert.match(mismatch,/Stok kartlarında fark var/);
   assert.match(mismatch,/Farklı kart · 3/);
   assert.match(mismatch,/Döküm doğrulanamadı/);
   for(const missing of [fixture({state:'unavailable'},{state:'unavailable'}),fixture({...stock,active:'<svg onload=x>'},{...pay,until:'2027-02-30'}),fixture({...stock,checkedAt:0},{...pay,count:-1})]){
    const html=render(missing);
    assert.match(html,/Stoklar doğrulanamadı/);
    assert.match(html,/Döküm doğrulanamadı/);
    assert.doesNotMatch(html,/Planlı hakediş yok|Ana depo okundu|Invalid Date|<svg|Test işlemi doğrulandı/);
   }
  }
 });
 test(variant+' retains the existing test workflow without server evidence',()=>{
  const report=fixture();
  for(const item of report.items)delete item.evidence;
  report.items[1].state='failed';
  report.items[2].state='disabled';
  for(const render of [cards,details]){
   const html=render(report);
   for(const text of ['Test işlemi doğrulandı','Son başarılı test','Son test işlemi başarısız','Test bağlantıları kapalı','Fatura'])assert.ok(html.includes(text),text);
   assert.doesNotMatch(html,/Ana depo|Döküm güncel|Planlı hakediş|495 aktif|Devre dışı/);
   assert.doesNotThrow(()=>render({items:[]}));
  }
 });
}
