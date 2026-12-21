import {confirmAction} from './action-confirmation.js';
import {acceptDialogFieldDefaults,canLeaveDialogDrafts} from './dialog-drafts.js';
import {listingPriceDraft} from './listing-price-drafts.js';
import {api} from './api.js';
import {uncertainApiOutcome} from './api-response.js';
import {stockRequest} from './stock-request-recovery.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {mountProductStockField} from './product-stock-field.js';
import {productPriceSummary} from './product-workspace-view.js';
import {mountProductPurchaseField} from './product-price-fields.js';
import {enhanceMoneyInputs} from './money-inputs.js';
import {canEditListing,canEditListingField,manualListingNote,listingAvailability,listingDisplayPriority,listingEditorLines,listingEditorStatus,listingOverviewLines,listingRecordedValue} from './marketplace-listing-editor-view.js';
import {mountListingWindow,mountTransferProgress,transferProgressPanel} from './marketplace-transfer-progress.js';

const quantityLimit=100000000;
const pause=(delay,signal)=>new Promise(resolve=>{
 if(signal.aborted){resolve();return;}
 const done=()=>{clearTimeout(timer);signal.removeEventListener('abort',done);resolve();};
 const timer=setTimeout(done,delay);
 signal.addEventListener('abort',done,{once:true});
});

export function changedListingValues(rows,onlyField){
 const changes=[];
 for(const row of rows){
  const values={};
  for(const field of row.querySelectorAll('[data-listing-field]')){
   if(field.disabled)continue;
   if(onlyField&&field.dataset.listingField!==onlyField)continue;
   const raw=field.value.trim();
   if(!raw||raw===field.defaultValue.trim())continue;
   const name=field.dataset.listingField;
   const value=name==='quantity'&&/^\d+$/.test(raw)?Number(raw):name==='priceCents'?parseMoneyAmount(raw):null;
   if(!Number.isSafeInteger(value)||(name==='quantity'?value<0||value>quantityLimit:value<1)){
    throw new Error(row.dataset.channel+' için stok adedini veya satış fiyatını kontrol edin.');
   }
   const initial=field.defaultValue.trim();
   if(initial&&(name==='quantity'?Number(initial):parseMoneyAmount(initial))===value)continue;
   values[name]=value;
  }
  if(Object.keys(values).length)changes.push({provider:row.dataset.channel,...values});
 }
 return changes;
}

export function broadcastListingValues(rows){
 const eligible=rows.filter(row=>row.dataset.channel!=='Shopify'&&row.dataset.saleClosed!=='true');
 const source=changedListingValues(eligible);
 const values={};
 for(const change of source){
  for(const key of ['quantity','priceCents']){
   if(!Object.hasOwn(change,key))continue;
   if(Object.hasOwn(values,key)&&values[key]!==change[key]){
    throw new Error('Farklı stok veya fiyat değerleri girdiniz. Tek değer kullanın veya satırdaki Güncelle düğmesini seçin.');
   }
   values[key]=change[key];
  }
 }
 const changes=[];
 for(const row of eligible){
  const change={provider:row.dataset.channel};
  for(const field of row.querySelectorAll('[data-listing-field]')){
   if(field.disabled)continue;
   const key=field.dataset.listingField;
   if(!Object.hasOwn(values,key))continue;
   const raw=field.defaultValue.trim();
   if(raw&&(key==='quantity'?Number(raw):parseMoneyAmount(raw))===values[key])continue;
   change[key]=values[key];
  }
  if(Object.keys(change).length>1)changes.push(change);
 }
 return changes;
}

export function listingQueueState(line,queue){
 const values={quantity:line.quantity,priceCents:line.priceCents};
 let status=line;
 for(const job of queue){
  const entry=job.lines.find(item=>item.provider===line.provider);
  if(!entry||entry.state==='skipped')continue;
  if(status===line||status.state==='succeeded')status=entry;
  if(job.done)continue;
  const changes=job.changes?.[line.provider];
  for(const key of Object.keys(values))if(changes?.[key]!=null)values[key]=changes[key];
 }
 return {status,values,started:status!==line};
}

