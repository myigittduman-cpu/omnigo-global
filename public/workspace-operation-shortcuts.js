import {esc,icon,toast} from './ui.js';
import {html,t} from './i18n.js';
import {copyTableText} from './table-copy-button.js';
import {marketplaceLogo} from './marketplace-branding.js';

const webmail='https://www1.mailmatik.com/Mondo/lang/sys/login.aspx';
const shortcutsFor=state=>['admin','client'].includes(state.user?.role)&&!state.demo?state.data?.operationShortcuts:null;
const isShopify=entry=>entry.name?.trim().toLowerCase()==='shopify';

export function shopifyAdminShortcut(state){
 const url=shortcutsFor(state)?.marketplaces?.find(isShopify)?.url;
 return typeof url==='string'&&/^https:\/\/[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.myshopify\.com\/admin$/.test(url)?url:null;
}

export function workspaceOperationShortcuts(state){
 const data=shortcutsFor(state);
 if(!data)return {};
 const menus={};
 if(data.mailboxes.length)menus.mailboxes={label:'Maillerim',icon:'inbox',links:data.mailboxes.map(address=>({label:address,url:webmail,mailbox:true}))};
 menus.marketplaces={label:'Pazaryerlerim',icon:'store',links:data.marketplaces.filter(entry=>!isShopify(entry)).map(entry=>({label:entry.name,url:entry.url,brand:true}))};
 return menus;
}

export function operationShortcutPanels(menus){
 return Object.entries(menus).map(([id,menu])=>{
  const items=menu.links.map(link=>html`<a class="workspace-shortcut-link" href="${esc(link.url)}" target="_blank" rel="noopener noreferrer" ${link.mailbox?html`data-shortcut-mailbox="${esc(link.label)}"`:''}><span class="workspace-shortcut-brand" aria-hidden="true">${link.brand?marketplaceLogo(link.label,''):icon('inbox')}</span><span class="workspace-shortcut-label">${esc(link.label)}</span><span class="workspace-shortcut-arrow" aria-hidden="true">${icon('arrow')}</span></a>`).join('');
  return html`<div id="workspace-shortcuts-${id}" class="document-download-options workspace-shortcut-options" role="group" aria-label="${t(menu.label)}" popover="manual" hidden>${items||html`<p>Bağlı pazaryeri bulunamadı.</p>`}</div>`;
 }).join('');
}

export function bindOperationShortcutLinks(holder,signal){
 holder.addEventListener('click',event=>{
  const link=event.target.closest('a.workspace-shortcut-link, a[data-shopify-admin-link]');
  if(!link||event.defaultPrevented)return;
  const desktop=holder.ownerDocument.defaultView;
  if(desktop.__OMNIGO_DESKTOP__){
   event.preventDefault();
   const openLogin=desktop.__OMNIGO_OPEN_WORKSPACE_LOGIN__;
   if(!openLogin){
    toast(t('Giriş bağlantılarını açmak için Windows uygulamasını güncelleyin.'));
    return;
   }
   void openLogin(link.href).catch(()=>toast(t('Giriş ekranı tarayıcıda açılamadı. Yeniden deneyin.')));
  }
  if(link.dataset.shortcutMailbox){
   void copyTableText(link.dataset.shortcutMailbox).catch(()=>{});
  }
 },{signal});
}
