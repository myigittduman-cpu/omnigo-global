import {t} from './i18n.js';
function key(state){
 const id=Number(state.user?.id),company=Number(state.company);
 return id>0&&company>0&&Number.isSafeInteger(id)&&Number.isSafeInteger(company)?'omnigo.reply.'+id+'.'+company:null;
}
export function replyAssistantEnabled(state){
 const name=key(state);
 if(!name)return false;
 try{return localStorage.getItem(name)!=='off';}catch{return false;}
}
export function bindAssistantSettings(panel,state,current){
 const input=panel.querySelector('[data-reply-enabled]');
 const status=panel.querySelector('[data-reply-status]');
 function updateStatus(){
  if(!status)return;
  status.dataset.on=String(input.checked);
  status.textContent=t(input.checked?'Açık':'Kapalı');
 }
 const name=key(state);
 input.checked=replyAssistantEnabled(state);
 input.disabled=!name;
 updateStatus();
 input.onchange=()=>{
  if(!current()||!name||key(state)!==name)return;
  const error=panel.querySelector('[data-settings-error]');
  const message=panel.querySelector('[data-settings-status]');
  try{
   localStorage.setItem(name,input.checked?'on':'off');
   error.textContent='';
   message.textContent=t('Bu cihazdaki tercih kaydedildi. Sorular ekranını yeniden açtığınızda uygulanır.');
  }catch{
   input.checked=replyAssistantEnabled(state);
   message.textContent='';
   error.textContent=t('Tarayıcı tercihi kaydedemedi.');
  }
  updateStatus();
 };
}
