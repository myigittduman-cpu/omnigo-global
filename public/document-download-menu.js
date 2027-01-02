// Hint static modules only on actual output controls. No store requests or document data.
function bindOutputResources(root){
 if(!root.head||root.defaultView?.navigator?.connection?.saveData)return;
 const pending=new Set();
 function hint(path){
  if(pending.has(path))return;
  const link=root.createElement('link');
  link.rel='modulepreload';
  link.href=new URL(path,import.meta.url).href;
  link.fetchPriority='low';
  link.onerror=()=>{link.remove();pending.delete(path);};
  pending.add(path);root.head.append(link);
 }
 function prepare(event){
  const button=event.target.closest?.('button[data-output-kind]:not(:disabled)');
  if(!button)return;
  const kind=button.dataset.outputKind;
  if(button.matches('[data-upcoming-share],[data-upcoming-download],[data-upcoming-print]'))hint('./upcoming-payment-export.js');
  if(button.matches('[data-upcoming-excel]'))hint('./upcoming-payment-workbook.js');
  if(kind==='print')hint('./vendor/document-pdf-6.4.299.js');
  if(button.matches('[data-archive-print],[data-archive-share],[data-file-center-download],[data-document-share],[data-document-print],[data-document-pdf]'))return;
  if(button.hasAttribute('data-table-page-output'))hint('./table-page-output.js');
  if(kind==='excel')hint('./vendor/report-xlsx-070.js');
  else{
   hint('./vendor/report-pdf-070.js');
   hint('./vendor/report-font-070.js');
  }
 }
 for(const event of ['pointerover','pointerdown','focusin'])root.addEventListener(event,prepare,{passive:true,capture:true});
}

export function bindDocumentDownloadMenu(root){
 bindOutputResources(root);
 const edge=8,gap=6,shortcutHeight=88;
 let active;
 const position=()=>{
  if(!active)return;
  const {trigger,panel,sellerPanel}=active;
  if(!trigger.isConnected){close();return;}
  const rect=trigger.getBoundingClientRect();
  const viewport=root.documentElement;
  const left=Math.max(edge,Math.min(rect.left,viewport.clientWidth-panel.offsetWidth-edge));
  const below=viewport.clientHeight-rect.bottom-edge-gap,above=rect.top-edge-gap;
  if(sellerPanel&&(above<=0||rect.top>=viewport.clientHeight)){close();return;}
  const shortcut=trigger.hasAttribute('data-workspace-shortcut-toggle');
  if(shortcut){
   const look=root.defaultView.getComputedStyle(trigger.querySelector('.menu-copy')??trigger);
   Object.assign(panel.style,{fontFamily:look.fontFamily,fontSize:look.fontSize,fontWeight:look.fontWeight,lineHeight:look.lineHeight});
  }
  const minimumBelow=shortcut?Math.min(shortcutHeight,panel.scrollHeight):panel.scrollHeight;
  const opensAbove=sellerPanel||(below<minimumBelow&&above>below);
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
  const sellerPanel=panel.id==='workspace-shortcuts-marketplaces';
  // Reveal only the missing space above the button, including in nested scroll containers.
  const requiredTop=edge+gap+shortcutHeight;
  if(sellerPanel&&trigger.getBoundingClientRect().top<requiredTop){
   const margin=trigger.style.scrollMarginTop;
   trigger.style.scrollMarginTop=requiredTop+'px';
   try{trigger.scrollIntoView({block:'nearest',inline:'nearest',behavior:'instant'});}
   finally{trigger.style.scrollMarginTop=margin;}
  }
  active={trigger,panel,sellerPanel};panel.hidden=false;trigger.setAttribute('aria-expanded','true');
  const nativePopover=typeof panel.showPopover==='function';
  if(nativePopover)panel.showPopover();
  if(sellerPanel)panel.scrollTop=0;
  position();
  if(!active)return;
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
