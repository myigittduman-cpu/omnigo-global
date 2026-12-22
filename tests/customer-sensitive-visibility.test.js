import test from 'node:test';
import assert from 'node:assert/strict';
import {analysisResult} from '../public/report-view.js';
import {reportTables} from '../public/report-export-data.js';
import {inventorySalesDetails} from '../public/inventory-sales-details.js';
import {inventoryStockForm} from '../public/inventory-stock-form.js';
import {salesChart} from '../public/report-chart.js';
import {inventoryPermissionAvailable} from '../public/inventory-permission-model.js';
import {closingResult} from '../public/monthly-closing.js';
import {summarySeries} from '../public/sales-summary-chart.js';
import {overviewTopContent,overviewSectionOptions} from '../public/overview-sections.js';
const totals={turnoverCents:10000,turnoverAverageCents:5000,panelSalesCents:10000,netCents:8500,orders:2,averageCents:4250,cancelCents:1000,returnCents:500};
const report={from:'2026-11-01',to:'2026-11-04',previousFrom:'2026-10-01',previousTo:'2026-10-04',totals,previousTotals:totals,notes:[],products:[],series:[],availableChannels:0,selectedChannels:0,comparisonAvailable:true};
test('Analiz ciroyu iki role, kesinti göstergelerini Omnigo’ya sunar',()=>{
 for(const admin of [false,true]){
  const content=analysisResult({...report,sensitiveVisibility:{cancellations:admin,returns:admin}});
  assert.match(content,/100,00/);
  assert.equal(content.includes('İptal/iade sonrası ciro'),admin);
  assert.equal(content.includes('İade edilen sipariş'),admin);
 }
});
test('Vizyona Aralık raporu ve dışa aktarımı müşteri ve yönetici için aynı görünürlük sınırını kullanır',()=>{
 const december={...report,company:{name:'Vizyona'},from:'2026-12-01',to:'2026-12-04',payments:{items:[]},
  totals:{...totals,salesTurnoverCents:9000,cancelledOrders:1,returnedOrders:1},detailedTurnover:true};
 const manager={...december,sensitiveVisibility:{cancellations:true,returns:true,afterCancellationTurnover:true}};
 const customer={...december,hideMarketplaceSalesCancellations:true,vizyonaClient:true,turnoverDisplayBasis:'after_cancellations',
  totals:{turnoverCents:9000,orders:1,soldUnits:2},previousTotals:{turnoverCents:9000,orders:1},sensitiveVisibility:{cancellations:false,returns:false,afterCancellationTurnover:false}};
 assert.match(analysisResult(manager),/Toplam ciro[\s\S]*İptal tutarı[\s\S]*İade tutarı[\s\S]*İptal\/iade sonrası ciro[\s\S]*₺85,00[\s\S]*Toplam sipariş[\s\S]*İptal edilen sipariş[\s\S]*İade edilen sipariş/);
 assert.match(analysisResult(customer),/Toplam Ciro[\s\S]*₺90,00/);
 assert.doesNotMatch(analysisResult(customer),/₺100,00|₺85,00/);
 assert.deepEqual(reportTables(customer)[0].rows.map(([label,value])=>[label,value]),[['Toplam Ciro (TL)',90],['Sipariş sayısı',1]]);
 assert.equal(summarySeries('amount',customer)[0].label,'Toplam Ciro');
 const closing=closingResult({...customer,fields:['turnoverCents','orders','cancelledOrders','returnCents'],rows:[]});
 assert.match(closing,/Toplam Ciro[\s\S]*₺90,00/);
 assert.doesNotMatch(closing,/iptal|iade/iu);
 assert.doesNotMatch(overviewTopContent({data:{channels:[],workspaceAccess:{vizyonaClient:true},turnoverDisplayBasis:'after_cancellations'}}),/İptal|İade/);
 const logistics={...customer,sensitiveVisibility:{turnover:false}};
 assert.doesNotMatch(JSON.stringify(reportTables(logistics)[0]),/Ciro/);
 assert.doesNotMatch(analysisResult(customer),/iptal|iade/i);
 assert.deepEqual(reportTables(manager)[0].rows.map(([label,value])=>[label,value]),[
  ['Toplam ciro (TL)',100],['İptal tutarı (TL)',10],['İade tutarı (TL)',5],['İptal/iade sonrası ciro (TL)',85],
  ['Toplam sipariş',2],['İptal edilen sipariş',1],['İade edilen sipariş',1],
 ]);
 assert.doesNotMatch(JSON.stringify(reportTables(customer)),/iptal|iade/i);
});
test('Müşteri stok ayrıntısı ve satış formu gizli iade seçeneği üretmez',()=>{
 const item={key:'a'.repeat(64),title:'Örnek ürün',quantity:5,storeSales:2,sensitiveVisibility:{cancellations:false,returns:false},markets:[{provider:'n11',gross:3,net:2,cancelled:1,returned:0}]};
 const content=inventorySalesDetails(item);assert.doesNotMatch(content,/<th>İptal<\/th>|<th>İade<\/th>/);
 assert.doesNotMatch(inventoryStockForm(item,true),/value="store_return"/);
 assert.match(inventoryStockForm({...item,sensitiveVisibility:{cancellations:true,returns:true}},true),/value="store_return"/);
});
test('Satış grafiği günlük ciro serisini ve aynı tutarı gösterir',()=>{
 const series=[{channel:'n11',available:true,days:[{date:'2026-11-01',turnoverCents:10000,netCents:8500,cancelCents:1000,returnCents:500}]}];
 assert.match(salesChart(series),/01\.11\.2026 · ₺100,00/);
 assert.doesNotMatch(salesChart(series),/report-deductions|₺85,00/);
});
test('Stok modeli uyumsuz izinleri ve müşteri operasyon sekmesini sunmaz',()=>{
 assert.equal(inventoryPermissionAvailable('marketplace','editStock'),false);
 assert.equal(inventoryPermissionAvailable('marketplace','recordStoreSale'),false);
 assert.equal(inventoryPermissionAvailable('store','viewMarketplaceStocks'),false);
 assert.equal(inventoryPermissionAvailable('horoz','recordStoreSale'),true);
 assert.equal(Object.hasOwn(overviewSectionOptions({user:{role:'client'}}),'attention'),false);
 assert.equal(Object.hasOwn(overviewSectionOptions({user:{role:'admin'}}),'attention'),true);
});
