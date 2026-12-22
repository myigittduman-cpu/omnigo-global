import {workspaceMenuLabelMarkup,workspaceMenuLabelText} from './workspace-menu-labels.js';
import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {html,t,text} from './i18n.js';
import {applyPermissionChoice} from './permission-grant-choice.js';
import {esc,openDialog} from './ui.js';
import {addDialogBack} from './dialog-return.js';
import {createSettingsDraftGuard} from './settings-drafts.js';
import {loadingState,contentError} from './content-state.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {permissionGroups,permissionGroupLabel,permissionPageEntries,permissionHelp} from './customer-permissions-view.js';

const endpoint='/management/role-defaults';

function rolePage(page,definition,grants,role,state,actions){
 const available=role!=='accounting_logistics'||page!=='support';
 const rights=grants[page]??{};
 const pageLabel=workspaceMenuLabelText(state,page,t(definition.label));
 const options=definition.actions.filter(action=>action!=='view');
 return html`<section>
  <div class="role-permission-row"><label><input type="checkbox" name="${esc(page+'.view')}"
   data-role-default-page="${esc(page)}" data-role-default-action="view"
   ${rights.view&&available?'checked':''} ${available?'':'disabled'}>
   <span>${state?workspaceMenuLabelMarkup(state,page,t(definition.label)):esc(pageLabel)}</span></label>
  </div>
  ${available&&options.length?html`<section class="permission-actions"><h6>İşlem izinleri</h6><div>${options.map(action=>html`
   <label><input type="checkbox" name="${esc(page+'.'+action)}" data-role-default-page="${esc(page)}" data-role-default-action="${esc(action)}"
    ${rights[action]?'checked':''} ${rights.view?'':'disabled'}><span>${esc(t(actions?.[action]||action))}
    <small class="permission-help">${esc(t(permissionHelp[action]||''))}</small></span></label>`).join('')}</div></section>`:''}
  ${available?'':html`<small>Bu rol için destek taleplerine erişim kapalı.</small>`}
 </section>`;
}

function roleForm(result,role,state){
 const {roles,permissionsCatalog}=result;
 const catalog=Object.fromEntries(permissionPageEntries(permissionsCatalog));
 const sections=permissionGroups(Object.keys(catalog));
 return html`<form data-role-defaults-form>
  <p class="settings-note" data-role-source hidden></p>
  <div class="settings-account-grid">${sections.map(group=>html`<fieldset class="settings-account-card permission-card"><legend>${permissionGroupLabel(group,state)}</legend>
    ${group.pages.map(page=>rolePage(page,catalog[page],roles[role].grants,role,state,result.actions)).join('')}
   </fieldset>`).join('')}</div>
  <p class="form-error" role="alert"></p><p class="settings-note" role="status"></p>
  <div class="settings-actions"><button type="submit" class="btn primary" disabled>Varsayılan olarak ayarla</button></div>
 </form>`;
}

export function roleDefaultsView(result,{state}={}){
 const entries=Object.entries(result?.roles??{}),role=entries[0]?.[0];
 if(!role)return html`<p class="form-error" role="alert">Rol varsayılanları yüklenemedi.</p>`;
 return html`<section data-application-role-defaults>
  <p class="settings-note">Burada kaydettiğiniz rol izinleri tüm mağazalarda bundan sonra oluşturulan kullanıcılar için geçerlidir. Mevcut bir kullanıcıya uygulamak için o kullanıcının yetkilerinde Varsayılana dön seçeneğini kullanın ve kaydedin.</p>
  <label class="settings-field"><span>Mağaza rolü</span><select data-role-defaults-role>
   ${entries.map(([key,preset])=>html`<option value="${esc(key)}">${esc(preset.label)}</option>`).join('')}
  </select></label>
  <div data-role-defaults-editor>${roleForm(result,role,state)}</div>
 </section>`;
}

export function previewCancellationChoices(grants,source,catalog){
 const next=structuredClone(grants);
 for(const [page,definition] of permissionPageEntries(catalog)){
  const selected=source?.[page],target=next[page];
  if(!selected||!target||!definition.actions.includes('viewCancelledRecords'))continue;
  if(page==='returns'){
   applyPermissionChoice(next,page,'view',Boolean(selected.view));
   if(target.view&&definition.actions.includes('viewReturnedRecords'))target.viewReturnedRecords=Boolean(selected.viewReturnedRecords);
  }
  if(target.view)target.viewCancelledRecords=Boolean(selected.view&&selected.viewCancelledRecords);
 }
 return next;
}

