/** Keep equal column boundaries across the desktop navigation rows. */
export function bindWorkspaceMenuColumns(holder,signal,mobile){
 const rows=()=>[...holder.querySelectorAll('.workspace-directory-links')];
 const measure=()=>{
  const directory=holder.querySelector('#workspace-directory');
  if(!directory||mobile.matches)return;
  const widths=[];
  for(const row of rows()){
   for(const [index,button] of [...row.children].entries()){
    const style=getComputedStyle(button);
    const children=[...button.children].map(child=>child.getBoundingClientRect().width).filter(Boolean);
    const insets=[style.paddingLeft,style.paddingRight,style.borderLeftWidth,style.borderRightWidth];
    const width=children.reduce((sum,value)=>sum+value,0)
     +insets.reduce((sum,value)=>sum+parseFloat(value),0)
     +Math.max(0,children.length-1)*(parseFloat(style.columnGap)||0);
    widths[index]=Math.max(widths[index]??0,Math.ceil(width));
   }
  }
  const columns=widths.map(width=>width+'px').join(' ');
  if(columns!==directory.style.getPropertyValue('--workspace-menu-columns')){
   directory.style.setProperty('--workspace-menu-columns',columns);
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
 holder.addEventListener('scroll',event=>{
  const row=event.target;
  if(mobile.matches||!row.matches?.('.workspace-directory-links'))return;
  for(const peer of rows()){
   if(peer!==row&&Math.abs(peer.scrollLeft-row.scrollLeft)>1)peer.scrollLeft=row.scrollLeft;
  }
 },{capture:true,signal});
 return refresh;
}
