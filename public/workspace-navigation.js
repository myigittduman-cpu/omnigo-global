import {mountFeatureVisits} from './feature-visits.js';
import {bindOverviewSalesDistribution} from './balanced-overview.js';
import {usesVizyonaInventory} from './customer-workspace-standard.js';
import {homeCard,homeDirectory,homeGroup,mountHomePanel} from './workspace-home.js';
import {bindDailyOrders} from './home-daily-orders.js';
import {t as i18nT,text as i18nText,html as i18nHtml,currentLocale} from './i18n.js';
import {menuDescriptions} from './menu-descriptions.js';
import {esc,icon} from './ui.js';
import {customerPageNames,workspaceMenuHidden} from './customer-modules.js';
import {fixedAdminWorkspaceGroups} from './workspace-focus-model.js';
import {adminWorkspaceMenuAvailable} from './admin-hidden-menus.js';
import {customerOverviewKeys,customerOverviewMenu} from './customer-overview-menu.js';
import {financeReportKeys,financeReportPages} from './finance-report-pages.js';
import {isFixedLogisticsMenuLabel,workspaceMenuDefaultLabel,workspaceMenuLabelMarkup,workspaceMenuLabelText} from './workspace-menu-labels.js';
import {workspaceMenuLayout} from './workspace-menu-layout.js';
import {customerWorkspaceGroups,usesStoreOverview} from './customer-workspace-standard.js';
import {bindOperationShortcutLinks,operationShortcutPanels,workspaceOperationShortcuts} from './workspace-operation-shortcuts.js';


export const clientPages=Object.freeze(['inventory','overview',...customerOverviewKeys,'fileCenter','storefront','shopify','financeProfitability','orders','returns','channels','analytics','tasks','payments','deliveries','cityProducts','shipments','shipmentInvoices','reports','support','customPages','inbox','connections']);
let navigationBinding;
const mountedNavigation=new WeakMap();

