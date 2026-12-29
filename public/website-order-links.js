import {marketplaceLogo,vizyonaWeb} from './marketplace-branding.js';
import {api} from './api.js';
import {escapeWebsite as esc} from './website-format.js';
import {html} from './i18n.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {canReadVizyonaWeb,openVizyonaWebOrders} from './vizyona-web-orders.js';

// XML orders have a different time window and no shipment actions. Never send
// their shortcut as a marketplace provider or save it in the orders snapshot.
export function bindVizyonaOrderSource(root,state,model,current){
 model.vizyonaWeb=state.view==='orders'&&canReadVizyonaWeb(state);
 if(!model.vizyonaWeb)return;
 const open=()=>{if(current()&&state.view==='orders'&&canReadVizyonaWeb(state))openVizyonaWebOrders(state,{from:model.history?"":model.from,to:model.to});};
 root.addEventListener('click',event=>{
  if(event.target.closest('[data-vizyona-orders]'))open();
 });
 root.addEventListener('change',event=>{
  const select=event.target;
  if(!select.matches('[data-order-filters] select[name="provider"]')||select.value!=='vizyona-web')return;
  event.stopPropagation();
  select.value=model.provider;
  if(!select.value)select.value='all';
  open();
 },true);
}

export function vizyonaOrderButton(model){
 return model.vizyonaWeb&&model.provider!=='shopify'?html`<button type="button" class="btn" data-vizyona-orders aria-haspopup="dialog">${marketplaceLogo(vizyonaWeb,'')}<span>Vizyona Web · Siparişler</span></button>`:'';
}

export function vizyonaOrderOption(enabled){
 return enabled?html`<option value="vizyona-web">Vizyona Web</option>`:'';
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
