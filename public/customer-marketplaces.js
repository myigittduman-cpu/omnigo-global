import {dialogScrollArea} from './dialog-view.js';
import {openManagementScreen} from './management-screen.js';
import {showFeedback} from './save-feedback.js';
import {fitMarketplacePages} from './marketplace-pages.js';
import {t as i18nT} from './i18n.js';
import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {toast} from './ui.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {openMarketEditor,openMarketplaceStoreName} from './market-editor.js';
import {canLeaveDialogDrafts} from './dialog-drafts.js';
import {managementCompanySelector,bindManagementCompany} from './customer-management-selector.js';

import {marketplaceSettingsView} from './customer-marketplace-view.js';
import {openCatalogNotices} from './catalog-notices.js';
import {ensureMarketplaceAccess,finishAccessCover} from './marketplace-access.js';

export {marketplaceSettingsView};
const selectionHint='Pazaryerleri ve API bilgileri yalnız seçtiğiniz müşteriye aittir. Değişiklikler Kaydet ve onaydan sonra uygulanır.';

export async function customerMarketplaces(state,onSave,companyId=null,screen=null){
 if(state.user?.role!=='admin')return;
 const token=workspaceToken(state),inWorkspace=()=>sameWorkspace(state,token);
 try{
  if(companyId===null){
   const chooser=openManagementScreen(screen,i18nT('Pazaryeri ayarları'),managementCompanySelector(state.companies,'',selectionHint),{className:'customer-settings-dialog management-company-chooser'});
   const selectedScreen=screen?{...screen,onReturn:()=>inWorkspace()&&customerMarketplaces(state,onSave,null,screen)}:screen;
   bindManagementCompany(chooser,state.companies,null,{current:inWorkspace,onSelect:id=>customerMarketplaces(state,onSave,id,selectedScreen)});
   return;
  }
  const company=state.companies.find(c=>Number(c.id)===Number(companyId));
  if(!company)throw new Error(i18nT('Mağaza seçin'));
  companyId=Number(company.id);
  if(!await ensureMarketplaceAccess(state,company)||!inWorkspace())return;
  const endpoint='/management/marketplaces?company='+companyId;
  let data=await api(endpoint),changed=false,busy=false,transition=false;
  let closeRefresh=Promise.resolve();
  if(!sameWorkspace(state,token))return;
  const dialog=openManagementScreen(screen,company.name+i18nT(' · Pazaryeri ayarları'),'',{className:'customer-settings-dialog marketplace-settings-dialog'}),body=dialog.querySelector('.dialog-body');
  const current=()=>dialog.open&&dialog.querySelector('.dialog-body')===body&&sameWorkspace(state,token);
  const paint=()=>{
   body.innerHTML=managementCompanySelector(state.companies,companyId,selectionHint)+marketplaceSettingsView(data.items,data.directConnections);
   bindManagementCompany(dialog,state.companies,companyId,{current:()=>inWorkspace()&&!busy,onSelect:async id=>{
    transition=true;await closeRefresh;if(changed){await onSave();changed=false;}
    if(inWorkspace())await customerMarketplaces(state,onSave,id,screen);
   }});
   const fit=fitMarketplacePages(body);
   const refresh=async()=>{
    const fresh=await api(endpoint);
    if(current()){
     const area=dialogScrollArea(dialog),scroll=area.scrollTop;
     data=fresh;paint();area.scrollTop=scroll;
    }
   };
   const bindCard=card=>{
    const provider=card.dataset.marketplace;
    const ordinary=data.items.find(entry=>entry.provider===provider);
    const item=ordinary??data.directConnections.find(entry=>entry.provider===provider);
    const url='/management/marketplaces/'+provider+'?company='+companyId;
    const addButton=card.querySelector('[data-marketplace-add]');
    const settingsButton=card.querySelector('[data-marketplace-configure]');
    const apiButton=card.querySelector('[data-marketplace-api]');
    const visibility=card.querySelector('[data-marketplace-visibility]');
    const mayOpen=async()=>!busy&&await canLeaveDialogDrafts()&&current()&&card.isConnected;
    const notices=card.querySelector('[data-catalog-notice]');
    if(notices)notices.onclick=async()=>{if(await mayOpen())openCatalogNotices(notices,dialog);};
    const update=updated=>{
     Object.assign(item,updated);
     addButton.disabled=item.selected;
     addButton.setAttribute('aria-label',i18nT(item.selected?'Mağaza eklendi':'Mağazayı Ekle'));
     addButton.querySelector('[data-marketplace-check]').hidden=!item.selected;
     settingsButton.disabled=!item.selected;
     apiButton.disabled=!item.selected;
     visibility.disabled=!item.selected;
     visibility.setAttribute('aria-pressed',String(item.selected&&!item.hidden));
     visibility.textContent=i18nT(!item.selected?'Henüz eklenmedi':item.hidden?'Kartı göster':'Kartı gizle');
     card.querySelector('[data-marketplace-credentials]').textContent=i18nT(item.configured?'API bilgileri kayıtlı.':'API bilgileri bekleniyor.');
     fit();
    };
    const storeName=(button,action)=>openMarketplaceStoreName({dialog,item,company,current,button,action,save:async name=>{
     busy=true;
     try{
      const saved=await api(url,'POST',{action,storeName:name,version:item.version});
      if(ordinary)changed=true;
      const updated=ordinary?{selected:true,hidden:false,storeName:name,version:item.version+1}:saved;
      return ()=>{update(updated);settingsButton.focus();};
     }finally{busy=false;}
    }});
    const openStoreEditor=(initialStep,button)=>openMarketEditor({dialog,item,company,current,initialStep,button,direct:!ordinary,onSaved:update,
     change:async action=>{
      const result=action?await api(url,'POST',{action,version:item.version}):null;
      if(ordinary)changed=true;
      return result;
     },refresh
    });
    visibility.onclick=async()=>{
     if(!item.selected||!await mayOpen())return;
     const hidden=!item.hidden,action=hidden?'hide':'show';
     busy=true;visibility.disabled=true;
     try{
      const prompt=i18nT(hidden?'Pazaryeri kartı gizlensin mi?':'Pazaryeri kartı gösterilsin mi?');
      if(!await confirmAction(item.name+' · '+prompt,{approveLabel:i18nT(hidden?'Kartı gizle':'Kartı göster'),scope:company.name})||!current())return;
      const saved=await api(url,'POST',{action,version:item.version},{confirmed:true});
      if(!current())return;
      changed=true;
      update(ordinary?{hidden,version:item.version+1}:saved);
      showFeedback(i18nT(hidden?'Kart gizlendi.':'Kart gösteriliyor.'),{kind:'success'});
     }catch(error){if(current())toast(error.message);}
     finally{busy=false;if(current()&&card.isConnected)visibility.disabled=!item.selected;}
    };
    addButton.onclick=async()=>{if(!item.selected&&await mayOpen())storeName(addButton,'add');};
    settingsButton.onclick=async()=>{
     if(!item.selected||!await mayOpen())return;
     await openStoreEditor(0,settingsButton);
    };
    apiButton.onclick=async()=>{
     if(!item.selected||!await mayOpen())return;
     await openStoreEditor(1,apiButton);
    };
   };
   for(const card of body.querySelectorAll('[data-marketplace]'))bindCard(card);
  };
  dialog.addEventListener('close',()=>{if(!transition&&changed&&inWorkspace())closeRefresh=Promise.resolve(onSave()).catch(error=>toast(error.message));},{once:true});paint();
 }catch(error){if(sameWorkspace(state,token))toast(error.message);}finally{finishAccessCover();}
}
