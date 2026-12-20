import {api} from './api.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {invalidateStockPages} from './workspace-page-cache.js';

// A small indexed revision lookup refreshes shared data only after a committed change.
export function startWorkspaceSync({state,isSignedIn,refresh,onIdentity=()=>{},onAppearance=()=>{}}){
 let stopped=false,running=false,timer,failures=0,seen=null;
 let appearanceCheck=0,pendingAppearance=null,stock=null;
 const events=new AbortController();
 const editing=()=>document.hidden||!navigator.onLine||document.querySelector('dialog[open]')||document.activeElement?.matches('input,textarea,select,[contenteditable="true"]');
 const blocked=()=>editing()||document.querySelector('[data-shipments]');
 const scopeKey=token=>JSON.stringify([token,state.month,state.dateRange?.from,state.dateRange?.to]);
 async function check(){
  if(stopped||running||!isSignedIn()||document.hidden||!navigator.onLine)return;
  running=true;const token=workspaceToken(state),view=state.view,key=scopeKey(token);
  try{
   const preferences=state.user.preferences;
   const checkAppearance=preferences&&Date.now()>=appearanceCheck;
   const data=await api('/workspace/revision?company='+token.company+(checkAppearance?'&appearance=1':''));
   if(stopped||!sameWorkspace(state,token))return;
   // Open stock dialogs own their refresh and draft guards. Do not block their signal
   // while the main workspace is waiting for an editor to close.
   const version=JSON.stringify([data.revision,data.inventoryRevision]);
   if(!stock||!sameWorkspace(state,stock.token))stock={token,version,next:0};
   else if(stock.version!==version&&Date.now()>=stock.next){
    stock={token,version,next:Date.now()+4000};
    invalidateStockPages(Number(token.company));
   }
   onIdentity(data.company);
   if(checkAppearance){
    appearanceCheck=Date.now()+30000;
    pendingAppearance=data.appearance?{user:state.user,preferences,values:data.appearance}:null;
   }
   if(pendingAppearance&&pendingAppearance.preferences!==state.user.preferences){
    pendingAppearance=null;
    appearanceCheck=0;
   }
   if(pendingAppearance?.user===state.user&&!editing()&&!document.querySelector('[data-shipments]')?.shipmentLayoutBusy?.()){
    onAppearance(pendingAppearance.values);
    pendingAppearance=null;
   }
   if(view!==state.view||key!==scopeKey(token)||blocked())return;
   if(!seen||seen.key!==key||seen.revision!==data.revision){await refresh();if(!sameWorkspace(state,token)||view!==state.view||key!==scopeKey(token)||blocked())return;seen={key,revision:data.revision};}
   failures=0;
  }catch{failures=Math.min(4,failures+1);}
  finally{running=false;}
 }
 const schedule=()=>{timer=setTimeout(async()=>{await check();if(!stopped)schedule();},Math.min(30000,1500*2**failures));};
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)void check();},{signal:events.signal});
 window.addEventListener('online',()=>void check(),{signal:events.signal});
 schedule();return ()=>{stopped=true;clearTimeout(timer);events.abort();};
}
