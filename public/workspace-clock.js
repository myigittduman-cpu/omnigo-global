import {html} from './i18n.js';
const timeFormat=new Intl.DateTimeFormat('tr-TR',{timeZone:'Europe/Istanbul',hour:'2-digit',minute:'2-digit',second:'2-digit'});
const dateFormat=new Intl.DateTimeFormat('en-GB',{timeZone:'Europe/Istanbul',day:'2-digit',month:'2-digit',year:'numeric'});
export function workspaceClock(){return html`<div class="workspace-clock" aria-label="Türkiye saati ve tarih"><time data-workspace-time></time><span data-workspace-date></span></div>`;}
function update(){
 const now=new Date();
 const time=timeFormat.format(now),day=dateFormat.format(now),timestamp=now.toISOString();
 for(const el of document.querySelectorAll('[data-workspace-time]')){
  if(el.textContent===time)continue;
  el.textContent=time;
  el.dateTime=timestamp;
 }
 for(const el of document.querySelectorAll('[data-workspace-date]'))if(el.textContent!==day)el.textContent=day;
}
if(typeof document!=='undefined'){setInterval(()=>{if(!document.hidden)update();},1000);document.addEventListener('visibilitychange',update);}
export const refreshWorkspaceClock=update;
