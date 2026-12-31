import {isVizyonaStore,vizyonaWeb,webChannel} from './marketplace-branding.js';
import {catalogNoticeButton} from './catalog-notices.js';
import {loadingState} from './content-state.js';
import {labelMap as localizedLabels} from './i18n.js';
import {connectionMessage} from './status-label.js';
import {currentLocale} from './i18n.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {esc,platform} from './ui.js';
import {healthActionButtons} from './connection-health-actions.js';
import {commerceHealthCards} from './commerce-health-card.js';
import {withWarehouse,warehousePanel} from './warehouse-health.js';
const labels=localizedLabels({no_records:'Hakediş kaydı yok',not_configured:'Bağlantı bekliyor',error:'Kontrol gerekli',missing_queue:'Kuyruk eksik',idle:'Aktarım başlatılmadı',unverified:'API kapsamı doğrulanmadı',seller_panel:'Satıcı panelinde',waiting:'İlk aktarım bekleniyor',running:'Aktarılıyor',retry:'Yeniden deneme bekliyor',stale:'Güncel değil',probe:'Kısmi kapsam',ready:'Aktarım sağlıklı',manual:'Manuel',on_demand:'İstek üzerine',inbox_open:'Sekme açıldığında',scan_queued:'Sırada',inactive:'Pasif'});
const controlTime=last=>last&&Number.isFinite(Date.parse(last))?new Date(last).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul',day:'2-digit',month:'2-digit',year:'numeric',hour:'2-digit',minute:'2-digit'}):'';
const timestamp=value=>value&&Number.isFinite(new Date(value).getTime())?new Date(value).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
const serviceLabels={catalog:'Ürün ve stok okuması',questions:'Pazaryeri soruları',payouts:'Yaklaşan hakedişler',requests:'İptal ve iade talepleri'};
const warningStates=new Set(['error','missing_queue','retry','stale']);
const healthyWindow=15*60*1000;
const failureLimit=3;
const readAge=(lastSuccess,checkedAt)=>Date.parse(checkedAt)-Date.parse(lastSuccess);
function payoutInfo(service){
 if(!service)return null;
 const last=Number.isFinite(Date.parse(service.lastSuccessAt))?service.lastSuccessAt:null;
 const estimated=service.coverage==='estimated_payouts';
 const verified=estimated&&Boolean(last)&&service.status==='probe'&&service.readVerified===true;
 const note=service.status==='no_records'?i18nT('Taranan dönemde hakediş kaydı bulunmuyor.'):
  verified||(estimated&&last&&service.status==='ready')?i18nT('Tahmini hakedişler doğrulandı.'):'';
 const time=controlTime(last);
 return {last,verified,note,time,description:time?i18nT('Son başarılı kontrol')+' · '+time:''};
}
function readStatus(status,lastSuccess,checkedAt,{lastProgressAt,failedScans}={}){
 const hasSuccess=Number.isFinite(Date.parse(lastSuccess));
 const fresh=readAge(lastSuccess,checkedAt)<healthyWindow||
  (hasSuccess&&readAge(lastProgressAt,checkedAt)<healthyWindow);
 if(status==='running'){
  if(failedScans>=failureLimit)return 'error';
  return fresh?'ready':hasSuccess?'stale':'waiting';
 }
 if(status==='stale'&&fresh)return 'ready';
 if(status==='retry'&&failedScans>=failureLimit)return 'error';
 if(['error','retry'].includes(status)&&failedScans>0&&failedScans<failureLimit){
  return fresh?'ready':hasSuccess?'stale':'waiting';
 }
 return status;
}
function connectionPresentation(item,checkedAt){
 if(item.direct)return item;
 const failedScans=Number(item.attempts)-(item.queueState==='running'?1:0);
 const orderStatus=item.status==='error'&&item.queueState==='running'&&failedScans===0?'running':item.status;
 const status=item.active?readStatus(orderStatus,item.lastSuccessAt,checkedAt,{failedScans}):'inactive';
 const message=status==='stale'?i18nT('Son başarılı sipariş kontrolünün üzerinden en az 15 dakika geçti.'):
  status==='ready'&&item.status!==status?i18nT('Son sipariş aktarımı başarılı.'):
  status==='waiting'&&item.status!==status?'':connectionMessage(item.message);
 const services=Object.fromEntries(Object.entries(item.services??{}).map(([key,service])=>{
  const serviceStatus=readStatus(service.status,service.lastSuccessAt,checkedAt,service);
  return [key,{...service,status:serviceStatus,message:serviceStatus===service.status||serviceStatus==='error'?service.message:null}];
 }));
 return {...item,status,message,services};
}
function panelTarget(item){
 const store=new Map([[1,'vizyona'],[2,'terzioglu'],[4,'fiesta']]).get(Number(item.companyId));
 const provider=new Map([['PTT AVM','ptt'],['idefix','idefix'],['Çiçeksepeti','cicek']]).get(item.channel);
 if(!store||!provider||(provider==='cicek'&&store!=='fiesta')||!item.active||item.readOnly||
  item.status==='not_configured'||!item.services?.payouts)return '';
 return 'omnigo-'+store+'-'+provider+'://renew/';
}

function panelControl(item,checkedAt){
 const target=panelTarget(item);
 if(!target)return '';
 const service=item.services.payouts;
 const info=payoutInfo(service);
 const age=Date.parse(checkedAt)-Date.parse(info.last);
 // Idefix can verify order earnings independently of the estimated payment report.
 const earningsOnly=item.channel==='idefix'&&service.readVerified===true&&service.coverage!=='estimated_payouts';
 const fresh=!earningsOnly&&age>=0&&age<=30*60*1000&&['ready','probe','no_records'].includes(service.status)
  &&(service.readVerified===true||service.coverage==='estimated_payouts'&&service.status!=='probe');
 return i18nHtml`<section data-panel-session class="report-note">
  <strong role="status">${fresh?i18nT('Hakediş kontrolü güncel'):i18nT('Ek ödeme takvimi henüz doğrulanmadı')}</strong>
  <p>${esc(earningsOnly?i18nT('API sipariş kazançlarını doğruladı. Bu kontrol ödeme tarihlerini kapsamaz.'):(info.description||i18nT('Henüz doğrulanmış okuma yok.')))}</p>
  <a class="btn secondary" href="${target}">Oturumu Yenile</a>
  <p>Yetkili Windows bilgisayarında açılır. Mağazayı kontrol edin. SMS kodunu yalnızca pazaryerinin kendi ekranına girin. Girişten sonra özel pencereyi kapatın.</p>
 </section>`;
}

