import {escapeWebsite as esc,websiteMoney as money} from './website-format.js';
import {fiestaSite} from './fiesta-shell.js';

export function acceptsCard(store,preview){
 const {s,data}=store;
 return Boolean(s.checkout?.enabled&&s.checkout.terms?.trim()&&!s.modules?.maintenance?.length&&
  (preview?s.shop.paymentMethods?.paytr===true:data.checkoutMethods?.includes('paytr')));
}

export function checkoutView(store,cart,photo){
 const products=[...cart].map(([key,quantity])=>({p:store.items.get(key),quantity}));
 const total=products.reduce((sum,{p,quantity})=>sum+p.priceCents*quantity,0);
 const site=store.s,modules=site.modules||{};
 const extra=(modules.custom||[]).filter(r=>cart.has(r.product)).map(r=>
  `<label class="wide">${esc(store.items.get(r.product).title)} · ${esc(r.label)}<input name="personal-${esc(r.product)}" maxlength="180"></label>`).join('');
 const pickup=modules.pickup?.length?`<label class="wide">Teslimat<select name="pickup"><option value="">Adrese teslim</option>${modules.pickup.map(r=>`<option value="${esc(r.name)}">${esc([r.name,r.city,r.address,r.hours].filter(Boolean).join(' · '))}</option>`).join('')}</select></label>`:'';
 const coupon=site.hasCoupons||modules.coupons?.length?'<label class="wide">Kupon kodu<input name="coupon" maxlength="32"></label>':'';
 return `<section class="wrap fa-checkout"><h1>Siparişi tamamla</h1>
 <form data-web-order-form method="post">
  <div class="fa-stock" hidden><strong>Stok doğrulanamadı</strong><p></p><a class="fa-edit" href="#cart">Sepeti düzenle</a></div>
  <section class="fa-delivery"><h2>Teslimat bilgileri</h2>
   <div class="fa-fields">
    <label class="wide">Ad soyad<input name="name" autocomplete="name" maxlength="120" required></label>
    <label>Telefon<input name="phone" type="tel" autocomplete="tel" maxlength="24" required></label>
    <label>E-posta<input name="email" type="email" autocomplete="email" maxlength="160" required></label>
    <label>İl<input name="city" autocomplete="address-level1" maxlength="80" required></label>
    <label>İlçe<input name="district" autocomplete="address-level2" maxlength="80" required></label>
    <label class="wide">Adres<textarea name="address" autocomplete="street-address" rows="3" maxlength="500" required></textarea></label>
    ${pickup}${coupon}${extra}
   </div>
   <a class="fa-edit" href="#cart">← Sepete dön</a>
  </section>
  <aside class="fa-bill"><h2>Sipariş özeti</h2>
   <ul>${products.map(({p,quantity})=>`<li>${photo(store,p)}<span>${esc(p.title)}<small>${quantity} adet</small></span><strong>${money(p.priceCents*quantity)}</strong></li>`).join('')}</ul>
   <div data-quote aria-live="polite"><div><span>Ara toplam</span><span>${money(total)}</span></div><div data-shipping><span>Kargo</span><span>—</span></div><div data-discount hidden><span>İndirim</span><span></span></div><div class="fa-total"><span>Toplam</span><strong>${money(total)}</strong></div></div>
   <label class="fa-method"><input type="radio" checked required name="method" value="paytr"><span>PayTR ile kartla ödeme</span><small>3D Secure</small></label>
   <details class="fa-terms"><summary>Sipariş koşulları</summary><p>${esc(site.checkout.terms)}</p></details>
   <label class="fa-accept"><input name="accepted" type="checkbox" required> Sipariş koşullarını okudum ve kabul ediyorum.</label>
   <p data-web-order-status role="alert"></p>
   <button type="button" class="fa-edit" data-refresh hidden>Tekrar kontrol et</button>
   <button class="gold" type="submit" disabled>Ödeme yükümlülüğüyle sipariş ver</button>
  </aside>
 </form></section>`;
}

const endpoint='/api/website-public/orders?site='+fiestaSite;
const unavailable='Sepetinizdeki bir ürün için yeterli stok doğrulanamadı. Sepete dönerek ürün veya adet değiştirebilirsiniz.';
class ServiceError extends Error {}
async function post(quote,payload,signal){
 const response=await fetch(endpoint+(quote?'&quote=1':''),{
  method:'POST',credentials:'omit',redirect:'error',cache:'no-store',headers:{'Content-Type':'application/json'},
  body:JSON.stringify(payload),signal
 });
 const value=await response.json();
 if(!response.ok){
  if(response.status>=400&&response.status<500&&typeof value?.error==='string')throw new ServiceError(value.error);
  throw Error('Order service error');
 }
 return value;
}

function openCard(key,requestId){
 const form=document.createElement('form');
 form.method='post';
 form.action='/api/website-public/paytr-card';
 for(const [name,value] of Object.entries({order:key,requestId})){
  const field=document.createElement('input');
  field.type='hidden';field.name=name;field.value=value;form.append(field);
 }
 document.body.append(form);
 form.submit();
}

