import {api} from './api.js';
import {t} from './i18n.js';
import {accountDirectoryRows} from './account-directory-view.js';
import {accountDirectoryPagination} from './account-directory-pagination.js';
import {openAccountDirectoryEditor} from './account-directory-editor.js';
import {bindInlineAccountCreation} from './account-directory-create.js';
import {createCustomerAccount} from './customer-account-form.js';
export function bindAccountDirectory(root,state,{current,openChild,drafts,company,onUpdated=()=>{},onAccountUpdated=()=>{},onReady}){
 if(state.user?.role!=='admin'||!root)return;
 const filters=root.querySelector('form'),status=root.querySelector('[role=status]');
 const tabs=[...root.querySelectorAll('[data-directory-tab]')];
 const table=root.querySelector('[data-directory-list]'),pages=root.querySelector('[data-directory-pages]');
 if(company){
  filters.elements.company.replaceChildren(new Option(company.name,String(company.id)));
  filters.elements.company.disabled=true;
 }
 let pageSize=company?8:3;
 pages.onchange=event=>{pageSize=Number(event.target.value);page=1;void refresh();};
 let renderedRows=null;
 let role='client',page=1,data=null,request=0,appliedQuery='';
 const valid=()=>root.isConnected&&current();
 function showWebAccess(allowed){
  const entry=root.querySelector('[data-directory-web-access]');
  if(!allowed||!company){entry?.remove();return;}
  if(entry)return;
  const button=document.createElement('button');
  button.type='button';button.className='btn';button.dataset.directoryWebAccess='';
  button.textContent=t('Web hesapları');
  root.querySelector('.account-directory-heading > div')?.append(button);
 }
 async function refresh(){
  if(!valid())return;const sequence=++request,values={...Object.fromEntries(new FormData(filters)),q:appliedQuery};status.textContent=t('Kullanıcılar yükleniyor…');
  if(company&&role==='client')values.company=String(company.id);
  try{const result=await api('/admin/users?'+new URLSearchParams({...values,role,page,pageSize}));if(!valid()||sequence!==request)return;
   showWebAccess(result.webAccess===true);
   renderRows(result);
   const previousPageButton=pages.contains(document.activeElement)?document.activeElement.dataset.directoryGoto:null;
   data=result;page=result.page;
   status.textContent=t('Güncel hesaplar gösteriliyor.');pages.innerHTML=accountDirectoryPagination(result,company?8:3);
   if(previousPageButton){
    const target=[...pages.querySelectorAll('button:not(:disabled)')].find(button=>button.dataset.directoryGoto===previousPageButton)||pages.querySelector('button:not(:disabled)');
    target?.focus({preventScroll:true});
   }
   if(!company){const selected=filters.elements.company.value;filters.elements.company.replaceChildren(new Option(t('Tüm mağazalar'),''),...result.companies.map(c=>new Option(c.name,String(c.id))));filters.elements.company.value=selected;}
   if(onReady){const ready=onReady;onReady=null;ready();}
  }catch(error){if(valid()&&sequence===request)status.textContent=error.message;}
 }
 async function selectRole(next,{focus=false,reload=false}={}){
  if(!valid()||!tabs.some(tab=>tab.dataset.directoryTab===next))return;
  if(next===role){if(reload)await refresh();return;}
  role=next;page=1;data=null;
  for(const tab of tabs){
   const active=tab.dataset.directoryTab===role;
   tab.setAttribute('aria-selected',String(active));tab.tabIndex=active?0:-1;
   if(active&&focus)tab.focus();
  }
  root.querySelector('#directory-panel').setAttribute('aria-labelledby','directory-tab-'+role);
  filters.querySelector('[data-directory-store-filter]').hidden=role==='admin';
  filters.elements.company.disabled=Boolean(company)||role==='admin';
  renderedRows=null;table.replaceChildren();pages.replaceChildren();
  await refresh();
 }
 root.querySelector('[role=tablist]').onkeydown=event=>{
  if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
  event.preventDefault();
  const next=event.key==='Home'?'client':event.key==='End'?'admin':role==='client'?'admin':'client';
  void selectRole(next,{focus:true});
 };
 function renderRows(result){
  const rows=accountDirectoryRows(result);
  if(rows===renderedRows)return;
  const previousEdit=table.contains(document.activeElement)?document.activeElement.dataset.directoryEdit:null;
  const left=table.querySelector('.account-directory-scroll')?.scrollLeft??0;
  table.innerHTML=rows;
  renderedRows=rows;
  table.querySelector('.account-directory-scroll').scrollLeft=left;
  if(previousEdit)table.querySelector('[data-directory-edit="'+CSS.escape(previousEdit)+'"]')?.focus({preventScroll:true});
 }
 function returnToDirectory(back){
  if(!valid())return;
  back();
  void refresh();
 }
 async function saved(id,user){
  onUpdated();
  if(user&&user.id===state.user.id)await onAccountUpdated(user);
  if(!valid()||!data)return;
  // Apply only the committed revision before refreshing page counts and filters.
  ++request;
  const visible=user?.id===id&&user.role===role&&(!company||role==='admin'||Number(user.companyId)===Number(company.id));
  data={...data,items:data.items.flatMap(item=>item.id!==id?[item]:visible?[user]:[])};
  renderRows(data);
 }
 const create=bindInlineAccountCreation(root,{drafts,current:valid,fixedAccountType:company?'admin':null,onSaved:accountType=>{onUpdated();void selectRole(accountType,{reload:true});}});
 filters.onsubmit=event=>{event.preventDefault();if(!valid())return;appliedQuery=filters.elements.q.value.trim();page=1;void refresh();};
 filters.onchange=()=>{page=1;void refresh();};
 root.onclick=event=>{const button=event.target.closest('button');if(!button||!valid())return;
  if(button.hasAttribute('data-directory-web-access')&&data?.webAccess===true&&company){
   const companies=data.companies;
   void openChild(async options=>{
    const {mountWebsiteAccess}=await import('./website-owner-access.js');
    if(options.current()&&data?.webAccess===true)await mountWebsiteAccess({...options,company,companies,onUpdated:()=>{onUpdated();void refresh();}});
   },button,t('Web hesapları'));
   return;
  }
  if(button.dataset.directoryTab){void selectRole(button.dataset.directoryTab);return;}
  if(button.hasAttribute('data-directory-create')){
   if(company&&role==='client')void openChild(options=>createCustomerAccount(state,onUpdated,{companyId:company.id,...options,onDone:()=>returnToDirectory(options.onDone)}),button,t('Yeni kullanıcı ekle'));
   else create(company?[company]:(data?.companies||state.companies),role);
  }
  const id=Number(button.dataset.directoryEdit),user=data?.items.find(u=>u.id===id);
  if(button.hasAttribute('data-directory-edit')&&user)void openChild(options=>openAccountDirectoryEditor(user,data.companies,{current,onSaved:updated=>saved(id,updated),...options,onDone:()=>returnToDirectory(options.onDone)}),button,t('Kullanıcıyı düzenle')+' · '+user.name);
  if(button.hasAttribute('data-directory-goto')&&!button.disabled){const next=Number(button.dataset.directoryGoto);if(Number.isInteger(next)&&next>=1&&next<=data?.pageCount&&next!==page){page=next;void refresh();}}
 };
 const interval=setInterval(()=>{if(!current()){clearInterval(interval);return;}if(root.isConnected&&!root.hidden&&!root.querySelector('[data-directory-index]')?.hidden&&!document.hidden&&!root.contains(document.activeElement)&&document.querySelectorAll('dialog[open]').length===1)void refresh();},15000);
 const dialog=root.closest('dialog');
 const dispose=()=>{clearInterval(interval);request++;dialog?.removeEventListener('close',dispose);};
 dialog?.addEventListener('close',dispose,{once:true});void refresh();
 return dispose;
}
