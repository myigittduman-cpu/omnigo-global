import test from 'node:test';
import assert from 'node:assert/strict';
import {monthlySales} from '../public/monthly-sales.js';
import {stats} from '../public/views.js';
import {overviewSalesDistribution} from '../public/balanced-overview.js';
import {analysisResult,syncAnalysisWebSummary} from '../public/report-view.js';
import {salesRangeResult} from '../public/sales-analytics-view.js';
import {summaryBody} from '../public/marketplace-summary.js';
import {reportTables} from '../public/report-export-data.js';
import {displayedTurnoverValue,turnoverDescription,turnoverValue,withSalesPolicyAccess} from '../public/sales-turnover.js';

const month='2027-01',from=month+'-01',to=month+'-31';
const company={id:1,name:'Vizyona'};
const fixture=(role='admin')=>{
 const admin=role==='admin';
 const mode=admin?{closingBreakdown:true}:{vizyonaClient:true,hideMarketplaceSalesCancellations:true,
  workspaceAccess:{vizyonaClient:true},turnoverDisplayBasis:'after_cancellations',
  sensitiveVisibility:{turnover:true,returns:false,cancellations:false,afterCancellationTurnover:false}};
 const values={orders:8,policyGrossCents:125000,policyAdjustmentCents:25000,policyRevenueCents:admin?95000:100000,
  ...(admin?{closingBreakdown:true,panelCancellationCents:5000}:{})};
 const zero=Object.fromEntries(Object.entries(values).map(([key,value])=>[key,value===true?true:0]));
 const sales=[{channel:'n11',month,...values},{channel:'Hepsiburada',month,...zero}];
 const common={company,...mode,salesPolicy:true};
 const data={...common,dateRange:{from,to},channels:sales.map(({channel:name})=>({name,status:'active'})),sales,summary:values};
 const state={user:{role,companyId:admin?null:1},company:1,month,view:'analytics',data};
 const report={...common,from,to,channel:'all',availableChannels:2,selectedChannels:2,generatedAt:'2027-02-01T09:00:00+03:00',
  previousFrom:'2026-12-01',previousTo:'2026-12-31',previousTotals:{orders:3,panelCancellationCents:7500},
  products:[],payments:{items:[]},notes:[],totals:values,
  series:sales.map(row=>({channel:row.channel,available:true,days:[{...row,date:from}],totals:row}))};
 return {state,report};
};
const headers=html=>[...html.matchAll(/<th scope="col">([^<]*)<\/th>/g)].map(m=>m[1]);
const metricLabels=html=>[...html.matchAll(/class="analysis-metric-value"><span>([^<]*)<\/span>/g)].map(m=>m[1]);

for(const role of ['admin','client'])test('Policy sales columns match overview, analytics and downloads for '+role,()=>{
 const {state,report}=fixture(role);
 const before=JSON.stringify({state,report});
 const admin=role==='admin',amount=admin?'₺950,00':'₺1.000,00';
 const labels=['Sipariş adedi','Toplam satış','İade / İptal',...(admin?['Omnigo iptali']:[]),'Ciro'];
 const cells=admin?[8,1250,250,50,950]:[8,1250,250,1000];
 const table=monthlySales(state),analytics=analysisResult(report,[],state);
 assert.deepEqual(headers(table),['Pazaryeri',...labels]);
 assert.deepEqual(metricLabels(analytics),labels);
 assert.deepEqual(headers(analytics),['Pazaryeri',...labels]);
 assert.ok(table.includes('<span>Ciro</span><strong>'+amount));
 assert.ok(analytics.includes('<tfoot>')&&analytics.includes(amount));
 assert.ok(stats(state.data,{payments:false,showDetails:false}).includes(amount));
 assert.ok(overviewSalesDistribution(state).includes(amount));
 assert.equal(displayedTurnoverValue(report.totals),report.totals.policyRevenueCents);
 assert.equal(turnoverValue(report.totals),report.totals.policyRevenueCents);
 const sheets=reportTables(report);
 const [summary,markets,days]=sheets;
 assert.deepEqual(summary.rows.map(row=>row[1]),cells);
 assert.deepEqual(summary.rows.slice(1).map(row=>row[2]),cells.slice(1).map(()=>null));
 assert.deepEqual(markets.head,['Pazaryeri',...labels.map((label,i)=>i?label+' (TL)':label)]);
 assert.deepEqual(markets.rows,[['n11',...cells],['Hepsiburada',...cells.map(()=>0)],['Toplam',...cells]]);
 assert.deepEqual(days.rows[0].slice(2,-1),cells);
 if(!admin)assert.doesNotMatch(table+analytics+JSON.stringify(sheets),/Omnigo iptali|₺50,00/);
 assert.equal(JSON.stringify({state,report}),before);
});

