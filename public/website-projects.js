import {websiteManagementHref} from './website-management-links.js';
import {api} from './api.js';
import {escapeWebsite as esc} from './website-format.js';
import {loadingState,contentError} from './content-state.js';
export function bindWebsiteProjects(root,state,current){
 const company=Number(state.company);let busy=false;
 const open=async key=>{
  if(!window.__OMNIGO_DESKTOP__){location.assign(websiteManagementHref(company,key));return;}
  await window.__TAURI_INTERNALS__.invoke('desktop_action',{action:'website_management:'+company+':'+key});
 };
 root.addEventListener('click',async event=>{
  const link=event.target.closest('[data-website-manage]');
  if(!link||!window.__OMNIGO_DESKTOP__||!current())return;
  event.preventDefault();
  try{await open(link.dataset.websiteManage);}
  catch{if(current())root.insertAdjacentHTML('beforeend',contentError('Site yönetimini açmak için tarayıcıdan Omnigo’ya giriş yapın veya masaüstü uygulamasını güncelleyin.'));}
 });
 const load=async()=>{try{const data=await api('/websites?company='+company);if(!current())return;root.innerHTML=`<header class="website-project-heading"><h2>Web sitelerim</h2><p>Her site boş bir taslakla başlar. Ürünleri, sayfaları ve görselleri siteye özel oluşturabilirsiniz.</p><button class="btn primary" data-website-create>Yeni boş site oluştur</button></header><div class="website-project-grid">${data.items.map(p=>`<article class="panel"><h3>${esc(p.brand)}</h3><p>Taslak ${p.version}${p.publishedVersion?' · Yayında '+p.publishedVersion:' · Henüz yayımlanmadı'}</p><a class="btn" data-website-manage="${esc(p.key)}" href="${esc(websiteManagementHref(company,p.key))}">Web sitesini yönet</a>${p.publishedVersion?`<a class="btn" href="/website.html?site=${p.key}" target="_blank" rel="noopener">Yayındaki siteyi aç</a>`:''}</article>`).join('')||'<p>Henüz site oluşturulmadı. Mevcut mağaza bilgileri kendiliğinden eklenmez.</p>'}</div>${state.user.role==='admin'&&state.data.storefrontPilot?'<button class="btn" data-website-example>Önceki Terzioğlu örnek taslağı</button>':''}`;}catch(e){if(current())root.innerHTML=contentError(e.message);}};
 root.innerHTML=loadingState('Site taslakları yükleniyor…');root.pageRefresh=load;
 root.addEventListener('click',async event=>{const button=event.target.closest('[data-website-create]');if(!button||busy||!current())return;busy=true;button.disabled=true;try{const value=await api('/websites?company='+company,'POST',{});if(current()){if(window.__OMNIGO_DESKTOP__)await load();await open(value.key);}}catch(e){if(current())root.insertAdjacentHTML('beforeend',contentError(e.message));}finally{busy=false;if(button.isConnected)button.disabled=false;}});
 void load();
}
