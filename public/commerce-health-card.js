import {esc} from './ui.js';
import {currentLocale,t} from './i18n.js';

const providers={
 parasut:['Paraşüt','parasut-mark.webp'],paytr:['PayTR','paytr-mark.png'],iyzico:['iyzico','iyzico-mark.png']
};
const statuses={
 disabled:'Test bağlantıları kapalı',unconfigured:'Test hesabı bağlanmadı',unreadable:'Bağlantı okunamadı',
 authorization:'Test yetkisi gerekli',configured:'Test bilgileri kayıtlı',verified:'Test işlemi doğrulandı',failed:'Son test işlemi başarısız',unknown:'Durum okunamadı'
};
const operations={oauth:'Yetkilendirme',inventory_read:'Stok okuma',stock_preview:'Stok eşleştirme',invoice:'Fatura',checkout:'Ödeme başlatma',retrieve:'Ödeme sonucu'};

export function commerceHealthCard(report){
 if(!report)return '';
 const rows=Object.entries(providers).map(([provider,[name,asset]])=>{
  const item=report.items?.find(record=>record.provider===provider);
  const state=item?.state??'unknown';
  const tone=state==='verified'?'ready':['failed','unreadable','unknown'].includes(state)?'error':'inactive';
  const last=item?.lastSuccess?new Date(item.lastSuccess*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
  return `<li><div class="commerce-health-heading"><span class="commerce-health-logo" data-provider="${provider}"><img src="/assets/${asset}" alt="${name}" width="90" height="34" loading="lazy"></span>
   <span class="health-badge ${tone}">${t(statuses[state]||statuses.unknown)}</span></div>
   <small>${t(item?.liveEnabled?'Canlı bağlantı açık':'Canlı bağlantı kapalı')}${item?.operation?' · '+esc(t(operations[item.operation]||item.operation)):''}</small>
   ${item?.lastSuccess?`<small>${t('Son başarılı test')} · ${esc(last)}</small>`:''}</li>`;
 }).join('');
 return `<article class="health-card commerce-health-card"><h3 class="health-marketplace-heading">${t('Muhasebe ve ödeme sistemleri')}</h3>
  <ul class="health-services">${rows}</ul><div class="health-card-actions"><button type="button" class="btn" data-commerce-health-refresh>Durumu yenile</button><button type="button" class="btn" data-commerce-health-manual>Manuel kontrol</button></div></article>`;
}

export function commerceHealthDetails(report){
 const rows=Object.entries(providers).map(([provider,[name]])=>{
  const item=report.items?.find(record=>record.provider===provider);
  const state=esc(t(statuses[item?.state]||statuses.unknown));
  const checked=item?.lastSuccess?new Date(item.lastSuccess*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
  const operation=item?.operation?esc(t(operations[item.operation]||item.operation)):'—';
  return `<tr><th scope="row">${name}</th><td>${state}</td><td>${item?.liveEnabled?'Açık':'Kapalı'}</td><td>${operation}</td><td>${esc(checked)}</td></tr>`;
 }).join('');
 return `<p>Seçili mağazanın kayıtlı bağlantı durumunu ve son test sonuçlarını gösterir.</p>
 <div class="inventory-table-wrap" tabindex="0" aria-label="Muhasebe ve ödeme sistemi kontrol sonuçları">
 <table class="corporate-table"><thead><tr><th scope="col">Sağlayıcı</th><th scope="col">Test durumu</th><th scope="col">Canlı bağlantı</th><th scope="col">Son işlem</th><th scope="col">Son başarılı test</th></tr></thead>
 <tbody>${rows}</tbody></table></div>`;
}
