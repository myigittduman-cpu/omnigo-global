import {t as i18nT,text as i18nText,html as i18nHtml,currentLocale} from './i18n.js';
import {menuDescriptions} from './menu-descriptions.js';
import {esc,icon} from './ui.js';
import {customerPageNames,workspaceMenuHidden} from './customer-modules.js';
import {mountWorkspaceSiteLink} from './workspace-site-link.js';
import {fixedAdminWorkspaceGroups} from './workspace-focus-model.js';
import {adminWorkspaceMenuAvailable} from './admin-hidden-menus.js';
import {bindMobileWorkspaceMenu,mobileMenuQuery} from './workspace-mobile-menu.js';
import {customerOverviewKeys,customerOverviewMenu} from './customer-overview-menu.js';
import {isShipmentDocumentPage} from './shipment-document-pages.js';
import {financeReportKeys,financeReportPages,isFinanceReportPage} from './finance-report-pages.js';
import {isFixedLogisticsMenuLabel,workspaceMenuDefaultLabel,workspaceMenuLabelMarkup,workspaceMenuLabelText} from './workspace-menu-labels.js';
import {workspaceMenuLayout} from './workspace-menu-layout.js';
import {bindWorkspaceMenuColumns} from './workspace-menu-columns.js';
import {mountWorkspaceStoreSelector} from './workspace-store-selector.js';
import {customerWorkspaceGroups} from './customer-workspace-standard.js';
import {bindOperationShortcutLinks,operationShortcutPanels,workspaceOperationShortcuts} from './workspace-operation-shortcuts.js';


export const clientPages=Object.freeze(['inventory','overview',...customerOverviewKeys,'fileCenter','storefront','shopify','financeProfitability','orders','returns','channels','analytics','tasks','payments','deliveries','cityProducts','shipments','shipmentInvoices','reports','support','customPages']);
let navigationBinding;
const mountedNavigation=new WeakMap();

const pendingCount=value=>Number.isSafeInteger(value)&&value>0?value:0;
const questionCountLabel=count=>i18nText`${count.toLocaleString(currentLocale())} yanıt bekleyen soru`;
const fixedCaption=label=>`<span data-workspace-menu-label title="${esc(label)}">${esc(label)}</span>`;
export function updateQuestionMenu(app,value){
 const badge=app.querySelector('.workspace-directory [data-question-count]');
 if(!badge)return;
 const count=badge.closest?.('button')?.disabled?0:pendingCount(value);
 const label=count?count.toLocaleString(currentLocale()):'';
 if(badge.textContent!==label)badge.textContent=label;
 badge.setAttribute('aria-label',questionCountLabel(count));
 badge.toggleAttribute('hidden',!count);
}
export function updateRequestMenu(app,value){
 const button=app.querySelector('.workspace-directory [data-nav="returns"]');
 const badge=button?.querySelector('[data-request-count]');
 if(!badge)return;
 const count=button.disabled?0:pendingCount(value);
 button.dataset.requestPending=String(Boolean(count));
 const label=count?String(count):'';
 if(badge.textContent!==label)badge.textContent=label;
 badge.setAttribute('aria-label',i18nText`${count} bekleyen talep`);
 badge.toggleAttribute('hidden',!count);
}

