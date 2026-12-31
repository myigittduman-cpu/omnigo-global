// Use the portal's masked sphere above the original artwork. The arrow,
// frame and wordmark stay in the image and never participate in layout changes.
function animateGlobe(image){
 const entry=image.closest('.og-entry');
 const canvas=document.createElement('canvas');
 canvas.width=480;
 canvas.height=270;
 canvas.setAttribute('aria-hidden','true');
 canvas.className='og-login-globe';
 Object.assign(canvas.style,{position:'absolute',top:'0',pointerEvents:'none'});
 const reduced=matchMedia('(prefers-reduced-motion: reduce)');
 const forced=matchMedia('(forced-colors: active)');
 const root=document.documentElement;
 const events=new AbortController();
 let visible=false,disposed=false,frame=0,previous=0,angle=12,paint,loading;
 const staticLogo=()=>reduced.matches||forced.matches||root.dataset.reducedMotion==='true';
 const playing=()=>!disposed&&visible&&!document.hidden&&!staticLogo()&&!entry.classList.contains('og-paused');
 function draw(now){
  frame=0;
  // A frame may see the new media preference before the change event.
  if(!playing()){update();return;}
  if(!previous||now-previous>=40){
   angle=(angle+Math.min(now-(previous||now),100)*.015)%360;
   paint(angle);
   previous=now;
  }
  frame=requestAnimationFrame(draw);
 }
 function update(){
  if(disposed)return;
  canvas.hidden=staticLogo();
  if(!playing()){
   cancelAnimationFrame(frame);
   frame=previous=0;
   return;
  }
  if(paint){
   if(!frame)frame=requestAnimationFrame(draw);
   return;
  }
  loading??=import('./workspace-globe.js').then(({createWorkspaceGlobe})=>{
   if(disposed)return;
   paint=createWorkspaceGlobe(canvas);
   if(!paint){dispose();return;}
   image.after(canvas);
   update();
  }).catch(dispose);
 }
 // The emblem includes a bottom gutter. Match the image box, not the gutter.
 const size=new ResizeObserver(([{contentRect}])=>{
  canvas.style.width=contentRect.width+'px';
  canvas.style.height=contentRect.height+'px';
 });
 const viewport=new IntersectionObserver(([item])=>{visible=item.isIntersecting;update();});
 const preferences=new MutationObserver(update);
 function dispose(){
  disposed=true;
  cancelAnimationFrame(frame);
  events.abort();size.disconnect();viewport.disconnect();preferences.disconnect();
  canvas.remove();
 }
 function start(){
  if(disposed||!image.naturalWidth)return;
  size.observe(image);
  viewport.observe(image);
 }
 preferences.observe(entry,{attributes:true,attributeFilter:['class']});
 preferences.observe(root,{attributes:true,attributeFilter:['data-reduced-motion']});
 for(const mode of [reduced,forced])mode.addEventListener('change',update,{signal:events.signal});
 document.addEventListener('visibilitychange',update,{signal:events.signal});
 if(image.complete)start();
 else image.addEventListener('load',start,{once:true,signal:events.signal});
 return dispose;
}

// The store/session check decides asynchronously whether to render sign-in.
const main=document.querySelector('[data-management-main]');
if(main){
 let current,stop;
 function sync(){
  const image=main.querySelector('.og-entry .og-emblem > img[src="/assets/omnigo-logo.png"]');
  if(image===current)return;
  stop?.();
  current=image;
  stop=image?animateGlobe(image):null;
 }
 new MutationObserver(sync).observe(main,{childList:true});
 sync();
}
