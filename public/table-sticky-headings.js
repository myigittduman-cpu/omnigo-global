const clipping=/^(auto|scroll|hidden|clip|overlay)$/;
const scrollable=/^(auto|scroll|overlay)$/;
const headingSelector='table:not([data-local-sticky-head]) > thead';
const fittedViewport='data-portal-table-fits';

// An empty overflow:auto viewport still captures position:sticky in both axes.
// Only release the table's own wrapper while it has no scroll range.
function syncViewports(heads,previous,view){
 const next=new Set();
 for(const head of heads){
  const table=head.parentElement,frame=table.parentElement;
  if(!frame?.classList.contains('corporate-table-viewport')||!frame.clientWidth||!frame.clientHeight)continue;
  if(!previous.has(frame)&&view.getComputedStyle(frame).overflowX!=='auto')continue;
  if(frame.scrollWidth>frame.clientWidth||frame.scrollHeight>frame.clientHeight||
     table.offsetWidth>frame.clientWidth||table.offsetHeight>frame.clientHeight)continue;
  next.add(frame);
 }
 for(const frame of previous)if(!next.has(frame))frame.removeAttribute(fittedViewport);
 for(const frame of next)if(!previous.has(frame))frame.setAttribute(fittedViewport,'');
 return next;
}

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
 for(const name of ['start','end','travel','source'])head.style.removeProperty('--portal-table-head-'+name);
}