/** UI allowlists are separate from, and do not replace, server authorization. */
export function workspaceNavigation(names,state,hasCompany=false){
 const admin=state.user?.role==='admin',client=state.user?.role==='client';
 if(!admin&&!client)return '';
 const visiblePages=admin?{}:customerPageNames(names,state);
 if(state.demo)delete visiblePages.fileCenter;
 const shortcuts=workspaceOperationShortcuts(state);
 const button=(id,slot,centered)=>{
  const shortcut=Object.hasOwn(shortcuts,id)?shortcuts[id]:null;
  const slotData=`data-menu-row="${slot.row}" data-menu-row-span="${slot.rowSpan}" data-menu-column="${slot.column}" data-menu-span="${slot.span}"`;
  if(shortcut)return i18nHtml`<button type="button" class="workspace-menu-link workspace-shortcut-toggle" ${slotData} ${centered?'data-menu-centered':''} data-workspace-shortcut-toggle aria-expanded="false" aria-controls="workspace-shortcuts-${id}"><span class="workspace-menu-icon">${icon(shortcut.icon)}</span><span class="menu-copy">${fixedCaption(i18nT(shortcut.label))}</span><svg class="workspace-shortcut-chevron" viewBox="0 0 20 20" aria-hidden="true"><path d="m5 8 5 5 5-5"/></svg></button>`;
  const pageIcon=id==='shopify'?'store':customerOverviewMenu[id]?.icon||financeReportPages[id]?.icon||(['cityProducts','stockCards'].includes(id)?'inventory':id);
  const disabled=admin&&!adminWorkspaceMenuAvailable(state,id);
  const active=state.view===id&&!disabled;
  const label=isFixedLogisticsMenuLabel(id)?workspaceMenuLabelText(state,id):i18nT(workspaceMenuDefaultLabel(id));
  const count=id==='returns'&&!disabled?pendingCount(state.data?.marketplaceRequestsPending):0;
  const questions=id==='inbox'&&!disabled?pendingCount(state.data?.marketplaceQuestionsPending):0;
  const badge=id==='inbox'
   ?i18nHtml`<span data-question-count ${questions?'':'hidden'} aria-label="${esc(questionCountLabel(questions))}">${questions?questions.toLocaleString(currentLocale()):''}</span>`
   :id==='returns'?i18nHtml`<span data-request-count ${count?'':'hidden'} aria-label="${esc(i18nText`${count} bekleyen talep`)}">${count||''}</span>`:'';
  return i18nHtml`<button type="button" data-nav="${id}" data-menu-row="${slot.row}" data-menu-row-span="${slot.rowSpan}" data-menu-column="${slot.column}" data-menu-span="${slot.span}" ${centered?'data-menu-centered':''} class="workspace-menu-link${active?' active':''}" ${active?'aria-current="page"':''} ${disabled?'disabled':''} ${count?'data-request-pending="true"':''}><span class="workspace-menu-icon">${icon(pageIcon)}</span><span class="menu-copy">${admin?fixedCaption(label):workspaceMenuLabelMarkup(state,id,label)}<small>${esc(i18nT(menuDescriptions[id]||''))}</small></span>${badge}</button>`;
 };
 const groups=(admin?fixedAdminWorkspaceGroups:customerWorkspaceGroups).map(group=>{
  const groupEntries=group.pages.filter(id=>admin?!workspaceMenuHidden(state,id):Object.hasOwn(visiblePages,id));
  if(group.id==='operations')groupEntries.push(...Object.keys(shortcuts));
  if(!groupEntries.length)return '';
  const layout=workspaceMenuLayout(groupEntries.length);
  const financeTrio=group.id==='finance'&&groupEntries.join(',')==='financeProfitability,analytics,payments';
  const links=groupEntries.map((entry,index)=>{
   const slot=financeTrio&&entry==='payments'?{...layout.slots[index],column:1,span:layout.units}:layout.slots[index];
   return button(entry,slot,groupEntries.length===1||groupEntries.length===3&&index===2);
  });
  const label=icon(group.icon)+(admin?fixedCaption(i18nT(group.label)):workspaceMenuLabelMarkup(state,'group.'+group.id,i18nT(group.label)));
  return i18nHtml`<section class="workspace-directory-group" data-menu-group="${group.id}" data-menu-columns="${layout.columns}" aria-labelledby="workspace-menu-${group.id}">
   <h2 id="workspace-menu-${group.id}"><span class="workspace-directory-heading-desktop">${label}</span><button type="button" class="workspace-directory-toggle" data-mobile-menu-toggle="${group.id}" aria-expanded="false" aria-controls="workspace-menu-panel-${group.id}">${label}<svg class="workspace-directory-chevron" viewBox="0 0 20 20" aria-hidden="true"><path d="m5 8 5 5 5-5"/></svg></button></h2>
   <div class="workspace-directory-panel" id="workspace-menu-panel-${group.id}">
    <div class="workspace-directory-scroll"><div class="workspace-directory-links" data-menu-layout="two-row" data-menu-count="${links.length}">${links.join('')}</div></div>
   </div>
  </section>`;
 }).join('');
 return i18nHtml`<nav class="workspace-top-navigation workspace-directory" data-menu-weighted data-fixed-workspace-layout ${admin?'data-admin-fixed-menu data-menu-label-snapshot':''} id="workspace-directory" aria-label="Ana menü">${hasCompany?'<div class="workspace-menu-customer"></div>':''}<div class="workspace-directory-grid">${groups}</div>${operationShortcutPanels(shortcuts)}</nav>`;
}

