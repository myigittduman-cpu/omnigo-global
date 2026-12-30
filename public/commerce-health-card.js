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

// Only the server can associate provider evidence with the selected store.
function providerEvidence(item){
 const data=item?.evidence;
 if(!data)return null;
 const count=value=>Number.isSafeInteger(value)&&value>=0;
 const date=new Date(data.checkedAt*1000);
 const checked=count(data.checkedAt)&&data.checkedAt>0&&Number.isFinite(date.getTime())
  ?date.toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):null;
 const result=(scope,status,tone,notes=[],time=null)=>({scope:t(scope),status:t(status),tone,notes,checked:time});
 if(item.provider==='parasut'){
  const scope='Ana depo stokları';
  const held=data.held===true?[t('Pazaryerlerine stok gönderimi kapalı.')]:[];
  if(!checked||!['ready','stale','mismatch'].includes(data.state)||![data.active,data.archived,data.missing].every(count)||data.missing>data.active)
   return result(scope,'Stoklar doğrulanamadı','error',held);
  const notes=[`${data.active} ${t('aktif')} · ${data.archived} ${t('arşivli')}`];
  if(data.missing)notes.push(`${t('Miktarı doğrulanamayan aktif kart')} · ${data.missing}`);
  if(data.state==='mismatch'&&count(data.differences)&&data.differences)notes.push(`${t('Farklı kart')} · ${data.differences}`);
  notes.push(...held);
  if(data.state==='mismatch')return result(scope,'Stok kartlarında fark var','error',notes,checked);
  if(data.state==='stale')return result(scope,'Depo verisi güncel değil','stale',notes,checked);
  return result(scope,'Ana depo okundu','ready',notes,checked);
 }
 if(item.provider==='paytr'){
  const scope='Resmî hakediş dökümü';
  const until=typeof data.until==='string'&&/^\d{4}-\d{2}-\d{2}$/.test(data.until)?new Date(data.until+'T00:00:00Z'):null;
  if(!checked||!['ready','stale','no_records'].includes(data.state)||!count(data.count)||!until||
     !Number.isFinite(until.getTime())||until.toISOString().slice(0,10)!==data.until||(data.state==='no_records'&&data.count>0))
   return result(scope,'Döküm doğrulanamadı','error');
  const notes=[`${t('Dönem sonu')} · ${until.toLocaleDateString(currentLocale(),{timeZone:'UTC'})}`];
  if(data.state==='stale')return result(scope,'Döküm güncel değil','stale',notes,checked);
  if(!data.count)return result(scope,'Planlı hakediş yok','ready',notes,checked);
  notes.unshift(`${t('Planlı hakediş')} · ${data.count}`);
  return result(scope,'Hakediş dökümü okundu','ready',notes,checked);
 }
 return data.state==='disabled'?result('Ödeme sistemi','Devre dışı','inactive'):result('Ödeme sistemi','Durum okunamadı','error');
}

function evidenceDetails(records){
 if(!records.some(({item})=>item?.evidence))return null;
 const rows=records.map(({name,item})=>{
  const evidence=providerEvidence(item);
  if(!evidence)return `<tr><th scope="row">${name}</th><td>${t('Test durumu')}</td><td>${esc(t(statuses[item?.state]||statuses.unknown))}</td><td>—</td><td>—</td></tr>`;
  const {scope,status,notes,checked}=evidence;
  return `<tr><th scope="row">${name}</th><td>${esc(scope)}</td><td>${esc(status)}</td><td>${notes.map(esc).join('<br>')||'—'}</td><td>${esc(checked||'—')}</td></tr>`;
 }).join('');
 return `<p>${t('Bu kontrol satış, tahsilat veya fatura gönderimini doğrulamaz.')}</p>
 <div class="inventory-table-wrap" tabindex="0" aria-label="Muhasebe ve ödeme sistemi kontrol sonuçları">
 <table class="corporate-table"><thead><tr>${['Sağlayıcı','Kapsam','Durum','Ayrıntılar','Son okuma'].map(label=>`<th scope="col">${t(label)}</th>`).join('')}</tr></thead>
 <tbody>${rows}</tbody></table></div>`;
}

export const commerceProviderName=provider=>Object.hasOwn(providers,provider)?providers[provider][0]:null;
export function commerceHealthCards(report,section){
 return Object.entries(providers).filter(([,item])=>item[2]===section).map(([provider,[name,asset]])=>{
  const item=report?.items?.find(record=>record.provider===provider);
  const evidence=providerEvidence(item);
  const state=item?.state??'unknown';
  const tone=evidence?.tone??(state==='verified'?'ready':['failed','unreadable','unknown'].includes(state)?'error':'inactive');
  const last=item?.lastSuccess?new Date(item.lastSuccess*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
  return `<article class="health-card commerce-health-card"><div class="health-card-body health-card-scroll">
   <h3 class="health-marketplace-heading"><span class="commerce-health-logo" data-provider="${provider}"><img src="/assets/${asset}" alt="${name}" width="90" height="34" loading="lazy"></span></h3>
   <span class="health-badge ${tone}">${esc(evidence?.status??t(statuses[state]||statuses.unknown))}</span>
   ${evidence?`<dl><div><dt>${t('Kapsam')}</dt><dd>${esc(evidence.scope)}</dd></div>
   ${evidence.notes.length?`<div><dt>${t('Ayrıntılar')}</dt><dd>${evidence.notes.map(esc).join('<br>')}</dd></div>`:''}
   ${evidence.checked?`<div><dt>${t('Son okuma')}</dt><dd>${esc(evidence.checked)}</dd></div>`:''}</dl>`:
   `<dl><div><dt>${t('Canlı bağlantı')}</dt><dd>${t(item?item.liveEnabled?'Açık':'Kapalı':'Durum okunamadı')}</dd></div>
   <div><dt>${t('Son işlem')}</dt><dd>${item?.operation?esc(t(operations[item.operation]||item.operation)):'—'}</dd></div>
   <div><dt>${t('Son başarılı test')}</dt><dd>${esc(last)}</dd></div></dl>`}</div>
   <div class="health-card-actions"><button type="button" class="btn" data-commerce-health-refresh="${provider}">${t('Durumu yenile')}</button><button type="button" class="btn" data-commerce-health-manual="${provider}">${t('Manuel kontrol')}</button></div></article>`;
 }).join('');
}

export function commerceHealthDetails(report,selectedProvider){
 const name=commerceProviderName(selectedProvider);
 const details=name&&evidenceDetails([{name,item:report?.items?.find(record=>record.provider===selectedProvider)}]);
 if(details)return details;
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
