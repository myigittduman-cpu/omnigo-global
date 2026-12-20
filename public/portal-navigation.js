import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {menuDescriptions} from './menu-descriptions.js';
import {esc,icon} from './ui.js';
import {orderedNavigation} from './navigation-order.js';
import {customerPageNames} from './customer-modules.js';
import {salesHomePage} from './sales-navigation.js';
import {workspaceMenuDefaultLabel,workspaceMenuLabelMarkup} from './workspace-menu-labels.js';
import {adminWorkspaceMenuAvailable} from './admin-hidden-menus.js';
import {isCustomPageView} from './custom-page-navigation.js';
export function portalNavigation(names,state,{mobile=false}={}){
 const visibleNames=customerPageNames(names,state);
 const admin=state.user.role==='admin',primary=admin?['overview','orders']:[salesHomePage(state),visibleNames.orders?'orders':'analytics','payments'];
 if(admin&&mobile){
  const buttons=primary.map(id=>{
   const enabled=adminWorkspaceMenuAvailable(state,id),selected=enabled&&state.view===id;
   return i18nHtml`<button type="button" data-nav="${id}" ${enabled?'':'disabled'} ${selected?'class="active" aria-current="page"':''}>${icon(id)}<span>${esc(i18nT(workspaceMenuDefaultLabel(id)))}</span></button>`;
  }).join('');
  return buttons+i18nHtml`<button type="button" data-more-menu class="${primary.includes(state.view)&&adminWorkspaceMenuAvailable(state,state.view)?'':'active'}" aria-controls="workspace-directory">${icon('more')}<span>Ana menü</span></button>`;
 }
 const entries=Object.entries(orderedNavigation(visibleNames,state.user)).filter(([id])=>!['inbox','shopify','orderMessages','customers'].includes(id)&&(!mobile||primary.includes(id)));
 const buttons=entries.map(([id,name])=>i18nHtml`<button data-nav="${id}" class="${state.view===id?'active':''}" ${state.view===id?'aria-current="page"':''}>${icon(['customers','storefront'].includes(id)?'store':['marketplaceStocks','stockCards'].includes(id)?'inventory':isCustomPageView(id)?'reports':id)}<span>${workspaceMenuLabelMarkup(state,id,i18nT(name))}${mobile?'':i18nHtml`<small class="menu-description">${i18nT(menuDescriptions[id])||''}</small>`}</span></button>`).join('');
 return buttons+(mobile?i18nHtml`<button type="button" data-more-menu class="${!primary.includes(state.view)?'active':''}" aria-controls="workspace-directory">${icon('more')}<span>Ana menü</span></button>`:'');
}
// Keep the existing shell binding; the mobile shortcut points to the inline menu.
export function openMoreMenu(){
 const menu=document.getElementById('workspace-directory');
 if(!menu)return;
 const shortcut=document.querySelector('.mobile-nav [data-more-menu]');
 if(shortcut){
  shortcut.parentElement.querySelector('.active')?.classList.remove('active');
  shortcut.classList.add('active');
 }
 menu.scrollIntoView({block:'start',behavior:'instant'});
 const mobileToggle=menu.querySelector('.workspace-directory-group:has([aria-current="page"]) [data-mobile-menu-toggle]')||menu.querySelector('[data-mobile-menu-toggle]');
 (mobileToggle?.getClientRects().length?mobileToggle:menu.querySelector('.workspace-menu-link'))?.focus({preventScroll:true});
}
