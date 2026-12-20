import {motionReduced} from './motion.js';

export function bindWorkspaceEmblem(brand,topbar,logo){
 const actions=topbar.querySelector('.top-actions');
 if(!logo||!actions)return null;
 const doc=brand.ownerDocument;
 const root=doc.documentElement;
 const reduced=matchMedia('(prefers-reduced-motion:reduce)');
 const forced=matchMedia('(forced-colors:active)');
 const mark=doc.createElement('div');
 mark.className='workspace-emblem';
 mark.hidden=true;
 const rings=doc.createElement('span');
 rings.className='workspace-emblem-rings';
 rings.setAttribute('aria-hidden','true');
 const image=logo.cloneNode();
 const canvas=doc.createElement('canvas');
 canvas.className='workspace-emblem-globe';
 canvas.width=480;canvas.height=270;
 canvas.setAttribute('aria-hidden','true');
 const glint=doc.createElement('span');
 glint.className='workspace-emblem-glint';
 glint.setAttribute('aria-hidden','true');
 mark.append(rings,image,canvas,glint);
 brand.append(mark);

 let inView=false,disposed=false,renderer,loading,frame=0,previous=0,angle=12;
 const running=()=>!disposed&&!mark.hidden&&inView&&!doc.hidden&&!motionReduced(root)&&!forced.matches;
 function animate(now){
  frame=0;
  if(!running())return;
  // The small globe does not need a new bitmap on every display refresh.
  if(!previous||now-previous>=40){
   angle=(angle+Math.min(100,now-(previous||now))*.015)%360;
   renderer(angle);
   previous=now;
  }
  frame=requestAnimationFrame(animate);
 }
 function update(){
  const active=running();
  mark.toggleAttribute('data-animated',active);
  if(!active){
   if(frame)cancelAnimationFrame(frame);
   frame=previous=0;
   return;
  }
  if(renderer){if(!frame)frame=requestAnimationFrame(animate);return;}
  loading??=import('./workspace-globe.js').then(module=>{
   renderer=module.createWorkspaceGlobe(canvas);
   if(renderer)update();
  }).catch(()=>{});
 }
 const preferences=new MutationObserver(update);
 preferences.observe(root,{attributes:true,attributeFilter:['data-reduced-motion']});
 const visibility=new IntersectionObserver(([entry])=>{inView=entry.isIntersecting;update();});
 visibility.observe(mark);
 doc.addEventListener('visibilitychange',update);
 for(const mode of [reduced,forced])mode.addEventListener('change',update);
 const setVisible=visible=>{
  mark.hidden=!visible;
  brand.closest('.workspace-directory-header')?.toggleAttribute('data-large-emblem',visible);
  update();
 };
 return {
  measure({topX,topY,bottomX,bottomY,frameBottom}){
   if(topbar.querySelector(':scope > .workspace-web-chat-slot')){
    mark.style.removeProperty('left');
    mark.style.removeProperty('top');
    mark.style.width='min(212px, 100%)';
    setVisible(true);
    return;
   }
   const rail=topbar.getBoundingClientRect(), origin=brand.getBoundingClientRect();
   const top=Math.max(actions.getBoundingClientRect().bottom+8,topY+8);
   const bottom=Math.min(rail.bottom,frameBottom)-8;
   const ratio=16/9;
   const leftEdge=y=>topX+(bottomX-topX)*Math.max(0,Math.min(1,(y-topY)/Math.max(1,bottomY-topY)));
   const right=rail.right-10;
   const width=Math.min(212,Math.max(0,bottom-top)*ratio,right-leftEdge(top)-10);
   if(width<130){setVisible(false);return;}
   const height=width/ratio;
   const y=(top+bottom-height)/2;
   const left=leftEdge(y)+10;
   mark.style.left=((left+right-width)/2-origin.left)+'px';
   mark.style.top=(y-origin.top)+'px';
   mark.style.width=width+'px';
   setVisible(true);
  },
  showHome(){setVisible(true);},
  disable(){setVisible(false);},
  dispose(){
   disposed=true;update();visibility.disconnect();preferences.disconnect();
   doc.removeEventListener('visibilitychange',update);
   for(const mode of [reduced,forced])mode.removeEventListener('change',update);
  }
 };
}
