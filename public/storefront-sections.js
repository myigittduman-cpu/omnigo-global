export function moveSiteSection(order,key,target,after=false){
 if(key===target||!order.includes(key)||!order.includes(target))return [...order];
 const next=order.filter(value=>value!==key),at=next.indexOf(target)+(after?1:0);next.splice(at,0,key);return next;
}

/** Pointer tabanlı tutamak: fare, kalem ve dokunmatik; ok düğmeleri klavyede de kalır. */
export function bindSiteSectionDrag(list,{read,write,current,signal}){
 let active=null;
 const finish=cancel=>{
  if(!active)return;const {pointer,key,before}=active;active=null;
  if(list.hasPointerCapture(pointer))list.releasePointerCapture(pointer);
  if(cancel)write(before);else write(read());
  list.removeAttribute('data-site-dragging');list.querySelector('[data-site-drag="'+key+'"]')?.focus({preventScroll:true});
 };
 list.addEventListener('pointerdown',event=>{
  const handle=event.target.closest('[data-site-drag]');if(!handle||event.button!==0||!current())return;
  event.preventDefault();active={pointer:event.pointerId,key:handle.dataset.siteDrag,before:[...read()]};list.setPointerCapture(event.pointerId);list.dataset.siteDragging=active.key;
 },{signal});
 list.addEventListener('pointermove',event=>{
  if(!active||event.pointerId!==active.pointer||!current())return;event.preventDefault();
  const scroller=list.closest('.site-builder-fields-scroll');if(scroller){const box=scroller.getBoundingClientRect();if(event.clientY<box.top+30)scroller.scrollTop-=14;else if(event.clientY>box.bottom-30)scroller.scrollTop+=14;}
  const row=document.elementFromPoint(event.clientX,event.clientY)?.closest('[data-site-section-row]');if(!row||!list.contains(row)||row.dataset.siteSectionRow===active.key)return;
  const rect=row.getBoundingClientRect(),next=moveSiteSection(read(),active.key,row.dataset.siteSectionRow,event.clientY>rect.top+rect.height/2);
  if(JSON.stringify(next)!==JSON.stringify(read()))write(next);
 },{signal});
 list.addEventListener('pointerup',event=>{if(active?.pointer===event.pointerId)finish(false);},{signal});
 list.addEventListener('pointercancel',()=>finish(true),{signal});
 list.addEventListener('lostpointercapture',()=>finish(true),{signal});
 list.addEventListener('keydown',event=>{if(active&&event.key==='Escape'){event.preventDefault();event.stopPropagation();finish(true);}},{signal});
 signal.addEventListener('abort',()=>{active=null;},{once:true});
}
