/** A category visit acknowledges only the snapshot received for this user/company. */
export async function acknowledgeCategory({state,category,current,visible=()=>true,load,send,update}){
 update();
 try{
  await load();
  if(!current()||!visible()||state.notificationError||!state.notificationData?.through)return;
  const through={...state.notificationData.through};
  if(!state.notificationData.counts?.unread)return;
  update();
  await send(category,through);
  if(current())await load({refresh:true});
 }catch(error){if(current())state.notificationActionError=error.message;}
 finally{if(current())update();}
}

// Acknowledge only the snapshot present when the bell was opened.
export async function acknowledgeNotificationVisit({current,load,mark}){
 const snapshot=await load();
 if(!current()||!snapshot?.through||!(snapshot.totalUnread??snapshot.counts?.unread))return;
 await mark({...snapshot.through});
}
