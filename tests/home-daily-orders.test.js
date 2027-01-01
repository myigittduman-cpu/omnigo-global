import assert from 'node:assert/strict';
import test from 'node:test';
import {bindDailyOrders,dailyClosingReport,dailyOrderFigures,homeSalesSection} from '../public/home-daily-orders.js';
import {bindMonthlyClosing} from '../public/monthly-closing.js';
import {bindAdminClosing} from '../public/admin-month-closing.js';
import {money} from '../public/ui.js';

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
