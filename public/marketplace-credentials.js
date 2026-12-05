import {api} from './api.js';
import {esc} from './ui.js';
import {html,t} from './i18n.js';

export function openMarketplaceCredentials({parent,current,company,item,fields,button}){
 const dialog=document.createElement('dialog'),abort=new AbortController(),{signal}=abort;
 dialog.className='action-confirm-dialog marketplace-credentials-dialog';
 dialog.setAttribute('aria-labelledby','marketplace-credentials-title');
 dialog.innerHTML=html`<h2 id="marketplace-credentials-title">Kayıtlı API bilgileri</h2>
  <p>${esc(company.name)} · ${esc(item.name)}</p>
  <form class="form-grid" autocomplete="off">
   <label>Omnigo Admin şifresi<input type="password" name="password" autocomplete="current-password" maxlength="512" required autofocus></label>
   <p class="form-error" role="alert"></p>
   <button class="btn primary" type="submit">Doğrula ve göster</button>
  </form>
  <div class="marketplace-credentials-values" hidden></div>
  <div class="dialog-actions"><button type="button" class="btn" data-hide-credentials>Kapat</button></div>`;
 const form=dialog.querySelector('form'),input=form.elements.password,submit=form.querySelector('[type=submit]');
 const error=form.querySelector('[role=alert]'),values=dialog.querySelector('.marketplace-credentials-values');
 const hide=dialog.querySelector('[data-hide-credentials]');
 const close=()=>{input.value='';values.replaceChildren();if(dialog.open)dialog.close();};
 const clearWhenHidden=()=>{if(document.hidden&&!values.hidden)close();};
 let timer;
 hide.onclick=close;
 dialog.addEventListener('cancel',event=>{if(event.target===dialog){event.preventDefault();close();}});
 parent.addEventListener('close',close,{signal});
 document.addEventListener('visibilitychange',clearWhenHidden,{signal});
 window.addEventListener('blur',()=>{if(!values.hidden)close();},{signal});
 dialog.addEventListener('close',()=>{
  abort.abort();clearTimeout(timer);input.value='';values.replaceChildren();dialog.remove();
  if(current()&&button.isConnected)button.focus({preventScroll:true});
 },{once:true});
 form.onsubmit=async event=>{
  event.preventDefault();
  if(!dialog.open||submit.disabled||!current()||!form.reportValidity())return;
  submit.disabled=true;error.textContent='';
  const password=input.value;
  input.value='';
  try{
   const endpoint='/management/marketplaces/'+encodeURIComponent(item.provider)+'/credentials?company='+Number(company.id);
   const result=await api(endpoint,'POST',{password},{confirmed:true,signal,accessRetried:true});
   if(!dialog.open||!current()||document.hidden){close();return;}
   for(const [name,label,type] of fields){
    if(!Object.hasOwn(result.fields,name))continue;
    const row=document.createElement('label'),field=document.createElement('input');
    row.textContent=t(label);field.readOnly=true;field.autocomplete='off';field.spellcheck=false;
    field.value=type==='select'?t(result.fields[name]==='production'?'Canlı':'Test'):result.fields[name];
    row.append(field);values.append(row);
   }
   form.hidden=true;values.hidden=false;hide.textContent=t('API bilgilerini gizle');hide.focus();
   timer=setTimeout(close,45000);
  }catch(failure){if(dialog.open&&!signal.aborted){error.textContent=failure.message;input.focus();}}
  finally{submit.disabled=false;}
 };
 document.body.append(dialog);dialog.showModal();
}
