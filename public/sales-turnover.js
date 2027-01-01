import {money} from './ui.js';
import {t,currentLocale} from './i18n.js';

/** Display projection only; never replaces invoice/net fields in source data. */
export const totalTurnoverLabel=()=>currentLocale()==='tr-TR'?'Toplam Ciro':'Toplam ciro';
export const isVizyonaReport=data=>data?.workspaceAccess?.vizyonaClient===true||data?.vizyonaClient===true;
export const salesTurnoverVisible=data=>data?.sensitiveVisibility?.turnover!==false&&data?.workspaceAccess?.storeRole!=='accounting_logistics';
export const customerTurnover=row=>row?.turnoverDisplayBasis==='after_cancellations'||row?.turnoverDisplayBasis==='before_cancellations'||row?.sensitiveVisibility?.cancellations===false;

const integer=value=>Number.isSafeInteger(value)?value:null;

// Period selection belongs to the server. Never apply the new breakdown to a mixed range.
const policyStart='2027-01';
export function salesPolicyActive(report,period=report){
 const start=period?.dateRange?.from??period?.from??period?.month;
 const selected=period?.salesPolicy===true||
  (report?.salesPolicy===true&&Object.hasOwn(period??{},'policyRevenueCents'));
 return selected&&(!start||start>=policyStart);
}
export const policyPanelVisible=report=>(report?.closingBreakdown??report?.totals?.closingBreakdown??report?.summary?.closingBreakdown)===true&&report.role!=='client'&&
 !isVizyonaReport(report)&&!customerTurnover(report);

export function withSalesPolicyAccess(report,state){
 if(!state||!salesPolicyActive(report))return report;
 const role=state.user?.role??report.role;
 const hidden=!salesTurnoverVisible(state.data)||state.data?.tableSensitiveVisibility?.analytics?.turnover===false;
 return {...report,role,...(hidden?{sensitiveVisibility:{...report.sensitiveVisibility,turnover:false}}:{})};
}

// The server marks verified operator splits on each applicable period, never on customer projections.
export function closingAmounts(row,verified=row?.refundsVerified!==false){
 const gross=integer(row.turnoverCents),cancelled=integer(row.cancelledTurnoverCents);
 const panel=integer(row.panelCancellationCents),returned=verified?integer(row.returnCents):null;
 const split=panel!==null&&cancelled!==null&&panel>=0&&panel<=cancelled;
 const sales=integer(row.salesTurnoverCents);
 const revenue=gross!==null&&cancelled!==null&&sales!==null&&sales===gross-cancelled&&returned!==null
  ?integer(sales-returned):null;
 return {gross,returned,revenue,customer:split?cancelled-panel:null,panel:split?panel:null};
}

export const displayedTurnoverValue=row=>Object.hasOwn(row??{},'policyRevenueCents')?integer(row.policyRevenueCents):
 row?.closingBreakdown===true?closingAmounts(row).revenue:rawTurnoverValue(row);

export function turnoverValue(row){
 if(Object.hasOwn(row??{},'policyRevenueCents'))return integer(row.policyRevenueCents);
 if(row?.closingBreakdown===true)return closingAmounts(row).revenue;
 if(row?.turnoverDisplayBasis==='after_cancellations'||row?.turnoverDisplayBasis==='before_cancellations')return rawTurnoverValue(row);
 if(Object.hasOwn(row||{},'salesTurnoverCents'))return Number.isSafeInteger(row.salesTurnoverCents)?row.salesTurnoverCents:null;
 if(!Object.hasOwn(row||{},'turnoverCents')&&!Object.hasOwn(row||{},'grossCents'))return rawTurnoverValue(row);
 const gross=rawTurnoverValue(row),cancelled=cancelledTurnoverValue(row);
 return gross===null||cancelled===null?null:gross-cancelled;
}
export function rawTurnoverValue(row){const value=Object.hasOwn(row||{},'turnoverCents')?row.turnoverCents:(row?.grossCents??row?.salesCents??row?.amountCents??row?.netCents);return Number.isSafeInteger(value)?value:null;}
export function cancelledTurnoverValue(row){if(!row)return null;const value=Object.hasOwn(row,'cancelledTurnoverCents')?row.cancelledTurnoverCents:(Object.hasOwn(row,'cancelCents')?row.cancelCents:0);return Number.isSafeInteger(value)?value:null;}
export const cancelledTurnoverMoney=row=>cancelledTurnoverValue(row)===null?t('Bekleniyor'):money(cancelledTurnoverValue(row));
export const rawTurnoverMoney=row=>rawTurnoverValue(row)===null?t('Bekleniyor'):money(rawTurnoverValue(row));
export const turnoverAverage=row=>row?.orders&&turnoverValue(row)!==null?Math.round(turnoverValue(row)/row.orders):null;
export const turnoverMoney=row=>turnoverValue(row)===null?t('Bekleniyor'):money(turnoverValue(row));
export function turnoverTotal(rows,valueOf=turnoverValue){
 const values=rows.map(valueOf);return values.every(Number.isSafeInteger)?values.reduce((sum,value)=>sum+value,0):null;
}
export const turnoverDays=(days,valueOf=turnoverValue)=>(days||[]).map(day=>({...day,amountCents:valueOf(day)}));
export const turnoverNote='Satış tutarından iptaller çıkarılır. İadeler, komisyon ve giderler bu tutardan düşülmez; bu rakam hesaba geçen ödeme değildir. Sipariş ve sevkiyat tabloları fatura tutarını kullanır.';
export const turnoverLabel=row=>customerTurnover(row)?'Ciro':'Satış cirosu';
// Marketplace summary periods carry the policy amounts without the parent report flag.
const usesPolicyNote=row=>salesPolicyActive(row)||(row?.salesPolicy===undefined&&row?.closingBreakdown===true&&
 row.from>=policyStart&&Object.hasOwn(row,'policyRevenueCents'));
export const turnoverDescription=row=>usesPolicyNote(row)?(policyPanelVisible(row)?
 'İade / İptal tutarı toplam satıştan düşülür. Omnigo iptalleri cirodan düşülmez. Yalnızca eksik satış tutarı bir kez eklenir.':
 'Ciro, toplam satıştan iade ve iptaller düşülerek hesaplanır.'):
 row?.closingBreakdown===true?'Toplam ciro, toplam satıştan iadeler, müşteri iptalleri ve Omnigo iptalleri düşülerek hesaplanır.':
 customerTurnover(row)&&row?.turnoverDisplayBasis!=='after_cancellations'?'Ciro, pazaryerlerinden aktarılan satış tutarıdır. Sipariş ve sevkiyat tablolarında fatura tutarı gösterilir.':turnoverNote;
