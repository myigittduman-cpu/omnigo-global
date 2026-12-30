import {api,setCsrf} from './api.js';
import {confirmMutation} from './action-confirmation.js';
import {html,t} from './i18n.js';
import {esc,openDialog,toast} from './ui.js';
import {addDialogBack} from './dialog-return.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {bindAccountPassword} from './account-credential-input.js';
import {ensureMarketplaceAccess,renewMarketplaceAccess} from './marketplace-access.js';
import {managementGrant} from './management-access-state.js';
import {customerAccountRoleField} from './customer-account-roles.js';

export async function createCustomerAccount(state,onSaved,{onBack=null,onDone=null,companyId=state.company,host=null,drafts,current=()=>true}={}){
 if(state.user?.role!=='admin'||!current())return;
 const token=workspaceToken(state);
 const authorized=()=>current()&&state.user?.role==='admin'&&sameWorkspace(state,token);
 const company=state.companies.find(item=>Number(item.id)===Number(companyId));
 if(!company||!await ensureMarketplaceAccess(state,company)||!authorized())return;
 const content=html`<p class="form-help">Kullanıcı yalnız seçtiğiniz mağazaya erişir.</p><form class="form-grid account-create-form" autocomplete="off"><label>Ad soyad<input name="name" required maxlength="100" autocomplete="off"></label><label>E-posta<input name="email" type="email" required maxlength="200" autocomplete="off"><small>Bilgilendirme ve şifre kurtarma için kullanılır.</small></label><label>Kullanıcı adı<input name="username" required minlength="5" autocomplete="off"><small>Girişte kullanılır. Sonradan yalnız yönetici değiştirebilir.</small></label><label>Bağlı mağaza<select name="companyId" disabled><option value="${Number(company.id)}">${esc(company.name)}</option></select><small>Hesap ve başlangıç yetkileri bu mağazaya bağlanır.</small></label>${customerAccountRoleField()}<label><span><input type="checkbox" name="websiteOnly"> Yalnız web sitesi yönetimi</span><small>Bu mağazada tek bir web sitesi hesabı oluşturulur.</small></label>
  <div class="account-new-password full-width">
   <label>Kullanıcı şifresi<input name="password" type="password" required autocomplete="new-password" aria-describedby="account-create-help"></label>
   <small id="account-create-help">En az 12 karakter ve bir özel karakter kullanın. Şifreniz ilk girişten sonra da geçerlidir.</small>
   <div class="account-password-actions"></div>
  </div>
  <p class="form-error full-width" role="alert"></p><button class="btn primary" type="submit">Kullanıcıyı kaydet</button></form>`;
 const panel=host||openDialog(t('Yeni kullanıcı ekle'),content,{className:'customer-settings-dialog account-editor-dialog'});
 if(host)host.innerHTML=content;
 else{
  if(onBack)addDialogBack(panel,onBack,'Kullanıcı listesine dön');
 }
 const form=panel.querySelector('form'),storeId=Number(company.id);
 const valid=()=>authorized()&&form.isConnected&&(Boolean(host)||panel.open);
 const actions=form.querySelector('.account-password-actions');
 const feedback=form.querySelector('[role=alert]');
 bindAccountPassword(form.elements.password,actions);
 const suggest=document.createElement('button');
 suggest.type='button';suggest.className='text-btn';suggest.textContent=t('Şifre öner');
 const input=form.elements.password;
 actions.append(suggest);
 suggest.onclick=async()=>{
  if(!valid()||input.disabled||suggest.disabled)return;
  feedback.textContent='';
  const previous=input.value;
  suggest.disabled=true;
  try{
   const result=await api('/management/initial-password?company='+storeId);
   if(valid()&&!input.disabled&&input.value===previous){
    input.value=result.password;
    input.dispatchEvent(new Event('input',{bubbles:true}));
   }
  }catch(error){if(valid())feedback.textContent=error.message;}
  finally{suggest.disabled=false;}
 };
 const save=async values=>{
  if(!valid())return false;
  try{
   feedback.textContent='';
   const payload={...values,companyId:storeId};
   await confirmMutation('/users','POST',payload);
   if(!valid())return false;
   // A different tab can renew the session while the form is open.
   // Re-check the actor before updating the proof. Never replay a create request.
   const session=await api('/me');
   if(!valid())return false;
   if(!Number.isSafeInteger(token.user)||token.user<1||session?.user?.id!==token.user||
      session.user.role!=='admin'||session.user.mustChangePassword||typeof session.csrf!=='string'||!session.csrf.trim()){
    feedback.textContent=t('Oturum değişti. Kayıt yapılmadı. Yönetici hesabınızla yeniden giriş yapın.');
    return false;
   }
   setCsrf(session.csrf);
   // Renew the management grant before sending account information after a session change.
   if(!managementGrant()&&!(await renewMarketplaceAccess(storeId,valid)))return false;
   if(!valid())return false;
   await api('/users','POST',payload,{confirmed:true});
   if(!valid())return true;
   form.reset();form.elements.password.value='';
   if(onDone){await onSaved?.();if(valid())await onDone();}
   else if(!host){
    panel.dispatchEvent(new Event('omnigo-dialog-navigation'));
    await new Promise(resolve=>{panel.addEventListener('close',resolve,{once:true});panel.close();});
    if(authorized())await onSaved?.();
   }
   toast(t('Kullanıcı oluşturuldu.'));return true;
  }catch(error){if(valid()&&!error.cancelled)feedback.textContent=error.message;return false;}
 };
 if(host){drafts.track(form,{label:t('Yeni kullanıcı bilgileri'),save});return;}
 const submit=form.querySelector('[type=submit]');
 form.onsubmit=async event=>{
  event.preventDefault();if(submit.disabled||!valid()||!form.reportValidity())return false;
  submit.disabled=true;
  try{return await save(Object.fromEntries(new FormData(form)));}finally{submit.disabled=false;}
 };
}
