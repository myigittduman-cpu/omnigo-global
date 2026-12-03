import {enabledStorefrontPayments,storefrontPaymentFields} from './storefront-payment-methods.js';
import {api} from './api.js';
import {esc,money,openDialog} from './ui.js';
import {mountStorefrontFrame} from './storefront-frame-host.js';
export function cartLines(cart){return [...cart].sort(([a],[b])=>a.localeCompare(b)).map(([key,quantity])=>({key,quantity}));}
export function cartTotal(products,cart){return products.reduce((total,item)=>total+item.priceCents*(cart.get(item.key)||0),0);}
export function openStorefrontPreview(data,{company,current,onOrder}){
 const viewData={...data,orders:[...data.orders]};
 const dialog=openDialog('E-Ticaret Sitesi · Önizleme',`<div class="storefront-preview-tools"><button class="btn" data-site-width="desktop" aria-pressed="true">Masaüstü · 1280 px</button><button class="btn" data-site-width="mobile" aria-pressed="false">Mobil · 390 px</button><span>Kaydedilmiş taslak · Sürüm ${data.version}</span></div><div class="site-preview-frame-canvas" data-site-preview-canvas></div><section class="site-cart panel" data-site-cart></section>`,{className:'storefront-dialog storefront-preview-dialog'});
 const cart=new Map(),host=dialog.querySelector('[data-site-cart]'),catalog=new Map(data.products.map(p=>[p.key,p]));let busy=false,requestId='',requestCart='',classicPayment='';
 const methods=enabledStorefrontPayments(data.site.shop);
 host.hidden=data.site.shop?.layout==='showcase';
 const valid=()=>dialog.open&&host.isConnected&&dialog.contains(host)&&current();
 const lifecycle=new AbortController();dialog.addEventListener('close',()=>{if(!dialog.open||!valid())lifecycle.abort();},{signal:lifecycle.signal});
 const siteFrame=mountStorefrontFrame(dialog.querySelector('[data-site-preview-canvas]'),{company,data:viewData,current:valid,signal:lifecycle.signal,onAction:action=>{
  if(action.action==='cart')host.scrollIntoView({block:'start'});
  if(action.action==='add'&&!busy&&catalog.has(action.key)&&catalog.get(action.key).available!==false){cart.set(action.key,Math.min(99,(cart.get(action.key)||0)+1));paint();}
  if(action.action==='remove'&&!busy&&catalog.has(action.key)){cart.delete(action.key);paint();}
  if(action.action==='quantity'&&!busy&&cart.has(action.key)&&Number.isInteger(action.quantity)&&action.quantity>=1&&action.quantity<=99){cart.set(action.key,action.quantity);paint();}
  if(action.action==='checkout')void submit(action.paymentMethod);
 }});
 const mode=matchMedia('(max-width:760px)').matches?'mobile':'desktop';siteFrame.width(mode);dialog.querySelectorAll('[data-site-width]').forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.siteWidth===mode)));
 const makeId=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('');
 function paint(message=''){
  host.innerHTML=`<h3>Deneme sepeti</h3><p>Bu akış ödeme almaz, stok düşmez ve gerçek Siparişler listesine kayıt eklemez.</p>${[...cart].map(([key,quantity])=>`<div class="site-cart-row"><span>${esc(catalog.get(key).title)}</span><label>Adet<input type="number" min="1" max="99" value="${quantity}" data-site-cart-quantity="${key}" ${busy?'disabled':''}></label><strong>${money(catalog.get(key).priceCents*quantity)}</strong><button class="btn" data-site-cart-remove="${key}" ${busy?'disabled':''}>Kaldır</button></div>`).join('')||'<p>Sepetiniz boş.</p>'}${cart.size&&!host.hidden?storefrontPaymentFields(data.site.shop,{selected:classicPayment}):''}<div class="site-cart-total"><strong>Toplam ${money(cartTotal(data.products,cart))}</strong><button class="btn primary" data-site-test-order ${busy||!cart.size?'disabled':''}>${busy?'Kaydediliyor…':'Deneme siparişi oluştur'}</button></div><p role="status" data-site-order-status>${esc(message)}</p>`;
  siteFrame.update(viewData,{cartCount:[...cart.values()].reduce((a,b)=>a+b,0),cart:cartLines(cart),busy,feedback:message});
 }
 dialog.addEventListener('change',event=>{
  if(event.target.name==='paymentMethod')classicPayment=event.target.value;
  const key=event.target.dataset.siteCartQuantity;if(!key||busy||!valid())return;
  const value=Number(event.target.value);if(Number.isInteger(value)&&value>=1&&value<=99)cart.set(key,value);paint();
 },{signal:lifecycle.signal});
 dialog.addEventListener('click',async event=>{
  const button=event.target.closest('button');if(!button||button.disabled||!valid())return;
  if(button.dataset.siteWidth){siteFrame.width(button.dataset.siteWidth);dialog.querySelectorAll('[data-site-width]').forEach(b=>b.setAttribute('aria-pressed',String(b===button)));}
  if(button.dataset.siteScroll)dialog.querySelector('[data-site-products]')?.scrollIntoView({block:'start'});
  if(button.hasAttribute('data-site-cart-open'))host.scrollIntoView({block:'start'});
  const key=button.dataset.siteCartAdd;
  if(key&&catalog.has(key)&&catalog.get(key).available!==false&&!busy){cart.set(key,Math.min(99,(cart.get(key)||0)+1));paint();}
  if(button.dataset.siteCartRemove&&!busy){cart.delete(button.dataset.siteCartRemove);paint();}
  if(button.hasAttribute('data-site-test-order'))await submit(host.querySelector('[name=paymentMethod]:checked')?.value);
 },{signal:lifecycle.signal});
 async function submit(paymentMethod){
  if(busy||!cart.size||!valid())return;
  if(methods.length?!methods.includes(paymentMethod):paymentMethod!==undefined)return;
  const lines=cartLines(cart),signature=JSON.stringify([lines,paymentMethod]);if(signature!==requestCart||!requestId){requestCart=signature;requestId=makeId();}
  busy=true;paint();
  try{const result=await api('/storefront/test-orders?company='+company,'POST',{version:data.version,requestId,lines,paymentMethod});if(!valid())return;viewData.orders=[result,...viewData.orders.filter(o=>o.id!==result.id)].slice(0,10);cart.clear();requestId='';busy=false;paint('Deneme #'+result.id+' kaydedildi. Ödeme alınmadı; stok ve pazaryeri kayıtları değişmedi.');void onOrder?.();}
  catch(error){if(valid()){busy=false;paint(error.message);}}
  finally{busy=false;}
 }
 paint();return dialog;
}
