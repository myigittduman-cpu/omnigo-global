import {currentLocale} from './i18n.js';
import {money} from './ui.js';
import {closingAmounts,totalTurnoverLabel,isVizyonaReport,cancelledTurnoverValue,customerTurnover,rawTurnoverValue,salesTurnoverVisible,salesPolicyActive,policyPanelVisible} from './sales-turnover.js';

const integer=value=>Number.isSafeInteger(value)?value:null;

export const salesBreakdownFields=[
 ['turnover','Toplam ciro',true],
 ['cancellationAmount','İptal tutarı',true],
 ['returnAmount','İade tutarı',true],
 ['afterReturns','İptal/iade sonrası ciro',true],
 ['orders','Toplam sipariş',false],
 ['cancelledOrders','İptal edilen sipariş',false],
 ['returnedOrders','İade edilen sipariş',false],
];

export const formatSalesMeasure=(value,amount)=>value==null?'—':amount?money(value):value.toLocaleString(currentLocale());

// The server decides which totals can be verified. Keep the same coverage guidance in every output.
export const unifiedAnalysis=report=>report?.unifiedSales===true&&salesPolicyActive(report);
export function analysisCoverageNote(report){
 if(unifiedAnalysis(report)&&report.salesPartial===true)return 'Bazı kanalların verileri eksik. Doğrulanamayan toplamlar gösterilmiyor.';
 return report.series.some(series=>series.days.some(day=>day.coverageLimited))?'Toplamlar doğrulanmış kayıtları içerir.':'';
}

export function analysisMeasures(totals,refundsVerified=true){
 const turnover=Object.hasOwn(totals||{},'totalTurnoverCents')?integer(totals.totalTurnoverCents):rawTurnoverValue(totals);
 const orders=integer(Object.hasOwn(totals??{},'policyRevenueCents')?totals.orders:totals?.totalOrders??totals?.orders);
 const cancelled=totals&&(Object.hasOwn(totals,'cancelledTurnoverCents')||Object.hasOwn(totals,'cancelCents'))?cancelledTurnoverValue(totals):null;
 const returned=refundsVerified?integer(totals?.returnCents):null;
 const afterCancellations=Object.hasOwn(totals||{},'salesTurnoverCents')?integer(totals.salesTurnoverCents):
  totals?.turnoverDisplayBasis==='after_cancellations'?rawTurnoverValue(totals):
  turnover!==null&&cancelled!==null?turnover-cancelled:null;
 const result={
  policyGross:integer(totals?.policyGrossCents),
  policyAdjustment:integer(totals?.policyAdjustmentCents),
  policyPanel:integer(totals?.panelCancellationCents),
  policyRevenue:integer(totals?.policyRevenueCents),
  turnover,
  afterReturns:afterCancellations!==null&&returned!==null?afterCancellations-returned:null,
  cancellationAmount:cancelled,
  returnAmount:returned,
  orders,
  cancelledOrders:integer(totals?.cancelledOrders),
  returnedOrders:refundsVerified?integer(totals?.returnedOrders):null,
  units:integer(totals?.soldUnits),
 };
 if(totals?.closingBreakdown===true){
  const values=closingAmounts(totals,refundsVerified&&totals.refundsVerified!==false);
  return {...result,turnover:values.gross,afterReturns:values.revenue,returnAmount:values.returned,
   customerCancellationAmount:values.customer,panelCancellationAmount:values.panel};
 }
 return result;
}

// The same projection drives the channel table, its totals, and PDF/Excel.
export function policyMarketplaceRows(report){
 return (report.series??[]).map(series=>({
  channel:series.channel,
  values:analysisMeasures(series.available===false?null:series.totals,series.refundsVerified??report.refundsVerified),
 }));
}

function policyBreakdown(report,period){
 const fields=[['orders','Sipariş adedi',false]];
 if(!salesTurnoverVisible(report))return fields;
 const rows=[period,period?.summary,period?.totals,...(period?.sales??[]),...(period?.series??[]).map(item=>item.totals)];
 const provided=field=>rows.some(row=>row&&Object.hasOwn(row,field));
 if(provided('policyGrossCents'))fields.push(['policyGross','Toplam satış',true]);
 if(provided('policyAdjustmentCents'))fields.push(['policyAdjustment','İade / İptal',true]);
 if(policyPanelVisible({...report,closingBreakdown:period?.closingBreakdown??report.closingBreakdown})&&provided('panelCancellationCents'))fields.push(['policyPanel','Omnigo iptali',true]);
 if(provided('policyRevenueCents'))fields.push(['policyRevenue','Ciro',true]);
 return fields;
}

export function visibleSalesBreakdown(report,{orders=true,period=report}={}){
 const moneyVisible=salesTurnoverVisible(report);
 // Product rows have their own existing set of redacted measures.
 if(orders&&salesPolicyActive(report,period))return policyBreakdown(report,period);
 if(isVizyonaReport(report))return [
  ...(moneyVisible?[['turnover',totalTurnoverLabel(),true]]:[]),
  ...(orders?[['orders','Sipariş sayısı',false]]:[]),
 ];
 const flags=report?.sensitiveVisibility;
 const cancellation=flags?.cancellations??!customerTurnover(report);
 const returns=flags?.returns??!customerTurnover(report);
 const net=cancellation&&returns&&flags?.afterCancellationTurnover!==false;
 const adjusted=report?.turnoverDisplayBasis==='after_cancellations'&&(!cancellation||flags?.afterCancellationTurnover===false);
 if(period?.closingBreakdown===true&&moneyVisible&&net&&(!salesPolicyActive(report)||policyPanelVisible(report)))return [
  ['turnover','Toplam satış',true],['returnAmount','İade',true],
  ['customerCancellationAmount','İptal',true],['panelCancellationAmount','Omnigo iptali',true],
  ['afterReturns','Toplam ciro',true],
  ...(orders?salesBreakdownFields.filter(([, ,amount])=>!amount):[]),
 ];
 return salesBreakdownFields.filter(([field,,amount])=>{
  if(amount&&!moneyVisible||!amount&&!orders)return false;
  if(field==='cancellationAmount'||field==='cancelledOrders')return cancellation;
  if(field==='returnAmount'||field==='returnedOrders')return returns;
  if(field==='afterReturns')return net;
  return true;
 }).map(entry=>adjusted
  ?entry[0]==='turnover'?['turnover','Ciro',true]:entry[0]==='orders'?['orders','Sipariş sayısı',false]:entry
  :entry);
}
