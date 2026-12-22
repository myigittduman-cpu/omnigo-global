import {startLiveSchedule} from './live-schedule.js';
import {t as i18nT} from './i18n.js';
import {checkPortalMaintenance,portalMaintenanceBlocked} from './portal-maintenance.js';
import {requestWebUpdate,requestWindowsUpdate,resumeWebUpdate,updateWorkInProgress} from './web-update.js';
import {APPLIED_REQUIRED_WEB,requiredWebUpdate,requiredWindowsUpdate} from './web-update-state.js';
// Refresh customer data without interrupting forms or overlapping requests.
export function startLiveRefresh({isSignedIn,refresh,notify}) {
 let failures=0;
 const display=message=>{const target=document.getElementById('connectionStatus');if(target){target.textContent=message;target.hidden=!message;}};
 async function tick(signal){
  if(portalMaintenanceBlocked()||!isSignedIn()||document.querySelector('dialog[open]:not(.payment-day-dialog,.received-payments-dialog)'))return;
  try{
   await refresh();if(signal.aborted)return;failures=0;display('');
  }catch(error){
   if(signal.aborted)return;
   failures++;
   display(i18nT('Veriler yenilenemedi · Son görünen bilgiler güncel olmayabilir.'));
   if(error.status===401)notify(i18nT('Oturumunuz sona erdi. Yeniden giriş yapın.'));
  }
 }
 return startLiveSchedule({
  run:tick,delay:()=>Math.min(120000,30000*2**Math.min(failures,2)),
  onOffline:()=>display(i18nT('İnternet bağlantısı yok · Veriler güncel olmayabilir.'))
 });
}

export async function watchWebVersion({windowsAudience=()=>null}={}){
 await checkPortalMaintenance();
 if(!portalMaintenanceBlocked())await resumeWebUpdate();
 const launch=await window.__omnigoMobileLaunch;
 let initial=null,shown=false,pending=null,prompting=false,checking=false,promptTimer;
 async function prompt(){
  if(portalMaintenanceBlocked()||!pending||shown||prompting||document.hidden||updateWorkInProgress())return false;
  prompting=true;
  try{
   shown=pending.windows?requestWindowsUpdate(pending.version,pending.audience):await requestWebUpdate(pending.version,deferPrompt);
   if(shown){clearInterval(promptTimer);promptTimer=null;document.removeEventListener('click',beforeAction,true);document.removeEventListener('keydown',beforeAction,true);}
   return shown;
  }
  finally{prompting=false;}
 }
 function beforeAction(event){
  if(portalMaintenanceBlocked()||!pending||shown||prompting||updateWorkInProgress())return;
  if(event.type==='keydown'&&!['Enter',' '].includes(event.key))return;
  event.preventDefault();event.stopImmediatePropagation();void prompt();
 }
 function deferPrompt(){
  // Keep the watcher suspended while the original view regains focus.
  setTimeout(()=>{shown=false;armPrompt();},3000);
 }
 function armPrompt(){
  if(promptTimer)return;
  promptTimer=setInterval(()=>void prompt(),500);
  document.addEventListener('click',beforeAction,true);
  document.addEventListener('keydown',beforeAction,true);
 }
 async function check(){
  if(portalMaintenanceBlocked()||document.hidden||!navigator.onLine||shown||checking)return;
  checking=true;
  try{
   const response=await fetch('/version.json',{cache:'no-store',credentials:'omit',signal:AbortSignal.timeout(10000)});
   if(!response.ok)return;
   const release=await response.json();
   if(typeof release.version!=='string')return;
   if(initial===null)initial=release.version;
   const audience=windowsAudience();
   const windows=window.__OMNIGO_DESKTOP__&&window.__OMNIGO_WINDOWS_UPDATE_CHANNEL__!=='store'&&/Windows/i.test(navigator.userAgent)
    ?requiredWindowsUpdate(release,audience,window.__OMNIGO_DESKTOP_VERSION__,window.__OMNIGO_WINDOWS_UPDATE_CHANNEL__||'legacy'):null;
   let applied;try{applied=localStorage.getItem(APPLIED_REQUIRED_WEB);}catch{/* Private mode may disable storage. */}
   const required=requiredWebUpdate(release,applied,launch);
   pending=windows?{windows:true,version:windows,audience}:required||initial!==release.version?{version:required||release.version}:null;
   if(!pending)return;
   armPrompt();
   await prompt();
  }catch{/* Network failures must not interrupt the current view. */}
  finally{checking=false;}
 }
 await check();setInterval(check,60000);
 window.addEventListener('online',check);
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)check();});
}
