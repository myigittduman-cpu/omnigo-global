const verticalOverflow=/^(auto|scroll|overlay)$/;
const nativeControls='textarea,select,input[type=number],[contenteditable]:not([contenteditable=false]),[data-native-scroll]';

function wheelDistance(event,viewport){
 const mode=event.deltaMode;
 const {deltaX,deltaY,wheelDeltaY}=event;
 if(!deltaY||Math.abs(deltaX)>.5||event.ctrlKey||event.shiftKey||event.altKey||event.metaKey)return 0;
 if(mode===1)return deltaY*24;
 if(mode===2)return deltaY*viewport*.85;
 // Chromium reports physical mouse notches in 120-unit steps. Leave precision gestures native.
 return mode===0&&Math.abs(deltaY)>=48&&wheelDeltaY&&wheelDeltaY%120===0?deltaY:0;
}

function findViewport(event,doc,view,distance){
 const path=event.composedPath();
 if(path[0]?.closest?.(nativeControls))return null;
 for(const node of path){
  if(!(node instanceof view.Element))continue;
  const root=node===doc.scrollingElement,limit=node.scrollHeight-node.clientHeight;
  if(node===doc.body&&!root)continue;
  if(limit>1){
   const style=view.getComputedStyle(node);
   if(verticalOverflow.test(style.overflowY)||root&&style.overflowY==='visible'){
    if(style.scrollSnapType&&style.scrollSnapType!=='none')return null;
    if(distance>0?node.scrollTop<limit-1:node.scrollTop>1)return {node,limit};
    if(/^(contain|none)$/.test(style.overscrollBehaviorY))return null;
   }
  }
  if(node.matches('dialog[open]'))return null;
 }
 return null;
}

export function observeVerticalWheel(doc,reduced){
 const view=doc?.defaultView;
 if(!view?.requestAnimationFrame)return ()=>{};
 let frame=0,scroll=null;

 function stop(){
  if(frame)view.cancelAnimationFrame(frame);
  frame=0;
  scroll=null;
 }

 function move(time){
  frame=0;
  if(!scroll||!scroll.node.isConnected||reduced()||Math.abs(scroll.node.scrollTop-scroll.written)>2){
   stop();
   return;
  }
  const elapsed=Math.max(1,Math.min(48,time-scroll.time));
  const remaining=scroll.goal-scroll.position;
  const done=Math.abs(remaining)<.8;
  scroll.position=done?scroll.goal:scroll.position+remaining*(-Math.expm1(-elapsed/30));
  scroll.time=time;
  scroll.node.scrollTo({top:scroll.position,behavior:'instant'});
  scroll.written=scroll.node.scrollTop;
  if(done)scroll=null;
  else frame=view.requestAnimationFrame(move);
 }

 function wheel(event){
  if(event.defaultPrevented||!event.cancelable||reduced()){stop();return;}
  const distance=wheelDistance(event,view.innerHeight);
  const viewport=distance&&findViewport(event,doc,view,distance);
  if(!viewport){stop();return;}
  const {node,limit}=viewport;
  event.preventDefault();
  if(scroll?.node!==node||Math.abs(scroll.written-node.scrollTop)>2){
   stop();
   const top=node.scrollTop;
   scroll={node,position:top,written:top,goal:top,time:view.performance.now()};
  }
  const reversing=Math.sign(scroll.goal-scroll.position)===-Math.sign(distance);
  const origin=reversing?scroll.position:scroll.goal;
  const maxStep=node.clientHeight*1.5;
  scroll.goal=Math.min(limit,Math.max(0,origin+Math.max(-maxStep,Math.min(maxStep,distance))));
  if(!frame)frame=view.requestAnimationFrame(move);
 }
 doc.addEventListener('wheel',wheel,{capture:true,passive:false});
 doc.addEventListener('pointerdown',stop,true);
 doc.addEventListener('keydown',stop,true);
 return ()=>{
  stop();
  doc.removeEventListener('wheel',wheel,true);
  doc.removeEventListener('pointerdown',stop,true);
  doc.removeEventListener('keydown',stop,true);
 };
}