function recoveryAction(item,key,admin){
 if(item.readOnly)return '';
 if(!item.active||item.status==='not_configured')return '';
 if(key==='updates'&&item.channel==='idefix'&&item.updatesEnabled!==false&&item.writeApprovalPending===true){
  return i18nHtml`<p class="report-note">İdefix test ortamında stok/fiyat gönderimini doğrulayın. İşlem sonucunu kontrol edip gönderim yetkisini etkinleştirin.</p>
   <a class="btn secondary" data-health-recovery href="https://satici.idefix.com/support" target="_blank" rel="noopener noreferrer" title="Yeni sekmede açılır">İdefix desteğini aç ↗</a>`;
 }
 if(key!=='payouts')return '';
 const payout=item.services?.payouts;
 if(item.channel==='Pazarama'&&warningStates.has(payout?.status)&&/\bMER-2\b/.test(payout.message??'')){
  return i18nHtml`<p class="report-note">MER-2 nedeniyle takvim doğrulanamadı. Mutabakat raporunu kontrol edin. Hata sürerse kodu ve tarih aralığını Pazarama desteğine iletin.</p>
   <a class="btn secondary" data-health-recovery href="https://isortagim.pazarama.com/invoice/reconciliation-report" target="_blank" rel="noopener noreferrer" title="Yeni sekmede açılır">Pazarama’da raporu aç ↗</a>`;
 }
 if(item.channel==='PTT AVM'&&['stale','manual'].includes(payout?.status)&&!payout.readVerified){
  const instruction=admin
   ?i18nT('Sunucu oturumu için pazaryeri kartında Oturumu Yenile düğmesini kullanın.')
   :i18nT('PTT AVM mağazanızın ödeme takvimini inceleyin. Omnigo ekibinden Hakediş Aktarımı eklentisindeki “Şimdi kontrol et” düğmesiyle veriyi yenilemesini isteyin.');
  return i18nHtml`<p class="report-note">${esc(instruction)}</p>
   <a class="btn secondary" data-health-recovery href="https://merchant.pttavm.com/accounting/payoff/future-payments" target="_blank" rel="noopener noreferrer" title="Yeni sekmede açılır">PTT AVM hakedişlerini aç ↗</a>`;
 }
 return '';
}
function systemHealth(items,company,showStockUpdates){
 const active=items.filter(item=>item.active&&item.status!=='not_configured');
 const latest=Math.max(...active.map(item=>Date.parse(item.lastSuccessAt)).filter(Number.isFinite));
 const pending=active.filter(item=>['running','waiting','retry','scan_queued'].includes(item.status)).length;
 const listings=showStockUpdates&&Number.isInteger(company.pendingListings)?company.pendingListings:null;
 const shipping={
  permission_required:'Amazon teslimat raporuna erişim reddedildi. Direct-to-Consumer Shipping (Restricted) rolünü kontrol edin. Rol eklendiyse Satıcı Merkezi’nde uygulamayı yeniden yetkilendirin.',
  requested:'Amazon teslimat raporu hazırlanıyor.',
  retry:'Amazon teslimat raporu yeniden denenecek.',
  unavailable:'Amazon teslimat raporu alınamadı. Satıcı Merkezi’nde rapor durumunu kontrol edin.',
  unmatched:'Amazon teslimat raporunda eşleşme bulunamadı. Alıcı bilgilerini Satıcı Merkezi’nde kontrol edin.',
  matched:'Son Amazon teslimat raporunda eşleşme bulundu.'
 };
 const notes=active.flatMap(item=>{
  const messages=[];
  if(item.provider==='amazontr'&&Object.hasOwn(shipping,item.shippingReportStatus))messages.push(shipping[item.shippingReportStatus]);
  if(warningStates.has(item.status))messages.push(item.status==='missing_queue'?'Sipariş aktarım kuyruğunu kontrol edin.':'Sipariş aktarımı için bağlantıyı ve son denemeyi kontrol edin.');
  if(showStockUpdates&&item.updatesEnabled){
   if(item.updateResult==='error')messages.push('Stok veya fiyat doğrulanamadı. Yeniden göndermeden önce pazaryeri değerlerini karşılaştırın.');
   if(item.updateResult==='updating')messages.push('Stok veya fiyat için geri doğrulama bekleniyor.');
   if(item.updateResult==='price_only')messages.push('Fiyat doğrulandı. Stok doğrulaması bekleniyor.');
   if(item.updateResult==='stock_only')messages.push('Stok doğrulandı. Fiyat doğrulaması bekleniyor.');
  }
  return messages.map(message=>i18nHtml`<p class="report-note"><strong>${esc(item.channel)}</strong> · ${esc(i18nT(message))}</p>`);
 });
 const writes=showStockUpdates?active.filter(item=>item.updatesEnabled):[];
 return i18nHtml`<section class="report-panel" aria-label="Entegrasyon ve Sistem Sağlığı">
  <div class="report-section-title"><h2>Entegrasyon ve Sistem Sağlığı</h2></div>
  <p class="report-note">Son başarılı sipariş kontrolü ${timestamp(Number.isFinite(latest)?latest:null)} · Aktarımı süren veya bekleyen kanal ${pending}
  ${listings===null?'':i18nHtml` · Stok eşitlemesi bekleyen yeni ilan ${listings}`}
  ${writes.length?i18nHtml` · Stok ve fiyat geri doğrulaması ${writes.filter(item=>item.updateResult==='ready').length}/${writes.length} kanal`:''}</p>
  ${notes.join('')}</section>`;
}

