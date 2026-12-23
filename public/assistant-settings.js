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
 const name=key(state);
 input.checked=replyAssistantEnabled(state);
 input.disabled=!name;
 input.onchange=()=>{
  if(!current()||!name||key(state)!==name)return;
  try{
   localStorage.setItem(name,input.checked?'on':'off');
   panel.querySelector('[data-settings-status]').textContent='Bu cihazdaki tercih kaydedildi. Sorular ekranını yeniden açtığınızda uygulanır.';
  }catch{
   input.checked=replyAssistantEnabled(state);
   panel.querySelector('[data-settings-error]').textContent='Tarayıcı tercihi kaydedemedi.';
  }
 };
}
