/** Keep equal column boundaries across the desktop navigation rows. */
export function bindWorkspaceMenuColumns(holder,signal,mobile){
 const rows=()=>[...holder.querySelectorAll('.workspace-directory-links')];
 const textRange=holder.ownerDocument.createRange();
 const pixels=value=>parseFloat(value)||0;
 const preferredWidth=button=>{
  const style=getComputedStyle(button);
  const caption=button.querySelector('[data-workspace-menu-label]');
  textRange.selectNodeContents(caption);
  const controls=[...button.children].filter(child=>!child.classList.contains('menu-copy'))
   .map(child=>child.getBoundingClientRect().width).filter(Boolean);
  const insets=[style.paddingLeft,style.paddingRight,style.borderLeftWidth,style.borderRightWidth];
  return Math.ceil(textRange.getBoundingClientRect().width+controls.reduce((sum,width)=>sum+width,0)
   +insets.reduce((sum,value)=>sum+pixels(value),0)+controls.length*pixels(style.columnGap));
 };
 const measure=()=>{
  if(mobile.matches)return;
  const sharedWidths=[];
  const strips=rows().filter(row=>row.clientWidth).map(row=>({row,widths:[...row.children].map(preferredWidth)}));
  for(const {widths} of strips){
   for(const [index,width] of widths.slice(0,-1).entries()){
    sharedWidths[index]=Math.max(sharedWidths[index]??0,width);
   }
  }
  let scale=1;
  for(const strip of strips){
   const {row,widths}=strip;
   // The final item has no divider after it and only needs room for its own label.
   strip.tracks=[...sharedWidths.slice(0,widths.length-1),widths.at(-1)];
   const gaps=(widths.length-1)*pixels(getComputedStyle(row).columnGap);
   const available=Math.max(0,row.clientWidth-gaps);
   scale=Math.min(scale,available/strip.tracks.reduce((sum,width)=>sum+width,0));
  }
  for(const {row,tracks} of strips){
   const columns=tracks.map(width=>Math.floor(width*scale*100)/100+'px').join(' ');
   if(columns!==row.style.getPropertyValue('--workspace-menu-columns')){
    row.style.setProperty('--workspace-menu-columns',columns);
   }
  }
 };
 const observer=new ResizeObserver(measure);
 const captions=new MutationObserver(measure);
 const refresh=()=>{
  observer.disconnect();
  for(const item of holder.querySelectorAll('.workspace-directory-links,.workspace-menu-icon,.menu-copy,[data-question-count],[data-request-count]'))observer.observe(item);
  measure();
 };
 captions.observe(holder,{childList:true,characterData:true,subtree:true});
 mobile.addEventListener('change',measure,{signal});
 signal.addEventListener('abort',()=>{observer.disconnect();captions.disconnect();},{once:true});
 return refresh;
}