const pendingCount=value=>Number.isSafeInteger(value)&&value>0?value:0;
const questionCountLabel=count=>i18nText`${count.toLocaleString(currentLocale())} yanıt bekleyen soru`;
const fixedCaption=label=>`<span data-workspace-menu-label title="${esc(label)}">${esc(label)}</span>`;
export function updateQuestionMenu(app,value){
 const badge=app.querySelector('#workspace-directory [data-question-count]');
 if(!badge)return;
 const count=badge.closest?.('button')?.disabled?0:pendingCount(value);
 const label=count?count.toLocaleString(currentLocale()):'';
 if(badge.textContent!==label)badge.textContent=label;
 badge.setAttribute('aria-label',questionCountLabel(count));
 badge.toggleAttribute('hidden',!count);
}
export function updateRequestMenu(app,value){
 const button=app.querySelector('#workspace-directory [data-nav="returns"]');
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
export function workspaceNavigation(names,state,hasCompany=false,home=false,{liveBadges=false}={}){
 const admin=state.user?.role==='admin',client=state.user?.role==='client';
 if(!admin&&!client)return '';
 const mirror=usesStoreOverview(state);
 const visiblePages=admin?{}:customerPageNames(names,state);
 if(state.demo)delete visiblePages.fileCenter;
 const sameStore=Number(state.company)>0&&Number(state.company)===Number(state.data?.company?.id)&&
  (!client||state.user.companyId==null||Number(state.company)===Number(state.user.companyId));
 const shortcuts=!home||sameStore?workspaceOperationShortcuts(state):{};
 if(home&&shortcuts.marketplaces){
  const channels=state.data?.inventoryLayout?.marketplaceChannels;
  const links=Array.isArray(channels)?shortcuts.marketplaces.links.filter(link=>channels.includes(link.label)):shortcuts.marketplaces.links;
  shortcuts.marketplaces={...shortcuts.marketplaces,links};
 }
 const visible=id=>admin?!workspaceMenuHidden(state,id):Object.hasOwn(visiblePages,id);
 const featureShopify=home&&visible('shopify')&&(!admin||adminWorkspaceMenuAvailable(state,'shopify'));
 const priority=home&&usesVizyonaInventory(state)?['shipments','deliveries'].filter(visible):null;
 const button=(id,slot,centered)=>{
  if(priority?.includes(id)){
   const title=id==='shipments'?'Şehir Dışı Sevkiyatlar':'Teslimatlar';
   return homeCard(id,'data-nav="'+id+'"',id==='shipments'?'shipments':'inventory',esc(i18nT(title)));
  }
  if(home&&id==='inventory'&&usesVizyonaInventory(state)){
   return homeCard('inventory','data-inventory-entry="cards"','inventory',esc(i18nT('Stok Kartları')))+
    homeCard('categories','data-inventory-entry="categories"','overview',esc(i18nT('Kategori Yönetimi')));
  }
  if(home&&mirror&&id==='mailboxes'&&!shortcuts.mailboxes)return homeCard(id,'disabled title="'+esc(i18nT('Mağaza e-postası tanımlı değil'))+'"','inbox',esc(i18nT('Maillerim')));
  if(home&&mirror&&id==='shopify'&&!featureShopify)return homeCard(id,'disabled data-home-featured title="'+esc(i18nT('Shopify bağlantısı etkin değil'))+'"','store','Shopify');
  const feature=id==='shopify'?' data-home-featured':'';
  const shortcut=Object.hasOwn(shortcuts,id)?shortcuts[id]:null;
  const slotData=slot?`data-menu-row="${slot.row}" data-menu-row-span="${slot.rowSpan}" data-menu-column="${slot.column}" data-menu-span="${slot.span}"`:'';
  if(home&&shortcut)return homeCard(id,'data-workspace-shortcut-toggle aria-expanded="false" aria-controls="workspace-shortcuts-'+id+'"',shortcut.icon,esc(i18nT(shortcut.label)));
  if(shortcut)return i18nHtml`<button type="button" class="workspace-menu-link workspace-shortcut-toggle" ${slotData} ${centered?'data-menu-centered':''} data-workspace-shortcut-toggle aria-expanded="false" aria-controls="workspace-shortcuts-${id}"><span class="workspace-menu-icon">${icon(shortcut.icon)}</span><span class="menu-copy">${fixedCaption(i18nT(shortcut.label))}</span><svg class="workspace-shortcut-chevron" viewBox="0 0 20 20" aria-hidden="true"><path d="m5 8 5 5 5-5"/></svg></button>`;
  const pageIcon=id==='shopify'?'store':customerOverviewMenu[id]?.icon||financeReportPages[id]?.icon||(['cityProducts','stockCards'].includes(id)?'inventory':id);
  const disabled=admin&&!adminWorkspaceMenuAvailable(state,id);
  const active=state.view===id&&!disabled;
  const label=mirror&&id==='shipments'&&state.data?.company?.fulfillment!=='own'?i18nT('Kargo Fişleri'):isFixedLogisticsMenuLabel(id)?workspaceMenuLabelText(state,id):i18nT(workspaceMenuDefaultLabel(id));
  const count=id==='returns'&&!disabled&&!liveBadges?pendingCount(state.data?.marketplaceRequestsPending):0;
  const questions=id==='inbox'&&!disabled&&!liveBadges?pendingCount(state.data?.marketplaceQuestionsPending):0;
  const badge=id==='inbox'
   ?i18nHtml`<span data-question-count ${questions?'':'hidden'} aria-label="${esc(questionCountLabel(questions))}">${questions?questions.toLocaleString(currentLocale()):''}</span>`
   :id==='returns'?i18nHtml`<span data-request-count ${count?'':'hidden'} aria-label="${esc(i18nText`${count} bekleyen talep`)}">${count||''}</span>`:'';
  if(home)return homeCard(id,'data-nav="'+id+'"'+(disabled?' disabled':'')+feature,pageIcon,admin||mirror?fixedCaption(label):workspaceMenuLabelMarkup(state,id,label),badge);
  return i18nHtml`<button type="button" data-nav="${id}" ${slotData} ${centered?'data-menu-centered':''} class="workspace-menu-link${active?' active':''}" ${active?'aria-current="page"':''} ${disabled?'disabled':''} ${count?'data-request-pending="true"':''}><span class="workspace-menu-icon">${icon(pageIcon)}</span><span class="menu-copy">${admin?fixedCaption(label):workspaceMenuLabelMarkup(state,id,label)}<small>${esc(i18nT(menuDescriptions[id]||''))}</small></span>${badge}</button>`;
 };
 const groups=(admin?fixedAdminWorkspaceGroups:customerWorkspaceGroups).map(group=>{
  const groupEntries=group.pages.filter(id=>!priority?.includes(id)&&(!mirror||!['deliveries','cityProducts'].includes(id))&&(!home||id!=='shopify')&&visible(id));
  if(group.id==='operations'){
   groupEntries.push(...Object.keys(shortcuts).filter(id=>!home||id!=='marketplaces'));
   if(home&&mirror&&!shortcuts.mailboxes)groupEntries.push('mailboxes');
   if(featureShopify||(home&&mirror))groupEntries.push('shopify');
   if(home&&admin&&!state.demo&&sameStore&&groupEntries.includes('cityProducts')){
    const order=['shipments','deliveries','stockCards','returns','cityProducts'];
    if(groupEntries.length===order.length&&order.every(id=>groupEntries.includes(id)))groupEntries.sort((a,b)=>order.indexOf(a)-order.indexOf(b));
   }
  }
  if(!groupEntries.length)return '';
  if(home){
   const title=admin||mirror?fixedCaption(i18nT(group.label)):workspaceMenuLabelMarkup(state,'group.'+group.id,i18nT(group.label));
   return homeGroup(group.id,title,groupEntries.map(entry=>button(entry,null,false)));
  }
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
 });
 if(home){
  const showDaily=sameStore&&!state.demo&&(admin?!workspaceMenuHidden(state,'orders')&&adminWorkspaceMenuAvailable(state,'orders'):Object.hasOwn(visiblePages,'orders'));
  return homeDirectory(state,groups,shortcuts,operationShortcutPanels,showDaily,priority?.map(id=>button(id,null,false)),sameStore&&!state.demo);
 }
 return i18nHtml`<nav class="workspace-top-navigation workspace-directory" data-menu-weighted data-fixed-workspace-layout ${admin?'data-admin-fixed-menu data-menu-label-snapshot':''} id="workspace-directory" aria-label="Ana menü">${hasCompany?'<div class="workspace-menu-customer"></div>':''}<div class="workspace-directory-grid">${groups.join('')}</div>${operationShortcutPanels(shortcuts)}</nav>`;
}


export function refreshWorkspaceShortcuts(app){mountedNavigation.get(app)?.refresh();}

export function resumeHomeCategory(app,categoryId){
 return mountedNavigation.get(app)?.resumeCategory(categoryId);
}
// Keep the same controls mounted when navigating between full-page sections.
export function mountWorkspaceNavigation(app,names,state,{reuseStructure=false,navigate}={}){
 mountFeatureVisits(state);
 const existing=mountedNavigation.get(app);
 if(existing?.holder.isConnected){
  existing.refresh(!reuseStructure,names);
  return existing.refresh;
 }
 navigationBinding?.abort();navigationBinding=new AbortController();
 if(!['admin','client'].includes(state.user?.role))return ()=>{};
 app.querySelector('.sidebar')?.remove();
 const workspace=app.querySelector('.workspace');
 workspace.classList.add('workspace-top-layout','workspace-top-layout--'+state.user.role);
 const topbar=workspace.querySelector('.topbar');
 const header=document.createElement('div');
 header.className='workspace-navigation-header';
 header.dataset.homeHub='';
 const holder=document.createElement('nav');
 holder.id='workspace-directory';holder.className='home-directory';holder.setAttribute('aria-label',i18nT('Ana menü'));
 if(state.user.role==='admin'||usesStoreOverview(state))holder.dataset.menuLabelSnapshot='';
 topbar.before(header);header.append(topbar,holder);
 const {signal}=navigationBinding;
 const resumeCategory=mountHomePanel(header,topbar,state,signal,navigate);
 const refreshDaily=bindDailyOrders(holder,state,signal,navigate);
 bindOperationShortcutLinks(holder,signal);
 let previous='',currentNames=names;
 function refresh(rebuild=true,nextNames=currentNames){
  currentNames=nextNames;
  if(rebuild){
   // Badge refreshes keep focus, open shortcuts and the daily order list intact.
   const markup=workspaceNavigation(currentNames,state,false,true,{liveBadges:true});
   if(markup!==previous){
    holder.innerHTML=markup;
    bindOverviewSalesDistribution(holder);
    previous=markup;
   }
  }
  updateRequestMenu(holder,state.data?.marketplaceRequestsPending);
  updateQuestionMenu(holder,state.data?.marketplaceQuestionsPending);
  refreshDaily();
 }
 mountedNavigation.set(app,{holder,refresh,resumeCategory});
 refresh();
 // The company chooser may have scrolled to the selected store before mounting.
 if(!app.querySelector('[data-full-page-back]')){
  app.scrollTop=0;
  window.scrollTo({top:0,behavior:'instant'});
 }
 return refresh;
}