export function mountListingEditor(target,item,{current,company,settings,capabilities,onStockSaved=()=>{},onClose=()=>{}}){
 const path='/inventory/active-marketplace-stock?'+new URLSearchParams({company});
 const dialog=target.closest('dialog');
 target.innerHTML=`
  <div class="listing-price-summary">${productPriceSummary({item,settings,capabilities,sharedSale:!item.removed})}</div>
  <form class="form-grid listing-editor-form">
   <div class="listing-editor-actions">
    <button type="submit" class="btn primary" disabled>Tüm ilan değişikliklerini gönder</button>
    <button type="button" class="btn secondary" data-show-transfer aria-haspopup="dialog" aria-controls="listing-transfer-progress" aria-expanded="false">Gönderim sonuçları</button>
    <button type="button" class="btn secondary" data-show-transfer-issues aria-haspopup="dialog" aria-controls="listing-transfer-progress" aria-expanded="false">Aktarılamayan pazaryerleri</button>
    <button type="button" class="btn secondary" data-open-channel="price" aria-haspopup="dialog" aria-controls="listing-channel-editor" aria-expanded="false">Pazaryeri bazlı fiyat</button>
    <button type="button" class="btn secondary" data-open-channel="stock" aria-haspopup="dialog" aria-controls="listing-channel-editor" aria-expanded="false" hidden>Pazaryeri bazlı stok</button>
   </div>
   <p class="listing-transfer-message" role="status" aria-live="polite">Pazaryeri bilgileri okunuyor…</p>
   <p class="form-error" role="alert"></p>
   ${transferProgressPanel}
   <dialog class="listing-detail-dialog listing-channel-panel transfer-progress-panel" id="listing-channel-editor" aria-labelledby="listing-channel-heading">
   <header><h3 id="listing-channel-heading"></h3><button type="button" class="btn secondary" data-close-listing-window>Kapat</button></header>
   <div class="listing-detail-body">
   <p class="form-error" role="alert"></p>
   <p class="listing-transfer-message" role="status" aria-live="polite"></p>
   <div class="listing-editor-table corporate-table-viewport" tabindex="0" aria-label="Pazaryerine göre düzenleme"><table class="corporate-table" data-local-sticky-head>
    <thead><tr><th scope="col">Pazaryeri</th><th scope="col">Alış fiyatı (₺)</th><th scope="col">Kayıtlı satış fiyatı (₺)</th><th scope="col">Yeni satış fiyatı (₺)</th><th scope="col">Kayıtlı stok</th><th scope="col">Yeni stok</th><th scope="col">Durum</th><th scope="col">İşlem</th></tr></thead>
    <tbody>${listingEditorLines([])}</tbody>
   </table></div>
   </div></dialog>
   <div class="listing-overview-table" tabindex="0" aria-label="Kayıtlı pazaryeri fiyat ve stokları"><table class="corporate-table">
    <thead><tr><th scope="col">Pazaryeri</th><th scope="col">Alış fiyatı (₺)</th><th scope="col">Pazaryeri satış fiyatı (₺)</th><th scope="col">Stok</th></tr></thead>
    <tbody></tbody></table></div>
  </form><p class="form-help product-price-note">Bu görünüm mevcut stok modelini kullanır. Pazaryerine yalnız gönderim düğmesiyle onayladığınız stok ve satış fiyatı değişiklikleri iletilir.</p><p class="form-help">Ürün bazlı satış fiyatı ve stok kaydı ilgili pazaryerine gönderilir. Ortak alış fiyatı maliyet bilgisidir ve pazaryerine gönderilmez.</p>`;
 const form=target.querySelector('.listing-editor-form'),body=form.querySelector('.listing-editor-table tbody');
 const status=form.querySelector('[role=status]'),error=form.querySelector('[role=alert]');
 const submit=form.querySelector('[type=submit]'),purchase=target.querySelector('[data-product-purchase]');
 const progress=mountTransferProgress(form.querySelector('.transfer-progress-panel'),form.querySelector('[data-show-transfer]'),
  form.querySelector('[data-show-transfer-issues]'),{item});
 const overview=form.querySelector('.listing-overview-table tbody');
 const channelPanel=form.querySelector('.listing-channel-panel');
 const channelButtons=[...form.querySelectorAll('[data-open-channel]')];
 const channelError=channelPanel.querySelector('[role=alert]');
 const channelStatus=channelPanel.querySelector('[role=status]');
 const channelWindow=mountListingWindow(channelPanel,()=>{
  for(const button of channelButtons)button.setAttribute('aria-expanded','false');
  enableSubmit();
 },()=>canLeaveDialogDrafts({withinDialog:true}));
 const sharedSale=target.querySelector('[data-product-shared-sale]');
 if(sharedSale)sharedSale.innerHTML=`<form class="form-grid product-price-field" novalidate>
  <div class="product-price-entry"><input name="sharedSalePrice" aria-label="Ortak satış fiyatı" type="text" inputmode="decimal" data-money-input data-try-prefix autocomplete="off">
  <button type="submit" class="btn" disabled>Pazaryerlerine aktar</button><button type="button" class="btn secondary" disabled>Vazgeç</button></div></form>`;
 const sharedPrice=sharedSale?.querySelector('input');
 const sharedSend=sharedSale?.querySelector('[type=submit]');
 const sharedReset=sharedSale?.querySelector('[type=button]');
 const controller=new AbortController();
 const {signal}=controller;let requestId=crypto.randomUUID(),signature=null,selection=null;
 const card=item.cardKey??item.key;
 const alive=()=>current()&&dialog.open&&dialog.contains(form)&&!signal.aborted;
 let broadcast=false;
 let sending=false,checking=false,revision=0,ambiguous=null,refreshNeeded=false,product=null,priceFields=[];
 const submitting=()=>sending&&!checking||priceFields.some(field=>field.busy());
 const fields=()=>[...form.querySelectorAll('[data-listing-field]')];
 const channelDraft=listingPriceDraft(target.ownerDocument.getElementById('app'),company,card);
 const editableFields=()=>sharedPrice?[...fields(),sharedPrice]:fields();
 const priceDraftGuard={
  notice:'Fiyat ve stok değişiklikleri yalnızca bu mağaza oturumunda taslak olarak saklanır. Pazaryerine gönderilmez.',
  busy:submitting,
  save:()=>{
   if(!alive()||!channelDraft.save(editableFields()))return false;
   for(const part of [form,sharedPrice?.form])if(part){
    acceptDialogFieldDefaults(part,[...part.elements].map(field=>field.name),{reorder:true});
   }
   return true;
  }
 };
 form.listingDraftGuard=priceDraftGuard;
 if(sharedPrice)sharedPrice.form.listingDraftGuard=priceDraftGuard;
 const changed=input=>!input.disabled&&input.value.trim()&&input.value.trim()!==input.defaultValue.trim();
 const lock=flag=>fields().forEach(input=>{input.disabled=flag||input.closest('.listing-remote-control').hidden;});
 const setStatus=value=>{if(alive())status.textContent=channelStatus.textContent=value;};
 const setError=value=>{if(alive())error.textContent=channelError.textContent=value;};
 const report=()=>[...body.rows];
 function showChannels(mode){
  if(!mode){channelWindow.close();return;}
  progress.close();
  channelPanel.dataset.editMode=mode;
  channelPanel.querySelector('h3').textContent=mode==='price'?'Pazaryeri bazlı fiyat':'Pazaryeri bazlı stok';
  for(const button of channelButtons)button.setAttribute('aria-expanded',String(button.dataset.openChannel===mode));
  channelWindow.open(channelButtons.find(button=>button.dataset.openChannel===mode));
 }
 for(const button of channelButtons)button.onclick=()=>showChannels(button.dataset.openChannel);
 const sharedTargets=()=>snapshot.filter(line=>canEditListingField(line,'priceCents')&&!line.closed&&line.provider!=='Shopify');
 function enableSubmit(){
  const sharedChanged=sharedPrice&&changed(sharedPrice);
  submit.disabled=sending||!product||!ambiguous&&!sharedChanged&&!fields().some(input=>changed(input)&&(!broadcast||input.closest('tr').dataset.channel!=='Shopify'&&input.closest('tr').dataset.saleClosed!=='true'));
  if(sharedPrice){
   sharedPrice.disabled=sending||Boolean(ambiguous)||!sharedTargets().length;
   sharedSend.disabled=sharedPrice.disabled||!changed(sharedPrice);
   sharedReset.disabled=sending||Boolean(ambiguous)||sharedPrice.value===sharedPrice.defaultValue;
  }
  for(const button of form.querySelectorAll('[data-listing-send-channel]')){
   button.disabled=sending||Boolean(ambiguous)||![...button.closest('tr').querySelectorAll('[data-listing-field]')].some(changed);
  }
  for(const button of form.querySelectorAll('[data-listing-save],[data-listing-reset]')){
   const field=button.dataset.listingSave||button.dataset.listingReset;
   const input=button.closest('td').querySelector('[data-listing-field]');
   button.disabled=sending||Boolean(ambiguous)||!input||input.dataset.listingField!==field
    ||input.value===input.defaultValue||Boolean(button.dataset.listingSave&&input.disabled);
  }
 }
 const editorPath=path+'&'+new URLSearchParams({editor:card});
 let queue=[],snapshot=[],purchaseField,stockField,layout='';
 function updateSharedPrice(){
  if(!sharedPrice||sharedPrice.value!==sharedPrice.defaultValue||sharedPrice===document.activeElement||queue.some(job=>!job.done))return;
  const prices=[...new Set(sharedTargets().map(line=>line.priceCents))];
  const common=prices.length===1?prices[0]:null;
  sharedPrice.placeholder=prices.length>1?'Pazaryerine göre değişiyor':'Satış fiyatı girin';
  sharedPrice.value=sharedPrice.defaultValue=common==null?'':'₺'+displayMoneyAmount(common);
  acceptDialogFieldDefaults(sharedPrice.form,[sharedPrice.name]);
 }
 function renderOverview(){
  const price=product?.purchaseGrossCents??product?.purchasePriceCents;
  overview.innerHTML=listingOverviewLines(snapshot,price);
 }
 function renderChannelLayout(lines){
  const template=body.cloneNode(false);
  template.innerHTML=listingEditorLines(lines,product.purchaseGrossCents??product.purchasePriceCents);
  const currentRows=new Map(report().map(row=>[row.dataset.channel,row]));
  const active=document.activeElement;
  const added=[];
  let position=body.firstElementChild;
  for(const next of [...template.rows]){
   const provider=next.dataset.channel;
   const row=currentRows.get(provider)??next;
   currentRows.delete(provider);
   if(row===next)added.push(...row.querySelectorAll('[data-listing-field]'));
   else for(const control of next.querySelectorAll('.listing-remote-control')){
    const cell=row.cells[control.closest('td').cellIndex];
    if(cell.querySelector('.listing-remote-control'))continue;
    cell.append(control);
    added.push(control.querySelector('[data-listing-field]'));
   }
   if(row!==position){
    if(row.parentNode===body&&body.moveBefore)body.moveBefore(row,position);
    else body.insertBefore(row,position);
   }
   position=row.nextElementSibling;
  }
  for(const row of currentRows.values())row.remove();
  enhanceMoneyInputs(body);
  for(const input of added)input.defaultValue=input.value;
  acceptDialogFieldDefaults(form,added.map(input=>input.name),{reorder:true});
  if(body.contains(active)&&document.activeElement!==active)active.focus({preventScroll:true});
 }
 function renderQueue(){
  const defaults=[];
  for(const row of report()){
   const provider=row.dataset.channel,line=snapshot.find(entry=>entry.provider===provider);
   if(!line)continue;
   const state=listingQueueState(line,queue),editable=canEditListing(line);
   row.dataset.state=state.status.state;
   row.querySelector('[data-listing-state]').innerHTML=listingEditorStatus(state.status,{started:state.started});
   row.dataset.saleClosed=String(line.closed===true);
   row.cells[2].textContent=listingRecordedValue(line,'priceCents');
   row.cells[4].textContent=listingRecordedValue(line,'quantity');
   for(const note of row.querySelectorAll('[data-listing-availability]')){
    note.hidden=canEditListingField(line,note.dataset.listingAvailability);
    note.textContent=note.hidden?'':editable?manualListingNote(line):listingAvailability(line);
   }
   row.querySelector('[data-listing-send-channel]').hidden=!(canEditListingField(line,'priceCents')||canEditListingField(line,'quantity'));
   for(const input of row.querySelectorAll('[data-listing-field]')){
    input.disabled=!canEditListingField(line,input.dataset.listingField);
    input.closest('.listing-remote-control').hidden=input.disabled;
    if(input.value!==input.defaultValue||input===document.activeElement)continue;
    const key=input.dataset.listingField,value=state.values[key];
    const formatted=value==null?'':key==='quantity'?String(value):'₺'+displayMoneyAmount(value);
    if(input.value===formatted)continue;
    input.value=input.defaultValue=formatted;
    defaults.push(input.name);
   }
  }
  if(defaults.length)acceptDialogFieldDefaults(form,defaults);
  enableSubmit();
 }
 function accepted(result,changes=[],showProgress=false,sharedPriceSent=false){
  revision++;refreshNeeded=true;
  queue=queue.filter(job=>!job.done&&job.requestId!==result.requestId);
  queue.push(result);
  const defaults=[];
  for(const input of fields()){
   const provider=input.closest('tr').dataset.channel;
   const change=changes.find(entry=>entry.provider===provider);
   const key=input.dataset.listingField;
   if(change?.[key]==null)continue;
   input.value=input.defaultValue=key==='quantity'?String(change[key]):'₺'+displayMoneyAmount(change[key]);
   defaults.push(input.name);
  }
  if(sharedPriceSent&&sharedPrice){
   sharedPrice.value=sharedPrice.defaultValue='₺'+displayMoneyAmount(changes[0].priceCents);
   acceptDialogFieldDefaults(sharedPrice.form,[sharedPrice.name]);
  }
  channelDraft.forget(sharedPriceSent&&sharedPrice?[...defaults,sharedPrice.name]:defaults);
  acceptDialogFieldDefaults(form,defaults);
  renderQueue();
  if(showProgress)showChannels(null);
  progress.update(result,snapshot,showProgress);
  setStatus(result.done?'':queue.length+' gönderim arka planda işleniyor. Düzenlemeye devam edebilirsiniz.');
 }
 function sync(data){
  const incoming=[...(data.pending??[])];
  if(data.latest?.requestId&&!incoming.some(job=>job.requestId===data.latest.requestId))incoming.push(data.latest);
  if(JSON.stringify(snapshot)!==JSON.stringify(data.lines))refreshNeeded=true;
  const nextLayout=JSON.stringify(data.lines.map(line=>[line.provider,listingDisplayPriority(line),line.manualBlocks]));
  if(layout!==nextLayout){
   renderChannelLayout(data.lines);
   layout=nextLayout;
  }
  if(stockField?.sync(data.stock))refreshNeeded=true;
  snapshot=data.lines;queue=incoming;
  const reported=progress.requestId?incoming.find(job=>job.requestId===progress.requestId):data.latest;
  progress.update(reported,snapshot);
  if(purchaseField&&!purchaseField.dirty()&&!purchaseField.busy()&&!purchase.contains(document.activeElement)
   &&product.purchasePriceVersion!==data.product.purchasePriceVersion){
   Object.assign(product,data.product);
   const price=product.purchaseGrossCents??product.purchasePriceCents;
   purchaseField.update(price);
   for(const cell of body.querySelectorAll('[data-listing-cost]'))cell.textContent=displayMoneyAmount(price)||'—';
   refreshNeeded=true;
  }
  renderQueue();
  updateSharedPrice();
  renderOverview();
  enableSubmit();
  const count=queue.filter(job=>!job.done).length;
  if(count)setStatus(count+' gönderim arka planda işleniyor. Düzenlemeye devam edebilirsiniz.');
  else if(data.latest?.requestId)setStatus('');
  else if(!snapshot.some(canEditListing))setStatus('Güncellemeye uygun aktif ilan bulunamadı.');
  else setStatus(broadcast?'Toplu gönderimden önce kanal ve değerleri kontrol edebilirsiniz.':'Yalnız değiştirdiğiniz stok ve satış fiyatı gönderilir.');
 }
 const editing=()=>sending||Boolean(ambiguous)||priceFields.some(field=>field.busy()||field.dirty())
  ||fields().some(input=>input.value!==input.defaultValue)
  ||Boolean(sharedPrice&&sharedPrice.value!==sharedPrice.defaultValue);
 let reading=false,refreshAgain=false;
 async function refresh(){
  if(!alive()||document.hidden||target.hidden||editing())return;
  if(!product||reading){refreshAgain=true;return;}
  reading=true;refreshAgain=false;
  const before=revision;
  try{
   const data=await api(editorPath,'GET',undefined,{signal});
   if(!alive()||editing()||before!==revision||refreshAgain)return;
   sync(data);
   const watched=progress.requestId;
   if(watched&&!progress.done&&!queue.some(job=>job.requestId===watched)){
    const query=new URLSearchParams({transfer:card,requestId:watched});
    const final=await api(path+'&'+query,'GET',undefined,{signal});
    if(alive()&&before===revision&&!refreshAgain&&progress.requestId===watched&&final.requestId===watched)
     progress.update(final,snapshot);
   }
  }catch(failure){
   if(!alive()||before!==revision)return;
   if([401,403,404].includes(failure.status)){setError(failure.message);return false;}
   setStatus('Güncel sonuç okunamadı. Yeniden denenecek.');
  }finally{
   reading=false;
   if(refreshAgain&&alive())void refresh();
  }
 }
 async function watch(){
  while(alive()){
   await pause(queue.some(job=>!job.done)?3000:9000,signal);
   if(await refresh()===false)return;
  }
 }
 form.addEventListener('input',enableSubmit);
 if(sharedSale){
  enhanceMoneyInputs(sharedSale);
  sharedPrice.addEventListener('input',enableSubmit);
  sharedReset.onclick=()=>{sharedPrice.value=sharedPrice.defaultValue;updateSharedPrice();enableSubmit();};
  sharedPrice.form.onsubmit=event=>{
   event.preventDefault();
   if(!sharedSend.disabled){selection={sharedPrice:true};form.requestSubmit();}
  };
 }
 form.addEventListener('click',event=>{
  const button=event.target.closest('[data-listing-save],[data-listing-reset],[data-listing-send-channel]');
  if(!button||button.disabled)return;
  const row=button.closest('tr'),provider=row.dataset.channel;
  if(button.hasAttribute('data-listing-send-channel')){
   selection={provider};form.requestSubmit();return;
  }
  const input=button.closest('td').querySelector('[data-listing-field]');
  if(button.hasAttribute('data-listing-reset')){input.value=input.defaultValue;enableSubmit();return;}
  selection={provider,field:input.dataset.listingField};form.requestSubmit();
 });
 form.onsubmit=async event=>{
  event.preventDefault();
  if(!alive()||sending)return false;
  const selected=selection;selection=null;
  const commonPrice=selected?.sharedPrice||(!selected&&sharedPrice&&changed(sharedPrice));
  const bulk=broadcast&&(!selected||commonPrice);
  if(priceFields.some(field=>field.busy()||field.dirty())){
   setError('Önce ortak stok ve alış fiyatı değişikliklerini kaydedin veya geri alın.');return false;
  }
  let changes;
  try{
   const rows=selected?.provider?report().filter(row=>row.dataset.channel===selected.provider):report();
   if(ambiguous)changes=ambiguous.changes;
   else if(commonPrice){
    const priceCents=parseMoneyAmount(sharedPrice.value);
    if(!Number.isSafeInteger(priceCents)||priceCents<1)throw new Error('Ortak satış fiyatını kontrol edin.');
    changes=sharedTargets().filter(line=>line.priceCents!==priceCents).map(line=>({provider:line.provider,priceCents}));
   }else changes=bulk?broadcastListingValues(rows):changedListingValues(rows,selected?.field);
  }
  catch(failure){setError(failure.message);return false;}
  if(!changes.length){setError('Göndermek için stok veya satış fiyatını değiştirin.');return false;}
  const broadcastListings=ambiguous?.broadcastListings??bulk;
  if((broadcastListings||commonPrice)&&!ambiguous){
   const summary=changes.map(change=>change.provider+' — '+[
    change.quantity!=null?change.quantity+' adet':'',
    change.priceCents!=null?'₺'+displayMoneyAmount(change.priceCents):''
   ].filter(Boolean).join(', ')).join('\n');
   const approved=await confirmAction(summary.split('\n').join(' • '),{
    heading:'Canlı ilanları güncelle',scope:product.sku,approveLabel:'İlanlara gönder'
   });
   if(!approved||!alive()||sending)return false;
  }
  const nextSignature=JSON.stringify({changes,broadcastListings});if(signature!==nextSignature){signature=nextSignature;requestId=crypto.randomUUID();}
  sending=true;lock(true);enableSubmit();setError('');
  let result;
  try{
   result=await stockRequest({path,body:ambiguous?undefined:{action:'transfer',cardKey:card,confirmed:true,requestId,changes,broadcastListings},
    statusPath:path+'&'+new URLSearchParams({transfer:card,requestId}),alive,confirmed:true,signal,
    valid:value=>value?.requestId===requestId&&typeof value.done==='boolean'&&Array.isArray(value.lines),
    checking:()=>{checking=true;setStatus('Gönderim sonucu aynı işlem numarasıyla kontrol ediliyor…');}
   });
  }catch(failure){
   if(!alive())return false;
   setStatus('');
   if(ambiguous||uncertainApiOutcome(failure)){
    ambiguous??={changes,broadcastListings,sharedPriceSent:Boolean(commonPrice)};
    setError([401,403].includes(failure.status)?failure.message:'İstek sonucu alınamadı. Aynı gönderimi tekrar kontrol edebilirsiniz.');
    submit.textContent='Aynı gönderimi kontrol et';
   }else{ambiguous=null;lock(false);setError(failure.message);}
   return false;
  }finally{sending=false;checking=false;if(alive())enableSubmit();}
  if(!alive())return false;
  const sharedPriceSent=ambiguous?.sharedPriceSent??Boolean(commonPrice);
  ambiguous=null;submit.textContent='Tüm ilan değişikliklerini gönder';signature=null;submit.disabled=true;refreshNeeded=true;
  lock(false);accepted(result,changes,!selected||sharedPriceSent,sharedPriceSent);
  return false;
 };
 dialog.addEventListener('omnigo-dialog-dismiss',event=>{
  if(submitting())event.preventDefault();
 });
 dialog.addEventListener('close',()=>{controller.abort();onClose(refreshNeeded);},{once:true});
 void (async()=>{
  try{
   const data=await api(editorPath,'GET',undefined,{signal});
   if(!alive())return;
   broadcast=data.broadcastListings===true;
   if(data.commonStockOnly===true){
    form.querySelector('[data-open-channel="stock"]').remove();
    target.querySelector('.product-price-note').textContent='Ortak stok, uygun ve eşleşmiş pazaryeri ilanlarına gönderilir.';
   }else{
    form.querySelector('[data-open-channel="stock"]').hidden=false;
    if(broadcast)target.querySelector('.product-price-note').textContent='Toplu gönderim yalnızca güncellenebilen açık ilanlara uygulanır. Pazaryeri bazlı düzenleme yalnız seçilen ilanı etkiler.';
   }
   product={...item,...data.product,title:data.product.title||item.title};
   const options={company,current:()=>alive()&&!sending,onSaved:()=>{refreshNeeded=true;}};
   priceFields=[];
   const stock=target.querySelector('[data-product-stock]');
   if(stock){
    stockField=mountProductStockField(stock,product,{...options,settings,saveLabel:settings.mode==='horoz'?'Pazaryerlerine aktar':'Kaydet',onSaved:(result,transfer)=>{
     revision++;refreshNeeded=true;onStockSaved(result);
     if(transfer)queueMicrotask(()=>{if(alive())accepted(transfer,[],true);});
    }});
    priceFields.push(stockField);
   }
   if(purchase)purchaseField=mountProductPurchaseField(purchase,product,{...options,onSaved:()=>{
    for(const cell of body.querySelectorAll('[data-listing-cost]'))cell.textContent=displayMoneyAmount(product.purchaseGrossCents??product.purchasePriceCents)||'—';
     renderOverview();
    revision++;refreshNeeded=true;
   }});
   if(purchaseField)priceFields.push(purchaseField);
   snapshot=data.lines;
   sync(data);
   if(channelDraft.restore(editableFields())){
    priceDraftGuard.save();enableSubmit();
    setStatus('Oturum taslağı açıldı. Değişiklikler henüz pazaryerine gönderilmedi.');
   }
   if(refreshAgain)void refresh();void watch();
  }catch(failure){setError(failure.message);setStatus('');}
 })();
 return {refresh,editing,busy:()=>sending&&!checking,submitting,hasChanges:()=>refreshNeeded,dispose:()=>{
  controller.abort();channelWindow.close();progress.close();priceFields.forEach(field=>field.dispose?.());
 }};
}
