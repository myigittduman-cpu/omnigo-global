import {api} from './api.js';
import {esc} from './ui.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {enhanceMoneyInputs} from './money-inputs.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';
import {choosePurchasePriceScope} from './inventory-purchase-scope.js';
import {grossPurchasePrice} from './inventory-price-view.js';

/** Bağımsız kayıtlar pazaryerine gönderim formunun alanlarına karışmaz. */
export function mountProductPriceField(target,{value,label,name='amountCents',optional=false,current,save,onSaved=()=>{}}){
 const parent=target.closest('form'),element=document.createElement(parent?'div':'form');
 element.className='product-price-field'+(parent?'':' form-grid');
 element.innerHTML=`<div class="product-price-entry"><input type="text" name="${esc(name)}" inputmode="decimal" data-try-prefix autocomplete="off" aria-label="${esc(label)}" placeholder="${optional?'':'0,00'}" value="${esc(displayMoneyAmount(value))}" ${optional?'':'required'}><button class="btn" type="${parent?'button':'submit'}" data-price-save>Kaydet</button><button class="btn secondary" type="button" data-price-reset>Vazgeç</button></div><small class="form-error" role="alert"></small>`;
 target.replaceChildren(element);
 const input=element.querySelector('input'),error=element.querySelector('[role=alert]'),reset=element.querySelector('[data-price-reset]');
 enhanceMoneyInputs(element);
 const form=parent??element;
 let baseline=value??null,busy=false,signature,requestId;
 const alive=()=>current()&&element.isConnected;
 const amount=()=>parseMoneyAmount(input.value,{optional});
 const dirty=()=>{try{return parseMoneyAmount(input.value,{optional:true})!==baseline;}catch{return true;}};
 function adopt(next){baseline=next??null;input.value=baseline===null?'':'₺'+displayMoneyAmount(baseline);input.defaultValue=input.value;input.setCustomValidity('');error.textContent='';acceptDialogFieldDefaults(form,[name]);}
 function controls(){element.querySelector('[data-price-save]').disabled=busy||!dirty();reset.disabled=busy||!dirty();input.disabled=busy;}
 async function submit(event){
  event?.preventDefault();
  if(busy||!alive())return false;
  error.textContent='';input.setCustomValidity('');
  try{
   const next=amount();if(!dirty())return false;
   if(!input.checkValidity()){input.reportValidity();return false;}
   const nextSignature=JSON.stringify(next);if(signature!==nextSignature){signature=nextSignature;requestId=crypto.randomUUID();}
   busy=true;controls();
   const result=await save(next,requestId);
   if(!alive()||result===null)return false;
   adopt(next);onSaved(result);return true;
  }catch(failure){if(alive()){error.textContent=failure.message;input.setCustomValidity(failure.message);}return false;}
  finally{busy=false;if(alive())controls();}
 }
 if(parent)element.querySelector('[data-price-save]').onclick=submit;
 else element.onsubmit=submit;
 input.addEventListener('input',()=>{error.textContent='';input.setCustomValidity('');controls();});
 input.addEventListener('keydown',event=>{
  if(event.isComposing)return;
  if(event.key==='Enter'){event.preventDefault();event.stopPropagation();if(!event.repeat)void submit();}
  if(event.key==='Escape'&&!busy){event.preventDefault();event.stopPropagation();adopt(baseline);controls();}
 });
 reset.onclick=()=>{if(!busy){adopt(baseline);controls();}};
 adopt(baseline);controls();
 return {busy:()=>busy,dirty,update:next=>{adopt(next);controls();}};
}

export function mountProductPurchaseField(target,item,{company,current,onSaved=()=>{}}){
 return mountProductPriceField(target,{value:grossPurchasePrice(item),label:'KDV dahil ortak alış fiyatı (₺)',name:'purchasePriceCents',current,
  save:async(amountCents,requestId)=>{
   const applyToPastOrders=await choosePurchasePriceScope(item,current);
   if(applyToPastOrders===null||!current())return null;
   const tax=Number.isInteger(item.purchaseVatRateBasisPoints)?{vatBasis:'included',vatRateBasisPoints:item.purchaseVatRateBasisPoints}:{};
   return api('/inventory/purchase-price?'+new URLSearchParams({company}),'POST',{productKey:item.key,version:item.purchasePriceVersion||0,requestId,amountCents,applyToPastOrders,...tax});
  },onSaved:result=>{Object.assign(item,result);onSaved(result);}});
}

export function mountProductLocalFields(target,item,{company,current,onSaved=()=>{}}){
 return [...target.querySelectorAll('[data-product-local-price]')].map(cell=>{
  const provider=cell.dataset.productLocalPrice;
  return mountProductPriceField(cell,{value:item.localPrices?.[provider]?.amountCents,name:'localPrice-'+provider+'Cents',optional:true,label:provider+' ürün bazlı fiyat (yalnız Omnigo)',current,
   save:(amountCents,requestId)=>api('/inventory/local-price?'+new URLSearchParams({company}),'POST',{productKey:item.key,provider,amountCents,version:item.localPrices?.[provider]?.version||0,requestId}),
   onSaved:result=>{item.localPrices??={};item.localPrices[provider]=result;onSaved(result);}});
 });
}
