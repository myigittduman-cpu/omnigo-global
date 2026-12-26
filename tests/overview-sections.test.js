import test from 'node:test';
import assert from 'node:assert/strict';
import {overviewSections,overviewTopResult} from '../public/overview-sections.js';
import {content} from '../public/views.js';
import {analysisShell} from '../public/report-view.js';
import {readFileSync} from 'node:fs';
import {directoryPageNumbers,accountDirectoryPagination} from '../public/account-directory-pagination.js';
import {salesProductImage} from '../public/top-products.js';
import {canDeletePayment} from '../public/payment-delete.js';
test('Genel bakış aynı mağazada seçilen sekmeyi korur; yeni mağaza özete döner',()=>{
 const state={company:1,overviewSections:{company:1,tab:'sales'},data:{channels:[]}};
 const result=overviewSections(state,{summary:'ÖZET-İÇERİK',sales:'SATIŞ-İÇERİK'});
 assert.match(result,/data-overview-tab="sales" aria-selected="true"/);assert.match(result,/id="overview-panel-summary"[^>]*hidden/);
 assert.match(overviewSections({...state,company:2},{summary:'Özet',sales:'Satış'}),/data-overview-tab="summary" aria-selected="true"/);
});
test('Numaralı sayfalama uzun listede sınırlıdır ve ilk/son sayfayı korur',()=>{
 assert.deepEqual(directoryPageNumbers(1,1),[1]);assert.deepEqual(directoryPageNumbers(2,3),[1,2,3]);assert.deepEqual(directoryPageNumbers(50,100),[1,null,49,50,51,null,100]);
 assert.match(accountDirectoryPagination({page:2,pageCount:3,total:7}),/data-directory-goto="2"[^>]*aria-current="page" disabled/);
});
test('TOP 10 ürün görselini ve toplu miktarı aynı ürün üzerinde korur',()=>{
 const url='/api/sales/product-image?company=1&productKey='+'a'.repeat(64)+'&v='+'b'.repeat(48);
 const data={notes:[],products:[{sku:'A',title:'Ürün A',channel:'n11',netQuantity:2,netCents:100,imageUrl:url},{sku:'A',title:'Ürün A',channel:'Hepsiburada',netQuantity:3,netCents:150}]};
 const view=overviewTopResult(data);assert.match(view,/n11, Hepsiburada/);assert.match(view,/>5<\/td>/);assert.match(view,/product-image\?company=1/);
 assert.equal(salesProductImage('https://evil.test'+url),'');assert.equal(salesProductImage('/api/sales/product-image?company=1&productKey=other&v=other'),'');assert.equal(salesProductImage(url),url);
});
test('Müşteride ve otomatik arşiv kaydında silme düğmesi yoktur',()=>{
 assert.equal(canDeletePayment({id:4},{user:{role:'client'}}),false);assert.equal(canDeletePayment({id:4,integration:'n11'},{user:{role:'admin'}}),false);assert.equal(canDeletePayment({id:4},{user:{role:'admin'}}),true);
});

test('Satış haritası iki rolde de yalnız Analiz ve Raporlar görünümünde yer alır',()=>{
 assert.doesNotMatch(readFileSync(new URL('../public/app.js',import.meta.url),'utf8'),/overviewMapShell|data-overview-sales-map/);
 for(const role of ['admin','client']){
  const permitted={overview:{view:true},overviewSales:{view:true},payments:{view:true}};
  const pages=Object.fromEntries(Object.keys(permitted).map(page=>[page,'shown']));
  const state={company:1,view:'overview',month:'2026-12',user:{role},data:{
   channels:[],sales:[],payments:[],summary:{},workspaceAccess:{pages,grants:permitted},upcoming:{today:'2026-12-18',periodItems:[]},
  }};
  const layout=content(state);
  assert.match(layout,/Bu Ay Beklenen Hakediş/);
  assert.doesNotMatch(layout,/data-overview-marketplace-status|Yaklaşan ödemeler|Günlük satış/);
  assert.match(layout,/overview-section-tabs/);
  assert.doesNotMatch(layout,/data-sales-map-root|data-overview-sales-map/);
  const analytics={...state,view:'analytics'};
  const initial=analysisShell(analytics);
  assert.match(initial,/analysis-view-controls[\s\S]*analysis-period[\s\S]*analysis-view-picker/);
  assert.match(initial,/data-analysis-view="map" aria-pressed="true"/);
  assert.match(initial,/data-sales-map-root\s*>/);
  assert.match(initial,/class="report-result" aria-live="polite" hidden/);
  analytics.reportFilters.viewMode='summary';
  analytics.reportFilters.channel='n11';
  const updated=analysisShell(analytics);
  assert.match(updated,/data-analysis-view="summary" aria-pressed="true"/);
  assert.match(updated,/data-sales-map-root hidden/);
 }
});

test('İş Ortağım dönem kartlarını yalnız hakediş erişimi olan kullanıcıda gösterir',()=>{
 const state={company:1,view:'overview',month:'2026-12',user:{role:'client'},data:{
  channels:[],sales:[],payments:[],summary:{},
  workspaceAccess:{pages:{overview:'shown',payments:'shown'},grants:{overview:{view:true},payments:{view:true}}},
  upcoming:{today:'2026-12-18',periodItems:[]},
  overviewPaymentPeriods:{
   month:{from:'2026-12-01',to:'2026-12-18',paidCents:4123783},
   previousMonth:{from:'2026-11-01',to:'2026-11-30',paidCents:7448649},
  },
 }};
 const visible=content(state);
 assert.match(visible,/class="sales-period-metrics overview-payment-periods"/);
 assert.match(visible,/Geçen Ay<\/h3>[\s\S]*?Hesaba geçen hakediş<\/dt><dd>₺\u00a074\.486,49/);
 state.data.workspaceAccess.grants.payments.view=false;
 assert.doesNotMatch(content(state),/overview-payment-periods|74\.486,49/);
});

test('Overview starts with three products and keeps ten available without duplicating report columns',()=>{
 const products=Array.from({length:12},(_,i)=>({title:'Model '+i,sku:'SKU-'+i,channel:'n11',netQuantity:12-i,turnoverCents:3000,returnCents:200,cancelledTurnoverCents:100}));
 const data={products,notes:['Kontrol']};
 const summary=overviewTopResult(data,true);
 assert.equal(summary.match(/data-top-extra hidden/g)?.length,7);
 assert.match(summary,/data-overview-top-more aria-expanded="false"/);
 assert.match(summary,/Toplam ciro/);
 assert.match(summary,/Kontrol/);
 assert.doesNotMatch(summary,/İade tutarı|İptal tutarı|SKU-10/);
 assert.doesNotMatch(overviewTopResult({products:products.slice(0,3)},true),/data-overview-top-more/);
 const restricted=overviewTopResult(data,false);
 assert.match(restricted,/İade tutarı/);
 assert.doesNotMatch(restricted,/Analiz ve Raporlar/);
 const limited=overviewTopResult({...data,sensitiveVisibility:{turnover:false,cancellations:false,returns:false}},true);
 assert.doesNotMatch(limited,/Toplam ciro|İade tutarı|İptal tutarı/);
});
