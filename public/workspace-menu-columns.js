/** Keep equal column boundaries across the desktop navigation rows. */
export function bindWorkspaceMenuColumns(holder,signal,mobile){
 const rows=()=>[...holder.querySelectorAll('.workspace-directory-links')];
 const textMeasure=holder.ownerDocument.createElement('canvas').getContext('2d');
 const pixels=value=>parseFloat(value)||0;
 const preferredWidth=button=>{
  const style=getComputedStyle(button);
  const caption=button.querySelector('[data-workspace-menu-label]');
  const font=getComputedStyle(caption);
  textMeasure.font=`${font.fontStyle} ${font.fontWeight} ${font.fontSize} ${font.fontFamily}`;
  if('letterSpacing' in textMeasure)textMeasure.letterSpacing=font.letterSpacing==='normal'?'0px':font.letterSpacing;
  const textWidth=textMeasure.measureText(caption.textContent.trim()).width;
  const controls=[...button.children].filter(child=>!child.classList.contains('menu-copy'))
   .map(child=>child.getBoundingClientRect().width).filter(Boolean);
  const insets=[style.paddingLeft,style.paddingRight,style.borderLeftWidth,style.borderRightWidth];
  return Math.ceil(textWidth+controls.reduce((sum,width)=>sum+width,0)
   +insets.reduce((sum,value)=>sum+pixels(value),0)+controls.length*pixels(style.columnGap));
 };
 const measure=()=>{
  if(mobile.matches)return;
  const sharedWidths=[];
  const strips=rows().filter(row=>row.clientWidth).map(row=>({row,width:row.clientWidth,gap:pixels(getComputedStyle(row).columnGap),widths:[...row.children].map(preferredWidth)}));
  for(const {widths} of strips){
   for(const [index,width] of widths.slice(0,-1).entries()){
    sharedWidths[index]=Math.max(sharedWidths[index]??0,width);
   }
  }
  let scale=1;
  for(const strip of strips){
   const {width,gap,widths}=strip;
   // The final item has no divider after it and only needs room for its own label.
   strip.tracks=[...sharedWidths.slice(0,widths.length-1),widths.at(-1)];
   const available=Math.max(0,width-(widths.length-1)*gap);
   scale=Math.min(scale,available/strip.tracks.reduce((sum,width)=>sum+width,0));
  }
  for(const {row,width,gap,tracks} of strips){
   const scaled=tracks.map(width=>Math.floor(width*scale*100)/100);
   const used=scaled.reduce((sum,width)=>sum+width,0)+(scaled.length-1)*gap;
   const last=scaled.length-1;
   scaled[last]=Math.min(tracks[last],scaled[last]+Math.max(0,width-used));
   const columns=scaled.map(width=>width+'px').join(' ');
   if(columns!==row.style.getPropertyValue('--workspace-menu-columns')){
    row.style.setProperty('--workspace-menu-columns',columns);
   }
  }
 };
 let frame=0;
 const scheduleMeasure=()=>{if(!frame)frame=requestAnimationFrame(()=>{frame=0;measure();});};
 const observer=new ResizeObserver(scheduleMeasure);
 const captions=new MutationObserver(scheduleMeasure);
 const refresh=()=>{
  observer.disconnect();
  for(const item of holder.querySelectorAll('.workspace-directory-links,.workspace-menu-icon,[data-question-count],[data-request-count]'))observer.observe(item);
  measure();
 };
 captions.observe(holder,{childList:true,characterData:true,subtree:true});
 mobile.addEventListener('change',measure,{signal});
 holder.ownerDocument.addEventListener('omnigo:menu-appearance',measure,{signal});
 holder.ownerDocument.fonts?.ready.then(()=>{if(!signal.aborted)measure();});
 signal.addEventListener('abort',()=>{observer.disconnect();captions.disconnect();if(frame)cancelAnimationFrame(frame);},{once:true});
 return refresh;
}
