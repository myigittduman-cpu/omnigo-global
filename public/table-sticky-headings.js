const clipping=/^(auto|scroll|hidden|clip|overlay)$/;
const scrollable=/^(auto|scroll|overlay)$/;
const headingSelector='table:not([data-local-sticky-head]) > thead';

function clippingParents(head,doc,view){
 const parents=[];
 for(let el=head.parentElement?.parentElement;el&&el!==doc.body;el=el.parentElement){
  const style=view.getComputedStyle(el);
  if(style.display!=='contents'&&clipping.test(style.overflowY))parents.push({el,overflow:style.overflowY});
 }
 return parents;
}

function clear(item){
 const {head}=item;
 head.removeAttribute('data-portal-table-head');
 head.removeAttribute('data-portal-table-head-native');
 head.removeAttribute('data-portal-table-head-pinned');
 head.removeAttribute('data-portal-table-head-timeline');
 head.style.removeProperty('--portal-table-head-offset');
 head.style.removeProperty('--portal-table-head-native-top');
 for(const name of ['start','end','travel'])head.style.removeProperty('--portal-table-head-'+name);
}

export function observeTableHeadings(root){
 const doc=root.ownerDocument,view=doc?.defaultView;
 if(!view?.ResizeObserver||!view.IntersectionObserver||!view.MutationObserver)return ()=>{};
 let scheduled=0,dirty=true;
 const supportsTimeline=view.CSS?.supports('animation-timeline: scroll(root block)')&&
  view.CSS?.supports('animation-range: 10px 100px');
 const known=new Map(),visible=new Set();
 const schedule=()=>{if(!scheduled)scheduled=view.requestAnimationFrame(update);};
 const intersection=new view.IntersectionObserver(entries=>{
  for(const entry of entries){
   const item=known.get(entry.target);
   if(!item)continue;
   if(entry.isIntersecting)visible.add(item);else visible.delete(item);
  }
  schedule();
 });
 const resize=new view.ResizeObserver(()=>{dirty=true;schedule();});
 const containsHeading=node=>node.nodeType===1&&(node.matches('table,thead')||node.querySelector(headingSelector));
 const mutations=new view.MutationObserver(records=>{
  if(!records.some(record=>[...record.addedNodes,...record.removedNodes].some(containsHeading)))return;
  dirty=true;schedule();
 });

 function sync(){
  const next=new Set();
  for(const head of root.querySelectorAll(headingSelector)){
   const table=head.parentElement;
   if(!head.rows.length||head.offsetWidth<=1||head.offsetHeight<=1)continue;
   next.add(table);
   let item=known.get(table);
   if(!item||item.head!==head){
    const wasVisible=visible.delete(item);
    if(item)clear(item);
    item={head,table,shift:0,native:false,top:0};
    if(wasVisible)visible.add(item);
    known.set(table,item);
    head.setAttribute('data-portal-table-head','');
    item.headingOffset=head.getBoundingClientRect().top-table.getBoundingClientRect().top;
    intersection.observe(table);resize.observe(table);
   }
   item.parents=clippingParents(head,doc,view);
   item.header=(table.closest('dialog')||table.closest('.workspace'))?.querySelector('.dialog-head,.workspace-navigation-header,.admin-navigation-header');
  }
  for(const [table,item] of known)if(!next.has(table)){
   intersection.unobserve(table);resize.unobserve(table);visible.delete(item);known.delete(table);
   clear(item);
  }
 }

 function measure(item){
  const {head,table,parents,header}=item;
  const rect=head.getBoundingClientRect(),tableRect=table.getBoundingClientRect();
  const base=tableRect.top+item.headingOffset;
  let top=0,bottom=view.innerHeight;
  for(const {el} of parents){
   const y=el.getBoundingClientRect().top+el.clientTop;
   top=Math.max(top,y);
   bottom=Math.min(bottom,y+el.clientHeight);
  }
  const scrollParents=parents.filter(parent=>parent.overflow!=='clip');
  const container=scrollParents[0];
  // Native sticky is tied to the nearest scroll container, including horizontal-only wrappers.
  const native=!container||(scrollParents.length===1&&scrollable.test(container.overflow)&&container.el.scrollHeight>container.el.clientHeight+1);
  const origin=container?container.el.getBoundingClientRect().top+container.el.clientTop:0;
  const fixedHeader=header&&['fixed','sticky'].includes(view.getComputedStyle(header).position);
  if(fixedHeader){
   const edge=header.getBoundingClientRect();
   if(edge.top<=top+1&&edge.bottom>top)top=edge.bottom;
  }
  const shift=rect.height&&top<bottom?Math.max(0,Math.min(top,tableRect.bottom-rect.height)-base):0;
  // A horizontal wrapper must remain scrollable. Let the browser track the page's
  // vertical scroll directly so the heading stays in phase with the table.
  const timeline=supportsTimeline&&!native&&!fixedHeader&&
   scrollParents.every(({el})=>el.scrollHeight<=el.clientHeight+1);
  const start=timeline?base+view.scrollY:0;
  const travel=timeline?Math.max(0,tableRect.bottom-rect.height-base):0;
  return {shift:shift>.5?shift:0,native,timeline:Boolean(timeline&&travel>0),start,travel,top:Math.max(0,top-origin)};
 }

 function update(){
  scheduled=0;
  if(dirty){dirty=false;sync();}
  const positions=[...visible].map(item=>[item,measure(item)]);
  for(const [item,{shift,native,timeline,start,travel,top}] of positions){
   if(item.native===native&&item.timeline===timeline&&item.shift===shift&&item.top===top&&item.start===start&&item.travel===travel)continue;
   if(item.native!==native)item.head.toggleAttribute('data-portal-table-head-native',native);
   if(item.timeline!==timeline)item.head.toggleAttribute('data-portal-table-head-timeline',timeline);
   if(Boolean(item.shift)!==Boolean(shift))item.head.toggleAttribute('data-portal-table-head-pinned',shift>0);
   if(timeline&&(!item.timeline||item.start!==start||item.travel!==travel)){
    item.head.style.setProperty('--portal-table-head-start',start+'px');
    item.head.style.setProperty('--portal-table-head-end',start+travel+'px');
    item.head.style.setProperty('--portal-table-head-travel',travel+'px');
   }
   if(native&&(item.top!==top||!item.native))item.head.style.setProperty('--portal-table-head-native-top',top+'px');
   if(!native&&item.native)item.head.style.removeProperty('--portal-table-head-native-top');
   if(!native&&!timeline&&shift>0)item.head.style.setProperty('--portal-table-head-offset',shift+'px');
   else if(!item.native&&item.shift>0)item.head.style.removeProperty('--portal-table-head-offset');
   Object.assign(item,{shift,native,timeline,start,travel,top});
  }
 }
 mutations.observe(root,{childList:true,subtree:true});
 view.addEventListener('scroll',schedule,{capture:true,passive:true});
 const onResize=()=>{dirty=true;schedule();};
 view.addEventListener('resize',onResize,{passive:true});
 schedule();
 return ()=>{
  view.cancelAnimationFrame(scheduled);
  view.removeEventListener('scroll',schedule,true);
  view.removeEventListener('resize',onResize);
  mutations.disconnect();resize.disconnect();intersection.disconnect();
  for(const item of known.values())clear(item);
 };
}
