import test from 'node:test';
import assert from 'node:assert/strict';
import {filterWebOrders} from '../public/vizyona-web-orders.js';
import {homeSalesSection,webDailyLabel} from '../public/home-daily-orders.js';
const state={company:1,user:{role:'client',companyId:1},data:{company:{id:1,name:'VİZYONA'},workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}};
test('web summary stays separate and never invents zero sales',()=>{
 const data={configured:true,sourceState:'ready',day:'2026-12-29',count:3,totalCents:250000};
 assert.match(webDailyLabel(data,data.day,true),/3 sipariş.*2.500/);
 assert.doesNotMatch(webDailyLabel(data,data.day,false),/2.500/);
 for(const sourceState of ['waiting','unavailable'])assert.doesNotMatch(webDailyLabel({...data,sourceState},data.day,true),/3 sipariş|2.500/);
 assert.doesNotMatch(webDailyLabel(data,'2026-12-30',true),/3 sipariş/);
 assert.match(homeSalesSection(state,true,false),/data-web-today/);
 assert.doesNotMatch(homeSalesSection(state,false,true),/data-web-today/);
 assert.doesNotMatch(homeSalesSection({...state,company:2},true,false),/data-web-today/);
});
test('combined website status and product filters',()=>{
 const row={orderNo:'459',date:'2026-12-29T10:00:00+03:00',status:'pending',items:[{sku:'ID56',name:'İndüksiyon'}]};
 for(const term of ['459','29.12.2026','id56','indüksiyon'])assert.deepEqual(filterWebOrders([row],term,'pending'),[row]);
 assert.deepEqual(filterWebOrders([row],'459','approved'),[]);
});
