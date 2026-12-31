import {tableSizeControl} from './table-size.js';
import {websiteLoginHref,websiteManagementHref} from './website-management-links.js';
import {setCsrf} from './api.js';
import {websiteSession} from './website-session.js';
import {contentError,loadingState} from './content-state.js';
import {openDialog} from './ui.js';
import {escapeWebsite as esc,websiteMoney as money} from './website-format.js';
import {storefrontPaymentLabel} from './storefront-payment-methods.js';
import {websiteOrderStatus} from './website-checkout.js';
import {paginationButtons} from './pagination-controls.js';

const params=new URL(location.href).searchParams;
const company=Number(params.get('company')),site=params.get('site');
const root=document.querySelector('[data-web-orders]');
const returnsOnly=root.dataset.webOrders==='returns';
const scope='?company='+company+'&site='+site;
let page=0,pageSize=25,loading=false,session;

async function load(){
 if(loading)return;
 loading=true;
 if(!root.querySelector('table'))root.innerHTML=loadingState('Siparişler yükleniyor…');
 try{
  const result=await session.request('/websites/orders'+scope+'&page='+page+'&pageSize='+page+(returnsOnly?'&view=returns':''));
  const rows=result.items.map(order=>`<tr><td>${esc(order.reference)}</td><td>${esc(new Date(order.created).toLocaleString('tr-TR'))}</td>
   <td>${esc(storefrontPaymentLabel(order.method))}</td><td>${money(order.totalCents)}</td><td>${esc(websiteOrderStatus[order.status])}</td>
   <td><button type="button" class="btn" data-order="${esc(order.key)}">Siparişi aç</button></td></tr>`).join('');
  root.innerHTML=`<div class="table-scroll"><table class="corporate-table"><thead><tr><th>Sipariş</th><th>Tarih</th><th>Ödeme</th><th>Toplam</th><th>Durum</th><th>İşlem</th></tr></thead>
   <tbody>${rows||`<tr><td colspan="6">${returnsOnly?'Bu sitede iptal veya iade kaydı yok.':'Bu siteye henüz sipariş gelmedi.'}</td></tr>`}</tbody></table></div>
   <nav aria-label="Sipariş sayfaları">${tableSizeControl(pageSize,25)}<button class="btn" data-step="-1" ${page?'':'disabled'}>Önceki</button>${paginationButtons({page,count:result.pages??page+1+Number(result.more),attribute:'data-website-order-page'})}<button class="btn" data-step="1" ${result.more?'':'disabled'}>Sonraki</button></nav>`;
 }catch(error){root.innerHTML=contentError(error.message);if(error.status===401)root.insertAdjacentHTML('beforeend','<a href="'+esc(session?.required?websiteManagementHref(company,site):websiteLoginHref())+'">Omnigo’ya giriş yap</a>');}
 finally{loading=false;}
}

async function openOrder(key){
 const route='/websites/orders'+scope+'&order='+key;
 const order=await session.request(route),buyer=order.buyer;
 const pending=['awaiting_transfer','due_on_delivery'].includes(order.status);
 const dialog=openDialog('Site siparişi',`<div class="web-order-details">
 <h3>${esc(order.reference)}</h3><dl>
 <dt>Ödeme</dt><dd>${esc(storefrontPaymentLabel(order.method))}</dd><dt>Durum</dt><dd data-order-state>${esc(websiteOrderStatus[order.status])}</dd>
 <dt>Toplam</dt><dd>${money(order.totalCents)}</dd><dt>Alıcı</dt><dd>${esc(buyer.name)}</dd><dt>Telefon</dt><dd>${esc(buyer.phone)}</dd>
 <dt>E-posta</dt><dd>${esc(buyer.email)}</dd><dt>Teslimat adresi</dt><dd>${esc([buyer.address,buyer.district,buyer.city].join(', '))}</dd></dl>
 <h3>Ürünler</h3><ul>${order.lines.map(line=>`<li>${esc(line.title)} · ${esc(line.sku)} · ${line.quantity} adet · ${money(line.unitCents*line.quantity)}</li>`).join('')}</ul>
 ${pending?'<details class="web-order-actions"><summary>Sipariş durumunu değiştir</summary><p>Ödeme alındıysa tahsil edildi olarak işaretleyin.</p><button type="button" class="btn" data-order-update="paid">Tahsil edildi olarak işaretle</button> <button type="button" class="btn" data-order-update="cancelled">Ödenmemiş siparişi iptal et</button></details>':''}
 ${order.status==='paid'&&order.hasReservedStock?'<details class="web-order-actions"><summary>İadeyi stoğa al</summary><p>Yalnızca siparişteki tüm ürünler teslim alındıysa onaylayın. Ödeme iadesini ayrıca işleyin.</p><button type="button" class="btn" data-order-update="returned">Tüm ürünleri stoğa geri al</button></details>':''}
 <p role="status" data-order-feedback></p></div>`);
 for(const button of dialog.querySelectorAll('[data-order-update]'))button.addEventListener('click',async()=>{
  const container=button.closest('details'),feedback=dialog.querySelector('[data-order-feedback]');
  const controls=container.querySelectorAll('button');controls.forEach(control=>control.disabled=true);
  try{
   const updated=await session.request(route,'PATCH',{status:button.dataset.orderUpdate});
   if(container.isConnected){dialog.querySelector('[data-order-state]').textContent=websiteOrderStatus[updated.status];container.remove();feedback.textContent='Sipariş durumu kaydedildi.';}
   await load();
  }catch(error){if(container.isConnected){feedback.textContent=error.message;controls.forEach(control=>control.disabled=false);}}
 });
}

root.addEventListener('change',event=>{if(event.target.matches('[data-table-size]')){if(loading){event.target.value=String(pageSize);return;}pageSize=Number(event.target.value);page=0;void load();}});
root.addEventListener('click',async event=>{
 const button=event.target.closest('button');if(!button||button.disabled||loading)return;
 if(button.hasAttribute('data-website-order-page')||button.dataset.step){
  if(loading)return;
  page=button.hasAttribute('data-website-order-page')?Number(button.dataset.websiteOrderPage):page+Number(button.dataset.step);
  await load();root.scrollIntoView({block:'start',behavior:'instant'});return;
 }
 if(button.dataset.order){
  button.disabled=true;
  try{await openOrder(button.dataset.order);}
  catch(error){root.insertAdjacentHTML('afterbegin',contentError(error.message));}
  finally{button.disabled=false;}
 }
});

try{
 if(!Number.isSafeInteger(company)||company<1||!/^[a-f0-9]{32}$/.test(site||''))throw Error('Geçerli bir site bağlantısı kullanın.');
 session=await websiteSession(company);const me=await session.me();setCsrf(me.csrf);
 if(session.required===false&&!session.panel)void import('./user-preferences.js').then(({loadSetupTheme})=>loadSetupTheme()).catch(()=>{/* Retain the standalone palette if the theme module is unavailable. */});
 const data=await session.request('/websites'+scope);
 document.querySelector('[data-web-orders-brand]').textContent=data.site.brand||'İsimsiz site';
 document.querySelector('[data-web-orders-back]').href=websiteManagementHref(company,site);
 await load();
 const order=params.get('order');
 if(/^[a-f0-9]{24}$/.test(order||'')){
  try{await openOrder(order);}catch(error){root.insertAdjacentHTML('afterbegin',contentError(error.message));}
 }
}catch(error){root.innerHTML=contentError(error.message);if(error.status===401)root.insertAdjacentHTML('beforeend','<a href="'+esc(session?.required?websiteManagementHref(company,site):websiteLoginHref())+'">Omnigo’ya giriş yap</a>');}
