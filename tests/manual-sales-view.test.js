import test from 'node:test';
import assert from 'node:assert/strict';
import {distributeManualSales,manualSalesTotals,manualSalesView,salesWithManualDetail} from '../public/manual-sales-view.js';
import {salesPeriodMetrics} from '../public/sales-period-metrics.js';
import {money} from '../public/ui.js';
import {analysisResult,analysisShell} from '../public/report-view.js';

const november={from:'2026-11-01',to:'2026-11-30'};
function workspace(view,role='client'){
 return {company:1,view,user:{role},data:{
  company:{id:1,name:'VİZYONA',hasLogo:true},
  workspaceAccess:{storeRole:role==='admin'?null:'accounting_logistics',pages:{[view]:'shown'},grants:{[view]:{view:true}}}
 }};
}

test('Vizyona Kasım manuel tutarı yalnız tam tarih aralığında ve erişilebilir satış ekranında gösterilir',()=>{
 const state=workspace('overviewSales','admin');
 assert.deepEqual(manualSalesTotals(state,november),{turnover:925454910,deductions:101297670,open:true,afterCancellations:824157240});
 for(const range of [{...november,to:'2026-11-29'},{...november,from:'2026-10-01'},{from:'2026-12-01',to:'2026-12-31'}]){
  assert.equal(salesWithManualDetail(state,range,'Canlı rapor'),'Canlı rapor');
 }
 state.company=state.data.company.id=9;
 assert.equal(manualSalesView(state,november),'');
 state.company=state.data.company.id=1;
 state.data.company.name='Fiesta Ankastre';
 assert.equal(manualSalesView(state,november),'');
 state.data.company.name='VİZYONA';
 state.user.role='client';
 assert.equal(manualSalesTotals(state,november),null);
 assert.equal(salesWithManualDetail(state,november,'Canlı rapor'),'Canlı rapor');
 assert.equal(manualSalesView(state,november),'');
});

test('Vizyona.com ayrıldıktan sonra kuruş farkı oluşmaz ve kanal filtresi aynı dağılımı kullanır',()=>{
 const state=workspace('analytics','admin');
 const total=925454910-4399000;
 assert.equal(distributeManualSales(total).reduce((a,b)=>a+b),total);
 assert.equal(distributeManualSales(101297670).reduce((a,b)=>a+b),101297670);
 const full=manualSalesView(state,november);
 assert.match(full,/data-manual-sales-active/);
 assert.doesNotMatch(full,/Manuel görünüm|<summary>/);
 assert.match(full,/İptal\/iade sonrası ciro<\/span><strong>[^<]*8\.241\.572,40/);
 assert.match(full,/manual-website-mark.*Vizyona\.com/);
 assert.equal((full.match(/<tr><th scope="row">/g)||[]).length,7);
 assert.match(full,/data-manual-sales-form/);
 const filtered=manualSalesView(state,{...november,channel:'Hepsiburada'});
 const channelNet=distributeManualSales(total)[0]-distributeManualSales(101297670)[0];
 assert(filtered.includes(`<span>İptal/iade sonrası ciro</span><strong>${money(channelNet)}</strong>`));
 assert(filtered.includes(`<td>${money(channelNet)}</td></tr>`));
 assert.equal((filtered.match(/<tr><th scope="row">/g)||[]).length,1);
 assert.doesNotMatch(filtered,/Vizyona\.com|Koçtaş/);
 assert.match(manualSalesView(workspace('analytics','admin'),november),/data-manual-sales-form/);
});

test('Dönem kutusu yalnız Kasım için manuel ciro ve birleşik iade iptal kullanır',()=>{
 const state=workspace('overview','admin');
 const html=salesPeriodMetrics({
  month:{from:'2026-12-01',to:'2026-12-31',turnoverCents:220000,orders:5},
  previousMonth:{...november,turnoverCents:120000,orders:4}
 },state);
 assert.match(html,/2\.200,00/);
 assert.doesNotMatch(html,/Manuel görünüm/);
 assert.match(html,/9\.254\.549,10/);
 assert.match(html,/1\.012\.976,70/);
 assert.doesNotMatch(html,/1\.200,00/);
});

test('Analiz Kasım tutarlarını kendi kartlarında ve pazaryeri tablosunda gösterir',()=>{
 const report={...november,channel:'all',totals:{turnoverCents:100000,orders:4},notes:[],series:[],products:[]};
 for(const role of ['admin','client']){
  const state=workspace('analytics',role);
  state.data.channels=[];
  assert.doesNotMatch(analysisShell(state),/data-manual-analysis/);
  if(role==='client'){
   const html=analysisResult({...report,vizyonaClient:true,turnoverDisplayBasis:'after_cancellations',hideMarketplaceSalesCancellations:true},[],state);
   assert.match(html,/Toplam Ciro[\s\S]*1\.000,00/);
   assert.doesNotMatch(html,/9\.254\.549,10|İade|İptal|Vizyona\.com/);
   continue;
  }
  const html=analysisResult(report,[],state);
  assert.match(html,/analysis-metrics[\s\S]*9\.254\.549,10[\s\S]*8\.241\.572,40/);
  assert.match(html,/İade \/ iptal[\s\S]*1\.012\.976,70/);
  assert.match(html,/Pazaryeri satışları[\s\S]*Vizyona\.com/);
  assert.doesNotMatch(html,/Manuel görünüm|data-manual-sales-form|data-manual-sales-active/);
  const december=analysisResult({...report,from:'2026-12-01',to:'2026-12-31'},[],state);
  assert.doesNotMatch(december,/8\.241\.572,40|Vizyona\.com/);
  state.company=state.data.company.id=9;
  assert.doesNotMatch(analysisResult(report,[],state),/8\.241\.572,40|Vizyona\.com/);
 }
});