function healthChart(items,checkedAt,showStockUpdates,admin,warehouse){
 const stock=warehouse?{catalog:'Ürün eşleştirme',updates:'Stok gönderimi',price:'Fiyat işlemi'}:{catalog:'Ürün ve katalog',updates:'Stok ve fiyat güncelleme'};
 const services = {orders:'Sipariş ve mutabakat',...stock,questions:'Müşteri iletişimi',requests:'İptal ve iade',payouts:'Finans ve hakediş'};
 if(!showStockUpdates)delete services.updates;
 const rows = items.map(item=>{
  const awaitingApi = /^f[iİı]esta ankastre$/iu.test(item.companyName?.trim()??'')
   && ['PTT AVM','idefix'].includes(item.channel)
   && /(?:^|\D)(?:401|403)(?:\D|$)/.test(item.catalogRead?.error??'');
  const cells = Object.entries(services).map(([key,title])=>{
   const diagnostic=item.warehouse?.[key];
   const status = key === 'orders' ? (item.active ? item.status : 'inactive') : item.services?.[key]?.status;
   // Direct checks require confirmed matches; legacy rows retain their transfer status.
   const checked = item.reconciliation?.directCheck ? ['healthy','empty'].includes(item.reconciliation.state) : item.reconciliation?.state!=='issue';
   const healthy = Boolean(item.active) && status === 'ready' && (key !== 'orders' || checked);
   const scope = {orders:'Sipariş',questions:'Sorular',payouts:'Yaklaşan hakediş'};
   const base = status ? (scope[key] ? scope[key]+' · ' : '')+(status==='unused'?'Kullanılmıyor':labels[status]||'Durum bilinmiyor') : 'Durum raporlanmıyor';
   const reconciliation = key==='orders' && item.reconciliation ? ({healthy:'Mutabakat sağlandı',issue:'Mutabakat farkı var',empty:'Taranan dönemde sipariş yok',stale:'Mutabakat güncel değil',retry:'Mutabakat yeniden denenecek'}[item.reconciliation.state]||'Mutabakat bekleniyor') : '';
   const text = reconciliation ? base+' · '+reconciliation : base;
   let failed = item.active && (status === 'error' || status === 'missing_queue' || (key === 'orders' && item.reconciliation?.state === 'issue'));
   let symbol = healthy ? '✓' : failed ? '✕' : (status === 'ready' ? reconciliation || 'Henüz doğrulanmadı' : labels[status] || (item.direct?'Kullanılmıyor':'Henüz doğrulanmadı'));
   let hint = key==='orders' && item.message ? text+' · '+item.message : item.services?.[key]?.message || text;
   if(key==='orders'&&status==='ready'&&item.reconciliation?.sourceAction==='missingPhone'){
    failed=false;
    symbol=i18nT('Teslimat telefonu bekleniyor');
    hint=i18nT('Sipariş okundu. Teslimat telefonu pazaryerinden yeniden kontrol ediliyor. Telefon geldiğinde eksik sevkiyat satırı otomatik oluşturulur.');
   }
   if(key === 'updates'&&!diagnostic){
    const enabled=item.updatesEnabled!==false;
    failed=enabled && item.updateResult==='error';
    symbol=!enabled?'Kullanılmıyor':failed?'✕':item.updateResult==='ready'?'✓':
     item.updateResult==='updating'?'Güncelleniyor':item.updateResult==='stock_only'?'Stok doğrulandı · Fiyat bekleniyor':
     item.updateResult==='price_only'?'Fiyat doğrulandı · Stok bekleniyor':'Henüz doğrulanmadı';
    hint=failed?'Son stok veya fiyat işlemi kontrol bekliyor':symbol==='✓'?'Güncel stok ve fiyat doğrulandı':symbol;
    if(enabled && item.updateOperations){
     const outcomes={updating:'güncelleniyor',succeeded:'doğrulandı',failed:'başarısız',uncertain:'sonuç belirsiz',unverified:'doğrulama bekliyor',closed:'ilan kapalı olduğu için doğrulanamadı'};
     const parts=Object.entries({stock:'Stok',price:'Fiyat'}).map(([operation,label])=>label+' '+(outcomes[item.updateOperations[operation]]||outcomes.unverified));
     hint=parts.join(' · ');
     if(failed)symbol=hint;
     if(item.updateResult==='price_closed')symbol='Son işlemde ilan kapalı';
     if(!Object.keys(item.updateOperations).length && item.catalogEmpty && !item.catalogRead?.error && readAge(item.catalogRead?.last_success,checkedAt)<healthyWindow){
      symbol='Güncellenecek ilan yok';hint='Son tamamlanan katalog sorgusunda bu mağazaya ait ilan bulunamadı.';
     }
     if(item.writeApprovalPending){symbol='Gönderim yetkisi bekleniyor';hint=symbol+' · '+hint;}
     const availability={
      no_listing:['Güncellenecek ilan yok','Son katalog okumasında güncellenebilecek bir ilan bulunamadı.'],
      no_open_listing:['Satışa açık ilan yok','Katalogdaki ilanlar satışa kapalı.'],
      zero_stock:['Stok 0 · Fiyat testi bekliyor','Koçtaş ilanlarının adedi sıfır. Mevcut fiyat gönderimi henüz doğrulanmadı.'],
      catalog_running:['Katalog aktarılıyor','Gönderim kontrolü için katalog okumasının tamamlanması bekleniyor.'],
      send_untested:['Gönderim testi bekliyor','Katalogda satışa açık ilan var. Stok ve fiyat gönderimi henüz doğrulanmadı.'],
     }[item.writeAvailability];
     if(availability&&!item.writeApprovalPending&&!item.updateResult)[symbol,hint]=availability;
     if(item.writeAvailability==='zero_stock'&&item.updateResult==='price_only'){
      symbol='Fiyat doğrulandı · Stok 0';hint='Fiyat gönderimi doğrulandı. Koçtaş ilanlarının stok adedi sıfır.';
     }
     const catalogueChecked=['no_listing','no_open_listing'].includes(item.writeAvailability)
      ||item.writeAvailability==='zero_stock'&&item.updateResult==='price_only';
     if(catalogueChecked&&!item.writeApprovalPending&&[null,undefined,'price_only','price_closed'].includes(item.updateResult)){
      symbol='✓';
      hint=item.writeAvailability==='zero_stock'?hint:availability[1];
     }
    }
    if(item.marketplaceReadAt){
     const read='Pazaryeri okuması güncel · '+timestamp(item.marketplaceReadAt);
     if(!enabled&&item.externalStockOwner)symbol='Entegra · Güncel okuma';
     else if(enabled&&!item.writeApprovalPending&&(!item.updateResult||['price_only','stock_only','unverified','price_closed'].includes(item.updateResult))&&!['no_listing','no_open_listing','zero_stock'].includes(item.writeAvailability))symbol='Pazaryerinden güncel';
     hint=hint===symbol?read:hint+' · '+read;
    }
   }
   if(key==='catalog'&&item.direct)hint=item.services?.catalog?.error||hint;
   if(key==='catalog'&&!item.direct&&!diagnostic){
    const read = item.catalogRead || {};
    const attempts=Number(read.attempts);
    failed = Boolean(read.error) && attempts>=failureLimit;
    const partial=read.error&&!(attempts>0);
    const stale=readAge(read.last_success,checkedAt)>=healthyWindow;
    symbol = failed ? '✕' : partial ? 'Kısmi okuma' : stale ? labels.stale : read.last_success ? '✓' : 'Henüz doğrulanmadı';
    hint = (failed||partial?read.error:null) || (read.last_success ? 'Son başarılı okuma · '+timestamp(read.last_success) : symbol);
   }
   if(awaitingApi&&failed){
    failed=false;
    symbol=i18nT('API Bekleniyor');
    hint=symbol;
   }
   const service=item.services?.[key];
   const payout=key==='payouts'?payoutInfo(service):null;
   if(payout?.note&&!service.message)hint=payout.note;
   if(item.active && status==='probe' && service?.readVerified===true && (payout?payout.last:service.lastSuccessAt) && !failed){
    symbol='✓';
    if(!payout?.verified)hint=[labels.probe,hint].join(' · ');
   }
   const grace=diagnostic||status==='no_records'?null:item.healthGrace?.[key];
   const holding=Number.isFinite(grace?.until)&&Date.parse(checkedAt)<grace.until*1000;
   if(holding){
    symbol='✓';
    failed=false;
    hint=i18nT('Son doğrulanmış sonuç gösteriliyor. Arka planda yeniden kontrol sürüyor.')+' '+hint;
   }else if(grace?.issue){
    symbol='✕';
    failed=true;
   }
   if(diagnostic){
    failed=diagnostic.tone==='error';
    symbol=diagnostic.label;
    hint=diagnostic.hint;
   }
   const last=diagnostic?diagnostic.at:key==='orders'?item.lastSuccessAt:key==='catalog'?(item.catalogRead?.last_success??service?.lastSuccessAt):key==='updates'?item.marketplaceReadAt:payout?payout.last:service?.lastSuccessAt;
   const time=controlTime(last);
   const label=i18nT(diagnostic?.caption??(key==='updates'?'Son pazaryeri okuması':'Son başarılı kontrol'));
   const description=label+' · '+(time||i18nT('Henüz doğrulanmış okuma yok.'));
   const next=diagnostic?null:key==='orders'?item.nextRunAt:service?.nextRunAt;
   const state=holding?i18nT('Yeniden kontrol ediliyor'):symbol==='✓'?i18nT('Doğrulandı'):symbol==='✕'?i18nT('Kontrol gerekli'):symbol;
   const headline=i18nText`${item.channel} · ${title}`;
   const shopifyInbox=admin&&!item.readOnly&&item.active&&item.channel==='Shopify'&&key==='questions'&&status==='seller_panel'
    ?i18nHtml`<p class="report-note"><a href="https://inbox.shopify.com/" target="_blank" rel="noopener noreferrer">Shopify Inbox’ı aç</a></p>`:'';
   const amazonAction=!item.readOnly&&item.channel==='Amazon Türkiye'&&['questions','requests'].includes(key)
    ?i18nHtml`<p class="report-note">${i18nT(key==='questions'?'Seller Central → Alıcı-satıcı mesajları':'Seller Central → Siparişler → İadeleri yönet')} <a href="https://sellercentral.amazon.com.tr/" target="_blank" rel="noopener noreferrer">Seller Central’ı aç</a></p>`:'';
   return i18nHtml`<td><small class="health-mobile-label">${i18nT(title)}</small>
    <button type="button" class="health-matrix-cell" data-health-matrix-cell="${esc(item.channel+':'+key)}" aria-pressed="false" aria-controls="health-matrix-detail" aria-label="${esc([headline,state,description].filter(Boolean).join(' · '))}"><span ${diagnostic?`data-tone="${diagnostic.tone}"`:''} title="${esc(hint)}" aria-label="${esc(hint)}" class="${symbol==='✓'?'health-result is-healthy':failed?'health-result needs-check':'health-neutral'}">${esc(symbol)}</span> <small title="${esc(description)}">${esc(time||'—')}</small></button>
    <template><header class="health-matrix-detail-head"><h3>${esc(headline)}</h3><span class="health-badge ${symbol==='✓'?'ready':failed?'error':'waiting'}">${esc(state)}</span></header>
     ${recoveryAction(item,key,admin)}
     <dl><div><dt>${esc(label)}</dt><dd>${timestamp(last)}</dd></div><div><dt>Kaynak durumu</dt><dd>${esc(hint)}</dd></div><div><dt>Sonraki deneme</dt><dd>${timestamp(next)}</dd></div>
     ${holding?i18nHtml`<div><dt>Yeniden kontrol süresi</dt><dd>${timestamp(grace.until*1000)}</dd></div>`:''}</dl>${amazonAction}${shopifyInbox}</template></td>`;
  }).join('');
  return i18nHtml`<tr><th scope="row">${platform(item.channel)}</th>${cells}</tr>`;
 }).join('');
 return i18nHtml`<section class="report-panel health-overview" aria-label="Aktarım özeti"><div class="report-section-title health-overview-header"><h2>Aktarım özeti</h2><div class="health-overview-output" data-health-output></div></div>
 <div class="report-table-scroll"><table class="health-matrix"><thead><tr><th scope="col">Pazaryeri</th>${Object.values(services).map(title=>i18nHtml`<th scope="col">${i18nT(title)}</th>`).join('')}</tr></thead><tbody>${rows}</tbody></table></div>
 <section id="health-matrix-detail" class="health-matrix-detail" aria-label="Aktarım ayrıntısı" aria-live="polite" hidden></section></section>`;
}

