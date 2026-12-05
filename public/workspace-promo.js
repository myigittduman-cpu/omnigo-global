import {t} from './i18n.js';
import {motionReduced} from './motion.js';

let completed=false;

export function bindWorkspacePromo(brand,topbar,title){
 const actions=topbar.querySelector('.top-actions');
 const preferences=brand.ownerDocument.documentElement;
 const reduced=matchMedia('(prefers-reduced-motion:reduce)');
 const forcedColors=matchMedia('(forced-colors:active)');
 const layer=document.createElement('div');
 layer.className='workspace-promo';
 layer.hidden=true;
 const video=document.createElement('video');
 video.muted=true;
 video.defaultMuted=true;
 video.playsInline=true;
 video.setAttribute('aria-hidden','true');
 const toggle=document.createElement('button');
 toggle.type='button';
 toggle.setAttribute('aria-label',t('Tanıtımı duraklat'));
 layer.append(video,toggle);
 brand.append(layer);

 let requested=false,playing=false,available=false,userPaused=false;
 let currentGeometry;
 const paint=()=>{
  layer.hidden=!available||!playing;
  brand.toggleAttribute('data-workspace-promo-visible',!layer.hidden);
 };
 const stop=()=>{available=false;video.pause();paint();};
 const failed=()=>{completed=true;playing=false;stop();};
 video.addEventListener('playing',()=>{playing=true;paint();});
 video.addEventListener('ended',failed);
 video.addEventListener('error',failed);
 toggle.addEventListener('click',()=>{
  userPaused=!video.paused;
  if(userPaused)video.pause();
  else void video.play().catch(failed);
  toggle.setAttribute('aria-label',t(userPaused?'Tanıtımı oynat':'Tanıtımı duraklat'));
  toggle.toggleAttribute('data-promo-paused',userPaused);
 });

 function measure(edge=currentGeometry){
  currentGeometry=edge;
  if(!edge||!actions||completed||motionReduced(preferences)||forcedColors.matches){stop();return;}
  const {topX,topY,bottomX,bottomY}=edge;
  const rail=topbar.getBoundingClientRect(),logo=brand.getBoundingClientRect();
  const top=Math.max(topY+10,actions.getBoundingClientRect().bottom+4);
  const bottom=Math.min(bottomY,title.getBoundingClientRect().top)-4;
  const ratio=328/160;
  const limit=topX+(bottomX-topX)*Math.min(1,(top-topY)/Math.max(1,bottomY-topY))+8;
  const right=rail.right-8;
  const width=Math.min(328,right-limit,(bottom-top)*ratio);
  if(width<132){stop();return;}
  const left=Math.max(limit,Math.min(right-width,(logo.left+logo.right-width)/2));
  layer.style.left=(left-logo.left)+'px';
  layer.style.top=(bottom-width/ratio-logo.top)+'px';
  layer.style.width=width+'px';
  layer.style.height=width/ratio+'px';
  available=true;
  if(!requested){
   requested=true;
   video.src='/assets/omnigo-workspace-intro.mp4';
  }
  if(video.paused&&!userPaused)void video.play().catch(error=>{
   if(error.name!=='AbortError')failed();
  });
  paint();
 }
 const update=()=>measure();
 const preferenceObserver=new MutationObserver(update);
 preferenceObserver.observe(preferences,{attributes:true,attributeFilter:['data-reduced-motion']});
 for(const mode of [reduced,forcedColors])mode.addEventListener('change',update);
 return {
  measure,
  disable(){currentGeometry=undefined;stop();},
  dispose(){
   stop();preferenceObserver.disconnect();
   for(const mode of [reduced,forcedColors])mode.removeEventListener('change',update);
  }
 };
}
