import {esc,platform} from './ui.js';
import {displayMoneyAmount} from './money-value.js';

const providers=['Hepsiburada','n11','idefix','PTT AVM','Pazarama','Koçtaş','Trendyol','Amazon Türkiye','Çiçeksepeti','MediaMarkt Türkiye'];
const descriptions={
 unsupported:'Stok ve fiyat gönderimi desteklenmiyor',loading:'Kontrol ediliyor',waiting:'Sırası bekleniyor',sending:'Aktarılıyor',skipped:'Gönderim seçilmedi',
 approval_required:'Test ortamı ve gönderim yetkisi doğrulaması bekleniyor',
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
 return '<div class="product-price-entry listing-remote-control">'+listingInput(line,field,label,value)+'<button type="button" class="btn" data-listing-save="'+field+'" disabled>Pazaryerine aktar</button><button type="button" class="btn secondary" data-listing-reset="'+field+'" disabled>Vazgeç</button></div>';
}

export const canEditListing=line=>line.state==='waiting';
export const canEditListingField=(line,field)=>canEditListing(line)&&line.manualBlocks?.[field]!==true;

export function manualListingNote(line){
 const {quantity,priceCents}=line.manualBlocks??{};
 if(quantity&&priceCents)return 'İki tercih de seçili. Yeni Pazaryeri İlanı → Pazaryerine özel taslak bilgileri bölümünde birini veya ikisini kaldırıp taslağı kaydedin.';
 if(quantity)return 'Manuel gönderim yalnız fiyatla sınırlı.';
 if(priceCents)return 'Manuel gönderim yalnız adetle sınırlı.';
 return '';
}

export function listingDisplayPriority(line){
 if(canEditListing(line))return 0;
 if(line.listingPresence==='present'||line.hasListing)return 1;
 return line.listingPresence==='missing'?3:2;
}

function orderedListingLines(lines){
 return [...lines].sort((first,second)=>listingDisplayPriority(first)-listingDisplayPriority(second));
}

export function listingAvailability(line){
 if(line.listingPresence==='missing')return 'Pazaryerinde tanımlı değil';
 if(line.listingPresence==='unmatched')return 'Eşleşme bekliyor';
 if(line.state==='approval_required')return 'Gönderim onayı bekleniyor';
 if(line.state==='unconnected')return 'Pazaryeri bağlantısı yok';
 if(line.closed)return 'Satışa kapalı';
 if(line.state==='unverified'&&line.listingPresence==='present')return 'Katalog güncelliği doğrulanamadı';
 if(line.listingPresence==='present')return 'Düzenlemeye kapalı';
 return line.state==='loading'?'Kontrol ediliyor':'İlan doğrulanamadı';
}

export function listingRecordedValue(line,field){
 const value=line[field];
 if(Number.isSafeInteger(value))return field==='priceCents'?displayMoneyAmount(value):String(value);
 if(canEditListing(line)||line.listingPresence==='present')return field==='priceCents'?'Fiyat bilgisi yok':'Stok bilgisi yok';
 return listingAvailability(line);
}

export function listingOverviewLines(lines,purchasePriceCents){
 const visible=lines.filter(line=>line.provider!=='Shopify'&&(line.state!=='unconnected'||line.hasListing||line.listingPresence==='present'));
 return orderedListingLines(visible).map(line=>`<tr><th scope="row">${platform(line.provider)}${listingDisplayPriority(line)===1?`<small class="listing-overview-availability">${esc(listingAvailability(line))}</small>`:''}${manualListingNote(line)?`<small class="listing-overview-availability">${esc(manualListingNote(line))}</small>`:''}</th>
  <td>${esc(displayMoneyAmount(purchasePriceCents)||'—')}</td>
  <td>${esc(listingRecordedValue(line,'priceCents'))}</td>
  <td>${esc(listingRecordedValue(line,'quantity'))}</td></tr>`).join('')||
  '<tr><td colspan="4">Bu ürün için pazaryeri ilanı bulunamadı.</td></tr>';
}
export function listingEditorLines(lines=[],purchasePriceCents=null){
 const byProvider=new Map(lines.map(line=>[line.provider,line]));
 const channels=byProvider.has('Teknosa')?[...providers,'Teknosa']:providers;
 const rows=channels.map(provider=>byProvider.get(provider)??{provider,state:lines.length?'unconnected':'loading'});
 return orderedListingLines(rows).map(line=>{
  const editable=canEditListingField(line,'priceCents')||canEditListingField(line,'quantity');
  const editor=(field,label,value)=>canEditListingField(line,field)
   ?`<span data-listing-availability="${field}" hidden></span>${remoteControl(line,field,label,value)}`
   :`<span data-listing-availability="${field}">${esc(canEditListing(line)?manualListingNote(line):listingAvailability(line))}</span>`;
  return `<tr class="listing-transfer-line" data-sale-closed="${line.closed===true}" data-channel="${esc(line.provider)}" data-state="${esc(line.state)}">
   <th scope="row">${platform(line.provider)}</th><td data-listing-cost>${esc(displayMoneyAmount(purchasePriceCents)||'—')}</td>
   <td>${esc(listingRecordedValue(line,'priceCents'))}</td><td>${editor('priceCents','satış fiyatı',displayMoneyAmount(line.priceCents))}</td>
   <td>${esc(listingRecordedValue(line,'quantity'))}</td><td class="listing-remote-stock">${editor('quantity','stok adedi',Number.isSafeInteger(line.quantity)?String(line.quantity):'')}</td>
   <td data-listing-state>${listingEditorStatus(line)}</td><td><button type="button" class="btn" data-listing-send-channel disabled${editable?'':' hidden'}>Güncelle</button></td></tr>`;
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
