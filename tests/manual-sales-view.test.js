import test from 'node:test';
import assert from 'node:assert/strict';
import {manualSalesAvailable,manualSalesReport,bindManualSales,manualSalesTotals,manualSalesView,salesWithManualDetail} from '../public/manual-sales-view.js';
import {salesPeriodMetrics} from '../public/sales-period-metrics.js';
import {analysisResult,analysisShell} from '../public/report-view.js';

const november={from:'2026-11-01',to:'2026-11-30'};
function workspace(view,role='client'){
 return {company:1,view,user:{role},data:{
  company:{id:1,name:'VİZYONA',hasLogo:true},
  workspaceAccess:{storeRole:role==='admin'?null:'accounting_logistics',pages:{[view]:'shown'},grants:{[view]:{view:true}}}
 }};
}

test('Kasım raporları her iki rolde de canlı içeriği aynen korur ve manuel form bağlamaz',()=>{
 for(const view of ['overview','overviewSales','analytics','channels']){
  for(const role of ['admin','client']){
   const state=workspace(view,role);
   for(const channel of ['all','Hepsiburada','n11','idefix','PTT AVM','Pazarama','Koçtaş']){
    const range={...november,channel};
    assert.equal(manualSalesAvailable(state,range),false);
    assert.equal(manualSalesTotals(state,range),null);
    assert.equal(manualSalesReport(state,range),null);
    assert.equal(manualSalesView(state,range),'');
    assert.equal(salesWithManualDetail(state,range,'<table>Canlı rapor</table>'),'<table>Canlı rapor</table>');
    bindManualSales({querySelectorAll:()=>assert.fail('Manuel form aranmamalı')},state,range);
   }
  }
 }
});

const totals={turnoverCents:120000,cancelledTurnoverCents:10000,returnCents:2500,orders:4};
function assertLive(html){
 assert.match(html,/1\.200,00/);
 assert.match(html,/100,00/);
 assert.match(html,/25,00/);
 assert.match(html,/1\.075,00/);
 assert.doesNotMatch(html,/data-manual-sales|Vizyona\.com|9\.254\.549,10|8\.241\.572,40/);
}

test('Kasım kartları hem bu ay hem geçen ay konumunda canlı ciro ve ayrı kesintileri gösterir',()=>{
 const state=workspace('overview','admin');
 assertLive(salesPeriodMetrics({month:{...november,...totals}},state));
 const html=salesPeriodMetrics({
  month:{from:'2026-12-01',to:'2026-12-31',turnoverCents:220000,orders:5},
  previousMonth:{...november,...totals}
 },state);
 assert.match(html,/2\.200,00/);
 assertLive(html);
});

test('Kanal filtresi ve güncel tutarlar yönetici analizine doğrudan yansır',()=>{
 const state=workspace('analytics','admin');
 state.data.channels=[];
 const report={...november,channel:'all',totals,notes:[],series:[],products:[]};
 assert.doesNotMatch(analysisShell(state),/data-manual-analysis/);
 assertLive(analysisResult(report,[],state));
 const filtered=analysisResult({...report,channel:'Hepsiburada',totals:{...totals,turnoverCents:200000}},[],state);
 assert.match(filtered,/2\.000,00/);
 assert.match(filtered,/1\.875,00/);
 assert.doesNotMatch(filtered,/1\.200,00|Vizyona\.com|data-manual-sales/);
});

test('Vizyona müşterisi yalnız sunucunun gönderdiği iptal sonrası toplamı görür',()=>{
 const state=workspace('analytics');
 state.data.channels=[];
 const report={...november,channel:'all',totals:{turnoverCents:110000,orders:4},notes:[],series:[],products:[],
  vizyonaClient:true,turnoverDisplayBasis:'after_cancellations',hideMarketplaceSalesCancellations:true};
 const html=analysisResult(report,[],state);
 assert.match(html,/Toplam Ciro[\s\S]*1\.100,00/);
 assert.doesNotMatch(html,/İade|İptal|Vizyona\.com|data-manual-sales/);
});
