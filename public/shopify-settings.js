import {api} from './api.js';
import {shopifyPageVisible} from './customer-access.js';
import {canLeaveDialogDrafts} from './dialog-drafts.js';
import {html,t} from './i18n.js';
import {openMarketEditor} from './market-editor.js';
import {ensureMarketplaceAccess,finishAccessCover} from './marketplace-access.js';
import {esc,icon,toast} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {bindOperationShortcutLinks,shopifyAdminShortcut} from './workspace-operation-shortcuts.js';

export function shopifySettings(state){
 if(!shopifyPageVisible(state))return '';
 const url=shopifyAdminShortcut(state);
 const link=url?html`<a class="btn" data-shopify-admin-link href="${esc(url)}" target="_blank" rel="noopener noreferrer">${icon('arrow')}Mağaza panelini aç</a>`:'';
 const button=state.user.role==='admin'?html`<button class="btn" type="button" data-shopify-settings>${icon('connections')}Mağaza ayarları</button>`:'';
 return link+button;
}

export function bindShopifySettings(root,state,{current=()=>true,onSave=()=>{},signal}={}){
 if(!shopifyPageVisible(state))return;
 const link=root.querySelector('[data-shopify-admin-link]');
 if(link)bindOperationShortcutLinks(link,signal);
 const button=root.querySelector('[data-shopify-settings]');
 if(!button||state.user.role!=='admin')return;
 const token=workspaceToken(state);
 const company=state.companies?.find(entry=>Number(entry.id)===Number(token.company));
 const live=()=>!signal?.aborted&&button.isConnected&&sameWorkspace(state,token)&&state.user.role==='admin'&&shopifyPageVisible(state)&&current();
 button.addEventListener('click',async()=>{
  if(button.disabled||!live())return;
  button.disabled=true;
  try{
   if(!company)throw new Error(t('Mağaza seçin'));
   if(!await canLeaveDialogDrafts()||!live())return;
   if(!await ensureMarketplaceAccess(state,company)||!live())return;
   const query='?company='+Number(company.id);
   const data=await api('/management/marketplaces'+query,'GET',undefined,{signal});
   if(!live())return;
   const item=data.directConnections?.find(entry=>entry.provider==='shopify');
   if(!item)throw new Error(t('Bu mağaza için Shopify bağlantısı kullanılamıyor.'));
   let changed=false;
   const panel=await openMarketEditor({
    dialog:null,company,item,button,direct:true,current:live,
    onSaved:saved=>{Object.assign(item,saved);changed=true;},
    change:action=>api('/management/marketplaces/shopify'+query,'POST',{action,version:item.version})
   });
   panel.addEventListener('close',async()=>{
    if(!changed||!live())return;
    try{await onSave();}catch(error){if(live())toast(error.message);}
   },{once:true});
  }catch(error){if(live())toast(error.message);}
  finally{button.disabled=false;finishAccessCover();}
 },{signal});
}
