import {api} from './api.js';
import {escapeWebsite as esc} from './website-format.js';
import {html} from './i18n.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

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
