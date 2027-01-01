import {currentLocale} from './i18n.js';
import {money} from './ui.js';
import {closingAmounts,totalTurnoverLabel,isVizyonaReport,cancelledTurnoverValue,customerTurnover,rawTurnoverValue,salesTurnoverVisible} from './sales-turnover.js';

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

export function analysisMeasures(totals,refundsVerified=true){
 const turnover=Object.hasOwn(totals||{},'totalTurnoverCents')?integer(totals.totalTurnoverCents):rawTurnoverValue(totals);
 const orders=integer(totals?.totalOrders??totals?.orders);
 const cancelled=totals&&(Object.hasOwn(totals,'cancelledTurnoverCents')||Object.hasOwn(totals,'cancelCents'))?cancelledTurnoverValue(totals):null;
 const returned=refundsVerified?integer(totals?.returnCents):null;
 const afterCancellations=Object.hasOwn(totals||{},'salesTurnoverCents')?integer(totals.salesTurnoverCents):
  totals?.turnoverDisplayBasis==='after_cancellations'?rawTurnoverValue(totals):
  turnover!==null&&cancelled!==null?turnover-cancelled:null;
 const result={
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

export function visibleSalesBreakdown(report,{orders=true,period=report}={}){
 const moneyVisible=salesTurnoverVisible(report);
 if(isVizyonaReport(report))return [
  ...(moneyVisible?[['turnover',totalTurnoverLabel(),true]]:[]),
  ...(orders?[['orders','Sipariş sayısı',false]]:[]),
 ];
 const flags=report?.sensitiveVisibility;
 const cancellation=flags?.cancellations??!customerTurnover(report);
 const returns=flags?.returns??!customerTurnover(report);
 const net=cancellation&&returns&&flags?.afterCancellationTurnover!==false;
 const adjusted=report?.turnoverDisplayBasis==='after_cancellations'&&(!cancellation||flags?.afterCancellationTurnover===false);
 if(period?.closingBreakdown===true&&moneyVisible&&net)return [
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
