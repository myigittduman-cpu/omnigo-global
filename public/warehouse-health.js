import {esc} from './ui.js';
import {html,t,currentLocale} from './i18n.js';

const valid=n=>Number.isSafeInteger(n)&&n>=0;
const count=n=>valid(n)?n.toLocaleString(currentLocale()):'—';
const time=n=>valid(n)&&n>0&&Number.isFinite(new Date(n*1000).getTime())?new Date(n*1000).toISOString():null;
const stamp=n=>time(n)?new Date(n*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul',day:'2-digit',month:'2-digit',year:'numeric',hour:'2-digit',minute:'2-digit'}):'—';
const warning=new Set(['error','missing_queue','retry','stale','not_configured']);
const stockHelp='Paraşüt Ana Depo miktarını, aynı ürün koduna bağlı ilanı ve sipariş rezervasyonunu karşılaştırın. Sonuç beklerken yeniden göndermeyin.';
const matchHelp='Stok Kartları bölümünde ürün kodunu kontrol edin. Tekrarlı kodları ve çelişen barkodları Paraşüt’te düzeltin. Pazaryerinden kart almayın.';
const grantHelp='Mağazanın stok gönderim yetkisini ve kanal izinlerini kontrol edin. Yetki doğrulanmadan stok göndermeyin.';

function stockState(source,item,channel){
 if(channel.failed>0)return ['error',count(channel.failed)+' sorunlu',stockHelp];
 if(channel.blocked>0)return ['error',count(channel.blocked)+' engelli',stockHelp];
 if(item.writeApprovalPending)return ['waiting','Onay bekliyor',item.channel==='idefix'?'İdefix test mağazasında gönderim ve geri okumayı doğrulayın. Canlı yazma onayı için İdefix desteğini kullanın.':grantHelp];
 if(!item.active)return ['inactive','Pasif','Önce mağazanın pazaryeri bağlantısını kontrol edin.'];
 if(channel.pending>0)return ['waiting',count(channel.pending)+' bekliyor',stockHelp];
 if(!['ready','mismatch'].includes(source.state))return ['waiting','Depo bekleniyor','Güncel Ana Depo okuması tamamlanmadan adet doğrulanamaz.'];
 if(channel.linked===0)return ['waiting','Eşleşme yok',matchHelp];
 if(channel.permitted===false||item.updatesEnabled===false)return ['waiting','İzin kapalı',item.channel==='idefix'?'İdefix yazma onayını ve Paraşüt uyumlu stok yetkisini kontrol edin. Eski stok modelini açmayın.':grantHelp];
 if(source.dispatchEnabled===false)return ['inactive','Gönderim kapalı','Fatura sonrası otomatik gönderim ayarını ve geçiş zamanını kontrol edin.'];
 if(!valid(channel.linked)||!valid(channel.verified)||source.dispatchEnabled!==true||channel.permitted!==true)return ['waiting','Doğrulanamadı',stockHelp];
 if(!channel.verified)return ['neutral','Geri okuma yok','Son 30 dakikada güncel miktarı doğrulayan işlem yok. Bu durum tek başına aktarım hatası değildir.'];
 return [channel.verified===channel.linked?'ready':'neutral',count(channel.verified)+' / '+count(channel.linked),'Son 30 dakikada güncel miktarı geri okunan eşleşmeler gösterilir.'];
}

export function warehouseChannel(source,item){
 const channel=source.channels?.[item.provider]??{};
 const [tone,label,help]=stockState(source,item,channel);
 const [priceTone,priceLabel]=({
  succeeded:['ready','Doğrulandı'],failed:['error','Başarısız'],uncertain:['error','Belirsiz'],
  closed:['inactive','İlan kapalı'],updating:['waiting','İşleniyor'],unverified:['waiting','Bekliyor']
 })[item.updateOperations?.price]??['neutral','Doğrulanmadı'];
 const numbers=[['Eşleşen',channel.linked],['Geri okunan',channel.verified],['Bekleyen',channel.pending],['Engelli',channel.blocked],['Hatalı',channel.failed]];
 const permission=channel.permitted===true?'Kanal izni açık':channel.permitted===false?'Kanal izni kapalı':'Kanal izni doğrulanamadı';
 const counts=[t(permission),...numbers.map(([name,n])=>t(name)+' '+count(n))].join(' · ');
 return {
  catalog:{tone:channel.linked>0?'neutral':'waiting',label:valid(channel.linked)?count(channel.linked)+' '+t('eşleşme'):t('Doğrulanamadı'),at:time(source.checkedAt),caption:'Ana Depo okuması',hint:t(matchHelp)},
  updates:{tone,label:t(label),at:time(channel.checkedAt),caption:'Son stok işlemi',hint:counts+' · '+t(help),help:t(help)},
  price:{tone:priceTone,label:t(priceLabel),at:time(item.priceOperationAt),caption:'Fiyat işlemi başlangıcı',hint:t('Son fiyat işleminin sonucudur. İlan fiyatını değiştirmeden önce satıcı panelinde mevcut fiyatı kontrol edin.')}
 };
}

// Remove legacy inbound catalog state from this presentation only. Do not change the source report.
export function withWarehouse(source,item){
 const {catalog,...services}=item.services??{};
 return {...item,warehouse:warehouseChannel(source,item),services,transfers:{orders:item.transfers?.orders,catalog:{status:'unused'}},
  catalogRead:null,catalogChanges:null,updateResult:null};
}

export function warehousePanel(source,items,web){
 const issues=[];
 const add=(name,step,channel='')=>issues.push({name,step,channel});
 const state={ready:'Güncel',mismatch:'Miktar farkı',stale:'Güncel değil',unavailable:'Doğrulanamadı'}[source.state]??'Doğrulanamadı';
 if(source.state!=='ready')add(state,source.state==='mismatch'?stockHelp:'Muhasebe Sistemleri bölümünde Paraşüt bağlantısını kontrol edin. Tam depo okumasını bekleyin. Eksik miktarı sıfır kabul etmeyin.');
 if(source.watch?.state!=='ready')add('Değişiklik kontrolü',source.watch?.state==='waiting'?'Değişiklik algılandı. Yeni depo okumasından sonra durumu yenileyin.':'Değişiklik izleyicisinin son başarılı çalışmasını ve Paraşüt erişimini kontrol edin.');
 if(source.review>0||source.missing>0)add('İncelenecek kartlar',matchHelp+' '+t('Miktarı eksik kartların Ana Depo bakiyesini doğrulayın.'));
 if(valid(source.active)&&valid(source.linked)&&source.active>source.linked)add('Eşleşmeyen ürünler','Her ürün tüm kanallarda listelenmek zorunda değildir. Satışta olması gereken kartların ilan kodlarını Stok Kartları bölümünde kontrol edin.');
 if(source.dispatchEnabled!==true)add('Fatura sonrası stok gönderimi',source.bridgeInstalled===false?'Muhasebe Sistemleri bölümünden Paraşüt bağlantısını kontrol edin.':source.transportEnabled===false?'Sunucudaki fatura sonrası gönderim başlangıcını kontrol edin. Geçişten önceki faturaları tekrar göndermeyin.':grantHelp);
 if(!valid(source.reservations))add('Rezervasyonlar','Son sipariş kontrolünü ve bekleyen faturaları inceleyin. Rezervasyonu fiziksel stoktan elle düşmeyin.');
 if(!web||web.sourceState!=='ready'||!web.shared)add('Fiesta Web','Site bağlantısını ve Siparişler ekranındaki web kayıtlarını kontrol edin. Aynı siparişi ikinci kez girmeyin.');
 for(const item of items){
  const alert=(name,detail)=>add(name,detail,item.channel);
  const {updates,price,catalog}=item.warehouse;
  if(!item.active||warning.has(item.status))alert('Sipariş aktarımı','Kanal kartındaki son başarılı okumayı ve bağlantı bilgilerini kontrol edin.');
  if(['issue','retry','stale'].includes(item.reconciliation?.state))alert('Mutabakat','Kanal kartında sipariş numarası, durum ve tutar farklarını inceleyin. Aynı siparişi tekrar oluşturmayın.');
  if(catalog.tone==='waiting')alert('Ürün eşleştirme',catalog.hint);
  if(item.writeApprovalPending||source.channels?.[item.provider]?.permitted===false||updates.tone==='error'||(updates.tone==='waiting'&&source.dispatchEnabled===true))alert('Stok gönderimi',updates.help);
  if(price.tone==='error')alert('Fiyat',price.hint);
  for(const [key,title,step] of [
   ['questions','Müşteri iletişimi','Pazaryeri Soruları ekranında son mesajı ve kanalın okuma yetkisini kontrol edin.'],
   ['requests','İptal ve iade','İptal Talepleri bölümünde son kayıt ile satıcı panelindeki talebi karşılaştırın.'],
   ['payouts','Finans ve hakediş','Kanal kartında son başarılı kontrolü ve ödeme takvimi erişimini inceleyin.']
  ])if(warning.has(item.services[key]?.status))alert(title,step);
 }
 const unlinked=valid(source.active)&&valid(source.linked)&&source.linked<=source.active?source.active-source.linked:null;
 const tile=(title,value,note,warn=false)=>html`<div class="warehouse-stat" data-tone="${warn?'waiting':'neutral'}"><span>${esc(t(title))}</span><strong>${esc(value)}</strong><small>${esc(note)}</small></div>`;
 const watch={ready:'Güncel',waiting:'Okuma bekliyor',error:'Kontrol gerekli',stale:'Gecikmiş'}[source.watch?.state]??'Doğrulanamadı';
 return html`<section class="report-panel warehouse-health" aria-label="Paraşüt Ana Depo">
  <header><h2>Paraşüt · Ana Depo</h2><button type="button" class="btn" data-health-refresh>Durumu yenile</button></header>
  <p class="report-note" data-warehouse-status>Ekran açıkken sonuçlar 30 saniyede bir yenilenir. Fiziksel miktarın kaynağı Paraşüt’tür.</p>
  <div class="warehouse-stats">
   ${tile('Ana Depo',t(state),stamp(source.checkedAt),source.state!=='ready')}
   ${tile('Değişiklik kontrolü',t(watch),stamp(source.watch?.checkedAt),source.watch?.state!=='ready')}
   ${tile('Eşleşen / etkin kart',count(source.linked)+' / '+count(source.active),t('Eşleşmeyen')+' · '+count(unlinked))}
   ${tile('İncelenecek kart',count(source.review),t('Miktarı eksik')+' · '+count(source.missing),source.review>0)}
   ${tile('Fiziksel stok farkı',count(source.differences),t('Paraşüt ve Omnigo'),source.differences>0)}
   ${tile('Ayrılan adet',count(source.reservations),stamp(source.orderCheckedAt),!valid(source.reservations))}
  </div>
  <p class="report-note">Fatura sonrası stok gönderimi · <strong>${t(source.dispatchEnabled===true?'Sunucu ayarı açık':source.dispatchEnabled===false?'Sunucu ayarı kapalı':'Doğrulanamadı')}</strong> · Kanal yetkisi ve geri okuma ayrıca kontrol edilir.</p>
  <details class="warehouse-actions" data-health-detail="warehouse"><summary>Kontrol ve çözüm adımları <b>${issues.length}</b></summary>
   ${issues.length?issues.map(({name,step,channel})=>html`<div class="warehouse-step"><strong>${esc(channel||t('Ana Depo'))} · ${esc(t(name))}</strong><span>${esc(t(step))}</span>
    ${channel?html`<button type="button" class="btn" data-warehouse-card="${esc(channel)}">Kanalı incele</button>`:
     ['İncelenecek kartlar','Eşleşmeyen ürünler','Miktar farkı'].includes(name)?html`<button type="button" class="btn" data-nav="stockCards">Stok kartları</button>`:
     ['Rezervasyonlar','Fiesta Web'].includes(name)?html`<button type="button" class="btn" data-nav="orders">Siparişler</button>`:
     html`<button type="button" class="btn" data-warehouse-account>Bağlantıyı incele</button>`}</div>`).join(''):html`<p>Mevcut sonuçlarda müdahale gerektiren kayıt yok.</p>`}
  </details>
 </section>`;
}
