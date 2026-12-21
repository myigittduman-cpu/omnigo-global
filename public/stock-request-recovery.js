import {api} from './api.js';
import {uncertainApiOutcome} from './api-response.js';
import {clearPageSnapshots} from './workspace-page-cache.js';

// A close or a tenant switch must never resume a save.
export function waitForStockRead(delay,signal){
 return new Promise(resolve=>{
  if(signal.aborted){resolve();return;}
  let timer;
  const done=()=>{
   clearTimeout(timer);
   signal.removeEventListener('abort',done);
   globalThis.removeEventListener?.('online',done);
   resolve();
  };
  signal.addEventListener('abort',done,{once:true});
  globalThis.addEventListener?.('online',done,{once:true});
  if(globalThis.navigator?.onLine!==false||!globalThis.addEventListener)timer=setTimeout(done,delay);
 });
}

// A browser can still report an active local network when its Internet connection is down.
function disconnected(error){
 const networkFailure=error instanceof TypeError&&/network|fetch|offline|load failed|internet|connection/i.test(error.message);
 return (!error.status&&(networkFailure||error.name==='TimeoutError'||error.name==='NetworkError'))
  ||[502,503,504].includes(error.status);
}

// Only the original submission may write. All automatic recovery attempts read its exact receipt.
export async function stockRequest({path,body,statusPath,valid,alive,signal,confirmed=false,checking}){
 const active=()=>!signal.aborted&&alive();
 const validate=(result,readOnly)=>{
  if(!valid(result,readOnly))throw new Error('Stok işlemine ait yanıt doğrulanamadı.');
  return result;
 };
 const read=async()=>{
  const readSignal=typeof AbortSignal.any==='function'&&typeof AbortSignal.timeout==='function'
   ?AbortSignal.any([signal,AbortSignal.timeout(20000)]):signal;
  return validate(await api(statusPath,'GET',undefined,{signal:readSignal}),true);
 };
 if(!active())return null;
 try{
  return body?validate(await api(path,'POST',body,{confirmed,signal}),false):await read();
 }catch(failure){
  if(!active())return null;
  if(!uncertainApiOutcome(failure))throw failure;
  checking?.();
  if(failure.name==='AbortError')throw failure;
  for(let attempt=0,delay=500;active();attempt++,delay=Math.min(30000,delay*2)){
   await waitForStockRead(delay,signal);
   if(!active())return null;
   try{
    const result=await read();
    if(!active())return null;
    if(body)clearPageSnapshots(path,body);
    return result;
   }catch(error){
    if(!active())return null;
    if(error.cancelled||error.name==='AbortError')throw error;
    if(!disconnected(error)&&(attempt>=3||(!uncertainApiOutcome(error)&&error.status!==404))){
     throw Object.assign(new Error(error.message,{cause:error}),{status:error.status,uncertain:true});
    }
   }
  }
  return null;
 }
}

// Sales and returns affect the ledger. Once queued or uncertain, even a manual check is read-only.
export function storeSaleCommand({endpoint,requestId,alive,signal,checking}){
 const path=endpoint('/commands'),statusPath=endpoint('/commands?'+new URLSearchParams({requestId}));
 let readOnly=false;
 return {
  readOnly:()=>readOnly,
  async send(body){
   const result=await stockRequest({path,statusPath,body:readOnly?undefined:body,alive,signal,
    checking:()=>{readOnly=true;checking();},
    // The GET endpoint returns only state and result, scoped to the requested ID.
    valid:(value,reading)=>['pending','done','failed'].includes(value?.state)
     &&(value.requestId===requestId||reading&&value.requestId===undefined)
   });
   if(result)readOnly=true;
   return result;
  }
 };
}
