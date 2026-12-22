import {api} from './api.js';
import {accountDirectoryPagination} from './account-directory-pagination.js';
import {customerAccountRoleLabel} from './customer-account-roles.js';
import {html,t} from './i18n.js';
import {esc} from './ui.js';

export function permissionDirectoryShell(){
 return html`<div class="account-directory-tabs permission-directory-tabs" role="group" aria-label="Kullanıcı kapsamı">
  <button type="button" class="btn" data-permission-directory-scope="store">Mağaza Kullanıcıları</button>
  <button type="button" class="btn" data-permission-directory-scope="admin">Omnigo Kullanıcıları</button>
  <button type="button" class="btn" data-permission-directory-scope="all">Tüm Kullanıcılar</button>
 </div><div data-permission-directory-global hidden>
  <div class="submitted-search-controls"><label>Kullanıcı ara<input type="search" data-permission-directory-search maxlength="150" autocomplete="off" placeholder="Ad, kullanıcı adı veya e-posta"></label><button class="btn" type="button" data-permission-directory-submit>Ara</button></div>
  <p class="form-help" data-permission-directory-status role="status"></p>
  <div data-permission-directory-list></div><div class="account-directory-pages" data-permission-directory-pages></div>
 </div>`;
}

function directoryRows(data){
 const companies=new Map(data.companies.map(company=>[Number(company.id),company.name]));
 return html`<div class="account-directory-scroll" tabindex="0" aria-label="Kullanıcı yetkileri tablosu"><table class="corporate-table">
  <thead><tr><th scope="col">Kullanıcı</th><th scope="col">Rol</th><th scope="col">Bağlı mağaza</th><th scope="col">İşlemler</th></tr></thead>
  <tbody>${data.items.map(user=>html`<tr><th scope="row"><strong>${esc(user.name)}</strong><small>${esc(user.username||user.email||'—')}</small></th><td>${esc(customerAccountRoleLabel(user))}</td>
   <td>${esc(user.role==='admin'?t('Tüm mağazalar'):companies.get(Number(user.companyId))||'—')}</td>
   <td>${user.role==='client'&&user.companyId?html`<button type="button" class="btn" data-permission-directory-user="${Number(user.id)}" aria-label="${esc(user.name)} · Yetkiler">Yetkiler</button>`:t('Tam erişim')}</td></tr>`).join('')||'<tr><td colspan="4">Aramanıza uygun kullanıcı bulunamadı.</td></tr>'}</tbody>
 </table></div>`;
}

export function bindPermissionDirectory(root,model,{current,openAccount}){
 const local=root.querySelector('[data-permission-account-list]'),global=root.querySelector('[data-permission-directory-global]');
 const input=global.querySelector('input'),status=global.querySelector('[role=status]'),list=global.querySelector('[data-permission-directory-list]');
 const pages=global.querySelector('[data-permission-directory-pages]');
 const scopes=[...root.querySelectorAll('[data-permission-directory-scope]')];
 let request=0,data=null,opening=false,loaded=false;
 input.value=model.query||'';
 const sync=()=>{
  const store=model.scope==='store';local.hidden=!store;global.hidden=store;
  for(const button of scopes)button.setAttribute('aria-pressed',String(button.dataset.permissionDirectoryScope===model.scope));
 };
 async function refresh(){
  if(!current()||model.scope==='store')return;
  const sequence=++request,scope=model.scope;
  status.textContent=t('Kullanıcılar yükleniyor…');global.setAttribute('aria-busy','true');
  try{
   const result=await api('/admin/users?'+new URLSearchParams({page:model.page||1,pageSize:model.pageSize||8,q:model.query||'',...(scope==='admin'?{role:'admin'}:{})}));
   if(!current()||sequence!==request)return;
   data=result;model.page=result.page;list.innerHTML=directoryRows(result);pages.innerHTML=accountDirectoryPagination(result);
   status.textContent='';loaded=true;
   if(model.focusId){
    const scroller=root.closest('.permission-panels');
    if(scroller)scroller.scrollTop=model.scrollTop||0;
    list.querySelector(`[data-permission-directory-user="${model.focusId}"]`)?.focus({preventScroll:true});
    delete model.focusId;
   }
  }catch(error){if(current()&&sequence===request){data=null;list.replaceChildren();pages.replaceChildren();status.textContent=error.message;}}
  finally{if(current()&&sequence===request)global.removeAttribute('aria-busy');}
 }
 pages.onchange=event=>{if(opening||!current())return;model.pageSize=Number(event.target.value);model.page=1;void refresh();};
 function search(){if(opening||!current())return;model.query=input.value.trim();model.page=1;void refresh();}
 input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();search();}});
 root.addEventListener('click',async event=>{
  const button=event.target.closest('button');if(!button||opening||!current())return;
  const next=button.dataset.permissionDirectoryScope;
  if(next&&next!==model.scope){request++;data=null;loaded=false;model.scope=next;model.page=1;sync();list.replaceChildren();pages.replaceChildren();global.removeAttribute('aria-busy');await refresh();return;}
  if(button.hasAttribute('data-permission-directory-submit')){search();return;}
  if(button.hasAttribute('data-directory-goto')&&pages.contains(button)&&!button.disabled&&data){
   const nextPage=Number(button.dataset.directoryGoto);
   if(nextPage>=1&&nextPage<=data.pageCount&&nextPage!==model.page){model.page=nextPage;await refresh();}
   return;
  }
  const user=data?.items.find(row=>row.id===Number(button.dataset.permissionDirectoryUser));
  if(user?.role!=='client'||!user.companyId||global.hasAttribute('aria-busy'))return;
  opening=true;button.disabled=true;
  try{await openAccount(user,button);}finally{opening=false;if(button.isConnected)button.disabled=false;}
 });
 sync();
 return ()=>{if(!loaded&&model.scope!=='store'&&!global.hasAttribute('aria-busy'))void refresh();};
}

export function permissionDirectoryReturn(user,directoryState){
 const companyId=Number(user.companyId);
 return {companyId,initialTab:"sections",directoryState:{...directoryState,preview:{company:companyId,id:String(user.id)}}};
}
