import {dialogScrollArea} from './dialog-view.js';
import {bindAssistantSettings} from './assistant-settings.js';
import {openManagementScreen} from './management-screen.js';
import {customerManagementCards} from './customer-page.js';
import {bindCustomerActions} from './customer-actions.js';
import {customerPermissions} from './customer-permissions.js';
import {managementHome,bindManagementHome} from './application-management.js';
import {bindUsernameSettings} from './account-username.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {api} from './api.js';
import {esc,toast,icon} from './ui.js';
import {applyPreferences,loadPreferences} from './user-preferences.js';
import {settingsSections,settingsCards,settingsContent} from './settings-view.js';
import {openSettingsAccountPage} from './settings-account-page.js';
import {bindPasswordChange} from './password-change.js';
import {bindSessionPreference} from './session-preferences.js';
import {createSettingsDraftGuard} from './settings-drafts.js';
import {bindSettingsActivity} from './settings-activity.js';
import {customerPageVisible} from './customer-access.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {bindTableSync,tableSyncPanel} from './settings-table-sync.js';
import {closeDialogThen} from './dialog-return.js';
import {workspaceMenuLabelText} from './workspace-menu-labels.js';
import {bindSystemHealth,systemHealthPanel} from './system-health.js';
import {bindGmailSettings,gmailSettingsPanel} from './gmail-settings.js';
import {gmailVisible} from './gmail-workspace.js';
function loadSettingsLayout(){
 for(const [href,key] of [['/settings-layout.css','settingsLayout'],['/system-health.css','systemHealth']]){
  if(document.querySelector(`link[data-${key.replace(/[A-Z]/g,char=>'-'+char.toLowerCase())}]`))continue;
  const link=document.createElement('link');link.rel='stylesheet';link.href=href;link.dataset[key]='';document.head.append(link);
 }
}
// Only mirror visible captions and logos. Do not copy buttons, grants or event handlers.
export function bindHomePreview(panel){
 const doc=panel.ownerDocument,preview=panel.querySelector('[data-home-preview]');
 if(!preview)return;
 const form=preview.closest('form');
 for(const group of doc.querySelectorAll('#workspace-directory .home-group:not([hidden])')){
  const section=doc.createElement('section'),heading=doc.createElement('strong');
  heading.textContent=group.querySelector('h2')?.textContent.trim()||'';
  section.append(heading);
  for(const item of group.querySelectorAll(':is(.home-card,.home-stock,[data-home-market]):not([hidden]):not(:disabled)')){
   const tile=doc.createElement('span'),market=item.dataset.homeMarket;
   const logo=market&&item.querySelector('.marketplace-mark');
   if(logo){
    tile.append(logo.cloneNode(true));
    tile.querySelector('img').alt=market;
   }else tile.textContent=market||(item.querySelector('.home-caption')||item).textContent.trim();
   if(item.dataset.homeStock==='status')tile.className='preview-status';
   if(market)tile.className='preview-market';
   section.append(tile);
  }
  if(section.childElementCount>1)preview.append(section);
 }
 if(preview.childElementCount===1)return;
 const update=()=>{
  preview.dataset.menuStyle=form.elements.menuStyle.value;
  preview.dataset.previewTheme=form.elements.theme.value;
 };
 update();
 preview.hidden=false;
 form.addEventListener('change',update);
}
export function bindSettings(root,state,options={}){
 const button=root.querySelector('[data-open-settings]');if(button)button.onclick=()=>openSettings(state,options);
}
function assistantPanel(user,company){
 const admin=user.role==='admin';
 const heading=(symbol,title,status,reply=false)=>i18nHtml`<header>
  <span class="assistant-settings-icon">${icon(symbol)}</span><h3>${i18nT(title)}</h3>
  <span class="assistant-settings-status" ${reply?'data-reply-status':''}>${i18nT(status)}</span>
 </header>`;
 return i18nHtml`<div class="assistant-settings-grid">
  <section class="assistant-settings-card">
   ${heading('inbox','Yanıt önerileri','Kapalı',true)}
   <p>Omnigo, yanıt verme yetkiniz olan pazaryeri soruları için taslak hazırlar. Göndermeden önce metni düzenleyebilirsiniz.</p>
   <label class="assistant-settings-toggle"><input type="checkbox" data-reply-enabled><span>Bu mağazada yerel yanıt önerilerini kullan</span></label>
   <small>${esc(company?.name||'')} · Tercihiniz bu cihazda hesabınıza kaydedilir.</small>
  </section>
  <section class="assistant-settings-card">
   ${heading('store','Omnigo AI sohbeti',admin?'Firma seçimi':'Mağazanız')}
   ${admin?i18nHtml`<p>Sohbeti açınca bir firma seçin. Başka bir firmaya geçmek için sorunuzda adını yazın.</p>
    <small>Sohbette firma değiştirmeniz portalda seçili mağazayı değiştirmez.</small>`:i18nHtml`<p>Satışlar, stoklar ve beklenen ödemeler hakkında soru sorabilirsiniz.</p>
    <small>Yanıtlar mağazanızda görme yetkiniz olan verilerle sınırlıdır.</small>`}
  </section>
  <section class="assistant-settings-card">
   ${heading('analytics','Fiyat ve ürün önerileri','İnceleme')}
   <p>Ürün eşleştirmelerini ve önerilen satış fiyatlarını inceleyebilirsiniz. Öneriler pazaryerlerine otomatik gönderilmez.</p>
   <small>Otomatik fiyat değişikliği kapalı.</small>
  </section>
  <section class="assistant-settings-card">
   ${heading('connections','Veri aktarımı','Otomasyon')}
   <p>Bağlı pazaryerlerinden gelen veriler aktarım görevleriyle güncellenir. Yanıt önerilerini kapatmak bu görevleri durdurmaz.</p>
   <small>${user.role==='admin'?i18nT('Aktarım görevlerini Bakım ve Sistem Sağlığı bölümünden izleyebilirsiniz.'):i18nT('Sonuçlar mağazanızın bağlantılarına ve erişim izinlerinize bağlıdır.')}</small>
  </section>
 </div>`;
}
export async function openSettings(state,options={}){
 loadSettingsLayout();
 const {onPasswordChanged,beforeLanguageChange,onLanguageChanged,onSessionEnded,initialSection=null,initialScroll=0,initialCard=null}=options;
 const user=state.user,drafts=createSettingsDraftGuard(),workspace=workspaceToken(state);let saved;
 const activeCompany=(state.companies??[]).find(item=>Number(item.id)===Number(workspace.company));
 const company=customerPageVisible(state,'shipments')?activeCompany:null;
 const storeManagement=user.role==='admin'&&Boolean(activeCompany);
 const sections=user.role==='admin'?{...settingsSections,...(activeCompany?{transfers:['Veri Aktarımı','Seçili mağazanın canlı tabloları'],notificationRules:['Bildirim Kuralları','Omnigo yöneticileri ve mağaza kullanıcılarının bildirim alıcıları']}:{}),...(gmailVisible(state)?{mail:['Mail Hesapları','Posta kutusu ekleme ve Google bağlantıları']}:{}),health:['Bakım ve Sistem Sağlığı','Yedekler, aktarım görevleri ve kapasite']}:settingsSections;
 const dialog=openManagementScreen({},i18nT('Ayarlar'),i18nHtml`<p role="status">Ayarlar yükleniyor…</p>`,{className:'settings-dialog',draftGuard:drafts,loading:true}),body=dialog.querySelector('.dialog-body');
 const scrollArea=dialogScrollArea(dialog);
 const active=()=>dialog.open&&body.isConnected&&state.user===user&&sameWorkspace(state,workspace);
 try{saved=user.preferences||await loadPreferences(user);}catch(error){if(active())body.innerHTML=i18nHtml`<p class="form-error" role="alert">${esc(error.message)}</p>`;return;}
 if(!active())return;
 const categories=user.role==='admin'&&saved.canManageApplication===true?{...sections,management:['Uygulama Yönetimi','Ortak düzen ve ayarların kapsamı'],history:['Değişiklik geçmişi','Yönetim ve hesap hareketleri']}: { ...sections };
 if(Number(state.company)>0&&!state.demo)categories.assistant=['Yapay zekâ ve otomasyon','Bu cihazdaki yanıt önerileri ve işlem kuralları'];
 let section=Object.hasOwn(categories,initialSection)?initialSection:null;
 let detail=null,switching=false,passwordObserver,stopTableSync,stopHealth;
 // Home bypasses the detail's regular Back event. Never submit a security form on exit.
 const leaveSettings=drafts.canLeave.bind(drafts);
 drafts.canLeave=async options=>{
  if(options?.home&&(switching||(detail&&!await detail.canLeave())))return false;
  return leaveSettings(options);
 };
 const heading=i18nHtml`${esc(user.operatorName||user.name)} için kişisel ayarlar`;
 const title=dialog.querySelector('#dialogTitle');
 const sectionTitle=id=>i18nT(categories[id][0],id==='account'?'account':undefined);
 body.innerHTML=i18nHtml`<div class="settings-overview">${storeManagement?i18nHtml`<section class="settings-store-management" aria-labelledby="settingsStoreManagement"><h3 class="settings-section-heading" id="settingsStoreManagement" tabindex="-1">Mağaza Yönetimi</h3>${customerManagementCards()}</section>`:''}<section aria-labelledby="settingsPersonalHeading"><h3 class="settings-section-heading" id="settingsPersonalHeading">${heading}</h3>${settingsCards(categories)}</section></div><section class="settings-content" hidden></section>`;
 const overview=body.querySelector('.settings-overview');
 const stores=overview.querySelector('.settings-store-management');
 const panel=body.querySelector('.settings-content');
 let overviewScroll=initialScroll,openedCard=null;
 const focusStoreManagement=()=>stores?.querySelector('h3')?.focus();
 if(stores){
  bindCustomerActions(stores,state,{...options.customerActions,screen:{onReturn:()=>sameWorkspace(state,workspace)&&openSettings(state,{...options,initialSection:null,initialScroll:overviewScroll,initialCard:openedCard})}});
  stores.addEventListener('click',event=>{
   const card=event.target.closest('.customer-action');
   if(card){overviewScroll=scrollArea.scrollTop;openedCard=card.id;}
  },true);
 }
 const savePreferences=async(preferences,message)=>{
  const error=body.querySelector('[data-settings-error]'),status=body.querySelector('[data-settings-status]');
  error.textContent='';status.textContent='';
  try{const result=await api('/account/preferences','PUT',{version:saved.version,preferences});if(!active())return false;saved=result;user.preferences=result;applyPreferences(result.preferences);status.textContent=message;return true;}
  catch(failure){if(active())error.textContent=failure.message;return false;}
 };
 const paint=()=>{
  passwordObserver?.disconnect();
  stopTableSync?.();
  stopHealth?.();
  overview.hidden=Boolean(section);
  panel.hidden=!section;
  title.textContent=section?sectionTitle(section):i18nT('Ayarlar');
  if(!section){panel.replaceChildren();panel.removeAttribute('aria-label');return;}
  const transfers=section==='transfers'&&user.role==='admin'&&activeCompany;
  const management=section==='management'&&saved.canManageApplication===true&&user.role==='admin';
  const content=section==='assistant'?assistantPanel(user,activeCompany):section==='mail'&&gmailVisible(state)?gmailSettingsPanel():section==='health'&&user.role==='admin'?systemHealthPanel():management?managementHome(activeCompany):transfers?tableSyncPanel(activeCompany):settingsContent(section,user,saved.preferences,company,workspaceMenuLabelText(state,'shipments'),saved.canManageApplication===true);
  panel.setAttribute('aria-label',sectionTitle(section));
  panel.innerHTML=i18nHtml`${content}<p class="form-error" data-settings-error role="alert"></p><p data-settings-status role="status"></p>`;
  if(section==='assistant')bindAssistantSettings(panel,state,()=>active()&&section==='assistant');
  if(section==='theme')bindHomePreview(panel);
  if(section==='mail'&&gmailVisible(state))void bindGmailSettings(panel,{company:activeCompany,drafts,current:()=>active()&&section==='mail'});
  if(section==='health'&&user.role==='admin')stopHealth=bindSystemHealth(panel,()=>active()&&section==='health',{
   openConnections:()=>closeDialogThen(dialog,()=>sameWorkspace(state,workspace)&&options.onNavigatePage?.('connections')),
  });
  if(management)bindManagementHome(panel,{
   activeCompany,
   drafts,
   current:()=>active()&&section==='management',
   openCustomers:async()=>{if(active()&&await drafts.canLeave()&&active()){section=null;paint();focusStoreManagement();}}
  });
  if(transfers){
   const transferOpen=()=>active()&&section==='transfers';
   stopTableSync=bindTableSync(panel,activeCompany,transferOpen,table=>workspaceMenuLabelText(state,table.key,table.label));
  }
  if(section==='history'||section==='sessions')bindSettingsActivity(body.querySelector('[data-settings-activity]'),state,{current:active});
  const layoutForm=body.querySelector('[data-settings-shipment-layout]');
  if(layoutForm)drafts.track(layoutForm,{label:i18nT('Tablo düzeni'),save:async values=>{
   const table=document.querySelector('[data-shipments]');
   const error=body.querySelector('[data-settings-error]');
   if(!sameWorkspace(state,workspace)){error.textContent=i18nT('Mağaza değişti. Ayarları yeniden açın.');return false;}
   if(table?.shipmentLayoutBusy?.()){error.textContent=i18nT('Önce düzenleme işlemlerini kaydedin veya düzenleme modundan çıkın.');return false;}
   const shipmentLayouts={...saved.preferences.shipmentLayouts,[company.id]:values.shipmentLayout};
   const applied=await savePreferences({...saved.preferences,shipmentLayouts},i18nT('Tablo düzeni kaydedildi.'));
   if(applied)table?.shipmentLayoutChanged?.();
   return applied;
  }});
  const languageForm=body.querySelector('[data-language]');
  const themeForm=body.querySelector('[data-theme-preference]');
  if(themeForm)drafts.track(themeForm,{label:i18nT('Tema'),save:values=>
   savePreferences({...saved.preferences,theme:values.theme,menuStyle:values.menuStyle},i18nT('Tema ve ana ekran görünümü kaydedildi.'))
  });
  if(languageForm)drafts.track(languageForm,{label:i18nT('Dil'),save:async values=>{
   if(await beforeLanguageChange?.()===false||!active())return false;
   if(!await savePreferences({...saved.preferences,language:values.language},''))return false;
   dialog.close();await onLanguageChanged?.();toast(i18nT('Dil tercihiniz kaydedildi.'));return true;
  }});
  if(section==='account'){
   bindUsernameSettings(body,user,{drafts,active});
   const passwordArea=body.querySelector('[data-password-area]');
   bindPasswordChange(passwordArea,async()=>{dialog.close();await onPasswordChanged?.();toast(i18nT('Şifreniz değişti. Yeni şifrenizle giriş yapın.'));});
   const trackPassword=()=>passwordArea.querySelectorAll('form').forEach(form=>drafts.track(form,{label:i18nT('Şifre değiştir'),manageButton:false}));
   trackPassword();passwordObserver=new MutationObserver(trackPassword);passwordObserver.observe(passwordArea,{childList:true,subtree:true});
   bindSessionPreference(body.querySelector('[data-session-preference]'),{active,drafts,beforeSignOut:beforeLanguageChange,onSignedOut:async()=>{dialog.close();await onSessionEnded?.();}});
  }
 };
 let returnCard=null;
 const back=event=>{
  if(!active()||!section||detail)return;
  if(options.fromHomeProfile&&section==='account')return;
  event.preventDefault();
  section=null;paint();scrollArea.scrollTop=overviewScroll;
  returnCard?.focus({preventScroll:true});
 };
 dialog.addEventListener('omnigo-dialog-dismiss',back);
 body.addEventListener('click',async event=>{
  const tab=event.target.closest('[data-settings-section]');
  const link=event.target.closest('a.settings-account-link');
  if(!tab&&!link)return;
  if(link)event.preventDefault();
  if(switching||!active())return;
  switching=true;
  try{
   if(detail&&(!await detail.close()||!active()))return;
   const resetDrafts=drafts.hasOtherChanges(null);
   if(!await drafts.canLeave()||!active())return;
   if(tab){
    overviewScroll=scrollArea.scrollTop;returnCard=tab;
    if(tab.dataset.settingsSection==='notificationRules'&&user.role==='admin'&&activeCompany){
     closeDialogThen(dialog,()=>sameWorkspace(state,workspace)&&customerPermissions(state,options.customerActions?.onSave,{companyId:activeCompany.id,initialTab:'notifications',screen:{onReturn:()=>openSettings(state,{...options,initialScroll:overviewScroll})}}));
     return;
    }
    section=tab.dataset.settingsSection;paint();scrollArea.scrollTop=0;
    title.tabIndex=-1;title.focus({preventScroll:true});return;
   }
   const scroll=scrollArea.scrollTop,panelScroll=panel.scrollTop,href=link.href;
   if(resetDrafts)paint();
   detail=openSettingsAccountPage(href,state,{host:dialog,panel,isCurrent:active,onClose:()=>{
    detail=null;
    if(!active())return;
    if(section==='management')paint();
    const restored=Array.from(panel.querySelectorAll('a.settings-account-link')).find(item=>item.href===href);
    restored?.focus({preventScroll:true});scrollArea.scrollTop=scroll;panel.scrollTop=panelScroll;
   }});
   if(detail){scrollArea.scrollTop=0;panel.scrollTop=0;}
  }finally{switching=false;}
 });
 const cleanup=()=>{dialog.removeEventListener('omnigo-dialog-dismiss',back);dialog.removeEventListener('close',cleanup);dialog.removeEventListener('omnigo-dialog-navigation',cleanup);passwordObserver?.disconnect();stopTableSync?.();stopHealth?.();};
 dialog.addEventListener('close',cleanup,{once:true});
 dialog.addEventListener('omnigo-dialog-navigation',cleanup,{once:true});
 paint();scrollArea.scrollTop=initialScroll;
 if(initialSection==='storeManagement')focusStoreManagement();
 if(initialCard)document.getElementById(initialCard)?.focus({preventScroll:true});
 requestAnimationFrame(()=>{if(active())document.dispatchEvent(new Event('omnigo-dialog-ready'));});
}