function directorySignature(root){
 const groups=[...root.querySelectorAll('.workspace-directory-group')];
 return JSON.stringify([root.querySelector('.workspace-directory')?.className,Boolean(root.querySelector('.workspace-menu-customer')),groups.map(group=>[
  group.dataset.menuGroup,group.querySelector('h2').textContent,
  [...group.querySelectorAll('.workspace-menu-link')].map(button=>[button.dataset.nav||button.getAttribute('aria-controls')||'',button.querySelector('.menu-copy')?.textContent.trim()])
 ]),[...root.querySelectorAll('.workspace-shortcut-link')].map(link=>[link.getAttribute('href'),link.textContent.trim()])]);
}

export function refreshWorkspaceShortcuts(app){mountedNavigation.get(app)?.refresh();}

/** Navigation continues through the app's role, tenant and unsaved-change guards. */
export function mountWorkspaceNavigation(app,names,state,{reuseStructure=false}={}){
 const existing=mountedNavigation.get(app);
 if(reuseStructure&&existing?.holder.isConnected){existing.refresh(false);return existing.refresh;}
 navigationBinding?.abort();navigationBinding=new AbortController();
 if(!['admin','client'].includes(state.user?.role))return ()=>{};
 app.querySelector('.sidebar')?.remove();
 const workspace=app.querySelector('.workspace');
 workspace.classList.add('workspace-top-layout',`workspace-top-layout--${state.user.role}`);
 let header=workspace.querySelector('.workspace-navigation-header');
 const topbar=workspace.querySelector('.topbar');
 if(!header){header=document.createElement('div');header.className='workspace-navigation-header';topbar.before(header);header.append(topbar);}
 header.classList.add('workspace-directory-header');
 let holder=header.querySelector('.workspace-navigation-slot');
 if(!holder){holder=document.createElement('div');holder.className='workspace-navigation-slot';header.append(holder);}
 holder.classList.add('workspace-directory-slot');
 bindOperationShortcutLinks(holder,navigationBinding.signal);
 const company=state.user.role==='client'?header.querySelector('.workspace-company'):null;
 const anchor=[...topbar.childNodes].find(node=>node.nodeType===8&&node.textContent==='selected-customer')||document.createComment('selected-customer');
 if(!anchor.parentNode)topbar.insertBefore(anchor,topbar.querySelector('.top-actions'));
 const mobile=window.matchMedia(mobileMenuQuery);
 const syncMobileMenu=bindMobileWorkspaceMenu(holder,navigationBinding.signal,mobile);
 const syncMenuColumns=bindWorkspaceMenuColumns(holder,navigationBinding.signal,mobile);
 const placeCompany=()=>{if(!company)return;const slot=holder.querySelector('.workspace-menu-customer');if(!mobile.matches&&slot){if(company.parentNode!==slot)slot.append(company);}else if(anchor.nextSibling!==company)anchor.after(company);};
 mobile.addEventListener('change',placeCompany,{signal:navigationBinding.signal});
 const refresh=(checkStructure=true)=>{
  if(checkStructure){
   const markup=workspaceNavigation(names,state,Boolean(company)),template=document.createElement('template');template.innerHTML=markup;
   if(!holder.querySelector('.workspace-directory')||directorySignature(holder)!==directorySignature(template.content)){
    holder.innerHTML=markup;
    syncMenuColumns();
   }
  }
  for(const button of holder.querySelectorAll('[data-nav]')){
   if(state.user.role==='admin')button.disabled=!adminWorkspaceMenuAvailable(state,button.dataset.nav);
   const selected=button.dataset.nav===state.view&&!button.disabled;
   button.classList.toggle('active',Boolean(selected));if(selected)button.setAttribute('aria-current','page');else button.removeAttribute('aria-current');
  }
  updateRequestMenu(holder,state.data?.marketplaceRequestsPending);
  updateQuestionMenu(holder,state.data?.marketplaceQuestionsPending);
  if(holder.dataset.navigationView!==state.view&&(isShipmentDocumentPage(state.view)||isFinanceReportPage(state.view)))syncMobileMenu('',{instant:true});
  else syncMobileMenu();
  holder.dataset.navigationView=state.view;
  placeCompany();
 };
 mountedNavigation.set(app,{holder,refresh});
 refresh();mountWorkspaceSiteLink(topbar);mountWorkspaceStoreSelector(app,state,{signal:navigationBinding.signal});return refresh;
}
