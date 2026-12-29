import test from 'node:test';
import assert from 'node:assert/strict';
import {calendarToday} from '../public/calendar-date.js';
import {filterWebOrders} from '../public/vizyona-web-orders.js';
import {homeSalesSection,webDailyLabel,webMonthLabel} from '../public/home-daily-orders.js';
const state={company:1,user:{role:'client',companyId:1},data:{company:{id:1,name:'VİZYONA'},workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}};
test('web summary stays separate and never invents zero sales',()=>{
 const data={configured:true,sourceState:'ready',day:'2026-12-29',count:3,totalCents:250000};
 assert.match(webDailyLabel(data,data.day,true),/3 · .*2.500/);
 assert.doesNotMatch(webDailyLabel(data,data.day,false),/2.500/);
 for(const sourceState of ['waiting','unavailable'])assert.doesNotMatch(webDailyLabel({...data,sourceState},data.day,true),/3|2.500/);
 assert.doesNotMatch(webDailyLabel(data,'2026-12-30',true),/3/);
 assert.match(homeSalesSection(state,true,false),/data-web-today/);
 assert.doesNotMatch(homeSalesSection(state,false,true),/data-web-today/);
 assert.doesNotMatch(homeSalesSection({...state,company:2},true,false),/data-web-today/);
});
test('combined website status and product filters',()=>{
 const row={orderNo:'459',date:'2026-12-29T10:00:00+03:00',status:'pending',items:[{sku:'ID56',name:'İndüksiyon'}]};
 for(const term of ['459','29.12.2026','id56','indüksiyon'])assert.deepEqual(filterWebOrders([row],term,'pending'),[row]);
 assert.deepEqual(filterWebOrders([row],'459','approved'),[]);
});
test('web history respects inclusive local order dates and approval',()=>{
 const rows=['2025-02-01','2026-01-01','2026-01-31','2026-02-01'].map(date=>({date:date+'T00:00:00+03:00',items:[],status:'approved'}));
 assert.deepEqual(filterWebOrders(rows,'','approved','2026-01-01','2026-01-31'),rows.slice(1,3));
 assert.deepEqual(filterWebOrders(rows,'','','','2026-01-01'),rows.slice(0,2));
 assert.deepEqual(filterWebOrders(rows,'',''),rows);
});

test('verified website activity zeroes follow the regular day and month format',()=>{
 const day=calendarToday();
 const value={configured:true,sourceState:'waiting',day,count:0,totalCents:0,monthCount:2,monthTotalCents:130000};
 assert.equal(webDailyLabel(value,day,true),'—');
 for(const stamp of [{checkedAt:1},{archivedAt:1}]){
  const data={...value,...stamp};
  assert.match(webDailyLabel(data,day,true),/^0 · .*0,00/);
  assert.equal(webDailyLabel(data,day,false),'0');
  assert.equal(webMonthLabel(data,day,false),'2');
  assert.match(webMonthLabel(data,day,true),/1\.300/);
  assert.equal(webDailyLabel({...data,sourceState:'unavailable'},day,true),'—');
  assert.doesNotMatch(webMonthLabel({...data,sourceState:'unavailable'},day,true),/1\.300/);
 }
});
test('one web row per section leaves the base marketplace totals intact',()=>{
 const day=calendarToday(),channels=[{channel:'n11',orders:2,turnoverCents:11000},{channel:'Vizyona Web',orders:3,turnoverCents:12000}];
 const data={...state.data,homeDay:{date:day,channels,showAmounts:true},homeMonth:{month:day.slice(0,7),channels,showAmounts:true}};
 for(const restricted of [true,false]){
  const markup=homeSalesSection({...state,data},true,restricted);
  assert.equal(markup.match(/data-web-today/g)?.length,1);
  assert.equal(markup.match(/data-web-month/g)?.length,1);
  assert.match(markup,/assets\/vizyona-web\.webp/);
  assert.match(markup,/110,00/);
  assert.doesNotMatch(markup,/230,00|120,00/);
  assert.doesNotMatch(homeSalesSection({...state,data},false,restricted),/data-web-month|data-web-today/);
 }
});
