import {openOrderDetail} from './order-detail.js';
import {labelMap as localizedLabels} from './i18n.js';
import {currentLocale} from './i18n.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {api} from './api.js';
import {esc,money,openDialog} from './ui.js';
import {operationProducts} from './operation-notification-products.js';
import {notificationTime} from './notification-time.js';
import {sameWorkspace} from './workspace-context.js';
import {loadNotificationDetail} from './notification-detail.js';
import {isMarketplaceChangeNotice,isSetupNotice,marketplaceChangeDestination} from './notification-destination.js';
import {openMarketplaceStatus} from './marketplace-status.js';
import {notificationFields} from './notification-detail-view.js';
import {inventoryNotificationDetail,inventoryNotificationTitle} from './inventory-notification.js';
import {marketplaceImportTitle,marketplaceImportReportView} from './marketplace-import-report.js';
import {cancellationNotice,customerOrderView} from './customer-order-notifications.js';
import {isUpcomingPayoutNotice,reviewUpcomingPayout,upcomingPayoutNoticeDetail} from './upcoming-payout-review.js';
import {upcomingPaymentDate} from './upcoming-payment-model.js';

const paymentOutcome=event=>event.events?.includes('payment_updated')&&['approval_overdue','approved'].includes(event.operation);
const labels=localizedLabels({new_order:'Yeni sipariş geldi',cancelled:'Sipariş iptal edildi',cancellation_requested:'Sipariş için iptal talebi geldi',delivery_added:'Teslimatlar listesine eklendi',shipment_added:'Sevkiyatlar tablosuna eklendi',reconciliation_issue:'Sipariş mutabakatında fark var',reconciliation_recovered:'Sipariş mutabakatı düzeldi'});
function saleStockLabel(item){
 const {saleStock:sale,marketplaceChange:change}=item;
 const name=change.title||item.productTitle||change.sku;
 const source=[sale.source,change.sku!==name&&change.sku].filter(Boolean).join(' · ');
 const state=item.saleDescription||(change.saleTransition===true?i18nT('Ürün satışa açıldı'):change.saleTransition===false?i18nT('Ürün satışa kapandı'):'');
 const heading=`<strong>${esc(name)}</strong> · ${esc(source)}<br>`+(state?esc(state)+' · ':'');
 if(sale.status==='failed')return heading+'<span class="marketplace-history-state is-error">'+esc(i18nT('Güncellenemeyen pazaryeri var'))+'</span>';
 const count=Number.isSafeInteger(sale.count)&&sale.count>0?sale.count:null;
 const message=count?i18nText`Satış nedeniyle stok ${count} adet azaldı.`:i18nT('Satış nedeniyle stok değişti.');
 return heading+esc(message)+' '+esc(i18nT('Diğer pazaryerlerinde aktarım sorunu olursa ayrıca bildirilecek.'));
}
function saleStockDetail(event){
 const sale=event.saleStock,failed=sale.status==='failed';
 const summary=`<section class="notification-detail-summary${failed?' is-cancelled':''}"><p>${saleStockLabel(event)}</p>${notificationTime(event.createdAt)}</section>`;
 const fields=[[i18nT('Satışın yapıldığı pazaryeri'),sale.source],[i18nT('Sipariş numarası'),sale.orderNumber,false,event.stockOrderId],[i18nT('Satış sonrası stok'),sale.target]];
 if(failed){
  const failures=Array.isArray(sale.channels)?sale.channels.filter(channel=>channel?.status==='failed'):[];
  for(const channel of failures){
   const amount=Number.isSafeInteger(channel.quantity)&&channel.quantity>=0?i18nText`Son okunan stok ${channel.quantity} adet`:'';
   fields.push([channel.provider,[channel.reason||i18nT('Aktarım doğrulanamadı.'),amount].filter(Boolean).join('\n'),true]);
  }
 }
 return summary+notificationFields(fields);
}
export function operationNotificationLabel(item){
 if(isSetupNotice(item))return esc(operationNotificationTitle(item));
 if(isMarketplaceChangeNotice(item)){
  if(item.saleStock&&item.marketplaceChange)return saleStockLabel(item);
  const change=item.marketplaceChange,title=change?.title||item.productTitle;
  const summary=item.message||[change?.provider,change?.sku,operationNotificationTitle(item)].filter(Boolean).join(' · ');
  return (title?`<strong>${esc(title)}</strong> · `:'')+esc(summary);
 }
 if(String(item.payoutChannel||'').trim().toLowerCase()==='shopify'){
  if(isUpcomingPayoutNotice(item))return esc(item.payoutDate?i18nText`${upcomingPaymentDate(item.payoutDate)} tarihli hakediş tutarı değişti`:i18nT('Hakediş tutarı değişti'));
  if(item.operation==='approval_overdue')return esc(i18nT('Hakediş onayı bekleniyor'));
 }
 if(isUpcomingPayoutNotice(item)&&item.payoutChannel&&item.payoutDate)return esc(i18nText`${item.payoutChannel} · ${upcomingPaymentDate(item.payoutDate)} tarihli hakediş tutarı değişti`);if(item.message)return esc(item.message);const importTitle=marketplaceImportTitle(item);if(importTitle)return esc(importTitle);const name=String(item.buyerName||'').trim();return (item.events||[]).filter(event=>labels[event]).map(event=>esc(name&&['delivery_added','shipment_added','cancelled'].includes(event)?i18nText`${name} siparişi ${event==='cancelled'?i18nT('iptal edildi'):event==='shipment_added'?i18nT('Sevkiyatlar listesine eklendi'):i18nT('Teslimatlar listesine eklendi')}`:labels[event])).join(' · ')||i18nT('Sipariş bilgileri güncellendi');
}
export function operationNotificationDetail(event){
 if(isMarketplaceChangeNotice(event)&&event.saleStock&&event.marketplaceChange)return saleStockDetail(event);
 if(event.purchaseImportId)return '<section data-purchase-import-notice>'+esc(i18nT('Aktarım ayrıntıları yükleniyor…'))+'</section>';
 if(isSetupNotice(event)){
  const body=event.events.includes('store_setup_started')?i18nT('Seçilen bağlantıların ilk aktarımı başlatıldı.'):
   event.events.includes('store_setup_issue')?i18nT('Mağaza kurulumundaki aktarım durumunu ve bağlantı bilgilerini kontrol edin.'):
   i18nT('Kurulumda seçilen canlı veri aktarımları doğrulandı.');
  return i18nHtml`<section class="notification-detail-summary"><p>${esc(body)}</p>${notificationTime(event.createdAt)}</section>`;
 }
 if(isUpcomingPayoutNotice(event))return upcomingPayoutNoticeDetail(event);
 if(paymentOutcome(event))return i18nHtml`<section class="notification-detail-summary"><p>${operationNotificationLabel(event)}</p>${notificationTime(event.createdAt)}</section>${notificationFields([[i18nT('Pazaryeri'),event.payoutChannel],[i18nT(event.operation==='approved'?'Hesaba geçiş tarihi':'Planlanan ödeme tarihi'),event.payoutDate?upcomingPaymentDate(event.payoutDate):'']])}<div class="operation-form-actions"><button type="button" class="btn" data-notification-payments>Hakedişlerim’i aç</button></div>`;
 if(marketplaceImportTitle(event))return marketplaceImportReportView(event);
 if(inventoryNotificationTitle(event))return inventoryNotificationDetail(event);
 const view=customerOrderView(event);
 if(view)return i18nHtml`<section class="notification-detail-summary ${cancellationNotice(event)?'is-cancelled':''}"><p>${operationNotificationLabel(event)}</p>${notificationTime(event.createdAt)}</section><div class="operation-form-actions"><button type="button" class="btn" data-customer-order-notification-view="${view}">${i18nT(view==='deliveries'?'Teslimatlar sayfasını aç':'Sevkiyatlar sayfasını aç')}</button></div>`;
 if(event.reconciliation){
  const result=event.reconciliation,areas={orders:i18nT('Siparişler'),sales:i18nT('Aylık satış özeti'),deliveries:i18nT('Teslimatlar'),shipments:i18nT('Sevkiyatlar')},types={missing:i18nT('Eksik kayıt'),duplicate:i18nT('Mükerrer kayıt'),amount:i18nT('Tutar / adet farkı'),unexpected:i18nT('Kaynakla eşleşmeyen kayıt'),period:i18nT('Dönem farkı'),status:i18nT('Durum farkı')};
  const money=value=>new Intl.NumberFormat(currentLocale(),{style:'currency',currency:'TRY'}).format(value/100);
  const amounts=values=>i18nText`Satış ${money(values[0])} · İptal ${money(values[1])} · İade ${money(values[2])} · ${values[3]} sipariş`;
  return i18nHtml`<p>${operationNotificationLabel(event)}</p>${notificationTime(event.createdAt)}<p>${esc(event.provider)} · ${result.orderCount} sipariş kontrol edildi. ${result.total} fark bulundu.</p><p>Kayıtlar otomatik değiştirilmedi. Bu sonuç, bildirimin oluşturulduğu andaki tamamlanmış aktarımı gösterir.</p>${result.items.map(item=>i18nHtml`<article class="health-card"><strong>${esc(areas[item.area]||item.area)} · ${esc(types[item.type]||item.type)}</strong><p>Kaynak referansı: ${esc(item.reference)}${item.recordId?i18nText` · Kayıt #${item.recordId}`:''}${item.count?i18nText` · ${item.count} kayıt`:''}</p>${item.expected?i18nHtml`<p>Beklenen: ${esc(amounts(item.expected))}</p><p>Kayıtlı: ${esc(amounts(item.actual))}</p>`:''}${item.field?i18nHtml`<p>${item.field==='invoiceCents'?i18nT('Fatura tutarı'):i18nT('Adet')} — Beklenen: ${esc(item.field==='invoiceCents'?money(item.expectedValue):item.expectedValue)} · Kayıtlı: ${esc(item.field==='invoiceCents'?money(item.actualValue):item.actualValue)}</p>`:''}</article>`).join('')}${result.truncated?i18nHtml('<p>İlk 50 fark gösteriliyor.</p>'):''}<p>Güncel kontrol: Bağlantı kontrolü → Sipariş mutabakatı.</p>`;
 }
 return i18nHtml`<section class="notification-detail-summary ${(event.events||[]).includes('cancelled')?'is-cancelled':''}"><p>${operationNotificationLabel(event)}</p>${notificationTime(event.createdAt)}</section>${notificationFields([[i18nT('İşlemi yapan'),event.actorName],[i18nT('Sipariş sayısı'),event.orderCount],[i18nT('Parça adedi'),event.pieceCount],[i18nT('İade durumu'),event.statusLabel],[i18nT('Müşteri adı'),event.buyerName],[i18nT('Pazaryeri'),event.provider],[i18nT('Sipariş numarası'),event.orderNumber],[i18nT('Şehir'),event.city],[i18nT('Talep edilen adet'),event.quantity],[i18nT('Talep tutarı'),Number.isSafeInteger(event.claimAmountCents)?money(event.claimAmountCents):null],[i18nT('İptal edilen adet'),event.cancelledQuantity],[i18nT('Eklenen sevkiyat satırı'),event.shipmentCount]])}${operationProducts(event)}`;
}
export async function openOperationNotification(item,state,token){
 if(!sameWorkspace(state,token)||isMarketplaceChangeNotice(item)&&state.user?.role!=='admin')return;
 const orderEvent=(item.events||[]).some(event=>['cancelled','cancellation_requested','return_updated','delivery_added','shipment_added'].includes(event));
 const endpoint=`/notifications/operation/${item.id}?company=${token.company}`;
 const request=signal=>api(endpoint,'GET',undefined,{signal});
 let detail,body;
 const redirect=event=>{
  if(!isMarketplaceChangeNotice(event))return;
  const target=marketplaceChangeDestination(event,state,token);
  if(!target)throw new Error(i18nT('Bu ürünün değişiklik geçmişine erişemiyorsunuz.'));
  if(event.saleStock)return;
  return ()=>{if(target.current())openMarketplaceStatus(target);};
 };
 const title=item.events?operationNotificationTitle(item):i18nT('Bildirim ayrıntıları');
 const dialog=await loadNotificationDetail(state,token,{title,className:'event-notification-dialog'+(marketplaceImportTitle(item)?' marketplace-import-dialog':'')+(orderEvent?' order-operation-dialog':''),request,redirect,titleFor:operationNotificationTitle,render:event=>{
  if(state.user?.role!=='admin'&&event.stockOrderId)event={...event,stockOrderId:null};
  detail=event;body=document.querySelector('#dialog .dialog-body');
  if(state.user?.role==='admin'&&Number.isSafeInteger(event.stockOrderId)&&event.stockOrderId!==0){
   const owner=body;
   owner.addEventListener('click',click=>{
    if(click.target.closest('[data-stock-order]')&&owner.closest('dialog[open]')&&state.user?.role==='admin'&&sameWorkspace(state,token)){
     void openOrderDetail(state,event.stockOrderId);
    }
   });
  }
  return operationNotificationDetail(event);
 },read:()=>api(`/notifications/operation/${item.id}/read?company=${token.company}`,'POST',{})});
 const current=()=>body&&dialog.open&&dialog.querySelector('.dialog-body')===body&&sameWorkspace(state,token);
 const purchaseImport=body?.querySelector('[data-purchase-import-notice]');
 if(purchaseImport&&current()){
  try{
   const {mountPurchasePriceImport}=await import('./purchase-price-import.js');
   if(current())await mountPurchasePriceImport(purchaseImport,{company:token.company,current,id:detail.purchaseImportId,
    onApplied:()=>{void document.querySelector('[data-inventory]')?.inventoryRefresh?.();}});
  }catch(error){if(current())purchaseImport.textContent=error.message;}
  return dialog;
 }
 const bindTarget=()=>{
  const target=body?.querySelector('[data-customer-order-notification-view],[data-notification-payments]');
  if(target&&current())target.onclick=()=>{
   if(!current())return;
   dialog.close();
   window.dispatchEvent(new CustomEvent('omnigo-order-open',{detail:{type:'operation',companyId:Number(token.company),view:target.dataset.customerOrderNotificationView||'payments'}}));
  };
 };
 bindTarget();
 const button=body?.querySelector('button[data-upcoming-review]');
 if(button&&state.user?.role==='admin'&&detail?.payoutChange&&Number(state.data?.company?.id)===Number(token.company)&&current()){
  button.onclick=async()=>{
   button.disabled=true;
   try{
    await reviewUpcomingPayout(detail.payoutChange,{company:state.data.company,current,onSave:async()=>{
     const latest=await request();
     if(!current())return;
     body.innerHTML=operationNotificationDetail(latest);
     bindTarget();
     await document.querySelector('[data-reporting="payments"]')?.reportRefresh?.();
    }});
   }finally{button.disabled=false;}
  };
 }
 return dialog;
}
export function operationNotificationTitle(event){
 if(isMarketplaceChangeNotice(event)&&event.saleStock)return i18nT(event.saleStock.status==='failed'?'Stok aktarım uyarısı':'Satış sonrası stok');
 if(isMarketplaceChangeNotice(event))return i18nT('Pazaryeri ürün bilgileri değişti');
 if(event.purchaseImportId||event.events?.includes('purchase_price_import_completed'))return i18nT('Alış fiyatı aktarımı');
 if(paymentOutcome(event))return i18nT(event.operation==='approved'?'Hakediş onaylandı':'Hakediş onayı bekleniyor');
 if(event.events?.includes('store_setup_started'))return i18nT('Mağaza aktarımı başladı');
 if(event.events?.includes('store_setup_issue'))return i18nT('Mağaza aktarımında sorun oluştu');
 if(event.events?.includes('store_setup_completed'))return i18nT('Mağaza kurulumu tamamlandı');
 return marketplaceImportTitle(event)||inventoryNotificationTitle(event)||(isUpcomingPayoutNotice(event)?i18nT('Hakediş tutarı değişti'):event.events?.includes('payment_updated')?i18nT('Hakediş bildirimi'):event.reconciliation?i18nT('Sipariş mutabakatı'):i18nT('Sipariş işlemi'));
}
