import {APPLIED_REQUIRED_WEB,UPDATE_STORAGE_KEY,UPDATE_FINALIZATION_MS,readPendingUpdate,rememberUpdate,releaseAtLeast,readWebRelease} from './web-update-state.js';
import {captureUpdateLogo,captureUpdateCaption,updateView} from './web-update-view.js';
import {captureUpdateReturn,waitForUpdateReturn,clearUpdateReturn} from './update-return.js';

async function reloadUpdateWindow(version){
 if(window.__omnigoMobileLaunch&&!window.__OMNIGO_DESKTOP__){
  const url=new URL(location.href);
  url.searchParams.set('ogWebUpdate',version+'-'+Date.now());
  location.replace(url.href);
  return;
 }
 if(window.__OMNIGO_DESKTOP__&&typeof window.__TAURI_INTERNALS__?.invoke==='function'){
  try{if(await window.__TAURI_INTERNALS__.invoke('desktop_action',{action:'reload_web_update'}))return;}catch{/* Older desktop hosts use the ordinary reload. */}
 }
 location.reload();
}

function showLoadingFrame(){
 return new Promise(resolve=>{
  const timer=setTimeout(resolve,120);
  requestAnimationFrame(()=>requestAnimationFrame(()=>{clearTimeout(timer);resolve();}));
 });
}

// Login already has an explicit update action. Restore the same shell on both sides of reload.
export async function reloadFromLogin(version){
 const view=updateView();
 try{
  try{rememberUpdate(sessionStorage,version);}catch{/* Private windows still need the ordinary reload. */}
  view.loading();
  await showLoadingFrame();
  await reloadUpdateWindow(version);
 }catch(error){
  if(view.dialog.open)view.close();
  try{sessionStorage.removeItem(UPDATE_STORAGE_KEY);}catch{/* Storage may be unavailable. */}
  throw error;
 }
}

