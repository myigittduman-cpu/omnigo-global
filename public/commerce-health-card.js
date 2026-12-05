import {esc} from './ui.js';
import {currentLocale,t} from './i18n.js';

const providers={
 parasut:['Paraşüt','parasut-mark.webp','accounting'],paytr:['PayTR','paytr-mark.png','payments'],iyzico:['iyzico','iyzico-mark.png','payments']
};
const statuses={
 disabled:'Test bağlantıları kapalı',unconfigured:'Test hesabı bağlanmadı',unreadable:'Bağlantı okunamadı',
 authorization:'Test yetkisi gerekli',configured:'Test bilgileri kayıtlı',verified:'Test işlemi doğrulandı',failed:'Son test işlemi başarısız',unknown:'Durum okunamadı'
};
const operations={oauth:'Yetkilendirme',inventory_read:'Stok okuma',stock_preview:'Stok eşleştirme',invoice:'Fatura',checkout:'Ödeme başlatma',retrieve:'Ödeme sonucu'};

export const commerceProviderName=provider=>Object.hasOwn(providers,provider)?providers[provider][0]:null;
export function commerceHealthCards(report,section){
 return Object.entries(providers).filter(([,item])=>item[2]===section).map(([provider,[name,asset]])=>{
  const item=report?.items?.find(record=>record.provider===provider);
  const state=item?.state??'unknown';
  const tone=state==='verified'?'ready':['failed','unreadable','unknown'].includes(state)?'error':'inactive';
  const last=item?.lastSuccess?new Date(item.lastSuccess*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
  return `<article class="health-card commerce-health-card"><div class="health-card-body health-card-scroll">
   <h3 class="health-marketplace-heading"><span class="commerce-health-logo" data-provider="${provider}"><img src="/assets/${asset}" alt="${name}" width="90" height="34" loading="lazy"></span></h3>
   <span class="health-badge ${tone}">${t(statuses[state]||statuses.unknown)}</span>
   <dl><div><dt>${t('Canlı bağlantı')}</dt><dd>${t(item?item.liveEnabled?'Açık':'Kapalı':'Durum okunamadı')}</dd></div>
   <div><dt>${t('Son işlem')}</dt><dd>${item?.operation?esc(t(operations[item.operation]||item.operation)):'—'}</dd></div>
   <div><dt>${t('Son başarılı test')}</dt><dd>${esc(last)}</dd></div></dl></div>
   <div class="health-card-actions"><button type="button" class="btn" data-commerce-health-refresh="${provider}">${t('Durumu yenile')}</button><button type="button" class="btn" data-commerce-health-manual="${provider}">${t('Manuel kontrol')}</button></div></article>`;
 }).join('');
}

export function commerceHealthDetails(report,selectedProvider){
 const rows=Object.entries(providers).filter(([provider])=>provider===selectedProvider).map(([provider,[name]])=>{
  const item=report?.items?.find(record=>record.provider===provider);
  const state=esc(t(statuses[item?.state]||statuses.unknown));
  const checked=item?.lastSuccess?new Date(item.lastSuccess*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
  const operation=item?.operation?esc(t(operations[item.operation]||item.operation)):'—';
  return `<tr><th scope="row">${name}</th><td>${state}</td><td>${item?item.liveEnabled?'Açık':'Kapalı':'Durum okunamadı'}</td><td>${operation}</td><td>${esc(checked)}</td></tr>`;
 }).join('');
 return `<p>Seçili mağazanın kayıtlı bağlantı durumunu ve son test sonuçlarını gösterir.</p>
 <div class="inventory-table-wrap" tabindex="0" aria-label="Muhasebe ve ödeme sistemi kontrol sonuçları">
 <table class="corporate-table"><thead><tr><th scope="col">Sağlayıcı</th><th scope="col">Test durumu</th><th scope="col">Canlı bağlantı</th><th scope="col">Son işlem</th><th scope="col">Son başarılı test</th></tr></thead>
 <tbody>${rows}</tbody></table></div>`;
}