export function bindRoleDefaults(root,result,{drafts,current,state,onUpdated,roleSource}){
 const panel=root?.matches('[data-application-role-defaults]')?root:root?.querySelector('[data-application-role-defaults]');
 if(!panel)return;
 const selector=panel.querySelector('[data-role-defaults-role]'),editor=panel.querySelector('[data-role-defaults-editor]');
 const active=()=>panel.isConnected&&current();
 let role=selector.value;
 if(roleSource&&Object.hasOwn(result.roles,roleSource.role)){
  role=selector.value=roleSource.role;
  editor.innerHTML=roleForm(result,role,state);
 }

 function bindForm(){
  const form=editor.querySelector('[data-role-defaults-form]'),preset=result.roles[role];
  const error=form.querySelector('[role=alert]'),status=form.querySelector('[role=status]');
  const controls=[...form.querySelectorAll('[data-role-default-action]')];
  let grants=structuredClone(preset.grants);
  const valid=()=>active()&&form.isConnected;
  function sync(){
   for(const control of controls){
    const {roleDefaultPage:page,roleDefaultAction:action}=control.dataset;
    if(action==='view'&&control.disabled)continue;
    control.checked=Boolean(grants[page]?.[action]);
    if(action!=='view')control.disabled=!grants[page]?.view;
   }
  }
  form.addEventListener('change',event=>{
   if(!event.target.matches('[data-role-default-action]'))return;
   const page=event.target.dataset.roleDefaultPage;
   const action=event.target.dataset.roleDefaultAction;
   grants[page]??={};
   if(action==='view'&&event.target.checked)grants[page]={...result.roles[role].grants[page],view:true};
   else applyPermissionChoice(grants,page,action,event.target.checked);
   sync();
   status.textContent='';error.textContent='';
  });
  async function persist(value){
   const saved=await api(endpoint,'PUT',{role,version:result.roles[role].version,grants:value},{confirmed:true});
   if(!valid())return null;
   Object.assign(result,saved);
   status.textContent=t('Rol varsayılanları kaydedildi.');
   onUpdated?.();
   return structuredClone(saved.roles[role].grants);
  }
  const draft=drafts.track(form,{label:preset.label,save:async()=>{
   if(!valid())return false;
   error.textContent='';status.textContent='';
   const approved=await confirmAction(text`${preset.label} rolü için yeni başlangıç izinlerini kaydetmek istiyor musunuz? Bu seçim yeni mağaza hesaplarında kullanılır.`,{
    heading:t('Rol varsayılanlarını kaydet'),approveLabel:t('Varsayılan olarak ayarla'),
   });
   if(!approved||!valid())return false;
   try{
    const saved=await persist(grants);
    if(!saved)return true;
    grants=saved;form.querySelector('[data-role-source]').hidden=true;
    sync();
    return true;
   }catch(failure){if(valid())error.textContent=failure.message;return false;}
  }});
  if(roleSource?.role===role){
   grants=previewCancellationChoices(grants,roleSource.grants,result.permissionsCatalog);
   sync();draft.refresh();
   if(draft.changed()){
    const notice=form.querySelector('[data-role-source]');
    notice.hidden=false;
    notice.textContent=text`${roleSource.name} için seçilen iptal ve talep izinleri bu taslağa aktarıldı. Kaydederseniz tüm mağazalarda bu rolle açılacak yeni hesaplara uygulanır.`;
   }
   roleSource=null;
  }
 }

 selector.onchange=async()=>{
  const next=selector.value;
  selector.value=role;
  if(next===role||!Object.hasOwn(result.roles,next)||!active())return;
  selector.disabled=true;
  try{
   if(!await drafts.canLeave()||!active())return;
   role=next;selector.value=role;editor.innerHTML=roleForm(result,role,state);bindForm();
  }finally{selector.disabled=false;}
 };
 bindForm();
}

export function mountPermissionRoleDefaults(content,state,{drafts,current,onUpdated,onReady,roleSource}){
 if(state.user?.role!=='admin'||!current())return;
 const active=()=>content.isConnected&&state.user?.role==='admin'&&current();
 async function load(){
  if(!active())return;
  content.innerHTML=loadingState('Rol varsayılanları yükleniyor…');
  try{
   const result=await api(endpoint);
   if(!active())return;
   content.innerHTML=roleDefaultsView(result,{state});
   bindRoleDefaults(content,result,{drafts,current:active,state,onUpdated,roleSource});
   onReady?.();
  }catch(error){
   if(!active())return;
   content.innerHTML=contentError(error.message)+html`<button class="btn" type="button" data-retry-role-defaults>Yeniden dene</button>`;
   content.querySelector('[data-retry-role-defaults]').onclick=load;
  }
 }
 void load();
}

export function openPermissionRoleDefaults(state,{onBack,onUpdated}){
 if(state.user?.role!=='admin')return;
 const token=workspaceToken(state),drafts=createSettingsDraftGuard();
 const dialog=openDialog(t('Rol Varsayılanları'),html`<section class="settings-content" data-role-defaults-content></section>`,
  {className:'settings-dialog',draftGuard:drafts});
 addDialogBack(dialog,onBack,'Kullanıcı Yetkilerine dön');
 const content=dialog.querySelector('[data-role-defaults-content]');
 mountPermissionRoleDefaults(content,state,{drafts,onUpdated,current:()=>dialog.open&&sameWorkspace(state,token)});
}