export function updateWorkInProgress({loginBehindModal=false}={}){
 if(document.querySelector('#app')?.workspaceTabsBusy?.(formsInProgress))return true;
 if([...document.querySelectorAll('dialog[open]')].some(dialog=>dialog.id!=='webUpdateDialog'))return true;
 if(document.querySelector('[data-shipments]')?.shipmentUpdateBlocked?.())return true;
 // Preserve ordinary, non-dialog forms such as login and the client support editor.
 return formsInProgress(document.querySelectorAll('#app form'),loginBehindModal);
}
function formsInProgress(forms,loginBehindModal=false){
 return [...forms].some(form=>[...form.elements].some(field=>{
  if(field.type==='submit'&&field.disabled)return true;
  if(field.disabled||['hidden','button','submit','reset'].includes(field.type)||field.readOnly)return false;
  if(['query','filter','category','provider','sort','month','from','to'].includes(field.name))return false;
  // After the initial clean check, the modal prevents edits but autofill can still run.
  if(loginBehindModal&&form.id==='loginForm'&&['email','password','rememberEmail','keepSession'].includes(field.name))return false;
  if(field.type==='file')return field.files?.length>0;
  if(['checkbox','radio'].includes(field.type))return field.checked!==field.defaultChecked;
  if(field.tagName==='SELECT')return [...field.options].some(option=>option.selected!==option.defaultSelected);
  return field.value!==field.defaultValue;
 }));
}
function applicationReady(){
 return new Promise((resolve,reject)=>{
  let timer;
  const clean=()=>{clearTimeout(timer);window.removeEventListener('omnigo-application-ready',done);};
  const done=()=>{clean();document.documentElement.dataset.omnigoApplicationFailed==='true'?reject(Error('Uygulama açılmadı. Bağlantınızı kontrol edip yeniden deneyin.')):resolve();};
  if(document.documentElement.dataset.omnigoApplicationReady==='true'){done();return;}
  window.addEventListener('omnigo-application-ready',done,{once:true});
  timer=setTimeout(()=>{clean();reject(Error('Güncelleme henüz yüklenemedi. Bağlantınızı kontrol edip yeniden deneyin.'));},30000);
 });
}
export async function requestWebUpdate(version,onDeferred){
 if(updateWorkInProgress())return false;
 const previousFocus=document.activeElement;
 const view=updateView();view.waiting();let busy=false;
 view.button.onclick=async()=>{
  if(busy)return;busy=true;
  const caption=captureUpdateCaption();
  if(caption)view.dialog.style.setProperty('--desktop-bar-height',caption.height+'px');
  view.loading();
  try{
   const latest=await readWebRelease();if(!releaseAtLeast(latest,version))throw Error('Yeni sürüm henüz erişilebilir değil. Yeniden deneyin.');
   await showLoadingFrame();
   if(updateWorkInProgress({loginBehindModal:view.dialog.open})){
    view.blocked();
    view.button.onclick=()=>{
     view.button.onclick=null;
     view.close();
     if(previousFocus?.isConnected&&!document.querySelector('dialog[open]'))previousFocus.focus({preventScroll:true});
     onDeferred?.();
    };
    return;
   }
   const logo=captureUpdateLogo(view.dialog);
   try{rememberUpdate(sessionStorage,latest,Date.now(),logo,caption);captureUpdateReturn();}
   catch(error){if(!window.__omnigoMobileLaunch||!['SecurityError','QuotaExceededError'].includes(error?.name))throw error;}
   await reloadUpdateWindow(latest);
  }catch(error){busy=false;view.error(error);}
 };
 return true;
}
export function requestWindowsUpdate(version,audience){
 if(updateWorkInProgress())return false;
 const view=updateView();
 if(view.dialog.open)return false;
 view.waiting();
 view.dialog.querySelector('h2').textContent='Windows güncellemesi gerekli';
 const message=view.dialog.querySelector('[role=status]');
 message.textContent=`${version} sürümüne güncelleyerek devam edin.`;
 const channel=audience==='admin'?'admin':'client';
 const installer=document.createElement('a');
 installer.className='btn';
 installer.textContent='Windows kurulum paketini indir';
 installer.href=`/updates/${channel}/${channel}-${version}-x64-setup.exe`;
 installer.download='';
 installer.hidden=true;
 installer.classList.add('windows-update-installer');
 view.button.after(installer);
 view.button.onclick=async()=>{
  if(view.button.disabled)return;
  view.button.disabled=true;
  try{
   if(typeof window.__TAURI_INTERNALS__?.invoke!=='function')throw Error('Windows güncelleme bağlantısı hazır değil. Uygulamayı yeniden açın.');
   await window.__TAURI_INTERNALS__.invoke('desktop_action',{action:'check_updates'});
  }catch(error){view.error(error);}
  finally{view.button.disabled=false;installer.hidden=false;}
 };
 return true;
}
export async function resumeWebUpdate(){
 let pending;try{pending=readPendingUpdate(sessionStorage);}catch{return false;}if(!pending)return false;
 const view=updateView();view.dialog.dataset.controllerReady='true';view.loading();
 const retry=async()=>{try{await readWebRelease();rememberUpdate(sessionStorage,pending.version,Date.now(),captureUpdateLogo(view.dialog)||pending.logo,pending.caption);await reloadUpdateWindow(pending.version);}catch(error){view.error(error);}};
 view.button.onclick=retry;
 try{
  const [,available,launch]=await Promise.all([applicationReady(),readWebRelease(),window.__omnigoMobileLaunch]);
  const version=launch||available;
  if(!releaseAtLeast(available,pending.version))throw Error('Yeni sürüm henüz erişilebilir değil. Yeniden deneyin.');
  if(!releaseAtLeast(version,pending.version))throw Error('Yeni sürüm henüz yüklenemedi. Yeniden deneyin.');
  await waitForUpdateReturn();
  try{localStorage.setItem(APPLIED_REQUIRED_WEB,version);}catch{/* Mobile launch checks work without persistent storage. */}
  // These five seconds follow verified loading; they do not predict download speed.
  await new Promise(resolve=>{const started=performance.now();const tick=()=>{const elapsed=Math.min(1,(performance.now()-started)/UPDATE_FINALIZATION_MS);view.progress(80+elapsed*20);if(elapsed<1)setTimeout(tick,40);else resolve();};tick();});
  sessionStorage.removeItem(UPDATE_STORAGE_KEY);clearUpdateReturn();view.success();await new Promise(resolve=>setTimeout(resolve,1000));view.close();return true;
 }catch(error){view.error(error);return true;}
}
