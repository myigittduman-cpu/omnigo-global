const pendingReads=new Set();

export function cancelInactivePageReads(){
 for(const read of pendingReads)if(!read.current())read.cancel();
}

/** Read requests may overlap; only the most recent request can paint this workspace. */
export function latestPageRead(model,current){
 let sequence=0,controller;
 const pending={current,cancel};
 function cancel(){
  sequence++;
  controller?.abort();
  controller=undefined;
  pendingReads.delete(pending);
  model.loading=false;
 }
 return {
  begin(){
   controller?.abort();
   controller=new AbortController();
   const ticket=++sequence;
   model.loading=true;
   pendingReads.add(pending);
   return {
    signal:controller.signal,
    active:()=>ticket===sequence&&current(),
    finish(){
     if(ticket!==sequence)return false;
     controller=undefined;
     pendingReads.delete(pending);
     model.loading=false;
     return current();
    }
   };
  },
  cancel
 };
}
