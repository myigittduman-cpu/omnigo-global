// Each job owns its cadence. A wake-up replaces the pending tick.
export function startLiveSchedule({run,delay,onOffline}){
 const events=new AbortController(),{signal}=events;
 let timer,running=false;
 const schedule=()=>{timer=setTimeout(tick,delay());};
 async function tick(){
  if(signal.aborted||running)return;
  clearTimeout(timer);
  running=true;
  try{
   if(!document.hidden){
    if(navigator.onLine)await run(signal);
    else onOffline?.();
   }
  }finally{
   running=false;
   if(!signal.aborted)schedule();
  }
 }
 window.addEventListener('online',tick,{signal});
 if(onOffline)window.addEventListener('offline',onOffline,{signal});
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)void tick();},{signal});
 schedule();
 return ()=>{events.abort();clearTimeout(timer);};
}
