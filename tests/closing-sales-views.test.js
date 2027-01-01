import test from 'node:test';
import assert from 'node:assert/strict';
import {analysisMeasures,visibleSalesBreakdown} from '../public/analysis-metrics.js';
import {displayedTurnoverValue,turnoverValue} from '../public/sales-turnover.js';
import {monthlySales} from '../public/monthly-sales.js';
import {overviewSalesDistribution} from '../public/balanced-overview.js';
import {salesPeriodMetrics} from '../public/sales-period-metrics.js';
import {summaryBody} from '../public/marketplace-summary.js';
import {salesChart} from '../public/report-chart.js';
import {reportTables} from '../public/report-export-data.js';
import {salesChannels,webOrdersEntry} from '../public/vizyona-web-orders.js';

const month='2026-12',from=month+'-01',to=month+'-31';
const company={id:1,name:'Vizyona'};
const sale={channel:'n11',month,from,to,available:true,closingBreakdown:true,orders:8,cancelledOrders:2,returnedOrders:1,
 turnoverCents:100000,cancelledTurnoverCents:25000,panelCancellationCents:15000,salesTurnoverCents:75000,returnCents:5000};
const web={...sale,channel:'Vizyona Web',orders:1,cancelledOrders:1,returnedOrders:0,
 turnoverCents:20000,cancelledTurnoverCents:20000,panelCancellationCents:20000,salesTurnoverCents:0,returnCents:0};
const dashboard=()=>({user:{role:'admin'},company:1,month,view:'overview',data:{company,closingBreakdown:true,
 channels:[{name:'n11',status:'active'}],sales:[sale,web]}});
const series=[{channel:'n11',available:true,days:[{...sale,date:from}]}];

test('Closed sales explain the gross-to-net calculation without treating an unknown split as zero',()=>{
 const fields=visibleSalesBreakdown(sale);
 assert.deepEqual(fields.slice(0,5).map(([,name])=>name),['Toplam satış','İade','İptal','Omnigo iptali','Toplam ciro']);
 assert.deepEqual(fields.map(([key])=>analysisMeasures(sale)[key]),[100000,5000,10000,15000,70000,8,2,1]);
 assert.equal(analysisMeasures({...sale,panelCancellationCents:null}).customerCancellationAmount,null);
 assert.equal(analysisMeasures({...sale,panelCancellationCents:25001}).panelCancellationAmount,null);
 assert.equal(turnoverValue({...sale,returnCents:null}),null);
 assert.equal(displayedTurnoverValue({...sale,refundsVerified:false}),null);
 assert.equal(analysisMeasures(sale,false).afterReturns,null);
 assert.equal(turnoverValue(sale),70000);
});

test('The monthly table and chart include a cancelled web sale once without changing connections',()=>{
 const state=dashboard();
 const table=monthlySales(state),chart=overviewSalesDistribution(state);
 assert.match(table,/Toplam ciro<\/span><strong>[^<]*700,00/);
 assert.equal((table.match(/data-label="Omnigo iptali"/g)||[]).length,2);
 assert.equal((chart.match(/data-sales-segment=/g)||[]).length,2);
 assert.match(chart,/700,00/);
 assert.doesNotMatch(chart,/1\.000,00|1\.200,00/);
 assert.equal(state.data.channels.length,1);
 assert.doesNotMatch(webOrdersEntry(state),/data-web-period/);
 state.data.channels.push({name:'Vizyona Web',status:'active'});
 assert.equal(salesChannels(state).length,2);
 state.month='2026-11';
 state.data.channels.pop();
 assert.equal(salesChannels(state).length,1);
});

test('Charts, monthly metrics and exports match while the prior period has no operator split',()=>{
 const ordinary={...sale,closingBreakdown:false,month:'2026-11',from:'2026-11-01',to:'2026-11-30'};
 assert.equal(displayedTurnoverValue(ordinary),100000);
 assert.equal(turnoverValue(ordinary),75000);
 const periods=salesPeriodMetrics({month:ordinary,previousMonth:sale},dashboard());
 assert.equal((periods.match(/Omnigo iptali/g)||[]).length,1);
 assert.match(salesChart(series),/700,00/);
 const card=summaryBody({...series[0],periods:{month:sale},turnoverDisplayBasis:'after_cancellations',
  sensitiveVisibility:{cancellations:true,returns:true},asOf:from},'amount',month);
 assert.match(card,/summary-month.*?700,00/s);
 assert.match(card,/Omnigo iptali/);
 const product={...sale,sku:'A',title:'Ürün',netQuantity:1};
 const [summary,days,products]=reportTables({company,from,to,series,totals:sale,previousTotals:ordinary,
  products:[product,{...product,channel:'idefix'}],closingBreakdown:true,notes:[],payments:{items:[]}});
 assert.deepEqual(summary.rows.slice(0,5).map(row=>row[1]),[1000,50,100,150,700]);
 assert.equal(summary.rows[3][2],null);
 assert.deepEqual(days.rows[0].slice(2,7),[1000,50,100,150,700]);
 assert.deepEqual(products.rows[0].slice(5),[2000,100,200,300,1400]);
});

test('Customer projections and restricted money fields keep their previous visibility',()=>{
 const state=dashboard();
 state.user={role:'client',companyId:1};
 state.data.workspaceAccess={vizyonaClient:true};
 state.data.sales=[{channel:'n11',month,turnoverCents:85000,orders:8,turnoverDisplayBasis:'after_cancellations'}];
 delete state.data.closingBreakdown;
 const table=monthlySales(state);
 assert.match(table,/850,00/);
 assert.doesNotMatch(table,/Omnigo iptali|İptal|Vizyona Web/);
 state.data.workspaceAccess.storeRole='accounting_logistics';
 assert.doesNotMatch(monthlySales(state),/850,00|Omnigo iptali/);
});

test('The closed period tables render PDF and Excel in memory without invoking share',async()=>{
 const {createPdf}=await import('../public/report-pdf.js');
 const {createWorkbook}=await import('../public/report-xlsx.js');
 const report={company,from,to,generatedAt:'2027-01-01T09:00:00+03:00',previousFrom:'2026-11-01',previousTo:'2026-11-30',
  series,availableChannels:1,selectedChannels:1,totals:sale,products:[],notes:[],payments:{items:[]},closingBreakdown:true};
 const tables=reportTables(report);
 const pdf=await createPdf(report,tables,[null,null],{titleInHeader:true});
 const workbook=await createWorkbook(report,tables);
 assert.equal(await pdf.slice(0,4).text(),'%PDF');
 assert.equal(await workbook.slice(0,2).text(),'PK');
});
