import test from 'node:test';
import assert from 'node:assert/strict';
import {calendarToday,shiftCalendarDay} from '../public/calendar-date.js';
import {bindStockInsights,insightSection,stockPlan,stockFigures} from '../public/report-stock-insights.js';

const today=calendarToday(),day=n=>shiftCalendarDay(today,-n);
const state=role=>({view:'analytics',user:{id:7,role,companyId:3},company:3,data:{company:{id:3},
 workspaceAccess:{pages:{inventory:'shown',analytics:'shown'},grants:{inventory:{view:true,viewSales:true,viewMarketplaceStocks:true},analytics:{view:true}}}}});
const report={channel:'all',company:{id:3},to:today};
const data=()=>({company:3,ranges:[[day(14),day(8)],[day(7),day(1)]],asOf:new Date().toISOString(),
 channels:[{channel:'Example',previous:9,recent:15}],excluded:[],products:[
  {sku:'S1',title:'<test>',previous:2,recent:14,stock:4},
  {sku:'S2',title:'Test 2',previous:7,recent:1,stock:null}
 ]});

test('Current all-channel scope requires reporting and stock permissions',()=>{
 for(const role of ['admin','client']){
  const user=state(role);
  assert.match(insightSection(user,report),/data-stock-insights/);
  for(const change of [{company:{id:1}},{channel:'Example'},{to:day(1)}]){
   assert.equal(insightSection(user,{...report,...change}),'');
  }
  for(const change of [{demo:true},{view:'shopify'},{company:2}])assert.equal(insightSection({...user,...change},report),'');
 }
 for(const key of ['view','viewSales','viewMarketplaceStocks']){
  const user=state('client');
  user.data.workspaceAccess.grants.inventory[key]=false;
  assert.equal(insightSection(user,report),'');
 }
 const user=state('client');
 user.data.workspaceAccess.grants.analytics.view=false;
 assert.equal(insightSection(user,report),'');
});

test('Velocity, depletion and replenishment are unit based with no speculative fallback',()=>{
 assert.deepEqual(stockPlan({previous:1,recent:14,stock:4}),{trend:'Hızlanan',speed:2,days:2,needed:24,status:'Kritik'});
 const plan=(stock,recent=7)=>stockPlan({previous:7,recent,stock});
 assert.equal(plan(0).status,'Tükendi');
 assert.equal(plan(7).status,'Kritik');
 assert.equal(plan(8).status,'Takviye');
 assert.equal(plan(14).needed,0);
 assert.equal(plan(12,0).trend,'Yavaşlayan');
 assert.equal(plan(12,0).days,null);
 for(const bad of [null,undefined,-1,0.5,'3'])assert.equal(plan(bad).needed,null);
 assert.throws(()=>plan(5,null));
});

test('Two exact weeks, no financial fields, unknown stocks stay unpriced and partial markets are labelled',()=>{
 const result=data();
 result.excluded=['Missing'];
 const markup=stockFigures(result,3);
 assert.match(markup,/Kritik/);
 assert.match(markup,/İzlenen kanallar/);
 assert.match(markup,/Missing/);
 assert.match(markup,/&lt;test&gt;/);
 assert.doesNotMatch(markup,/Mağaza toplamı|₺|<test>/);
 assert.throws(()=>stockFigures(result,4));
 assert.throws(()=>stockFigures({...result,asOf:'2021-03-04T00:00:00Z'},3));
 assert.throws(()=>stockFigures(result,3,day(1)));
 result.products[0].recent++;
 assert.throws(()=>stockFigures(result,3));
});

test('stock alerts describe only known categories with escaped identifiers',()=>{
 const alerts=['closed','identity','different','idle','unknown'].map(kind=>({kind,sku:'<sku>',channel:'A&B'}));
 const view=stockFigures({...data(),alerts},3);
 assert.match(view,/Stok uyarıları \(4\)/);
 assert.match(view,/&lt;sku&gt;/);
 assert.match(view,/A&amp;B/);
 assert.doesNotMatch(view,/<sku>|unknown/);
});

test('Lazy stock request ignores late data after context change and keeps filters untouched',async()=>{
 const user=state('admin');
 user.reportFilters={from:day(20),to:today,hidden:['Example']};
 const before=structuredClone(user.reportFilters),host={};
 const panel={isConnected:true,open:false,querySelector:()=>host};
 const requests=[];
 let resolve;
 const bind=bindStockInsights({querySelector:()=>panel},user,()=>true,url=>new Promise(done=>{requests.push(url);resolve=done;}));
 bind(report,false);
 assert.deepEqual(requests,[]);
 panel.open=true;
 const pending=panel.ontoggle();
 assert.deepEqual(requests,['/analytics/report?company=3&stockInsights=1']);
 user.contextRevision=2;
 resolve(data());await pending;
 assert.doesNotMatch(host.innerHTML,/Example/);
 assert.deepEqual(user.reportFilters,before);
});

test('Stock signals bypass the cache only for the current store and discard superseded, closed and detached reads',async t=>{
 const originalWindow=globalThis.window,originalObserver=globalThis.MutationObserver;
 let removed,disconnected=false;
 globalThis.window=new EventTarget();
 globalThis.MutationObserver=class{
  constructor(callback){removed=callback;}
  observe(){}
  disconnect(){disconnected=true;}
 };
 t.after(()=>{
  if(originalWindow)globalThis.window=originalWindow;else delete globalThis.window;
  if(originalObserver)globalThis.MutationObserver=originalObserver;else delete globalThis.MutationObserver;
 });
 const changed=async company=>{
  window.dispatchEvent(new CustomEvent('omnigo-inventory-changed',{detail:{company}}));
  await new Promise(resolve=>setTimeout(resolve,110));
 };
 const host={},user=state('client'),requests=[];
 const panel={open:true,isConnected:true,querySelector:()=>host};
 const root={isConnected:true,ownerDocument:{body:{}},querySelector:()=>panel};
 const bind=bindStockInsights(root,user,()=>true,(_url,_method,_body,{signal})=>
  new Promise(resolve=>requests.push({signal,resolve})));
 const finish=async(index,title)=>{
  const result=data();result.products[0].title=title;
  requests[index].resolve(result);await Promise.resolve();
 };
 bind(report,true);await finish(0,'Initial');
 await changed(4);bind(report,true);
 assert.equal(requests.length,1);
 await changed(3);await changed(3);
 assert.equal(requests.length,3);
 assert.equal(requests[1].signal.aborted,true);
 await finish(2,'Updated');await finish(1,'Old');
 assert.match(host.innerHTML,/Updated/);
 assert.doesNotMatch(host.innerHTML,/Old/);
 panel.open=false;await panel.ontoggle();
 await changed(3);
 assert.equal(requests.length,3);
 panel.open=true;void panel.ontoggle();
 panel.open=false;await panel.ontoggle();
 assert.equal(requests[3].signal.aborted,true);
 await finish(3,'Closed');
 assert.doesNotMatch(host.innerHTML,/Closed/);
 panel.open=true;void panel.ontoggle();
 root.isConnected=panel.isConnected=false;removed();
 assert.equal(disconnected,true);
 assert.equal(requests[4].signal.aborted,true);
 assert.equal(panel.ontoggle,null);
 await finish(4,'Removed');await changed(3);
 assert.equal(requests.length,5);
 assert.doesNotMatch(host.innerHTML,/Removed/);
});
