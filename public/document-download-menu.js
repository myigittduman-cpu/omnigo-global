export function bindDocumentDownloadMenu(root){
 let active;
 const position=()=>{
  if(!active)return;
  const {trigger,panel}=active;
  if(!trigger.isConnected){close();return;}
  const rect=trigger.getBoundingClientRect(),edge=8,gap=6;
  const viewport=root.documentElement;
  const left=Math.max(edge,Math.min(rect.left,viewport.clientWidth-panel.offsetWidth-edge));
  const below=viewport.clientHeight-rect.bottom-edge-gap,above=rect.top-edge-gap;
  const shortcut=trigger.hasAttribute('data-workspace-shortcut-toggle');
  if(shortcut){
   const look=root.defaultView.getComputedStyle(trigger.querySelector('.menu-copy')??trigger);
   Object.assign(panel.style,{fontFamily:look.fontFamily,fontSize:look.fontSize,fontWeight:look.fontWeight,lineHeight:look.lineHeight});
  }
  const minimumBelow=shortcut?Math.min(88,panel.scrollHeight):panel.scrollHeight;
  const opensAbove=below<minimumBelow&&above>below;
  panel.style.maxBlockSize=`${Math.max(0,opensAbove?above:below)}px`;
  panel.style.left=`${left}px`;
  panel.style.top=`${opensAbove?rect.top-gap-panel.offsetHeight:rect.bottom+gap}px`;
 };
 const close=({restoreFocus=false}={})=>{
  if(!active)return;
  const {trigger,panel}=active;active=undefined;
  if(typeof panel.hidePopover==='function'&&panel.matches(':popover-open'))panel.hidePopover();
  panel.hidden=true;trigger.setAttribute('aria-expanded','false');
  if(restoreFocus&&trigger.isConnected)trigger.focus({preventScroll:true});
 };
 const activeShortcut=()=>active?.trigger.hasAttribute('data-workspace-shortcut-toggle');
 root.addEventListener('pointerdown',event=>{
  if(activeShortcut()&&!active.trigger.contains(event.target)&&!active.panel.contains(event.target))close();
 },true);
 root.addEventListener('visibilitychange',()=>{
  if(root.hidden&&activeShortcut())close();
 });
 root.addEventListener('click',event=>{
  const trigger=event.target.closest('[data-download-menu-toggle],[data-workspace-shortcut-toggle]');
  if(active?.panel.contains(event.target)){
   const selection=active;
   if(event.target.closest('button:not(:disabled),a[href]'))setTimeout(()=>{if(active===selection)close({restoreFocus:true});},0);
   return;
  }
  if(trigger===active?.trigger){close();return;}
  close();
  if(!trigger)return;
  const panel=trigger.hasAttribute('data-workspace-shortcut-toggle')?root.getElementById(trigger.getAttribute('aria-controls')):trigger.nextElementSibling;
  if(!panel)return;
  active={trigger,panel};panel.hidden=false;trigger.setAttribute('aria-expanded','true');
  const nativePopover=typeof panel.showPopover==='function';
  if(nativePopover)panel.showPopover();
  position();
  if(nativePopover)panel.ontoggle=()=>{
   if(active?.panel===panel&&!panel.matches(':popover-open'))close();
  };
  panel.querySelector('button:not(:disabled),a[href]')?.focus({preventScroll:true});
 },true);
 root.addEventListener('keydown',event=>{
  if(event.key!=='Escape'||!active)return;
  event.preventDefault();event.stopPropagation();close({restoreFocus:true});
 },true);
 root.addEventListener('scroll',event=>{if(event.target!==active?.panel)position();},true);
 root.defaultView.addEventListener('resize',position);
}
