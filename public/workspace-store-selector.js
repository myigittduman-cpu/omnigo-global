import {workspaceCompany} from './workspace-company.js';
import {mobileMenuQuery} from './workspace-mobile-menu.js';
import {gmailButton,gmailVisible,openGmail} from './gmail-workspace.js';

export function workspaceStoreSelectorMarkup(state){
 const company=state.companies?.find(item=>Number(item.id)===Number(state.company));
 return state.user?.role==='admin'&&company?(gmailVisible(state)?gmailButton:'')+workspaceCompany(company,{companies:state.companies,canSwitch:true,selectLabel:'Mağaza değiştir',storeIcon:true}):'';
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

export function captionStoreSelectorPlacement({width,height,brandRight,controlsLeft}){
 const right=Math.min(width-10,controlsLeft-12),room=right-brandRight-20;
 if(height<44||room<180)return null;
 return {left:right-Math.min(250,room),top:(height-40)/2,width:Math.min(250,room)};
}

export function mountWorkspaceStoreSelector(app,state,{signal}={}){
 const workspace=app.querySelector('.workspace'),holder=workspace?.querySelector('.workspace-directory-slot');
 if(!holder)return;
 const notification=workspace.querySelector('.top-actions .notification-center>.notification-bell');
 const fallback=gmailVisible(state)&&notification?document.createElement('template'):null;
 if(fallback){
  fallback.innerHTML=gmailButton;
  const button=fallback.content.firstElementChild;
  button.classList.add('workspace-gmail-fallback');
  button.addEventListener('click',()=>void openGmail(state),{signal});
  notification.parentElement.before(button);
  signal?.addEventListener('abort',()=>button.remove(),{once:true});
 }
 const fallbackButton=fallback?notification.parentElement.previousElementSibling:null;
 const markup=workspaceStoreSelectorMarkup(state);if(!markup)return;
 let card=holder.querySelector('.workspace-store-selector');
 if(!card){card=document.createElement('div');card.className='workspace-store-selector customer-selector customer-selector--compact';}
 if(card.innerHTML!==markup)card.innerHTML=markup;
 card.hidden=true;card.inert=true;
 const mobile=matchMedia(mobileMenuQuery);let stopped=false,caption=null,chat=null;
 const showFallback=visible=>{if(fallbackButton)fallbackButton.hidden=!visible;};
 // Existing desktop shells start dragging on any non-button mousedown.
 card.addEventListener('mousedown',event=>event.stopPropagation(),{signal});
 card.querySelector('[data-open-gmail]')?.addEventListener('click',()=>void openGmail(state),{signal});
 const place=()=>{
  if(stopped)return;
  if(!holder.isConnected){stop();return;}
  const bar=document.getElementById('omnigo-desktop-toolbar'),dock=document.querySelector('.portal-chat');
  if(caption!==bar){if(caption)resize.unobserve(caption);caption=bar;if(bar)resize.observe(bar);captionChanges.disconnect();if(bar)captionChanges.observe(bar,{childList:true,subtree:true,characterData:true});}
  if(chat!==dock){if(chat)resize.unobserve(chat);chat=dock;if(chat)resize.observe(chat);chatChanges.disconnect();if(chat)chatChanges.observe(chat,{attributes:true,attributeFilter:['style','data-dock']});}
  if(bar&&!bar.hidden&&!mobile.matches&&innerWidth>=1100){
   const bounds=bar.getBoundingClientRect(),brand=bar.querySelector('.desktop-bar-brand')?.getBoundingClientRect();
   const edges=[...bar.querySelectorAll('.desktop-window-controls,.desktop-bar-actions'),...(chat?.dataset.dock==='top'?[chat]:[])].map(el=>el.getBoundingClientRect()).filter(box=>box.width);
   const position=brand?captionStoreSelectorPlacement({width:bounds.width,height:bounds.height,brandRight:brand.right-bounds.left,controlsLeft:Math.min(bounds.right,...edges.map(box=>box.left))-bounds.left}):null;
   if(position){
    if(card.parentElement!==bar)bar.append(card);
    card.dataset.placement='caption';card.hidden=false;card.inert=false;showFallback(false);workspace.setAttribute('data-store-selector-docked','');
    Object.assign(card.style,{left:position.left+'px',top:position.top+'px',width:position.width+'px'});return;
   }
  }
  if(!bar&&!window.__TAURI_INTERNALS__&&!window.__OMNIGO_DESKTOP__&&!/OmnigoAndroid\//.test(navigator.userAgent)&&notification?.isConnected){
   const {width,height}=notification.getBoundingClientRect();
   if(width&&height){
    if(card.nextElementSibling!==notification)notification.before(card);
    card.dataset.placement='web';card.hidden=false;card.inert=false;showFallback(false);
    workspace.setAttribute('data-store-selector-docked','');
    Object.assign(card.style,{left:'',top:'',width:(card.querySelector('[data-open-gmail]')?2*width+6:width)+'px',height:height+'px'});
    card.style.setProperty('--store-control-radius',getComputedStyle(notification).borderRadius);
    return;
   }
  }
  delete card.dataset.placement;
  card.style.height='';
  const menu=holder.querySelector('#workspace-directory');if(!menu)return;
  if(card.parentElement!==menu)menu.append(card);
  const bounds=menu.getBoundingClientRect(),header=menu.closest('.workspace-directory-header'),style=getComputedStyle(header);
  const occupied=[...menu.querySelectorAll('.workspace-directory-group h2,.workspace-menu-link')].map(element=>{
   const box=element.getBoundingClientRect();return {top:box.top-bounds.top,bottom:box.bottom-bounds.top,right:Math.min(box.right,bounds.right)-bounds.left,width:box.width,height:box.height};
  }).filter(box=>box.width&&box.height);
  const diagonal=header.hasAttribute('data-menu-diagonal')?Object.fromEntries([['topX','--menu-edge-top-x'],['topY','--menu-edge-top-y'],['bottomX','--menu-edge-bottom-x'],['bottomY','--menu-edge-bottom-y']].map(([key,name])=>[key,parseFloat(style.getPropertyValue(name))])):null;
  const position=mobile.matches||innerWidth<1100?null:storeSelectorPlacement({width:bounds.width,height:bounds.height,occupied,diagonal});
  card.hidden=!position;card.inert=!position;showFallback(!position);workspace.toggleAttribute('data-store-selector-docked',Boolean(position));
  if(position)Object.assign(card.style,{left:position.left+'px',top:position.top+'px',width:position.width+'px'});
 };
 const captionChanges=new MutationObserver(place),chatChanges=new MutationObserver(place);
 const resize=new ResizeObserver(place);resize.observe(holder);
 if(notification)resize.observe(notification);
 const changes=new MutationObserver(place);changes.observe(holder,{childList:true,subtree:true});
 const header=holder.closest('.workspace-directory-header'),edges=new MutationObserver(place);edges.observe(header,{attributes:true,attributeFilter:['style','data-menu-diagonal']});
 mobile.addEventListener('change',place,{signal});window.addEventListener('resize',place,{signal});
 window.addEventListener('omnigo-desktop-chrome-ready',place,{signal});
 const ownerChanges=new MutationObserver(place);ownerChanges.observe(app,{childList:true});
 const bodyChanges=new MutationObserver(place);bodyChanges.observe(document.body,{childList:true});
 function stop(){stopped=true;resize.disconnect();changes.disconnect();edges.disconnect();captionChanges.disconnect();chatChanges.disconnect();ownerChanges.disconnect();bodyChanges.disconnect();card.remove();workspace.removeAttribute('data-store-selector-docked');}
 signal?.addEventListener('abort',stop,{once:true});
 place();document.fonts?.ready.then(()=>{if(!signal?.aborted)place();});
}