let matrixNotice;
export function selectHealthMatrixCell(root,key,{reveal=false}={}){
 const button=[...root.querySelectorAll('[data-health-matrix-cell]')].find(entry=>entry.dataset.healthMatrixCell===key);
 const panel=root.querySelector('#health-matrix-detail');
 const detail=button?.nextElementSibling;
 if(!panel||!detail?.matches('template'))return;
 const previousSide=reveal?null:matrixNotice?.side;
 const duration=detail.content.querySelector('[data-health-recovery]')?30000:5000;
 const expires=reveal?Date.now()+duration:matrixNotice?.expires;
 matrixNotice?.close();
 if(!expires||expires<=Date.now())return;
 const listeners=new AbortController();
 const close=()=>{
  clearTimeout(timer);
  listeners.abort();

  panel.hidden=true;
  button.setAttribute('aria-pressed','false');
  matrixNotice=null;
 };
 const timer=setTimeout(close,expires-Date.now());
 matrixNotice={close,expires};
 button.setAttribute('aria-pressed','true');
 panel.replaceChildren(detail.content.cloneNode(true));
 panel.hidden=false;
 const recovery=panel.querySelector('[data-health-recovery]');
 if(reveal&&recovery)panel.scrollTop=0;
 const container=panel.parentElement;
 const cellBounds=button.getBoundingClientRect();
 const gap=6;
 const spaceBelow=Math.min(container.getBoundingClientRect().bottom,innerHeight)-cellBounds.bottom;
 const side=previousSide??(spaceBelow>=panel.offsetHeight+gap||cellBounds.top<panel.offsetHeight+gap?'below':'above');
 matrixNotice.side=side;
 const place=()=>{
  const cell=button.getBoundingClientRect();
  const frame=container.getBoundingClientRect();
  const left=cell.left-frame.left-container.clientLeft;
  const top=(side==='below'?cell.bottom+gap:cell.top-panel.offsetHeight-gap)-frame.top-container.clientTop;
  panel.style.left=Math.max(0,Math.min(container.clientWidth-panel.offsetWidth,left))+'px';
  panel.style.top=Math.max(0,Math.min(container.clientHeight-panel.offsetHeight,top))+'px';
 };
 place();
 button.closest('.report-table-scroll')?.addEventListener('scroll',place,{passive:true,signal:listeners.signal});
 document.addEventListener('pointerdown',event=>{
  if(!panel.contains(event.target)&&!button.contains(event.target))close();
 },{capture:true,signal:listeners.signal});
 document.addEventListener('keydown',event=>{
  if(event.key==='Escape'){
   if(recovery&&panel.contains(event.target))button.focus({preventScroll:true});
   close();
  }
  if(recovery&&event.key==='Tab'&&!event.shiftKey&&event.target===button){
   event.preventDefault();
   recovery.focus();
  }
 },{signal:listeners.signal});
}
function serviceList(services={},warehouse){
 const stock=warehouse?Object.entries({catalog:'Ürün eşleştirme',updates:'Stok gönderimi',price:'Fiyat işlemi'}).map(([key,title])=>{
  const {label,tone,hint,at}=warehouse[key];
  return i18nHtml`<li data-service="${key}"><div class="health-detail-heading"><strong>${i18nT(title)}</strong>
   <span class="health-badge ${esc(tone)}">${esc(label)}</span></div>
   <small>${esc(controlTime(at)||'—')}</small>${key==='updates'?i18nHtml`<p class="report-note">${esc(hint)}</p>`:''}</li>`;
 }).join(''):'';
 return i18nHtml`<ul class="health-services">${stock}${Object.keys(serviceLabels).map(key=>{
 if(warehouse&&key==='catalog')return '';
 const service=services[key];
 if(!service)return i18nHtml`<li data-service="${esc(key)}"><div class="health-detail-heading"><strong>${i18nT(serviceLabels[key])}</strong><span>—</span></div></li>`;
 const payout=key==='payouts'?payoutInfo(service):null;
 const status=payout?.verified?'ready':service.status;
 const message=service.message||payout?.note;
 const heading=i18nHtml`<strong>${i18nT(serviceLabels[key])}</strong><span class="health-badge ${esc(status)}">${esc(labels[status])}</span>`;
 return i18nHtml`<li data-service="${esc(key)}"><div class="health-detail-heading">${heading}</div>${payout?.time?i18nHtml`<small>${esc(payout.description)}</small>`:''}${message&&!warningStates.has(status)?i18nHtml`<p class="health-detail report-note">${esc(message)}</p>`:''}</li>`;
 }).join('')}</ul>`;
}
function shipmentWarningDetails(reconciliation){
 const rows=reconciliation.shipmentDetails||[];
 if(!rows.length)return '';
 const reasons={missingPhone:'Teslimat telefonu eksik',missingAddress:'Teslimat adresi eksik',
  missingBuyer:'Siparişi veren kişinin adı eksik',invalidProvince:'Teslimat ili kontrol edilmeli',missingProduct:'Ürün bilgisi eksik'};
 const number=new Intl.NumberFormat(currentLocale());
 const shown=rows.reduce((sum,row)=>sum+row.count,0);
 const hasReason=rows.some(row=>row.reasons.length);
 return i18nHtml`
  <p><strong>Oluşturulamayan sevkiyat kayıtları</strong></p>
  <ul class="health-shipment-warning-list">
   ${rows.map(row=>i18nHtml`<li><strong>Sipariş ${esc(row.order)}</strong>
    ${row.count>1?i18nHtml`<small>${number.format(row.count)} sevkiyat kaydı</small>`:''}
    <p>${row.reasons.map(code=>reasons[code]).filter(Boolean).map(reason=>i18nT(reason)).join(' · ')||i18nT('Oluşmama nedeni doğrulanamadı.')}</p></li>`).join('')}
  </ul>
  ${shown<reconciliation.missingAreas?.shipments?i18nHtml`<p>İlk ${number.format(shown)} sevkiyat kaydı gösteriliyor.</p>`:''}
  ${hasReason?i18nHtml`<p>Eksik teslimat bilgilerini <strong>Teslimatlar → Diğer / Kontrol</strong> bölümünden inceleyin.</p>`:''}`;
}
function marketplaceNotifications(item){
 if(!item.active)return '';
 const warnings=[],successes=[];
 if(warningStates.has(item.status))warnings.push(['Sipariş aktarımı',item.message||labels[item.status]]);
 if(item.status==='ready'&&item.lastSuccessAt)successes.push(['Sipariş aktarımı',item.message||labels.ready,item.lastSuccessAt]);
 for(const [service,data] of Object.entries(item.services??{})){
  if(warningStates.has(data.status))warnings.push([serviceLabels[service],data.error||data.message||labels[data.status]]);
  if(data.status==='ready')successes.push([serviceLabels[service],labels.ready,data.lastSuccessAt]);
 }
 const catalog=item.transfers?.catalog;
 if(!item.services?.catalog&&warningStates.has(catalog?.status)){
  warnings.push([serviceLabels.catalog,item.catalogRead?.error||labels[catalog.status]]);
 }
 if(!item.services?.catalog&&catalog?.status==='ready')successes.push([serviceLabels.catalog,labels.ready,item.catalogRead?.last_success]);
 const reconciliation=item.reconciliation;
 const latestDifference=reconciliation?.state==='issue';
 const priorDifference=reconciliation?.state==='waiting'&&reconciliation.total>0&&reconciliation.checkedAt;
 if(latestDifference||priorDifference){
  const breakdown={missing:'Eksik kayıt',duplicate:'Mükerrer kayıt',amount:'Tutar veya adet farkı',
   unexpected:'Kaynakta bulunmayan kayıt',period:'Dönem farkı',status:'Durum farkı'};
  const format=new Intl.NumberFormat(currentLocale());
  const differences=Object.entries(breakdown).flatMap(([key,label])=>{
   const count=reconciliation.counts?.[key];
   return Number.isSafeInteger(count)&&count>0?[i18nT(label)+' ('+format.format(count)+')']:[];
  });
  for(const [area,label] of Object.entries({orders:'Siparişler',sales:'Satış özeti',deliveries:'Teslimatlar',shipments:'Sevkiyatlar'})){
   const count=reconciliation.missingAreas?.[area];
   if(Number.isSafeInteger(count)&&count>0)differences.push(i18nT(label)+' ('+format.format(count)+')');
  }
  warnings.push([priorDifference?'Son tamamlanan sipariş mutabakatı':'Sipariş mutabakatı',
   differences.join(' · ')||i18nT('Fark bulundu'),reconciliation.checkedAt,shipmentWarningDetails(reconciliation)]);
 }
 if(item.reconciliation?.state==='healthy')successes.push(['Sipariş mutabakatı',i18nT('Kayıtlar eşleşiyor'),item.reconciliation.checkedAt]);
 if(item.updateResult==='error'&&item.updatesEnabled!==false)warnings.push(['Stok ve fiyat güncelleme',i18nT('Son stok veya fiyat işlemi başarısız')]);
 if(item.updateResult==='ready'&&item.updatesEnabled!==false)successes.push(['Stok ve fiyat güncelleme',i18nT('Güncel stok ve fiyat doğrulandı')]);
 const buttons=[
  {tone:'warning',symbol:'!',name:i18nT('Uyarılar'),items:warnings},
  {tone:'success',symbol:'✓',name:i18nT('Olumlu bildirimler'),items:successes},
 ].map(({tone,symbol,name,items})=>items.length?i18nHtml`
  <button type="button" class="health-notice-trigger is-${tone}" data-health-notice aria-haspopup="dialog" title="${esc(name)}"
   aria-label="${esc(i18nText`${item.channel} · ${name}`)}"><span aria-hidden="true">${symbol}</span></button>
  <template data-health-notice-title="${esc(i18nText`${item.channel} · ${name}`)}"><ul class="health-notice-list">
   ${items.map(([title,message,when,details])=>i18nHtml`<li><div><strong>${i18nT(title)}</strong>${when?i18nHtml`<small>${timestamp(when)}</small>`:''}</div><p>${esc(message)}</p>${details||''}</li>`).join('')}
  </ul></template>`:'').join('');
 return buttons?i18nHtml`<span class="health-notice-actions">${buttons}</span>`:'';
}
function transferProgress(transfers={}){
 const names={orders:'Sipariş aktarımı',catalog:'Ürün ve stok aktarımı'};
 const states={unknown:'Durum bilgisi bekleniyor',waiting:'Sırada',running:'Okuma sürüyor',retry:'Yeniden deneme bekliyor',error:'Kontrol gerekli',ready:'Tamamlandı',
  direct_read:'Doğrudan okuma',not_reported:'Raporlanmıyor'};
 return Object.entries(names).map(([kind,title])=>{
  const stage=transfers?.[kind]??{status:'unknown'};

  const {status,pages,totalPages}=stage;
  if(status==='unused')return '';
  const caption=status==='published'&&Number.isSafeInteger(stage.products)&&stage.products>=0
   ?stage.products+' '+i18nT('ürün')+' · '+i18nT('Yayımlandı')
   :states[status]??(Object.hasOwn(labels,status)?labels[status]:i18nT('Kontrol gerekli'));
  const percent=status==='ready'?100:Number.isSafeInteger(totalPages)&&totalPages>pages&&Number.isSafeInteger(pages)&&pages>0
   ?Math.max(1,Math.floor(pages/totalPages*100)):null;
  const reading=status==='running';
  const showPercent=percent!==null;
  const percentage=showPercent?new Intl.NumberFormat(currentLocale(),{style:'percent',maximumFractionDigits:0}).format(percent/100):'';
  const detail=Number.isSafeInteger(pages)&&pages>0
   ?(percent===null?i18nT('Okunan sayfa')+' '+pages:pages+' / '+totalPages+' '+i18nT('sayfa')):'';
  const value=percent===null?'':`value="${percent}"`;
  return i18nHtml`<div class="health-transfer" data-health-transfer="${kind}">
   <strong class="health-transfer-title">${i18nT(title)}</strong>
   <small class="health-transfer-status">${esc(i18nT(caption))}${showPercent?' · '+percentage:''}</small>
   <span class="health-transfer-flow" aria-hidden="true" ${reading?'data-flow-active':''}></span>
   <progress max="100" ${value} aria-label="${i18nT(title)}" class="${reading?'is-reading':'is-static'}" aria-valuetext="${esc(showPercent?percentage:i18nT(caption))}"></progress>
   ${status!=='ready'&&detail?i18nHtml`<small class="health-transfer-detail">${esc(detail)}</small>`:''}
  </div>`;
 }).join('');
}
function reconciliationStatus(value){
 if(!value)return '';
 const status=value.sourceAction==='missingPhone'?i18nT('Teslimat telefonu bekleniyor'):i18nT(({healthy:'Kayıtlar eşleşiyor',issue:'Fark bulundu',empty:'Taranan dönemde sipariş yok',
  retry:'Mutabakat yeniden denenecek',stale:'Mutabakat güncel değil'})[value.state]||'Tamamlanmış kontrol bekleniyor');
 const heading=i18nHtml`<strong>Sipariş mutabakatı</strong><small>${status}</small>`;
 const checked=value.directCheck&&Number.isSafeInteger(value.orderCount)&&value.checkedAt
  ? `${value.matchedCount}/${value.orderCount} ${i18nT('sipariş eşleşti')} · ${timestamp(value.checkedAt)}` : '';
 return i18nHtml`<div class="health-detail-heading"${checked?` title="${esc(checked)}"`:''}>${heading}</div>`;
}
const healthSections=Object.freeze({marketplaces:'Pazaryeri Bağlantıları',payments:'Ödeme Sistemleri',accounting:'Muhasebe Sistemleri'});
export function selectHealthSection(root,section){
 if(!Object.hasOwn(healthSections,section))return;
 root.dataset.healthSection=section;
 for(const button of root.querySelectorAll('[data-health-section-button]'))button.setAttribute('aria-pressed',String(button.dataset.healthSectionButton===section));
 for(const panel of root.querySelectorAll('[data-health-section-panel]'))panel.hidden=panel.dataset.healthSectionPanel!==section;
}

