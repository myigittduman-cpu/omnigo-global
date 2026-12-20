/** Align dividers across rows. Wrap multi-word labels before breaking single words. */
export function workspaceMenuTracks(strips){
 const shared=[];
 for(const {widths} of strips){
  for(const [index,{preferred,minimum}] of widths.slice(0,-1).entries()){
   shared[index]={
    preferred:Math.max(shared[index]?.preferred??0,preferred),
    minimum:Math.max(shared[index]?.minimum??0,minimum)
   };
  }
 }
 let growth=1,scale=1;
 const rows=strips.map(({width,gap,widths})=>{
  if(!widths.length)return [];
  // The final item has no following divider, so it can use its own width.
  const tracks=[...shared.slice(0,widths.length-1),widths.at(-1)];
  const available=Math.max(0,width-(tracks.length-1)*gap);
  const minimum=tracks.reduce((sum,track)=>sum+track.minimum,0);
  const preferred=tracks.reduce((sum,track)=>sum+track.preferred,0);
  if(minimum>available){growth=0;scale=Math.min(scale,available/minimum);}
  else if(preferred>available)growth=Math.min(growth,(available-minimum)/(preferred-minimum));
  return tracks;
 });
 return rows.map((tracks,index)=>{
  if(!tracks.length)return [];
  const {width,gap}=strips[index];
  const scaled=tracks.map(({preferred,minimum})=>Math.floor((minimum*scale+(preferred-minimum)*growth)*100)/100);
  const used=scaled.reduce((sum,value)=>sum+value,0)+(scaled.length-1)*gap;
  const last=scaled.length-1;
  scaled[last]=Math.min(tracks[last].preferred,scaled[last]+Math.max(0,width-used));
  return scaled;
 });
}

export function bindWorkspaceMenuColumns(holder,signal,mobile){
 const rows=()=>[...holder.querySelectorAll('.workspace-directory-links')];
 const textMeasure=holder.ownerDocument.createElement('canvas').getContext('2d');
 const pixels=value=>parseFloat(value)||0;
 const preferredWidth=(button,wrapWords)=>{
  const style=getComputedStyle(button);
  const caption=button.querySelector('[data-workspace-menu-label]');
  const font=getComputedStyle(caption);
  textMeasure.font=`${font.fontStyle} ${font.fontWeight} ${font.fontSize} ${font.fontFamily}`;
  if('letterSpacing' in textMeasure)textMeasure.letterSpacing=font.letterSpacing==='normal'?'0px':font.letterSpacing;
  const label=caption.textContent.trim();
  const textWidth=textMeasure.measureText(label).width;
  const longestWord=wrapWords&&label.includes(' ')?Math.max(...label.split(/\s+/).map(word=>textMeasure.measureText(word).width)):textWidth;
  const controls=[...button.children].filter(child=>!child.classList.contains('menu-copy'))
   .map(child=>child.getBoundingClientRect().width).filter(Boolean);
  const insets=[style.paddingLeft,style.paddingRight,style.borderLeftWidth,style.borderRightWidth];
  const extraWidth=controls.reduce((sum,width)=>sum+width,0)
   +insets.reduce((sum,value)=>sum+pixels(value),0)+controls.length*pixels(style.columnGap);
  return {preferred:Math.ceil(textWidth+extraWidth),minimum:Math.ceil(longestWord+extraWidth)};
 };
 const measure=()=>{
  if(mobile.matches)return;
  // A fifth management entry makes the long questions label a shared column.
  const wrapWords=Boolean(holder.querySelector('[data-nav="inbox"]+[data-nav="shopify"]'));
  const strips=rows().filter(row=>row.clientWidth).map(row=>({
   row,width:row.clientWidth,gap:pixels(getComputedStyle(row).columnGap),
   widths:[...row.children].map(button=>preferredWidth(button,wrapWords))
  }));
  const tracks=workspaceMenuTracks(strips);
  for(const [index,{row}] of strips.entries()){
   const columns=tracks[index].map(width=>width+'px').join(' ');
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
