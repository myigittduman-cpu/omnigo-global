import {turnoverDescription,displayedTurnoverValue,salesTurnoverVisible,customerTurnover,salesPolicyActive} from './sales-turnover.js';
import {analysisMeasures,visibleSalesBreakdown,policyMarketplaceRows,analysisCoverageNote,unifiedAnalysis} from './analysis-metrics.js';
import {rankBestsellers} from './report-bestsellers.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {paymentLabel} from './payment-calendar.js';
import {paymentIsApproved} from './payment-approval.js';
export const exportText=value=>String(value??'').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g,'').slice(0,2000);
export function reportTables(r){
 const amounts=salesTurnoverVisible(r),asLira=value=>Number.isSafeInteger(value)?value/100:null;
 const fields=visibleSalesBreakdown(r);
 const policy=salesPolicyActive(r);
 const unified=unifiedAnalysis(r),coverage=analysisCoverageNote(r);
 const notes=[
  unified?i18nText`${r.availableChannels}/${r.selectedChannels} satış kanalında veri mevcut.`:i18nText`${r.availableChannels}/${r.selectedChannels} pazaryerinin günlük verisi mevcut.`,
  ...r.series.filter(s=>!s.available).map(s=>s.channel+': '+(unified&&!s.message?i18nT('Veri yok'):s.message)),...r.notes,...(coverage?[i18nT(coverage)]:[]),
  i18nT('Hakedişler yönetici tarafından elle girilir. Eski otomatik kayıtlar toplam ve takvim dışında tutulur.'),
  ...(amounts&&!r.hideMarketplaceSalesCancellations?[i18nT(turnoverDescription(r))]:[]),
  i18nT(!unified&&!r.hideMarketplaceSalesCancellations&&r.turnoverDisplayBasis==='after_cancellations'?'Sipariş sayısı, seçili dönemde tamamen iptal edilmemiş siparişleri gösterir.':'Sipariş sayısı, seçili dönemdeki sipariş kayıtlarının sayısıdır.'),
  i18nT('Gün içindeki veriler son aktarım saatine kadardır. Boş hücre: veri yok / teyit bekliyor.'),
 ];
 const current=analysisMeasures(r.totals,r.refundsVerified),previous=analysisMeasures(r.previousTotals,r.refundsVerified);
 const productFields=visibleSalesBreakdown(r,{orders:false});
 const value=(metrics,field,amount)=>amount?asLira(metrics[field]):metrics[field];
 const label=([,title,amount])=>i18nT(title)+(amount?' (TL)':'');
 const payments=policy&&!amounts?[]:[...(r.payments?.items??[]),...(r.payments?.undatedItems??[])];
 const received=payment=>payment.status==='paid'&&!payment.integration&&paymentIsApproved(payment);
 const priorPolicy=Object.hasOwn(r.previousTotals??{},'policyRevenueCents');
 const summary=fields.map(entry=>[label(entry),value(current,entry[0],entry[2]),
  policy&&!priorPolicy&&entry[2]?null:value(previous,entry[0],entry[2])]);
 const marketRows=policy?policyMarketplaceRows(r):[];
 const marketValues=values=>fields.map(([key,,amount])=>value(values,key,amount));
 return [
  {name:i18nT('Özet'),head:[i18nT('Gösterge'),i18nT('Seçili dönem'),i18nT('Önceki dönem')],rows:summary,money:amounts?[1,2]:[],integerRows:fields.flatMap(([, ,amount],index)=>amount?[]:[index])},
  ...(marketRows.length?[{name:i18nT('Pazaryeri satışları'),head:[i18nT('Pazaryeri'),...fields.map(label)],
   rows:[...marketRows.map(({channel,values})=>[channel,...marketValues(values)]),[i18nT('Toplam'),...marketValues(current)]],
   money:fields.flatMap(([, ,amount],index)=>amount?[1+index]:[]),integers:[1]}]:[]),
  {name:i18nT('Günlük satışlar'),head:[i18nT('Pazaryeri'),i18nT('Gün'),...fields.map(label),i18nT('Kapsam')],rows:r.series.flatMap(s=>s.days.map(d=>{
   const known=amounts?displayedTurnoverValue(d):d.orders??null;
   const coverage=d.coverageLimited?(known===null?'Teyit bekliyor':'Kısmi veri'):known===null?'Veri yok':d.partial?'Kısmi gün':'Tam gün';
   const metrics=analysisMeasures(d,s.refundsVerified??r.refundsVerified);
   return [s.channel,d.date,...fields.map(([key,,amount])=>value(metrics,key,amount)),i18nT(coverage)];
  })),money:fields.flatMap(([, ,amount],index)=>amount?[2+index]:[]),integers:fields.flatMap(([, ,amount],index)=>amount?[]:[2+index])},
  {name:i18nT('En çok satanlar'),head:[i18nT('Sıra'),i18nT('Ürün kodu'),i18nT('Ürün'),i18nT('Pazaryerleri'),i18nT(customerTurnover(r)?'Satış adedi':'Net adet'),...productFields.map(label)],
   rows:rankBestsellers(r.products).map(p=>{
    const metrics=analysisMeasures(p,r.refundsVerified!==false&&p.refundsVerified!==false);
    return [p.rank,p.sku,p.title,p.channels.join(', '),p.netQuantity,...productFields.map(([key,,amount])=>value(metrics,key,amount))];
   }),money:productFields.map((_,index)=>5+index)},
  {name:i18nT('Hakedişler'),head:[i18nT('Pazaryeri'),i18nT('Planlanan tarih'),i18nT('Beklenen (TL)'),i18nT('Durum'),i18nT('Hesaba geçiş'),i18nT('Gerçekleşen (TL)'),i18nT('Kaynak / teyit')],rows:payments.map(p=>[p.channel,p.expectedDate||i18nT("Tarih belirlenmedi"),p.expectedCents/100,paymentLabel(p)+(received(p)?' ✓':'')+(p.status==='sent'?i18nT(' · Aktarım bildirildi'):''),p.paidDate||null,p.actualCents==null?null:p.actualCents/100,p.status==='paid'?p.confirmation:p.verificationSource||p.source]),money:[2,5],receivedRows:payments.flatMap((payment,index)=>received(payment)?[index]:[])},
  {name:i18nT('Veri kapsamı'),head:[i18nT('Bilgi'),i18nT('Açıklama')],rows:[[i18nT('Firma'),r.company.name],[i18nT('Dönem'),r.from+' – '+r.to],[i18nT('Önceki dönem'),r.previousFrom+' – '+r.previousTo],[i18nT('Oluşturulma'),r.generatedAt],...r.series.filter(s=>s.asOf).map(s=>[i18nText`${s.channel} son aktarım`,s.asOf]),...notes.map(n=>[i18nT('Not'),n])],money:[]}
 ];
}


