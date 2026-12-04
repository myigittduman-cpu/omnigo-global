/** Keep equal column boundaries across the desktop navigation rows. */
export function bindWorkspaceMenuColumns(holder,signal,mobile){
 const rows=()=>[...holder.querySelectorAll('.workspace-directory-links')];
 const measure=()=>{
  if(mobile.matches)return;
  const strips=rows(),widths=[];
  for(const row of strips){
   for(const [index,button] of [...row.children].slice(0,-1).entries()){
    const style=getComputedStyle(button);
    const children=[...button.children].map(child=>child.getBoundingClientRect().width).filter(Boolean);
    const insets=[style.paddingLeft,style.paddingRight,style.borderLeftWidth,style.borderRightWidth];
    const width=children.reduce((sum,value)=>sum+value,0)
     +insets.reduce((sum,value)=>sum+parseFloat(value),0)
     +Math.max(0,children.length-1)*(parseFloat(style.columnGap)||0);
    widths[index]=Math.max(widths[index]??0,Math.ceil(width));
   }
  }
  for(const row of strips){
   // The final link has no following divider. Size it to its label and omit unused tracks.
   const columns=[...widths.slice(0,row.childElementCount-1).map(width=>width+'px'),'max-content'].join(' ');
   if(columns!==row.style.getPropertyValue('--workspace-menu-columns')){
    row.style.setProperty('--workspace-menu-columns',columns);
   }
  }
 };
 const observer=new ResizeObserver(measure);
 const refresh=()=>{
  observer.disconnect();
  for(const item of holder.querySelectorAll('.menu-copy,[data-question-count],[data-request-count]'))observer.observe(item);
  measure();
 };
 mobile.addEventListener('change',measure,{signal});
 signal.addEventListener('abort',()=>observer.disconnect(),{once:true});
 return refresh;
}