export function healthShell(){return i18nHtml`<section class="reporting" data-reporting="connections"><div class="health-result" aria-live="polite">${loadingState('Bağlantılar kontrol ediliyor…')}</div></section>`;}
function marketplaceCardHead(item){
 return i18nHtml`<div class="health-card-head">
  <h3 class="health-marketplace-heading">${platform(item.channel)}${marketplaceNotifications(item)}</h3>
  ${item.active?i18nHtml`<div class="health-head-progress">${transferProgress(item.transfers)}</div>`:''}
 </div>`;
}
function fiestaServices(web,ready){
 const {stock={},questions={},payouts={}}=web;
 const counted=value=>Number.isSafeInteger(value)&&value>=0;
 const validTime=value=>Number.isSafeInteger(value)&&value>0&&Number.isFinite(new Date(value*1000).getTime());
 const stamp=value=>validTime(value)?controlTime(new Date(value*1000).toISOString()):'';
 const detail=(key,title,tone,label,notes=[])=>i18nHtml`<li data-service="${key}">
  <div class="health-detail-heading"><strong>${esc(i18nT(title))}</strong><span class="health-badge ${tone}">${esc(label)}</span></div>
  ${notes.filter(Boolean).map(text=>i18nHtml`<small>${esc(text)}</small>`).join('')}</li>`;
 const unavailable=(key,title)=>detail(key,title,'error',i18nT('Doğrulanamadı'));
 const inventory=stamp(stock.checkedAt)&&[stock.active,stock.archived,stock.missing].every(counted)&&['ready','stale','mismatch'].includes(stock.state)
  ?detail('catalog','Paraşüt · Ana depo',stock.state==='ready'?'ready':'stale',
   stock.state==='ready'?i18nT('Okundu'):stock.state==='stale'?i18nT('Güncel değil'):i18nT('Kart farkı var'),[
    stock.active+' '+i18nT('etkin')+' · '+stock.archived+' '+i18nT('arşivli')+' · '+stamp(stock.checkedAt),
    stock.missing?stock.missing+' '+i18nT('etkin kartta miktar eksik'):'',
    stock.watch?.state==='ready'?i18nT('Değişiklik kontrolü')+' · '+stamp(stock.watch.checkedAt):
     stock.watch?.state==='waiting'?i18nT('Değişiklik algılandı. Tam depo okuması bekleniyor.'):
     stock.watch?i18nT('Son değişiklik kontrolü doğrulanamadı.'):'',
    stock.held?i18nT('Web satışı kapalı'):''])
  :unavailable('catalog','Paraşüt · Ana depo');
 const inbox=counted(questions.count)&&['ready','disabled'].includes(questions.state)
  ?detail('questions','Ürün soruları',questions.state==='disabled'?'inactive':'ready',i18nT(questions.state==='disabled'?'Form kapalı':'Form açık'),
    [questions.count+' '+i18nT('kayıt')]):unavailable('questions','Ürün soruları');
 const statement=stamp(payouts.checkedAt)&&['ready','stale','no_records'].includes(payouts.state)
  ?detail('payouts','PayTR · Hakedişler',payouts.state,
    payouts.state==='no_records'?i18nT('Planlı ödeme yok'):payouts.state==='stale'?i18nT('Güncel değil'):i18nT('Planlı ödeme var'),
    [i18nT('Döküm')+' · '+stamp(payouts.checkedAt)]):unavailable('payouts','PayTR · Hakedişler');
 const changes=ready&&counted(web.cancelled)&&counted(web.returned)
  ?detail('requests','Sipariş durumu','ready',web.cancelled+' '+i18nT('iptal')+' · '+web.returned+' '+i18nT('iade'))
  :unavailable('requests','İptal ve iade');
 return i18nHtml`<ul class="health-services">${inventory}${inbox}${statement}${changes}</ul>`;
}
function webHealthCard(report,q,shopify,admin){
 const channel=webChannel(report.company);
 if(!admin||report.readOnly||shopify||!channel)return '';
 if(channel.id==='website'){
  const status=report.fiestaWeb;
  if(!status||!('fiesta web fiesta ankastre fiestaankastre web fiestaankastre.com web sitesi omnigo siparişler'.includes(q))||
     report.items.some(i=>Number(i.companyId)===Number(report.company.id)&&i.channel===channel.label))return '';
  const checked=Number.isSafeInteger(status.attemptedAt)&&status.attemptedAt>0?status.attemptedAt*1000:null;
  const ready=status.sourceState==='ready'&&checked!==null&&Number.isFinite(new Date(checked).getTime());
  const hasCount=Number.isSafeInteger(status.orderCount)&&status.orderCount>=0;
  const message=ready&&hasCount?status.orderCount+' '+i18nT('web siparişi')+' · '+i18nT(status.shared?'Ortak sipariş listesine bağlı':'Liste bağlantısı doğrulanamadı')
   :i18nT(ready?'Web siparişleri doğrudan mağazanın sipariş kayıtlarından okunuyor.':'Web siparişlerine erişim doğrulanamadı.');
  const catalog=status.catalog?.state==='ready'?{status:'published',products:status.catalog.products}
   :{status:status.catalog?'error':'not_reported'};
  const item={channel:channel.label,active:true,status:ready?'ready':'error',lastSuccessAt:ready?checked:null,message,
   transfers:{orders:{status:ready?'direct_read':'error'},catalog}};
  return i18nHtml`<article class="health-card"><div class="health-card-body">
   ${marketplaceCardHead(item)}
   <span class="health-badge ${item.status}">${esc(i18nT(ready?'Sipariş kaynağı bağlı':'Kontrol gerekli'))}</span>
   <div class="health-order-summary"><p>${esc(message)}</p></div>
   <dl><div><dt>Mağaza</dt><dd>${esc(report.company.name)}</dd></div>
   <div><dt>Son kontrol</dt><dd>${timestamp(checked)}</dd></div>
   <div><dt>Bağlantı</dt><dd>Omnigo · Web sitesi</dd></div></dl>
   ${fiestaServices(status,ready)}
  </div><div class="health-card-actions">
   <button type="button" class="btn" data-health-refresh>Durumu yenile</button>
   <button type="button" class="btn" data-fiesta-history>Paraşüt geçmişi</button>
  </div></article>`;
 }
 const health=report.vizyonaWeb;
 if(!health||!isVizyonaStore(report.company)||report.items.some(i=>Number(i.companyId)===1&&i.channel===vizyonaWeb)||
    !'vizyona web vizyonagrup.com entegra xml'.includes(q))return '';
 const checked=Number.isSafeInteger(health.attemptedAt)&&health.attemptedAt>0?health.attemptedAt*1000:null;
 const status=health.configured!==true?'inactive':health.sourceState==='waiting'?'waiting':
  health.sourceState==='ready'&&checked?'ready':'error';
 const [badge,message]={
  inactive:['XML bağlantısı kurulmadı','Web siparişleri için XML kaynağı tanımlanmamış.'],
  waiting:['Sipariş bekleniyor','Son 7 gün için XML kaydı bekleniyor.'],
  ready:['XML aktarımı sağlıklı','Son 7 günün web siparişleri saatlik kontrol ediliyor.'],
  error:['Kontrol gerekli','Güncel XML aktarımı doğrulanamadı.']
 }[status];
 return i18nHtml`<article class="health-card"><div class="health-card-body">
  <div class="health-card-head"><h3 class="health-marketplace-heading">${platform(vizyonaWeb)}</h3></div>
  <span class="health-badge ${status}">${esc(i18nT(badge))}</span>
  <div class="health-order-summary"><p>${esc(i18nT(message))}</p></div>
  <dl><div><dt>Mağaza</dt><dd>www.vizyonagrup.com</dd></div>
  <div><dt>Bağlantı</dt><dd>Entegra · Sipariş XML</dd></div>
  <div><dt>Son kontrol</dt><dd>${timestamp(checked)}</dd></div></dl>
  </div></article>`;
}
export function healthResult(report,search='',options={}){
 const {admin=Boolean(report.commerce),section='marketplaces',shopify=false}=options;
 if(!report.company?.id)return i18nHtml('<p class="report-empty">Bağlantıları görmek için müşteri seçin.</p>');
 const warehouse=admin&&!report.readOnly&&!shopify?report.mainWarehouse:null;
 const q=search.toLocaleLowerCase('tr-TR'),web=webHealthCard(report,q,shopify,admin),items=report.items.filter(i=>(String(i.channel).toLowerCase()==='shopify')===shopify&&Number(i.companyId)===Number(report.company.id)&&(i.channel+' '+i.storeName).toLocaleLowerCase('tr-TR').includes(q))
  .map(item=>connectionPresentation(report.readOnly?{...item,readOnly:true,message:labels[item.status]??''}:item,report.checkedAt))
  .map(item=>warehouse?withWarehouse(warehouse,item):item);
 const showStockUpdates=!/^v[iİı]zyona$/iu.test(report.company.name?.trim()??'');
 const summary=items.length?healthChart(items,report.checkedAt,showStockUpdates,admin,warehouse):web?'':i18nHtml('<p class="report-empty">Bu sayfada eşleşen bağlantı bulunmuyor.</p>');
 const cards=items.map(i=>i18nHtml`<article class="health-card"><div class="health-card-body">
   ${marketplaceCardHead(i)}
   <span class="health-badge ${i.active?esc(i.status):'inactive'}" data-health-order-channel="${esc(i.channel)}" data-health-order-status="${i.active?esc(i.status):'inactive'}">${esc(labels[i.active?i.status:'inactive'])}</span>
   ${i.active?i18nHtml`<div class="health-order-summary"><p data-health-order-message ${warningStates.has(i.status)?'hidden':''}>${esc(i.message)}</p></div>`:''}
   <dl><div><dt>Mağaza</dt><dd>${esc(i.storeName)||i18nT('Ad eklenmemiş')}</dd></div>
   <div><dt>Son başarılı sipariş kontrolü</dt><dd>${timestamp(i.lastSuccessAt)}</dd></div>
   <div><dt>Veri başlangıcı</dt><dd>${timestamp(i.coverageFrom)}</dd></div></dl>
   ${admin&&!report.readOnly?panelControl(i,report.checkedAt):''}
   ${serviceList(i.services,i.warehouse)}${reconciliationStatus(i.reconciliation)}
   <div class="health-catalog-notices">${catalogNoticeButton(i.catalogChanges,i.channel)}</div></div>${admin&&!report.readOnly?healthActionButtons(i):''}
  </article>`).join('')+web;
 const note=i18nHtml`<p class="report-note">${esc(report.company.name)} · Son kontrol ${timestamp(report.checkedAt)}</p>`;
 if(!admin||shopify)return `${note}${summary}<div class="health-grid health-marketplace-grid">${cards}</div>`;
 const sections=Object.entries(healthSections);
 return i18nHtml`${note}
  <div class="health-section-picker" role="group" aria-label="Bağlantı bölümleri">${sections.map(([key,label])=>i18nHtml`<button type="button" class="btn" data-health-section-button="${key}" aria-pressed="${key===section}" aria-controls="health-section-${key}">${i18nT(label)}</button>`).join('')}</div>
  ${sections.map(([key,label])=>i18nHtml`<section id="health-section-${key}" data-health-section-panel="${key}" aria-label="${esc(i18nT(label))}" ${key===section?'':'hidden'}>
   ${key==='marketplaces'?(warehouse?warehousePanel(warehouse,items,report.fiestaWeb):items.length?systemHealth(items,report.company,showStockUpdates):'')+summary:''}
   <div class="health-grid health-provider-grid ${key==='marketplaces'?'health-marketplace-grid':''}">${key==='marketplaces'?cards:commerceHealthCards(report.commerce,key)}</div>
  </section>`).join('')}`;
}
