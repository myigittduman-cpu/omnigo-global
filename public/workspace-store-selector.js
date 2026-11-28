import {workspaceCompany} from './workspace-company.js';
import {mobileMenuQuery} from './workspace-mobile-menu.js';

export function workspaceStoreSelectorMarkup(state){
 const company=state.companies?.find(item=>Number(item.id)===Number(state.company));
 return state.user?.role==='admin'&&company?workspaceCompany(company,{companies:state.companies,canSwitch:true,selectLabel:'Mağaza değiştir'}):'';
}

export function storeSelectorPlacement({width,height,occupied=[],diagonal=null}){
 const block=52,pad=10,center=(height-block)/2;
 const edge=y=>{
  if(!diagonal)return width;
  const {topX,topY,bottomX,bottomY}=diagonal;
  if(y<=topY)return topX;
  if(y<bottomY)return topX+(bottomX-topX)*(y-topY)/(bottomY-topY);
  return bottomX-16*Math.min(1,(y-bottomY)/Math.max(1,height-bottomY));
 };
 let best=null;
 for(const top of [pad,center,height-block-pad]){
  if(top<pad||top+block>height-pad)continue;
  const right=Math.min(width,edge(top),edge(top+block))-pad;
  const left=Math.max(pad,...occupied.filter(rect=>rect.top<top+block+6&&rect.bottom>top-6).map(rect=>rect.right+12));
  const room=right-left;
  if(room<200)continue;
  const score=room-Math.abs(top-center)/10;
  if(!best||score>best.score)best={left:right-Math.min(280,room),top,width:Math.min(280,room),height:block,score};
 }
 return best;
}

export function mountWorkspaceStoreSelector(app,state,{signal}={}){
 const workspace=app.querySelector('.workspace'),holder=workspace?.querySelector('.workspace-directory-slot');
 if(!holder||state.user?.role!=='admin')return;
 const markup=workspaceStoreSelectorMarkup(state);if(!markup)return;
 let card=holder.querySelector('.workspace-store-selector');
 if(!card){card=document.createElement('div');card.className='workspace-store-selector customer-selector customer-selector--compact';}
 if(card.innerHTML!==markup)card.innerHTML=markup;
 card.hidden=true;card.inert=true;
 const mobile=matchMedia(mobileMenuQuery);
 const place=()=>{
  const menu=holder.querySelector('#workspace-directory');if(!menu||!holder.isConnected)return;
  if(card.parentElement!==menu)menu.append(card);
  const bounds=menu.getBoundingClientRect(),header=menu.closest('.workspace-directory-header'),style=getComputedStyle(header);
  const occupied=[...menu.querySelectorAll('.workspace-directory-group h2,.workspace-menu-link')].map(element=>{
   const box=element.getBoundingClientRect();return {top:box.top-bounds.top,bottom:box.bottom-bounds.top,right:Math.min(box.right,bounds.right)-bounds.left,width:box.width,height:box.height};
  }).filter(box=>box.width&&box.height);
  const diagonal=header.hasAttribute('data-menu-diagonal')?Object.fromEntries([['topX','--menu-edge-top-x'],['topY','--menu-edge-top-y'],['bottomX','--menu-edge-bottom-x'],['bottomY','--menu-edge-bottom-y']].map(([key,name])=>[key,parseFloat(style.getPropertyValue(name))])):null;
  const position=mobile.matches||innerWidth<1100?null:storeSelectorPlacement({width:bounds.width,height:bounds.height,occupied,diagonal});
  card.hidden=!position;card.inert=!position;workspace.toggleAttribute('data-store-selector-docked',Boolean(position));
  if(position)Object.assign(card.style,{left:position.left+'px',top:position.top+'px',width:position.width+'px'});
 };
 const resize=new ResizeObserver(place);resize.observe(holder);
 const changes=new MutationObserver(place);changes.observe(holder,{childList:true,subtree:true});
 const header=holder.closest('.workspace-directory-header'),edges=new MutationObserver(place);edges.observe(header,{attributes:true,attributeFilter:['style','data-menu-diagonal']});
 mobile.addEventListener('change',place,{signal});window.addEventListener('resize',place,{signal});
 signal?.addEventListener('abort',()=>{resize.disconnect();changes.disconnect();edges.disconnect();card.hidden=true;card.inert=true;workspace.removeAttribute('data-store-selector-docked');},{once:true});
 place();document.fonts?.ready.then(()=>{if(!signal?.aborted)place();});
}
