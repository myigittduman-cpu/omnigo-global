import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {bindAccountMail} from './account-directory-editor.js';
import {googleAuthorizationUrl} from './gmail-workspace.js';
import {esc} from './ui.js';

export function gmailSettingsPanel(){
 return '<section class="settings-account-card" data-gmail-settings aria-label="Mail Hesapları"><p role="status">Mail hesapları yükleniyor…</p></section>';
}

export async function bindGmailSettings(panel,{company,drafts,current}){
 const section=panel.querySelector('[data-gmail-settings]');
 const store=company?.id?{company:Number(company.id)}:{};
 const call=(action,account,method='GET',data)=>api('/gmail/'+action+'?'+new URLSearchParams({...store,...(account?{mailbox:account.id}:{})}),method,data);
 const active=()=>current()&&section.isConnected;
 try{
  const {accounts}=await call('mailboxes');
  if(!active())return;
  section.innerHTML='<label class="settings-field"><span>Posta kutusu</span><select data-mail-settings-select>'+
   accounts.map(account=>'<option value="'+esc(account.id)+'">'+esc(account.name+(account.configuredEmail&&account.id!=='shared'?' · '+account.configuredEmail:''))+'</option>').join('')+
   '</select></label><div data-mail-settings-account></div>';
  const picker=section.querySelector('select'),card=section.querySelector('[data-mail-settings-account]');
  let selected=accounts[0],busy=false;
  const paint=account=>{
   selected=account;
   card.innerHTML='<div data-mail-settings-connection></div><div data-mail-settings-assignment></div>';
   const connection=card.querySelector('[data-mail-settings-connection]');
   const valid=()=>active()&&selected===account&&connection.isConnected;
   const render=(state,feedback='')=>{
    connection.innerHTML='<p class="form-help">'+esc(state.email?'Bağlı · '+state.email:state.configuredEmail||'Adres tanımlı değil')+'</p>'+
     '<div class="settings-actions">'+(state.email?'<button class="btn" type="button" data-mail-setting="disconnect">Çıkış yap</button>':state.available?'<button class="btn primary" type="button" data-mail-setting="connect">Google hesabını bağla</button>':'')+
     '<button class="btn" type="button" data-mail-setting="refresh">Bağlantıyı kontrol et</button></div><p role="status">'+esc(feedback)+'</p>';
   };
   render(account);
   connection.onclick=async event=>{
    const button=event.target.closest('[data-mail-setting]');
    if(!button||!valid()||busy||drafts.hasOtherChanges(null))return;
    busy=true;button.disabled=true;
    const note=connection.querySelector('[role=status]');
    try{
     if(button.dataset.mailSetting==='connect'){
      const url=googleAuthorizationUrl((await call('authorize',account,'POST',{})).url);
      if(!valid())return;
      const link=document.createElement('a');link.className='btn primary';link.href=url;link.target='_blank';link.rel='noopener noreferrer';link.textContent='Google’da yetkilendir';
      button.replaceWith(link);
      note.textContent='Google onayından sonra bağlantıyı kontrol edin.';
      if(window.__OMNIGO_DESKTOP__){try{await window.__OMNIGO_OPEN_WORKSPACE_LOGIN__(url);}catch{}}
      return;
     }
     if(button.dataset.mailSetting==='disconnect'){
      const label=account.id==='shared'?'Omnigo Global ortak posta kutusu için tüm yöneticilerin bağlantısı kesilecek.':'Bu posta kutusunun Omnigo bağlantısı kesilecek.';
      if(!await confirmAction(label,{approveLabel:'Çıkış yap'})||!valid())return;
      await call('disconnect',account,'POST',{confirmed:true});
     }
     const status=await call('status',account);
     if(valid()){Object.assign(account,status);render(account,button.dataset.mailSetting==='disconnect'?'Posta kutusundan çıkış yapıldı.':'Bağlantı kontrol edildi.');}
    }catch(error){if(valid())note.textContent=error.message;}
    finally{busy=false;button.disabled=false;}
   };
   if(account.ownerId)void bindAccountMail(card.querySelector('[data-mail-settings-assignment]'),account.ownerId,valid,drafts,async()=>{
    const status=await call('status',account);
    if(valid()){Object.assign(account,status);render(account);}
   });
  };
  picker.onchange=async()=>{
   const next=accounts.find(account=>account.id===picker.value);
   if(!next||busy||!await drafts.canLeave()||!active()){picker.value=selected.id;return;}
   paint(next);
  };
  paint(selected);
 }catch(error){if(active())section.querySelector('[role=status]').textContent=error.message;}
}