test('January policy notes match sales details, marketplace periods and exported reports without exposing manager actions',()=>{
 const {report}=fixture('admin');
 const detail=data=>salesRangeResult({...data,available:true,productCount:0,asOf:data.generatedAt},{products:false});
 const notes=data=>reportTables(data).at(-1).rows.map(row=>row[1]).join(' ');
 const period={...report.totals,from,to,available:true,policyRevenueCents:100000};
 const summary=data=>summaryBody({...data,available:true,asOf:report.generatedAt,days:[]},'amount',month,true);
 const manager={...report,totals:period};
 const expected='Omnigo iptalleri cirodan düşülmez. Yalnızca eksik satış tutarı bir kez eklenir.';
 for(const text of [detail(manager),summary({periods:{month:period}}),notes(manager)]){
  assert.ok(text.includes(expected));
  assert.doesNotMatch(text,/Omnigo iptalleri düşülerek/);
 }
 assert.equal(turnoverValue(period),100000);
 const client={...fixture('client').report,hideMarketplaceSalesCancellations:false};
 const clientText='Ciro, toplam satıştan iade ve iptaller düşülerek hesaplanır.';
 for(const text of [detail(client),notes(client),turnoverDescription({...manager,role:'client'})]){
  assert.ok(text.includes(clientText));
  assert.doesNotMatch(text,/Omnigo iptal|eksik satış/);
 }
 assert.doesNotMatch(summary({...client,periods:{month:{...client.totals,from,to,available:true}}}),/Omnigo iptal|eksik satış/);
 const prior='Toplam ciro, toplam satıştan iadeler, müşteri iptalleri ve Omnigo iptalleri düşülerek hesaplanır.';
 assert.equal(turnoverDescription({...period,from:'2026-12-01',to:'2026-12-31'}),prior);
 assert.equal(turnoverDescription({...manager,from:'2026-12-31'}),prior);
 assert.equal(turnoverDescription({...period,salesPolicy:false}),prior);
});

test('Hidden money, restricted projections and stale role markers never reveal operator deductions',()=>{
 const {state,report}=fixture('client');
 state.data.sensitiveVisibility={turnover:false};
 state.data.tableSensitiveVisibility={overviewSales:{turnover:true}};
 const output=withSalesPolicyAccess(report,state);
 assert.deepEqual(headers(monthlySales(state)),['Pazaryeri','Sipariş adedi']);
 assert.deepEqual(metricLabels(analysisResult(report,[],state)),['Sipariş adedi']);
 assert.deepEqual(reportTables(output)[1].head,['Pazaryeri','Sipariş adedi']);
 assert.doesNotMatch(monthlySales(state)+analysisResult(report,[],state)+JSON.stringify(reportTables(output)),/₺|1250|Omnigo iptali/);
 const projected=fixture('client');
 const {report:manager}=fixture('admin');
 const restricted={...projected.report,series:[],totals:{orders:5,policyRevenueCents:22000}};
 assert.deepEqual(metricLabels(analysisResult(restricted)),['Sipariş adedi','Ciro']);
 assert.doesNotMatch(analysisResult(manager,[],projected.state)+JSON.stringify(reportTables(withSalesPolicyAccess(manager,projected.state))),/Omnigo iptali/);
});

test('Missing and unavailable values never become zero, including a mixed comparison period',()=>{
 const {state,report}=fixture('admin');
 state.data.sales[0].policyRevenueCents=null;
 assert.equal(displayedTurnoverValue({...state.data.sales[0],turnoverCents:100}),null);
 assert.match(monthlySales(state),/Bekleniyor/);
 report.series[0].available=false;
 report.totals=null;
 assert.deepEqual(reportTables(report)[1].rows[0],['n11',null,null,null,null,null]);
 assert.doesNotMatch(analysisResult(report),/₺950,00/);
 assert.deepEqual(metricLabels(analysisResult({...report,series:[]})),['Sipariş adedi']);
 for(const old of [{...report,from:'2026-12-31'},{...report,salesPolicy:false}]){
  assert.doesNotMatch(analysisResult(old),/data-policy-markets/);
  assert.equal(reportTables(old)[1].name,'Günlük satışlar');
 }
});

