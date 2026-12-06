import {api} from './api.js';
import {escapeWebsite as esc,websiteMoney as money} from './website-format.js';
import {websiteOrderStatus} from './website-checkout.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

export async function bindWebsiteOrderLinks(root,state){
 const token=workspaceToken(state);
 const current=()=>root.isConnected&&sameWorkspace(state,token)&&state.view==='orders';
 try{
  const {items}=await api('/websites?'+new URLSearchParams({company:token.company}));
  if(!current())return;
  for(const site of items.filter(site=>site.sharedStock)){
   const scope=new URLSearchParams({company:token.company,site:site.key});
   const href='/website-orders.html?'+scope;
   const section=document.createElement('section');
   section.className='orders-workspace';
   section.innerHTML=`<h2>Web siparişleri · ${esc(site.brand)}</h2><a class="btn" href="${esc(href)}">Tüm web siparişlerini aç</a>`;
   root.before(section);
   try{
    const {items:orders}=await api('/websites/orders?'+scope);
    if(!current())return;
    const rows=orders.slice(0,5).map(order=>`<tr><td><a href="${esc(href+'&order='+encodeURIComponent(order.key))}">${esc(order.reference)}</a></td><td>${esc(new Date(order.created).toLocaleString('tr-TR'))}</td><td>${money(order.totalCents)}</td><td>${esc(websiteOrderStatus[order.status])}</td></tr>`).join('');
    section.insertAdjacentHTML('beforeend',`<div class="table-scroll"><table class="corporate-table"><thead><tr><th>Sipariş</th><th>Tarih</th><th>Toplam</th><th>Durum</th></tr></thead><tbody>${rows||'<tr><td colspan="4">Henüz web siparişi yok.</td></tr>'}</tbody></table></div>`);
   }catch{
    if(current())section.insertAdjacentHTML('beforeend','<p>Son web siparişleri alınamadı.</p>');
   }
  }
 }catch{
  // Website management may be disabled or outside the selected user's scope.
 }
}
