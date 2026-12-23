import test from 'node:test';
import assert from 'node:assert/strict';
import {analysisResult,dailyManagerAllowed,dailyManagerFigures,managerRange} from '../public/report-view.js';
import {managerComparison} from '../public/reporting.js';

const workspace=()=>({view:'analytics',user:{id:24,role:'admin'},company:4,data:{company:{id:4,name:'Test A'}},
 reportFilters:{from:'2025-01-01',to:'2025-01-31',channel:'n11',hidden:['Example']},draft:'unsaved'});
function example(range=managerRange()){
 const channel=(name,before,after)=>({channel:name,available:true,days:[
  {date:range.from,orders:2,turnoverCents:before,partial:false},
  {date:range.to,orders:1,turnoverCents:after,partial:false},
 ]});
 return {...range,company:{id:4},selectedChannels:2,products:[],notes:[],totals:{},
  series:[channel('Hepsiburada',10000,5000),channel('n11',0,1000)]};
}

test('Istanbul full days cross month/year boundaries, with per-channel and store change',({mock})=>{
 mock.timers.enable({apis:['Date'],now:new Date('2026-12-31T21:30:00Z')});
 assert.deepEqual(managerRange(),{from:'2026-12-30',to:'2026-12-31',channel:'all'});
 assert.equal(managerRange('2024-03-01').to,'2024-02-29');
 const state=workspace(),report=example(),html=dailyManagerFigures(state,report);
 assert.match(html,/Mağaza toplamı/);
 assert.match(html,/30 Aralık 2026/);
 assert.match(html,/31 Aralık 2026/);
 assert.match(html,/-40%/);
 assert.equal(html.match(/Ciro düşüşü/g).length,2);
 assert.match(html,/yüzde hesaplanmaz/);
 assert.match(analysisResult(report,[],state),/data-manager-summary/);
});

test('Unknown and partial days never become zero sales or generate a decrease',()=>{
 for(const mode of ['partial','coverageLimited','missing','unknown','duplicate','unavailable']){
  const report=example(),series=report.series[0],day=series.days[1];
  if(mode==='missing')series.days.pop();
  else if(mode==='duplicate')series.days.push(day);
  else if(mode==='unknown')day.turnoverCents=null;
  else if(mode==='unavailable')series.available=false;
  else day[mode]=true;
  const html=dailyManagerFigures(workspace(),report);
  assert.doesNotMatch(html,/Ciro düşüşü/);
  assert.match(html,/Eksik veya kısmi/);
 }
 const report=example();
 report.selectedChannels++;
 const html=dailyManagerFigures(workspace(),report);
 assert.doesNotMatch(html,/-40%/);
 assert.match(html,/Eksik veya kısmi/);
});

test('Only the current non-demo analytics admin can request a comparison',async()=>{
 for(const override of [{view:'shopify'},{user:{role:'client'}},{demo:true},{data:{company:{id:4},publicDemo:true}},{company:2}]){
  const state={...workspace(),...override};
  assert.equal(dailyManagerAllowed(state),false);
  assert.doesNotMatch(analysisResult(example(),[],state),/data-manager-summary/);
  let calls=0;
  await managerComparison(state,()=>true,()=>null,()=>calls++).update(null);
  assert.equal(calls,0);
 }
 const report=example();
 report.sensitiveVisibility={turnover:false};
 assert.doesNotMatch(dailyManagerFigures(workspace(),report),/Ciro|₺/);
 report.company.id=2;
 assert.equal(dailyManagerFigures(workspace(),report),'');
});

test('Independent range, no mutation or repeated fetches, stale workspace cannot repaint',async()=>{
 for(const change of [{company:1},{user:{id:25,role:'admin'}},{contextRevision:1},{user:{id:24,role:'client'}},{}]){
  const state=workspace(),host={},before=structuredClone(state);
  let finish,url,active=true;
  const comparison=managerComparison(state,()=>active,()=>host,path=>new Promise(resolve=>{finish=resolve;url=path;}));
  const pending=comparison.update(state.reportFilters);
  assert.deepEqual(Object.fromEntries(new URL(url,'https://example.invalid').searchParams),{company:'4',...managerRange()});
  assert.deepEqual(state,before);
  if(!Object.keys(change).length)active=false;
  Object.assign(state,change);finish(example());await pending;
  assert.doesNotMatch(host.innerHTML,/Hepsiburada/);
 }
 const state=workspace(),host={};
 let calls=0;
 const comparison=managerComparison(state,()=>true,()=>host,()=>{calls++;return example();});
 await comparison.update(example());
 assert.equal(calls,0);
 assert.match(host.innerHTML,/Ciro düşüşü/);
 await comparison.update(state.reportFilters);
 assert.equal(calls,0);
 await comparison.update(state.reportFilters,true);
 assert.equal(calls,1);
 assert.deepEqual(state,workspace());
});

test('A late response never replaces a newer complete result',async()=>{
 const state=workspace(),host={};
 let finish;
 const comparison=managerComparison(state,()=>true,()=>host,()=>new Promise(resolve=>{finish=resolve;}));
 const pending=comparison.update(state.reportFilters);
 const updated=example();
 updated.series[0].days[1].turnoverCents=15000;
 await comparison.update(updated);
 finish(example());await pending;
 assert.doesNotMatch(host.innerHTML,/Ciro düşüşü/);
 assert.match(host.innerHTML,/\+60%/);
});

test('Midnight invalidates the old period, a failed request cannot turn into a trend',async({mock})=>{
 mock.timers.enable({apis:['Date'],now:new Date('2026-12-31T20:59:58Z')});
 const state=workspace(),host={},ranges=[];
 const comparison=managerComparison(state,()=>true,()=>host,path=>{
  ranges.push(new URL(path,'https://example.invalid').searchParams.get('to'));
  if(ranges.length===2)throw new Error('private response');
  return example();
 });
 await comparison.update(state.reportFilters);
 assert.match(host.innerHTML,/30 Aralık 2026/);
 mock.timers.tick(3000);
 await comparison.update(state.reportFilters);
 assert.deepEqual(ranges,['2026-12-30','2026-12-31']);
 assert.doesNotMatch(host.innerHTML,/Ciro düşüşü|private response|30 Aralık/);
 assert.match(host.innerHTML,/alınamadı/);
});
