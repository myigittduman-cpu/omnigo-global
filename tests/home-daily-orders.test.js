import assert from 'node:assert/strict';
import test from 'node:test';
import {bindDailyOrders,dailyClosingReport,dailyOrderFigures,homeSalesSection} from '../public/home-daily-orders.js';
import {bindMonthlyClosing} from '../public/monthly-closing.js';
import {bindAdminClosing} from '../public/admin-month-closing.js';
import {money} from '../public/ui.js';
import {calendarToday} from '../public/calendar-date.js';

test('unified daily refresh uses the reported set once without manufacturing connected zeroes',()=>{
 const web={channel:'Fiesta Web',orders:2,grossCents:4200};
 const data={unified:true,showAmounts:true,channels:[web,{...web},{channel:'Shopify',orders:1,grossCents:1000}]};
 const html=dailyOrderFigures(data,['Teknosa','n11'],'Fiesta Web');
 assert.match(html,/3 sipariş · ₺52,00/);
 assert.equal(html.match(/data-web-today/g)?.length,1);
 assert.doesNotMatch(html,/Teknosa|n11|dahil değildir/);
 assert.match(html,/Fiestaankastre Web/);
 assert.match(dailyOrderFigures({...data,partial:true}),/Kısmi aktarım/);
 assert.match(dailyOrderFigures({...data,channels:[web,{...web,grossCents:5000}]}),/Kısmi aktarım · 2 sipariş · —/);
 assert.match(dailyOrderFigures({...data,channels:[{...web,orders:null,grossCents:null}]}),/— sipariş · —/);
 assert.doesNotMatch(dailyOrderFigures({...data,channels:[]}),/0 sipariş/);
 assert.doesNotMatch(dailyOrderFigures({...data,showAmounts:false}),/₺|data-web-today/);
});

test('unified home snapshot and refresh agree for customers and admins, with order links scoped separately',()=>{
 const date=calendarToday(),month=date.slice(0,7);
 const channels=[{channel:'Vizyona Web',orders:1,turnoverCents:5050},{channel:'n11',orders:2,turnoverCents:9900}];
 for(const role of ['admin','client']){
  const state=clientWorkspace();
  state.user.role=role;
  state.data.company.name='VİZYONA';
  state.data.workspaceAccess.pages.orders='shown';
  state.data.workspaceAccess.grants.orders={view:true};
  state.data.homeDay={unified:true,date,channels,showAmounts:true};
  state.data.homeMonth={unified:true,month,channels,showAmounts:true,partial:true};
  const html=homeSalesSection(state,true,role==='client');
  assert.match(html,/3 sipariş · ₺149,50/);
  assert.match(html,/data-default="₺149,50"/);
  assert.match(html,/Bilinen ciro/);
  for(const marker of ['data-web-month','data-web-today','data-daily-orders'])assert.equal(html.split(marker).length,2);
  assert.doesNotMatch(html,/dahil değildir|Siparişler yükleniyor/);
  state.data.sensitiveVisibility={turnover:false};
  const restricted=homeSalesSection(state,false,true);
  assert.match(restricted,/3 sipariş/);
  assert.doesNotMatch(restricted,/₺|data-web-month|data-web-today|data-daily-orders/);
 }
});

test('daily orders preserve unknown amounts and fill connected channels with zero recorded orders',()=>{
 const rows=[{channel:'n11',orders:2,grossCents:12549},{channel:'Trendyol',orders:1,grossCents:null}];
 const html=dailyOrderFigures({channels:rows,showAmounts:true},['n11','Trendyol','PTT AVM','Shopify']);
 assert(html.includes('<strong>3 sipariş · —</strong>'));
 assert(html.includes('2 · '+money(12549)));assert(html.includes('PTT AVM <b>0 · '+money(0)));
 assert(html.includes('<span data-daily-sales="positive">n11 <b>2'));
 assert(html.includes('<span data-daily-sales="zero">PTT AVM <b>0'));
 assert(html.includes('<span data-daily-sales="positive">Trendyol <b>1 · —'));
 assert(!html.includes('Shopify'));assert.equal(html.split('n11').length,2);
 assert(!dailyOrderFigures({channels:rows,showAmounts:false}).includes('₺'));
 const empty=dailyOrderFigures({channels:[],showAmounts:true});
 assert(empty.includes('<strong>0 sipariş · '+money(0)+'</strong>'));
});

