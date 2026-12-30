import {isWebLabel,vizyonaWeb,webChannel} from './marketplace-branding.js';
import {api} from './api.js';
import {escapeWebsite as esc} from './website-format.js';
import {html,t,currentLocale} from './i18n.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {canReadWebOrders} from './vizyona-web-orders.js';
import {platform,money,openDialog,now} from './ui.js';

function consumeWebFilter(state,model){
 const provider=model.webChannel.id;
 const legacy=!state.webOrderFilter&&provider==='vizyona-web';
 const filter=legacy?state.vizyonaWebFilter:state.webOrderFilter;
 if(!filter||Number(filter.company)!==Number(state.company)||(!legacy&&filter.provider!==provider))return false;
 if(legacy)delete state.vizyonaWebFilter;
 else delete state.webOrderFilter;
 Object.assign(model,{provider,status:'all',query:'',page:0,data:null});
 if(state.user.role==='admin'){
  model.province='all';
  model.from=filter.from||'';
  model.to=filter.to||'';
 }else{
  model.history=!filter.from;
  model.from=filter.from||state.data.marketplaceSales?.historyStart||now();
  model.to=filter.to||now();
 }
 return true;
}

export function bindWebOrderSource(root,state,model,current,restored=model.provider,refreshWeb=()=>{}){
 const web=state.view==='orders'&&canReadWebOrders(state)?webChannel(state.data.company):null;
 model.webChannel=web;
 const staleWeb=model.data?.items?.some(item=>isWebLabel(item.provider)&&item.provider!==web?.label);
 if(staleWeb||(restored==='website'&&isWebLabel(model.data?.directProviders?.website)&&web?.id!=='website')){
  Object.assign(model,{provider:'all',page:0,data:null});
 }
 if(!web)return;
 if(restored===web.id)model.provider=restored;
 consumeWebFilter(state,model);
 const active=()=>current()&&canReadWebOrders(state)&&webChannel(state.data.company).id===web.id;
 root.applyWebOrderFilter=()=>{
  if(!active()||!consumeWebFilter(state,model))return false;
  refreshWeb();
  return true;
 };
 if(web.id==='vizyona-web')root.applyVizyonaWebFilter=root.applyWebOrderFilter;
 root.addEventListener('click',event=>{
  if(!active()||event.target.closest('a,input,select,.shipment-sku-cell,[data-shipment-copy]')||window.getSelection()?.toString())return;
  const row=event.target.closest('[data-web-order]');
  if(!row)return;
  const order=model.data?.items?.find(item=>item.provider===web.label&&item.readOnly===true&&
   item.cancellationStatusOnly!=='cancelled'&&String(item.id)===row.dataset.webOrder);
  if(order)openDialog(t('Sipariş ayrıntıları'),webOrderDetail(order),{className:'notification-detail-dialog order-detail-dialog'});
 });
}

export {bindWebOrderSource as bindVizyonaOrderSource};

export function isReadOnlyWebOrder(order){
 return isWebLabel(order.provider);
}

function webOrderContacts(order){
 const field=(label,values)=>{const value=[...new Set(values?.filter(Boolean))].join(' · ');return value?html`<p><strong>${esc(t(label))}</strong> · ${esc(value)}</p>`:'';};
 const destinations=order.destinations||[];
 return field('Müşteri',order.customerNames)+field('Alıcı',order.recipientNames)+field('Telefon',order.phones)+
  field('Teslimat adresi',order.deliveryAddresses)+field('Şehir',order.cities)+
  field('E-posta',destinations.map(place=>place.email))+field('Firma',destinations.map(place=>place.company))+
  field('Fatura adresi',destinations.map(place=>[place.billingAddress,place.billingDistrict,place.billingCity].filter(Boolean).join(' / ')));
}

export function webOrderDetail(order){
 const date=new Date(order.createdAt);
 const dateLabel=Number.isFinite(date.getTime())?date.toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
 return html`<section class="order-detail-package">${platform(order.provider||vizyonaWeb)}
  <h3>${esc(order.orderNumbers?.join(', ')||order.externalId||'—')}</h3>
  <p>${esc(dateLabel)} · ${esc(order.statusLabel||'—')}</p>
  ${Number.isSafeInteger(order.grossCents)?html`<p>Sipariş tutarı · ${money(order.grossCents)}</p>`:''}
  ${order.archived?html`<p class="form-help">Arşiv kaydı · Son aktarılan durum gösteriliyor.</p>`:''}
  ${webOrderContacts(order)}
  <h3>Ürünler</h3>
  ${(order.products||[]).map(item=>html`<p><strong>${esc(item.title||'—')}</strong><br>${esc(item.sku||item.productCode||'—')} · ${esc(String(item.quantity??'—'))} adet</p>`).join('')}
 </section>`;
}

export function vizyonaOrderOption(enabled,selected){
 return enabled?html`<option value="vizyona-web"${selected==='vizyona-web'?' selected':''}>Vizyona Web</option>`:'';
}

export function webOrderOption(web,selected){
 if(!web||selected==='shopify')return '';
 if(web===true)return vizyonaOrderOption(true,selected);
 return html`<option value="${esc(web.id)}"${selected===web.id?' selected':''}>${esc(web.label)}</option>`;
}

export async function bindWebsiteOrderLinks(root,state){
 const token=workspaceToken(state);
 const current=()=>root.isConnected&&sameWorkspace(state,token)&&state.view==='orders';
 try{
  const {items}=await api('/websites?'+new URLSearchParams({company:token.company}));
  if(!current())return;
  // The main order table already handles the website provider, search and paging.
  const links=items.filter(site=>site.sharedStock).map(site=>{
   const scope=new URLSearchParams({company:token.company,site:site.key});
   const href='/website-orders.html?'+scope;
   return html`<a class="btn" href="${esc(href)}">Web siparişlerini yönet · ${esc(site.brand)}</a>`;
  });
  if(!links.length)return;
  const nav=document.createElement('nav');
  nav.className='toolbar';
  nav.innerHTML=links.join('');
  root.before(nav);
 }catch{
  // Website management may be disabled or outside the selected user's scope.
 }
}
