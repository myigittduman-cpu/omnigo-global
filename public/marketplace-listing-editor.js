import {confirmAction} from './action-confirmation.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';
import {api} from './api.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {mountProductStockField} from './product-stock-field.js';
import {productPriceSummary} from './product-workspace-view.js';
import {mountProductPurchaseField} from './product-price-fields.js';
import {enhanceMoneyInputs} from './money-inputs.js';
import {listingEditorLines,listingTransferStatus} from './marketplace-listing-editor-view.js';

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
  ${productPriceSummary({item,settings,capabilities})}
  <form class="form-grid listing-editor-form">
   <button type="submit" class="btn primary" disabled>Tüm ilan değişikliklerini gönder</button>
   <p class="listing-transfer-message" role="status" aria-live="polite">Pazaryeri bilgileri okunuyor…</p>
   <p class="form-error" role="alert"></p>
   <div class="listing-editor-table" tabindex="0" aria-label="Pazaryeri fiyat ve stokları"><table class="corporate-table">
    <thead><tr><th scope="col">Pazaryeri</th><th scope="col">Alış fiyatı (₺)</th><th scope="col">Pazaryeri satış fiyatı (₺)</th><th scope="col">Ürün bazlı fiyat (₺)</th><th scope="col">Stok</th><th scope="col">Ürün bazlı stok</th><th scope="col">Durum</th><th scope="col">İşlem</th></tr></thead>
    <tbody>${listingEditorLines([])}</tbody>
   </table></div>
  </form><p class="form-help product-price-note">Bu görünüm mevcut stok modelini kullanır. Pazaryerine yalnız gönderim düğmesiyle onayladığınız stok ve satış fiyatı değişiklikleri iletilir.</p><p class="form-help">Ürün bazlı satış fiyatı ve stok kaydı ilgili pazaryerine gönderilir. Ortak alış fiyatı maliyet bilgisidir ve pazaryerine gönderilmez.</p>`;
 const form=target.querySelector('.listing-editor-form'),body=form.querySelector('tbody');
 const status=form.querySelector('[role=status]'),error=form.querySelector('[role=alert]');
 const submit=form.querySelector('[type=submit]'),purchase=target.querySelector('[data-product-purchase]');
 const controller=new AbortController();
 const {signal}=controller;let requestId=crypto.randomUUID(),signature=null,selection=null;
 const card=item.cardKey??item.key;
 const alive=()=>current()&&dialog.open&&dialog.contains(form)&&!signal.aborted;
 let broadcast=false;
 let sending=false,revision=0,ambiguous=null,refreshNeeded=false,product=null,priceFields=[];
 const fields=()=>[...form.querySelectorAll('[data-listing-field]')];
 const changed=input=>!input.disabled&&input.value.trim()&&input.value.trim()!==input.defaultValue.trim();
 const lock=flag=>fields().forEach(input=>{input.disabled=flag;});
 const setStatus=value=>{if(alive())status.textContent=value;};
 const setError=value=>{if(alive())error.textContent=value;};
 const report=()=>[...body.rows];
 function enableSubmit(){
  submit.disabled=sending||!product||!ambiguous&&!fields().some(input=>changed(input)&&(!broadcast||input.closest('tr').dataset.channel!=='Shopify'&&input.closest('tr').dataset.saleClosed!=='true'));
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
 function renderQueue(){
  const defaults=[];
  for(const row of report()){
   const provider=row.dataset.channel,line=snapshot.find(entry=>entry.provider===provider);
   if(!line)continue;
   const state=listingQueueState(line,queue);
   row.dataset.state=state.status.state;
   row.querySelector('[data-listing-state]').innerHTML=listingTransferStatus(state.status,{started:state.started});
   row.dataset.saleClosed=String(line.closed===true);
   row.cells[2].textContent=displayMoneyAmount(line.priceCents)||'—';
   row.cells[4].textContent=line.quantity??'—';
   for(const input of row.querySelectorAll('[data-listing-field]')){
    input.disabled=line.state!=='waiting';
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
 function accepted(result,changes=[]){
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
  acceptDialogFieldDefaults(form,defaults);
  renderQueue();
  setStatus(result.done?'Kanal sonucunu kontrol edin.':queue.length+' gönderim arka planda işleniyor. Düzenlemeye devam edebilirsiniz.');
 }
 function sync(data){
  const incoming=[...(data.pending??[])];
  if(data.latest?.requestId&&!incoming.some(job=>job.requestId===data.latest.requestId))incoming.push(data.latest);
  if(JSON.stringify(snapshot)!==JSON.stringify(data.lines))refreshNeeded=true;
  const nextLayout=JSON.stringify(data.lines.map(line=>[line.provider,line.state]));
  if(layout&&layout!==nextLayout&&!fields().some(input=>input.value!==input.defaultValue)&&!body.contains(document.activeElement)){
   body.innerHTML=listingEditorLines(data.lines,data.product.purchaseGrossCents??data.product.purchasePriceCents);
   enhanceMoneyInputs(body);
   for(const field of fields())field.defaultValue=field.value;
   acceptDialogFieldDefaults(form,fields().map(field=>field.name));
   layout=nextLayout;
  }
  layout||=nextLayout;
  if(stockField?.sync(data.stock))refreshNeeded=true;
  snapshot=data.lines;queue=incoming;
  if(purchaseField&&!purchaseField.dirty()&&!purchaseField.busy()&&!purchase.contains(document.activeElement)
   &&product.purchasePriceVersion!==data.product.purchasePriceVersion){
   Object.assign(product,data.product);
   const price=product.purchaseGrossCents??product.purchasePriceCents;
   purchaseField.update(price);
   for(const cell of body.querySelectorAll('[data-listing-cost]'))cell.textContent=displayMoneyAmount(price)||'—';
   refreshNeeded=true;
  }
  renderQueue();
  const count=queue.filter(job=>!job.done).length;
  if(count)setStatus(count+' gönderim arka planda işleniyor. Düzenlemeye devam edebilirsiniz.');
  else if(data.latest?.requestId)setStatus(data.latest.lines.every(line=>['succeeded','skipped'].includes(line.state))?
   'Son gönderim doğrulandı.':'Son gönderimde doğrulanamayan satırlar var. Kanal sonuçlarını kontrol edin.');
 }
 async function watch(){
  while(alive()){
   await pause(queue.some(job=>!job.done)?3000:9000,signal);
   if(!alive()||document.hidden||target.hidden||sending||ambiguous)continue;
   const before=revision;
   try{
    const data=await api(editorPath,'GET',undefined,{signal});
    if(alive()&&!sending&&!ambiguous&&before===revision)sync(data);
   }catch(failure){
    if([401,403,404].includes(failure.status)){setError(failure.message);return;}
    setStatus('Güncel sonuç okunamadı. Yeniden denenecek.');
   }
  }
 }
 form.addEventListener('input',enableSubmit);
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
  const bulk=broadcast&&!selected;
  if(priceFields.some(field=>field.busy()||field.dirty())){
   setError('Önce ortak stok ve alış fiyatı değişikliklerini kaydedin veya geri alın.');return false;
  }
  let changes;
  try{
   const rows=selected?report().filter(row=>row.dataset.channel===selected.provider):report();
   changes=ambiguous?.changes??(bulk?broadcastListingValues(rows):changedListingValues(rows,selected?.field));
  }
  catch(failure){setError(failure.message);return false;}
  if(!changes.length){setError('Göndermek için stok veya satış fiyatını değiştirin.');return false;}
  const broadcastListings=ambiguous?.broadcastListings??bulk;
  if(broadcastListings&&!ambiguous){
   const summary=changes.map(change=>change.provider+' — '+[
    change.quantity!=null?change.quantity+' adet':'',
    change.priceCents!=null?'₺'+displayMoneyAmount(change.priceCents):''
   ].filter(Boolean).join(', ')).join('\n');
   const approved=await confirmAction(summary.split('\n').join(' • '),{
    heading:'Canlı ilanları güncelle',scope:'Fiesta Ankastre · '+product.sku+' · Shopify hariç',approveLabel:'İlanlara gönder'
   });
   if(!approved||!alive()||sending)return false;
  }
  const nextSignature=JSON.stringify({changes,broadcastListings});if(signature!==nextSignature){signature=nextSignature;requestId=crypto.randomUUID();}
  sending=true;lock(true);enableSubmit();setError('');
  let result;
  try{
   result=await api(path,'POST',{action:'transfer',cardKey:card,confirmed:true,requestId,changes,broadcastListings},{confirmed:true,signal});
  }catch(failure){
   if(!alive())return false;
   if(!failure.status||failure.status>=500){
    ambiguous={changes,broadcastListings};
    setError('İstek sonucu alınamadı. Aynı gönderimi tekrar kontrol edebilirsiniz.');
    submit.textContent='Aynı gönderimi kontrol et';
   }else{ambiguous=null;lock(false);setError(failure.message);}
   return false;
  }finally{sending=false;if(alive())enableSubmit();}
  if(!alive())return false;
  ambiguous=null;submit.textContent='Tüm ilan değişikliklerini gönder';signature=null;submit.disabled=true;refreshNeeded=true;
  lock(false);accepted(result,changes);
  return false;
 };
 dialog.addEventListener('omnigo-dialog-dismiss',event=>{
  if(sending||priceFields.some(field=>field.busy()))event.preventDefault();
 });
 dialog.addEventListener('close',()=>{controller.abort();onClose(refreshNeeded);},{once:true});
 void (async()=>{
  try{
   const data=await api(editorPath,'GET',undefined,{signal});
   if(!alive())return;
   broadcast=data.broadcastListings===true;
   if(broadcast)target.querySelector('.product-price-note').textContent='Tüm ilan değişikliklerini gönder, girdiğiniz stok veya satış fiyatını Shopify hariç tüm uygun açık ilanlara uygular. Kaydet ve Güncelle yalnız ilgili satırı etkiler.';
   product={...item,...data.product,title:data.product.title||item.title};
   body.innerHTML=listingEditorLines(data.lines,product.purchaseGrossCents??product.purchasePriceCents);
   enhanceMoneyInputs(body);
   for(const field of fields())field.defaultValue=field.value;
   const options={company,current:()=>alive()&&!sending,onSaved:()=>{refreshNeeded=true;}};
   priceFields=[];
   const stock=target.querySelector('[data-product-stock]');
   if(stock){
    stockField=mountProductStockField(stock,product,{...options,settings,onSaved:(result,transfer)=>{
     revision++;refreshNeeded=true;onStockSaved(result);
     if(transfer)queueMicrotask(()=>{if(alive())accepted(transfer);});
    }});
    priceFields.push(stockField);
   }
   if(purchase)purchaseField=mountProductPurchaseField(purchase,product,{...options,onSaved:()=>{
    for(const cell of body.querySelectorAll('[data-listing-cost]'))cell.textContent=displayMoneyAmount(product.purchaseGrossCents??product.purchasePriceCents)||'—';
    revision++;refreshNeeded=true;
   }});
   if(purchaseField)priceFields.push(purchaseField);
   acceptDialogFieldDefaults(form,fields().map(field=>field.name));
   snapshot=data.lines;
   setStatus(fields().length?(broadcast?'Toplu gönderimden önce kanal ve değerleri kontrol edebilirsiniz.':'Yalnız değiştirdiğiniz stok ve satış fiyatı gönderilir.'): 'Güncellemeye uygun aktif ilan bulunamadı.');
   sync(data);void watch();
  }catch(failure){setError(failure.message);setStatus('');}
 })();
 return {busy:()=>sending,submitting:()=>sending||priceFields.some(field=>field.busy()),hasChanges:()=>refreshNeeded,dispose:()=>{controller.abort();priceFields.forEach(field=>field.dispose?.());}};
}
