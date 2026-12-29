import test from 'node:test';
import assert from 'node:assert/strict';
import {canReadVizyonaWeb,webOrdersTable} from '../public/vizyona-web-orders.js';

const state={
 company:1,user:{role:'client',companyId:1},
 data:{company:{id:1,name:'VİZYONA'},workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}
};
const data={configured:true,checkedAt:1798533900,rows:[
 {orderNo:'A<42>',date:'2026-12-29',totalCents:125020,status:'approved',items:[{sku:'S&1',name:'<script>test</script>',quantity:2}]},
 {orderNo:'B',date:'2026-12-28',totalCents:null,status:'pending',items:[]},
 {orderNo:'C',date:'2026-12-27',totalCents:0,status:'unknown',items:[]}
]};

test('web order access follows selected store, membership and order visibility',()=>{
 assert.ok(canReadVizyonaWeb(state));
 assert.ok(canReadVizyonaWeb({...state,user:{role:'admin'}}));
 for(const override of [{company:4},{demo:true},{user:{role:'client',companyId:2}},{user:{role:'other'}},
  {data:{...state.data,publicDemo:true}},{data:{...state.data,workspaceAccess:{pages:{orders:'hidden'}}}},
  {data:{...state.data,company:{id:1,name:'Other'}}}])assert.equal(canReadVizyonaWeb({...state,...override}),false);
});
test('web order data stays read only and escapes text, suppresses amounts and keeps unknown statuses',()=>{
 const table=webOrdersTable(data,true);
 for(const text of ['A&lt;42&gt;','S&amp;1','&lt;script&gt;','2 adet','Onaylandı','Onay bekliyor','Doğrulanamadı','1.250,20'])assert.ok(table.includes(text),text);
 assert.doesNotMatch(table,/<script>|<button|<input|<form/);
 assert.doesNotMatch(webOrdersTable(data,false),/Sipariş tutarı|1\.250|₺/);
});
test('unconfigured, unverified and empty web feeds never manufacture order data',()=>{
 assert.match(webOrdersTable({...data,configured:false},true),/XML bağlantısı kurulmadı/);
 assert.match(webOrdersTable({...data,checkedAt:null},true),/doğrulanamadı/);
 assert.match(webOrdersTable({...data,rows:[]},true,data.checkedAt),/Aktarılmış web siparişi/);
 for(const override of [{configured:false},{checkedAt:null},{rows:[]}])assert.doesNotMatch(webOrdersTable({...data,...override},true),/A&lt;42|1\.250|₺|<table/);
});
test('waiting and unavailable sources cannot imply a verified empty order list',()=>{
 const source={...data,checkedAt:0};
 const waiting=webOrdersTable({...source,sourceState:'waiting'},true);
 assert.match(waiting,/Henüz aktarılmış web siparişi yok/);
 assert.doesNotMatch(waiting,/<table|₺|bulunamadı/);
 assert.match(webOrdersTable({...source,sourceState:'unavailable'},true),/ulaşılamıyor/);
 assert.match(webOrdersTable({...data,rows:[]},true,data.checkedAt+7201),/Güncel XML aktarımı doğrulanamadı/);
});
test('failed refresh and age over two hours label the previous snapshot without losing rows',()=>{
 for(const [source,age] of [[data,7201],[{...data,sourceState:'unavailable'},1]]){
  const table=webOrdersTable(source,true,data.checkedAt+age);
  assert.match(table,/Son doğrulanan kayıtlar/);
  assert.match(table,/Sipariş durumu/);
  assert.match(table,/A&lt;42&gt;/);
 }
 assert.doesNotMatch(webOrdersTable(data,true,data.checkedAt+7200),/Son doğrulanan kayıtlar/);
});