export function orderController({preview,cart,save,credential}){
 let submitting=false,attempt=null,generation=0,controller=null;
 const tracking=new URL(location.href).searchParams;
 function disconnect(){
  controller?.abort();
  generation++;
 }
 function connect(form,store){
  disconnect();
  if(!form)return;
  const products=[...cart].map(([key,quantity])=>({key,quantity}));
  const submit=form.querySelector('[type=submit]'),message=form.querySelector('[data-web-order-status]');
  const retry=form.querySelector('[data-refresh]');
  const terms=form.elements.namedItem('accepted');
  const field=name=>String(form.elements.namedItem(name)?.value||'').trim();
  const base={version:store.data.version,lines:products,method:'paytr',dealerCode:credential(),
   source:(tracking.get('utm_source')||'').slice(0,80),campaign:(tracking.get('campaign')||'').slice(0,32)};
  const choices=()=>({coupon:field('coupon'),pickup:field('pickup'),city:field('city'),district:field('district')});
  const modules=store.s.modules||{};
  const addressMatters=Boolean(modules.regions?.length||modules.locations?.length);
  const changesPrice=name=>['pickup','coupon'].includes(name)||addressMatters&&['city','district'].includes(name);
  const priceKey=()=>JSON.stringify(Object.entries(choices()).filter(([name])=>changesPrice(name)));
  let quoted='',pending=null;
  const stock=form.querySelector('.fa-stock');
  const busy=()=>{delete form.dataset.total;submit.disabled=true;retry.hidden=true;};
  const showPrice=q=>{
   form.querySelector('[data-shipping] span:last-child').textContent=money(q.shippingCents);
   const discount=form.querySelector('[data-discount]');
   discount.hidden=!q.discountCents;discount.lastElementChild.textContent='−'+money(q.discountCents);
   form.querySelector('.fa-total strong').textContent=money(q.totalCents);
  };
  async function refresh(){
   if(submitting||!form.isConnected)return;
   disconnect();
   const seq=generation;
   controller=new AbortController();
   const key=priceKey();
   busy();
   stock.hidden=true;
   message.textContent='Stok ve tutar kontrol ediliyor…';
   try{
    // The editor only quotes published product keys. It never sends buyer or draft fields.
    const payload=preview?{lines:products,version:base.version,method:'paytr'}:{...base,...choices()};
    const q=await post(true,{...payload,checkStock:true},AbortSignal.any([controller.signal,AbortSignal.timeout(15000)]));
    if(seq!==generation||!form.isConnected||key!==priceKey())return;
    if(preview&&q.subtotalCents!==undefined&&q.subtotalCents!==products.reduce((sum,p)=>sum+store.items.get(p.key).priceCents*p.quantity,0)){
     throw new ServiceError('Önizlemede taslak fiyatlar gösteriliyor.');
    }
    if(![q.shippingCents,q.totalCents,q.discountCents].every(n=>Number.isSafeInteger(n)&&n>=0)||q.totalCents===0)throw Error('Invalid amount');
    showPrice(q);
    if(q.stockReady===false){
     stock.querySelector('p').textContent=unavailable;
     stock.hidden=false;retry.hidden=false;
     message.textContent='Stok kontrolü tamamlanmadan ödeme yapılamaz.';
     return;
    }
    if(q.stockReady!==true)throw new ServiceError('Stok bilgisi alınamadı.');
    quoted=key;
    form.dataset.total=String(q.totalCents);
    submit.disabled=preview;
    message.textContent='';
   }catch(error){
    if(seq!==generation||!form.isConnected)return;
    retry.hidden=false;
    message.textContent=error instanceof ServiceError?error.message:'Sipariş tutarı doğrulanamadı. Lütfen tekrar deneyin.';
   }
  }
  form.onsubmit=async event=>{
   event.preventDefault();
   if(preview||submitting||!form.isConnected||submit.disabled||!terms.checked||!form.reportValidity())return;
   if(quoted!==priceKey()||!form.dataset.total){terms.checked=false;await refresh();return;}
   const buyer=Object.fromEntries(['name','phone','email','city','district','address'].map(name=>[name,field(name)]));
   const custom=Object.fromEntries([...new FormData(form)].filter(([k,v])=>k.startsWith('personal-')&&v).map(([k,v])=>[k.slice(9),v]));
   const order={...base,...choices(),buyer,custom,expectedCents:Number(form.dataset.total),accepted:true};
   const signature=JSON.stringify(order);
   if(!attempt||attempt.signature!==signature)attempt={signature,id:crypto.randomUUID().replaceAll('-','')};
   submitting=true;submit.disabled=true;message.textContent='Siparişiniz kaydediliyor…';
   const controls=[...form.elements].filter(c=>!c.disabled);
   controls.forEach(el=>{el.disabled=true;});
   try{
    const value=await post(false,{...order,requestId:attempt.id},AbortSignal.timeout(25000));
    if(value.method!=='paytr'||!/^([a-f0-9]{24})$/.test(value.key)||value.totalCents!==order.expectedCents)throw Error('Invalid order');
    if(value.status!=='awaiting_card'){
     message.textContent='Sipariş kaydı mevcut. Yeniden ödeme yapmadan önce mağazayla iletişime geçin.';
     submitting=false;
     return;
    }
    message.textContent='PayTR kart ekranı açılıyor…';
    openCard(value.key,attempt.id);
    cart.clear();save();
   }catch(error){
    submitting=false;
    controls.forEach(el=>{el.disabled=false;});
    const known=error instanceof ServiceError;
    message.textContent=known?error.message:'Sipariş yanıtı alınamadı. Bilgileri değiştirmeden tekrar deneyin.';
    if(known){busy();terms.checked=false;retry.hidden=false;}
    else submit.disabled=false;
    if(!form.isConnected||location.hash.split('?')[0]!=='#checkout')location.reload();
   }
  };
  if(preview)submit.title='Önizlemede sipariş oluşturulmaz.';
  retry.onclick=()=>{terms.checked=false;void refresh();};
  form.oninput=event=>{
   if(preview||!changesPrice(event.target.name))return;
   disconnect();busy();terms.checked=false;
   clearTimeout(pending);pending=setTimeout(refresh,450);
  };
  void refresh();
 }
 return {connect,disconnect,isBusy:()=>submitting};
}

