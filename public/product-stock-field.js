import {uncertainApiOutcome} from './api-response.js';
import {stockRequest,waitForStockRead} from './stock-request-recovery.js';
import {esc} from './ui.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';
import {parseStockAmount} from './inventory-stock-form.js';

export const productStockValue=(item,settings)=>settings.mode==='horoz'?item.quantity:item.storeQuantity;

/** Aynı sayım tekrarlandığında aynı kalıcı komut kimliği kullanılır. */
export function mountProductStockField(target,item,{company,settings,current,saveLabel='Kaydet',onSaved=()=>{}}){
 const form=document.createElement('form');form.className='form-grid product-price-field product-stock-field';form.noValidate=true;
 const label=settings.mode==='horoz'?'Güncel ortak stok adedi':'Güncel mağaza stok adedi';
 form.innerHTML=`<div class="product-price-entry"><input name="stockQuantity" type="text" inputmode="numeric" autocomplete="off" maxlength="10" aria-label="${esc(label)}" required><button type="submit" class="btn" data-stock-save>Kaydet</button><button type="button" class="btn secondary" data-stock-reset>Vazgeç</button></div><small class="form-help" data-stock-message role="status"></small><small class="form-error" role="alert"></small>`;
 target.replaceChildren(form);
 const input=form.elements.stockQuantity,save=form.querySelector('[data-stock-save]'),reset=form.querySelector('[data-stock-reset]'),error=form.querySelector('[role=alert]'),message=form.querySelector('[role=status]');
 const controller=new AbortController(),path='/inventory/product-stock?'+new URLSearchParams({company});
 let baseline=productStockValue(item,settings),busy=false,checking=false,request=null,uncertain=false,accepted=false;
 const alive=()=>current()&&form.isConnected&&!controller.signal.aborted;
 const dirty=()=>{try{return request!==null||parseStockAmount(input.value)!==baseline;}catch{return input.value!==String(baseline??'');}};
 function controls(){input.disabled=busy||uncertain||accepted;save.disabled=busy||!dirty();reset.disabled=busy||uncertain||accepted||!dirty();save.textContent=uncertain||accepted?'Kontrol et':saveLabel;}
 function adopt(){baseline=productStockValue(item,settings);input.value=String(baseline??'');input.defaultValue=input.value;input.placeholder=settings.marketplaceStockReadOnly&&item.marketplaceStockDifferent?'Pazaryeri adetleri farklı':'';input.setCustomValidity('');acceptDialogFieldDefaults(form,['stockQuantity']);}
 async function submit(event){
  event.preventDefault();if(!alive()||busy||!dirty())return false;
  error.textContent='';input.setCustomValidity('');
  try{
   if(!request){const amount=parseStockAmount(input.value);request={productKey:item.key,requestId:crypto.randomUUID(),version:item.version,mode:baseline===null||baseline===undefined?'initialize':'set',amount,...(settings.mode==='horoz'?{sourceVersion:item.sourceVersion}:{})};}
   busy=true;controls();
   const statusPath=path+'&'+new URLSearchParams({requestId:request.requestId});
   const check=(body,confirmed=false)=>stockRequest({path,body,statusPath,alive,confirmed,signal:controller.signal,
    valid:(value,reading)=>value?.requestId===request.requestId&&['pending','done','failed'].includes(value.state)
     &&(reading||!value.marketplaceTransferRequired)
     &&(value.state!=='done'||value.stock&&Object.hasOwn(value.stock,settings.mode==='horoz'?'quantity':'storeQuantity')),
    checking:()=>{checking=true;message.textContent='Bağlantı yeniden kurulduğunda stok kaydı kontrol edilecek.';}
   });
   let result=await check(accepted||uncertain?undefined:request);
   if(!alive())return false;
   uncertain=false;accepted=result.state==='pending';
   for(let attempt=0;result.state==='pending'&&attempt<36&&alive();attempt++){
    checking=true;
    message.textContent='Stok kaydı sırada. Tamamlanması bekleniyor…';
    await waitForStockRead(750,controller.signal);if(!alive())return false;
    result=await check();
    if(!alive())return false;
   }
   if(!alive())return false;
   if(result.state==='pending'){accepted=true;message.textContent='Kayıt sunucuda sürüyor. Kontrol et ile sonucu okuyabilirsiniz.';return false;}
   // A deferred local command may still need its first marketplace transfer.
   if(result.state==='done'&&result.marketplaceTransferRequired===true){
    checking=false;result=await check(request,true);if(!alive())return false;
    if(result.marketplaceTransferRequired||result.state==='pending')throw new Error('Stok aktarımı henüz doğrulanamadı.');
   }
   accepted=false;
   if(result.state!=='done'){request=null;throw new Error(result.result?.error||'Stok kaydı tamamlanamadı. Güncel ürünü yeniden açın.');}
   Object.assign(item,result.stock);request=null;adopt();
   message.textContent=result.marketplaceTransferError||(result.marketplaceTransfer
    ?(settings.marketplaceStockReadOnly?'Stok gönderimi sıraya alındı. Sonuçları Gönderim sonuçları bölümünden izleyebilirsiniz.':'Ortak stok kaydedildi. Pazaryeri gönderimi Aktarım Durumu bölümünden izlenebilir.')
    :'Stok adedi kaydedildi.');
   onSaved(result.stock,result.marketplaceTransfer);return true;
  }catch(failure){
   if(alive()){
    uncertain=request!==null&&(uncertain||uncertainApiOutcome(failure));
    if(!uncertain&&!accepted)request=null;
    message.textContent='';
    error.textContent=uncertain&&![401,403].includes(failure.status)?'Kayıt sonucu alınamadı. Kontrol et ile aynı işlemi yeniden doğrulayın.':failure.message;
   }
   return false;
  }finally{busy=false;checking=false;if(alive())controls();}
 }
 form.onsubmit=submit;
 input.addEventListener('input',()=>{error.textContent='';input.setCustomValidity('');controls();});
 input.addEventListener('keydown',event=>{if(event.isComposing)return;if(event.key==='Escape'&&!busy&&!accepted&&!uncertain){event.preventDefault();event.stopPropagation();request=null;adopt();controls();}});
 reset.onclick=()=>{if(!busy&&!uncertain&&!accepted){request=null;adopt();error.textContent='';message.textContent='';controls();}};
 adopt();controls();
 return {busy:()=>busy&&!checking,dirty,dispose:()=>controller.abort(),sync:stock=>{
  if(!alive()||busy||dirty()||document.activeElement===input||!stock)return false;
  if(item.version===stock.version&&item.sourceVersion===stock.sourceVersion&&baseline===productStockValue(stock,settings)
    &&item.marketplaceStockDifferent===stock.marketplaceStockDifferent)return false;
  Object.assign(item,stock);adopt();controls();return true;
 }};
}