test('daily polling uses one role-scoped source and preserves a newer dashboard snapshot',async t=>{
 const controller=new AbortController(),calls=[];
 const original=globalThis.document;
 globalThis.document=new EventTarget();
 t.after(()=>{controller.abort();if(original===undefined)delete globalThis.document;else globalThis.document=original;});
 t.mock.timers.enable({apis:['Date'],now:new Date('2027-01-02T09:30:00Z')});
 const date=calendarToday();
 const receipt={date,unified:true,showAmounts:true,channels:[{channel:'Shopify',orders:3,grossCents:7050}]};
 t.mock.method(globalThis,'fetch',async url=>{calls.push(url);return Response.json(receipt);});
 for(const role of ['client','admin']){
  const state=clientWorkspace();
  state.user.role=role;
  state.data.homeDay={date,unified:true,showAmounts:true,channels:[{channel:'Shopify',orders:1,turnoverCents:4000}]};
  const output={innerHTML:'initial'};
  const holder={isConnected:true,closest:()=>null,querySelector:key=>key==='[data-daily-orders]'?output:null};
  const refresh=bindDailyOrders(holder,state,controller.signal,()=>{});
  await refresh();
  assert.equal(output.innerHTML,'initial');
  t.mock.timers.tick(61000);
  await refresh();
  assert.match(output.innerHTML,/3 sipariş · ₺70,50/);
  state.data.homeDay={...state.data.homeDay,channels:[{channel:'Shopify',orders:4,turnoverCents:8150}]};
  await refresh();
  assert.match(output.innerHTML,/4 sipariş · ₺81,50/);
 }
 assert.deepEqual(calls,['/api/orders?company=1&view=daily','/api/admin/orders?company=1&view=daily']);
});

function clientWorkspace(){
 return {company:1,user:{role:'client',companyId:1},data:{company:{id:1},workspaceAccess:{
  vizyonaClient:true,overviewSections:['summary'],pages:{overview:'shown'},grants:{overview:{view:true}}
 }}};
}

test('daily closing opens the customer report for authorized Vizyona accounts and retains the administrator report',()=>{
 const client=clientWorkspace();
 for(const withOrders of [true,false]){
  const html=homeSalesSection(client,withOrders,true);
  assert.equal(html.match(/data-month-close/g)?.length,1);
  assert.equal(html.includes('data-nav="orders"'),withOrders);
 }
 const customer=dailyClosingReport(client);
 assert.equal(customer.bind,bindMonthlyClosing);
 assert.match(customer.shell(),/data-closing-form/);
 assert.doesNotMatch(customer.shell(),/data-admin-closing|data-close-share|data-close-add/);
 const admin={...client,user:{role:'admin'}};
 assert.match(homeSalesSection(admin,true,false),/data-month-close/);
 assert.equal(dailyClosingReport(admin).bind,bindAdminClosing);
 assert.match(dailyClosingReport(admin).shell(),/data-admin-closing/);
});

test('customer shortcut enforces store membership, current permissions and demo restrictions',()=>{
 for(const restrict of [
  s=>s.data.workspaceAccess.vizyonaClient=false,s=>s.company=2,s=>s.user.companyId=2,s=>s.data.company.id=2,
  s=>s.data.workspaceAccess.overviewSections=['sales'],s=>s.data.workspaceAccess.pages.overview='hidden',
  s=>s.data.workspaceAccess.grants.overview.view=false,s=>s.user.websiteOnly=true,s=>s.data.publicDemo=true,s=>s.demo=true
 ]){
  const state=clientWorkspace();
  restrict(state);
  assert.equal(dailyClosingReport(state),null);
  assert.doesNotMatch(homeSalesSection(state,true,true),/data-month-close/);
 }
});

test('daily button checks the active workspace again at click time',t=>{
 const state=clientWorkspace(),calls=[],controller=new AbortController();
 const original=globalThis.document;
 globalThis.document=new EventTarget();
 t.after(()=>{controller.abort();if(original===undefined)delete globalThis.document;else globalThis.document=original;});
 let click;
 const holder={addEventListener:(name,fn)=>{if(name==='click')click=()=>fn({target:{closest:s=>s==='[data-month-close]'}});}};
 bindDailyOrders(holder,state,controller.signal,(...args)=>calls.push(args));
 click();
 state.data.workspaceAccess.grants.overview.view=false;
 click();
 assert.deepEqual(calls,[['overview',{position:{section:'closing'}}]]);
});