export function observeTableHeadings(root){
 const doc=root.ownerDocument,view=doc?.defaultView;
 if(!view?.ResizeObserver||!view.IntersectionObserver||!view.MutationObserver)return ()=>{};
 let scheduled=0,dirty=true;
 const supportsTimeline=view.CSS?.supports('animation-timeline: --portal-table-scroll')&&
  view.CSS?.supports('scroll-timeline-name: --portal-table-scroll')&&
  view.CSS?.supports('animation-range: 10px 100px');
 const known=new Map(),visible=new Set();
 const timelineSources=new Set(),layoutNodes=new Set();
 let fitted=new Set();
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
  if(!records.some(record=>record.type==='attributes'||[...record.addedNodes,...record.removedNodes].some(containsHeading)))return;
  dirty=true;schedule();
 });

 function sync(){
  const next=new Set();
  const nextSources=new Set();
  const nextLayout=new Set();
  const heads=[...root.querySelectorAll(headingSelector)].filter(head=>head.rows.length&&head.offsetWidth>1&&head.offsetHeight>1);
  if(view.CSS?.supports('overflow: clip'))fitted=syncViewports(heads,fitted,view);
  for(const head of heads){
   const table=head.parentElement;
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
   const surface=table.closest('dialog')||table.closest('.workspace');
   item.header=surface?.querySelector(':scope > [data-workspace-heading],:scope > .main > .workspace-content-actions > [data-workspace-heading]')||
    surface?.querySelector('.dialog-head,.workspace-navigation-header,.admin-navigation-header');
   const containers=item.parents.filter(parent=>parent.overflow!=='clip');
   const vertical=containers.find(({el,overflow})=>scrollable.test(overflow)&&el.scrollHeight>el.clientHeight+1);
   item.scroller=vertical?.el;
   item.useNative=!containers.length||vertical===containers[0];
   if(item.header)nextLayout.add(item.header);
   for(let element=table.parentElement;element&&element!==doc.body;element=element.parentElement){
    nextLayout.add(element);
    if(element===item.scroller)break;
   }
   if(supportsTimeline&&!item.useNative&&item.scroller)nextSources.add(item.scroller);
  }
  for(const [table,item] of known)if(!next.has(table)){
   intersection.unobserve(table);resize.unobserve(table);visible.delete(item);known.delete(table);
   clear(item);
  }
  for(const source of timelineSources)if(!nextSources.has(source))source.removeAttribute('data-portal-table-scroll');
  for(const source of nextSources)if(!timelineSources.has(source))source.setAttribute('data-portal-table-scroll','');
  timelineSources.clear();
  for(const source of nextSources)timelineSources.add(source);
  for(const node of layoutNodes)if(!nextLayout.has(node))resize.unobserve(node);
  // Compact headings change padding while their content box stays the same.
  for(const node of nextLayout)if(!layoutNodes.has(node))resize.observe(node,{box:'border-box'});
  layoutNodes.clear();
  for(const node of nextLayout)layoutNodes.add(node);
 }

 function measure(item){
  const {head,table,parents,header,scroller,useNative}=item;
  const rect=head.getBoundingClientRect(),tableRect=table.getBoundingClientRect();
  const base=tableRect.top+item.headingOffset;
  let top=0,bottom=view.innerHeight;
  for(const {el} of parents){
   const y=el.getBoundingClientRect().top+el.clientTop;
   top=Math.max(top,y);
   bottom=Math.min(bottom,y+el.clientHeight);
  }
  const origin=scroller?scroller.getBoundingClientRect().top+scroller.clientTop:0;
  let inset=0;
  const headerStyle=header&&view.getComputedStyle(header);
  if(headerStyle){
   const edge=header.getBoundingClientRect();
   if(headerStyle.position==='sticky'&&(!scroller||scroller.contains(header))&&headerStyle.top!=='auto'){
    inset=Math.max(0,(parseFloat(headerStyle.top)||0)+edge.height);
   }else if(headerStyle.position==='fixed'&&edge.top<=origin+1&&edge.bottom>origin){
    inset=edge.bottom-origin;
   }
  }
  top=Math.max(top,origin+inset);
  const shift=rect.height&&top<bottom?Math.max(0,Math.min(top,tableRect.bottom-rect.height)-base):0;
  // A horizontal wrapper still clips the table, but the heading follows the
  // outer vertical scroll source directly, including the desktop app's viewport.
  const travel=Math.max(0,tableRect.bottom-rect.height-base);
  const timeline=supportsTimeline&&!useNative&&travel>0;
  const start=timeline?base-origin+(scroller?scroller.scrollTop:view.scrollY)-inset:0;
  return {shift:!useNative&&!timeline&&shift>.5?shift:0,native:useNative,timeline,start,travel,
   top:inset,source:scroller?'--portal-table-scroll':'scroll(root block)'};
 }

 function update(){
  scheduled=0;
  const layoutChanged=dirty;
  if(dirty){dirty=false;sync();}
  const targets=layoutChanged?[...known.values()]:[...visible].filter(item=>!item.native&&!item.timeline);
  const positions=targets.map(item=>[item,measure(item)]);
  for(const [item,{shift,native,timeline,start,travel,top,source}] of positions){
   if(item.native===native&&item.timeline===timeline&&item.shift===shift&&item.top===top&&item.start===start&&item.travel===travel&&item.source===source)continue;
   if(item.native!==native)item.head.toggleAttribute('data-portal-table-head-native',native);
   if(item.timeline!==timeline)item.head.toggleAttribute('data-portal-table-head-timeline',timeline);
   if(Boolean(item.shift)!==Boolean(shift))item.head.toggleAttribute('data-portal-table-head-pinned',shift>0);
   if(timeline&&(!item.timeline||item.start!==start||item.travel!==travel||item.source!==source)){
    item.head.style.setProperty('--portal-table-head-start',start+'px');
    item.head.style.setProperty('--portal-table-head-end',start+travel+'px');
    item.head.style.setProperty('--portal-table-head-travel',travel+'px');
    item.head.style.setProperty('--portal-table-head-source',source);
   }
   if(native&&(item.top!==top||!item.native))item.head.style.setProperty('--portal-table-head-native-top',top+'px');
   if(!native&&item.native)item.head.style.removeProperty('--portal-table-head-native-top');
   if(shift>0)item.head.style.setProperty('--portal-table-head-offset',shift+'px');
   else if(item.shift>0)item.head.style.removeProperty('--portal-table-head-offset');
   Object.assign(item,{shift,native,timeline,start,travel,top,source});
  }
 }
 mutations.observe(root,{childList:true,subtree:true,attributes:true,attributeFilter:['open','hidden']});
 const onScroll=()=>{if([...visible].some(item=>!item.native&&!item.timeline))schedule();};
 view.addEventListener('scroll',onScroll,{capture:true,passive:true});
 const onResize=()=>{dirty=true;schedule();};
 view.addEventListener('resize',onResize,{passive:true});
 schedule();
 return ()=>{
  view.cancelAnimationFrame(scheduled);
  view.removeEventListener('scroll',onScroll,true);
  view.removeEventListener('resize',onResize);
  mutations.disconnect();resize.disconnect();intersection.disconnect();
  for(const item of known.values())clear(item);
  for(const frame of fitted)frame.removeAttribute(fittedViewport);
  for(const source of timelineSources)source.removeAttribute('data-portal-table-scroll');
 };
}
