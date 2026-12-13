import {esc,platform} from './ui.js';
import {displayMoneyAmount} from './money-value.js';

const providers=['Hepsiburada','n11','idefix','PTT AVM','Pazarama','Koçtaş','Trendyol','Amazon Türkiye','Çiçeksepeti','MediaMarkt Türkiye'];
const descriptions={
 unsupported:'Stok ve fiyat gönderimi desteklenmiyor',loading:'Kontrol ediliyor',waiting:'Sırası bekleniyor',sending:'Aktarılıyor',skipped:'Gönderim seçilmedi',
 approval_required:'Stage testi ve eş zamanlı bağlantı onayı bekleniyor',
 queued:'Sırada',accepted:'Onay bekleniyor',checking:'Doğrulanıyor',succeeded:'Doğrulandı',
 failed:'Aktarılamadı',uncertain:'Sonuç doğrulanamadı',missing:'Aktif ilan bulunamadı',
 unverified:'Katalog güncelliği doğrulanamadı',ineligible:'İlan güncellemeye uygun değil',unconnected:'Pazaryeri bağlantısı yok',
};

export function listingTransferStatus(line,{started=false}={}){
 let label=descriptions[line.state]||descriptions.loading;
 if(!started){
  if(line.closed&&line.state==='missing')label='Satışa kapalı';
  if(line.state==='waiting')label=line.provider==='Koçtaş'&&line.closed?'İlan kapalı · stok/fiyat güncellenebilir':'Güncellemeye hazır';
 }else if(line.state==='ineligible'&&line.closed)label='Satışa kapalı';
 const positive=line.state==='succeeded';
 const negative=started&&['failed','uncertain','missing','unverified','ineligible','unconnected'].includes(line.state);
 const mark=positive?'<b class="listing-success" aria-hidden="true">✓</b>':negative?'<b class="listing-failure" aria-hidden="true">✕</b>':'';
 const details=line.message||line.details?.map(operation=>[(operation.kind==='stock'?'Stok':'Satış fiyatı'),descriptions[operation.state],operation.message]
  .filter(Boolean).join(' · ')).join(' / ');
 return `<span class="listing-transfer-mark">${mark}</span><span><strong>${esc(label)}</strong>${details?`<small>${esc(details)}</small>`:''}</span>`;
}

export function listingEditorStatus(line,{started=false}={}){
 if(!started&&line.state!=='waiting'&&line.state!=='loading')return '—';
 if(started&&['failed','uncertain','missing','unverified','ineligible','unconnected','approval_required','unsupported','skipped'].includes(line.state))return '—';
 return listingTransferStatus({...line,message:null,details:[]},{started});
}

function listingInput(line,field,label,value){
 const editable=line.state==='waiting';
 const missing=value===''?'—':value;
 if(!editable)return esc(missing);
 return `<input type="text" name="${field}-${esc(line.provider)}" data-listing-field="${field}" ${field==='priceCents'?'data-money-input data-try-prefix':''} inputmode="${field==='quantity'?'numeric':'decimal'}"
  autocomplete="off" aria-label="${esc(line.provider+' '+label)}" value="${esc(value)}" placeholder="—">`;
}

function remoteControl(line,field,label,value){
 if(line.state!=='waiting')return '—';
 return '<div class="product-price-entry listing-remote-control">'+listingInput(line,field,label,value)+'<button type="button" class="btn" data-listing-save="'+field+'" disabled>Pazaryerine aktar</button><button type="button" class="btn secondary" data-listing-reset="'+field+'" disabled>Vazgeç</button></div>';
}

export function listingOverviewLines(lines,purchasePriceCents){
 const visible=lines.filter(line=>line.state!=='unconnected'||line.hasListing);
 return visible.map(line=>`<tr><th scope="row">${platform(line.provider)}</th>
  <td>${esc(displayMoneyAmount(purchasePriceCents)||'—')}</td>
  <td>${esc(displayMoneyAmount(line.priceCents)||'—')}</td>
  <td>${Number.isSafeInteger(line.quantity)?line.quantity:'—'}</td></tr>`).join('')||
  '<tr><td colspan="4">Bu ürün için pazaryeri ilanı bulunamadı.</td></tr>';
}
export function listingEditorLines(lines=[],purchasePriceCents=null){
 const byProvider=new Map(lines.map(line=>[line.provider,line]));
 const channels=byProvider.has('Teknosa')?[...providers,'Teknosa']:providers;
 return channels.map(provider=>{
  const line=byProvider.get(provider)??{provider,state:lines.length?'unconnected':'loading'};
  return `<tr class="listing-transfer-line" data-sale-closed="${line.closed===true}" data-channel="${esc(provider)}" data-state="${esc(line.state)}"><th scope="row">${platform(provider)}</th><td data-listing-cost>${esc(displayMoneyAmount(purchasePriceCents)||'—')}</td><td>${esc(displayMoneyAmount(line.priceCents)||'—')}</td><td>${remoteControl(line,'priceCents','satış fiyatı',displayMoneyAmount(line.priceCents))}</td><td>${Number.isSafeInteger(line.quantity)?line.quantity:'—'}</td><td class="listing-remote-stock">${remoteControl(line,'quantity','stok adedi',Number.isSafeInteger(line.quantity)?String(line.quantity):'')}</td><td data-listing-state>${listingEditorStatus(line)}</td><td>${line.state==='waiting'?'<button type="button" class="btn" data-listing-send-channel disabled>Güncelle</button>':'—'}</td></tr>`;
 }).join('');
}

export function listingTransferLines(lines=[],purchasePriceCents=null,{localProviders}={}){
 const byProvider=new Map(lines.map(line=>[line.provider,line]));
 return providers.map(provider=>{
  const line=byProvider.get(provider)??{provider,state:'loading'};
  return `<tr class="listing-transfer-line" data-channel="${esc(provider)}" data-state="${esc(line.state)}">
   <th scope="row">${platform(provider)}</th>
   <td data-listing-cost>${esc(displayMoneyAmount(purchasePriceCents)||'—')}</td>
   <td>${listingInput(line,'priceCents','satış fiyatı',displayMoneyAmount(line.priceCents))}</td>
   ${localProviders?`<td ${localProviders.has(provider)?`data-product-local-price="${esc(provider)}"`:''}>—</td>`:''}
   <td>${listingInput(line,'quantity','stok adedi',Number.isSafeInteger(line.quantity)?String(line.quantity):'')}</td>
   <td data-listing-state>${listingTransferStatus(line)}</td>
  </tr>`;
 }).join('');
}