test('The marketplace worksheet renders to both Excel and PDF without sending files',async()=>{
 const {createPdf}=await import('../public/report-pdf.js');
 const {createWorkbook}=await import('../public/report-xlsx.js');
 for(const role of ['admin','client']){
  const {report}=fixture(role),tables=reportTables(report);
  const pdf=await createPdf(report,tables,[null,null],{titleInHeader:true});
  const workbook=await createWorkbook(report,tables);
  assert.equal(await pdf.slice(0,4).text(),'%PDF');
  assert.equal(await workbook.slice(0,2).text(),'PK');
 }
});

test('Unified reports keep unknown totals blank without losing verified channels or zero days',()=>{
 for(const role of ['client','admin']){
  const {report,state}=fixture(role);
  report.unifiedSales=true;
  report.salesPartial=true;
  report.totals={...report.totals,orders:null,policyRevenueCents:null,totalOrders:8};
  report.series[1].channel='Shopify';
  report.series.push({channel:'Vizyona Web',available:false,days:[],message:'Veri bekleniyor.'});
  report.selectedChannels=3;
  const html=analysisResult(report,[],state);
  const [summary,markets,days,...rest]=reportTables(report);
  assert.match(html,/Doğrulanamayan toplamlar gösterilmiyor/);
  assert.match(html,/Sipariş adedi<\/span><strong>—<\/strong>/);
  assert.match(html,/Ciro<\/span><strong>—<\/strong>/);
  assert.match(html,/Shopify · 01\.01\.2027 · ₺0,00/);
  assert.doesNotMatch(html,/Vizyona Web · 01\.01\.2027 ·|NaN/);
  assert.equal(summary.rows[0][1],null);
  assert.equal(summary.rows.at(-1)[1],null);
  assert.equal(markets.rows.at(-1)[1],null);
  assert.equal(markets.rows.at(-1).at(-1),null);
  assert.equal(markets.rows[0][1],8);
  assert.equal(markets.rows[1][1],0);
  assert.equal(markets.rows[2][1],null);
  assert.equal(days.rows[1][2],0);
  assert.match(JSON.stringify(rest.at(-1)),/Doğrulanamayan toplamlar gösterilmiyor/);
  if(role==='client')assert.doesNotMatch(html+JSON.stringify(markets),/Omnigo iptal/);
  for(const legacy of [{...report,from:'2026-12-31'},{...report,salesPolicy:false},{...report,unifiedSales:false}]){
   assert.doesNotMatch(analysisResult(legacy,[],state)+JSON.stringify(reportTables(legacy)),/Doğrulanamayan toplamlar gösterilmiyor/);
  }
 }
});

test('Web coverage follows each report for both roles and returns to the original December display',()=>{
 for(const role of ['admin','client'])for(const [id,name,channel] of [[1,'Vizyona','Vizyona Web'],[4,'Fiesta Ankastre','Fiesta Web']]){
  const {state,report}=fixture(role);
  state.data.company={id,name};
  report.company=state.data.company;
  report.unifiedSales=true;
  report.series[0].channel=channel;
  const note={},amount={};
  const root={querySelector:selector=>selector==='[data-web-exclusion]'?note:
   selector.includes(id===1?'[data-vizyona-web-orders]':'[data-fiesta-web-orders]')?amount:null};
  syncAnalysisWebSummary(root,state);
  assert.ok(note.hidden&&amount.hidden);
  syncAnalysisWebSummary(root,state,report);
  assert.ok(!note.hidden&&amount.hidden);
  assert.match(note.textContent,/bu raporun kapsamındadır/);
  syncAnalysisWebSummary(root,state,{...report,channel:'n11',series:[]});
  assert.ok(!note.hidden&&!amount.hidden);
  assert.match(note.textContent,/dahil değildir/);
  syncAnalysisWebSummary(root,state,{...report,from:'2026-12-01',to:'2026-12-31',closingBreakdown:role==='admin'&&id===1});
  assert.equal(note.hidden,role==='admin'&&id===1);
  assert.equal(amount.hidden,note.hidden);
  assert.match(note.textContent,/dahil değildir/);
  state.data.tableSensitiveVisibility={analytics:{turnover:false}};
  syncAnalysisWebSummary(root,state,null);
  assert.ok(amount.hidden);
 }
});

test('A channel summary can adopt the policy while product rows retain their own projection',()=>{
 const {report}=fixture('client');
 const detail=salesRangeResult({...report,available:true,productCount:1,asOf:report.generatedAt,page:0,
  products:[{title:'Deneme',sku:'QA-1',netQuantity:1,turnoverCents:17800}]},{products:false});
 assert.match(detail,/İade \/ İptal/);
 const table=detail.slice(detail.indexOf('<table>'),detail.indexOf('</table>'));
 assert.match(table,/₺178,00/);
 assert.doesNotMatch(table,/İade \/ İptal|Omnigo iptali/);
});
