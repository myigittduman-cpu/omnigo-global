import {t as i18nT,text as i18nText} from './i18n.js';
import {openOperationNotification} from './operation-notification.js';
import {openOrderNotification} from './order-detail.js';
import {customerCan} from './customer-access.js';
import {openShipmentNotification} from './shipment-notification.js';
import {api} from './api.js';
import {toast} from './ui.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {notificationScopeKey,notificationList,notificationControls,notificationCount} from './notification-view.js';
import {bindOrderAlertControls,bindOrderSoundPreview} from './order-alerts.js';
import {openTicket} from './support.js';
import {selectedNotificationCategory,notificationFeedCategory} from './notification-category.js';
import {acknowledgeCategory} from './notification-visit.js';
import {openUserNotification} from './user-notification.js';
import {openSupportResolution} from './support-resolution-notification.js';
import {canInterruptWithNotification} from './mobile-notification-policy.js';
import {clientSummaryDestination,isMarketplaceChangeNotice} from './notification-destination.js';

const styles=document.createElement('link');styles.rel='stylesheet';styles.href='/notifications.css';document.head.append(styles);
let binding,boundCenter;
const feedReads=new WeakMap();
const resolutionCursors=new WeakMap();
function updateResolutionCursor(state,token,next){
 if(state.user.role!=='client'||!Number.isSafeInteger(next))return;
 const saved=resolutionCursors.get(state);
 const previous=state.notificationData?.through?.resolved;
 const baseline=saved&&sameWorkspace(state,saved.token)?saved.value:previous;
 const seen=Number.isSafeInteger(previous)&&Number.isSafeInteger(baseline)?Math.max(previous,baseline):baseline;
 resolutionCursors.set(state,{token,value:Number.isSafeInteger(seen)?Math.max(seen,next):next});
 if(Number.isSafeInteger(seen)&&next>seen&&canInterruptWithNotification('resolved'))toast(i18nT('Destek talebiniz çözüldü.'));
}
function recentNotifications(items){
 const seen=new Set(),recent=[];
 for(const item of items){
  const key=JSON.stringify([item.companyId??item.company,item.type,String(item.id)]);
  if(item.id!=null&&seen.has(key))continue;
  seen.add(key);
  recent.push(item);
  if(recent.length===10)break;
 }
 return recent;
}
const bellScope=(state,company)=>state.user?.role==='admin'?'scope=all':'company='+encodeURIComponent(company);
export function loadNotifications(state,{force=false}={}){
 if(!['admin','client'].includes(state.user?.role)||!state.company||state.notificationBusy&&!force)return;
 const token=workspaceToken(state),category=selectedNotificationCategory(state);
 const previous=feedReads.get(state);
 const key=JSON.stringify([token,state.user.role,category]);
 if(!force&&previous?.key===key)return previous.promise;
 previous?.controller.abort();
 const controller=new AbortController();
 const revision=state.notificationRequest=(state.notificationRequest||0)+1;
 const page=0,filter='all';
 const current=()=>sameWorkspace(state,token)&&state.notificationRequest===revision&&selectedNotificationCategory(state)===category;
 const promise=read().finally(()=>{if(feedReads.get(state)?.controller===controller)feedReads.delete(state);});
 feedReads.set(state,{key,controller,promise});
 return promise;
 async function read(){
 try{
  const data=await api(`/notifications?${bellScope(state,token.company)}&page=${page}&filter=${filter}&category=${notificationFeedCategory(state,category)}`,'GET',undefined,{signal:controller.signal});
  if(!current())return;
  updateResolutionCursor(state,token,data.through?.resolved);
  data.items=recentNotifications(data.items||[]);data.hasMore=false;
  (state.notificationFeeds??={})[category]=data;
  state.notificationData=data;state.notificationPage=page;state.notificationError='';
 }catch(error){if(!current()||controller.signal.aborted)return;state.notificationError=error.message;if(error.status===401)throw error;}
 }
}
const renderedNotifications=new WeakMap();
// Compare source markup because browsers normalize serialized attributes.
// A remounted alert would be announced again on every background poll.
function paintNotifications(element,markup){
 if(renderedNotifications.get(element)===markup)return;
 const scroll=element.scrollTop;
 element.innerHTML=markup;
 element.scrollTop=scroll;
 renderedNotifications.set(element,markup);
}
export function updateNotificationList(root,state){
 const bell=root.querySelector('.notification-bell'),count=notificationCount(state),badge=bell?.querySelector('.notification-count');
 if(badge){if(badge.textContent!==String(count||''))badge.textContent=count||'';badge.hidden=!count;bell.setAttribute('aria-label',i18nText`Bildirimler${count?i18nText`, ${count} okunmamış`:''}`);}
 // Opening the panel paints the latest feed synchronously before acknowledging it.
 if(root.querySelector('.notification-panel')?.hidden)return;
 const active=document.activeElement,key=['notification','notificationFilter','notificationCategory','notificationAction'].find(key=>active?.dataset?.[key]),value=key?active.dataset[key]:null;
 const controls=root.querySelector('.notification-controls');
 if(controls)paintNotifications(controls,notificationControls(state));
 const body=root.querySelector('.notification-body');if(!body)return;
 const data=state.notificationData?.counts?state.notificationData:null;
 const markup=notificationList(data,state.notificationError,state.notificationFilter,selectedNotificationCategory(state),state.user?.role==='admin');
 paintNotifications(body,markup);
 if(key){const target=Array.from(root.querySelectorAll('.notification-panel button')).find(button=>button.dataset[key]===value&&!button.disabled)||controls?.querySelector('[aria-pressed="true"]');target?.focus({preventScroll:true});}
}
export function bindNotifications(root,state,render){
 bindOrderSoundPreview(root);
 const center=root.querySelector('.notification-center');
 if(center===boundCenter)return;
 binding?.abort();boundCenter=center;
 if(!center)return;
 binding=new AbortController();
 bindOrderAlertControls(center,state);
 const bell=center.querySelector('.notification-bell'),panel=center.querySelector('.notification-panel'),options={signal:binding.signal};
 // Keep the panel in the shared header for event delegation, but paint it in the browser's top layer.
 const topLayer=typeof panel.showPopover==='function';
 if(topLayer)panel.setAttribute('popover','manual');
 const header=center.closest('.topbar'),mobileNav=root.querySelector('.mobile-nav');
 const positionPanel=()=>{
  if(panel.hidden||!header)return;
  const {clientHeight:height,clientWidth:width}=document.documentElement;
  const bellBounds=bell.getBoundingClientRect();
  const navTop=mobileNav?.getBoundingClientRect().top;
  const bottom=navTop>0&&navTop<height?height-navTop+8:12;
  const top=Math.min(bellBounds.bottom+8,height-bottom-120);
  panel.style.setProperty('--notification-top',`max(${top}px,calc(env(safe-area-inset-top) + 8px))`);
  panel.style.setProperty('--notification-bottom',`max(${bottom}px,env(safe-area-inset-bottom))`);
  panel.style.setProperty('--notification-desktop-top',`${Math.max(12,bellBounds.bottom+12)}px`);
  panel.style.setProperty('--notification-desktop-right',`${width-bellBounds.right}px`);
 };
 if(header){
  const observer=new ResizeObserver(positionPanel);
  observer.observe(header);
  options.signal.addEventListener('abort',()=>observer.disconnect(),{once:true});
 }
 window.addEventListener('resize',positionPanel,options);
 let positionFrame=0;
 window.addEventListener('scroll',event=>{
  if(panel.hidden||positionFrame||panel.contains(event.target))return;
  positionFrame=requestAnimationFrame(()=>{positionFrame=0;if(!options.signal.aborted)positionPanel();});
 },{...options,passive:true,capture:true});
 let visit=0;
 const close=(focus=false)=>{
  if(panel.hidden)return;
  visit++;
  if(topLayer&&panel.matches(':popover-open'))panel.hidePopover();
  panel.hidden=true;bell.setAttribute('aria-expanded','false');
  if(focus)bell.focus({preventScroll:true});
 };
 options.signal.addEventListener('abort',()=>close(),{once:true});
 const visitCategory=()=>{
  const generation=++visit,token=workspaceToken(state),category=selectedNotificationCategory(state);
  return acknowledgeCategory({
   state,category,current:()=>generation===visit&&sameWorkspace(state,token)&&center.isConnected&&selectedNotificationCategory(state)===category,
   visible:()=>!panel.hidden,load:({refresh=false}={})=>loadNotifications(state,{force:refresh}),
   send:(selected,through)=>api(`/notifications/read-all?${bellScope(state,token.company)}&category=${notificationFeedCategory(state,selected)}`,'POST',{through},{confirmed:true}),
   update:()=>updateNotificationList(root,state)
  });
 };
 // Start only a read on press. Marking items still requires the panel to be visible.
 bell.addEventListener('pointerdown',event=>{
  if(!event.isPrimary||event.button!==0||!panel.hidden||state.notificationBusy||navigator.connection?.saveData)return;
  void loadNotifications(state)?.then(()=>{
   if(center.isConnected&&panel.hidden)updateNotificationList(root,state);
  }).catch(()=>{/* The normal click path retries and displays any error. */});
 },{...options,passive:true});
 bell.addEventListener('click',()=>{
  if(!panel.hidden){close();return;}
  panel.hidden=false;positionPanel();
  if(topLayer)panel.showPopover();
  bell.setAttribute('aria-expanded','true');
  panel.querySelector('.notification-body').scrollTop=0;
  if(state.notificationBusy){updateNotificationList(root,state);return;}
  void visitCategory();
 },options);
 document.addEventListener('pointerdown',event=>{if(!center.contains(event.target))close();},options);
 document.addEventListener('keydown',event=>{
  if(event.key!=='Escape'||panel.hidden)return;
  event.preventDefault();event.stopPropagation();close(true);
 },{...options,capture:true});
 document.addEventListener('focusin',event=>{if(!center.contains(event.target))close();},options);
 center.addEventListener('keydown',event=>{if(event.target===bell&&event.key==='ArrowDown'){event.preventDefault();if(panel.hidden)bell.click();panel.querySelector('button')?.focus({preventScroll:true});}},options);
 center.addEventListener('click',async event=>{
  const button=event.target.closest('[data-notification],[data-notification-more],[data-notification-retry],[data-notification-filter],[data-notification-category],[data-notification-action]');
  if(!button||state.notificationBusy&&!button.dataset.notification)return;
  const token=workspaceToken(state);
  if(button.dataset.notificationCategory){
   const category=button.dataset.notificationCategory;
   const previousCategory=selectedNotificationCategory(state);
   if(category===previousCategory&&state.notificationData?.through&&!state.notificationError)return;
   if(state.notificationData?.counts)(state.notificationFeeds??={})[previousCategory]=state.notificationData;
   state.notificationCategory=category;state.notificationFilter='all';state.notificationPage=0;
   const counts=state.notificationData;
   state.notificationData=state.notificationFeeds?.[category]??(counts?{
    ...counts,items:[],counts:null,through:null,undoId:null,hasMore:false
   }:null);
   state.notificationConfirmDelete=false;state.notificationError='';state.notificationActionError='';
   void visitCategory();
   return;
  }
  button.disabled=true;
  try{
   if(button.dataset.notificationFilter){
    state.notificationFilter=button.dataset.notificationFilter;
    state.notificationPage=0;state.notificationData=state.notificationData?{...state.notificationData,items:[],counts:null,through:null,undoId:null,hasMore:false}:null;state.notificationConfirmDelete=false;state.notificationError='';state.notificationActionError='';
    await loadNotifications(state);
    if(sameWorkspace(state,token)&&center.isConnected)updateNotificationList(root,state);return;
   }
   if(button.dataset.notificationAction){
    const action=button.dataset.notificationAction;
    if(action==='delete'||action==='cancel-delete'){state.notificationConfirmDelete=action==='delete';state.notificationActionError='';updateNotificationList(root,state);return;}
    const through=state.notificationData?.through,undoId=state.notificationData?.undoId;
    if(action!=='undo'&&!through)return;
    visit++;state.notificationBusy=true;state.notificationRequest++;state.notificationActionError='';updateNotificationList(root,state);
    try{
     const endpoint=action==='confirm-delete'?'dismiss-all':action==='undo'?'undo':'read-all';
     await api(`/notifications/${endpoint}?${bellScope(state,token.company)}&category=${notificationFeedCategory(state,selectedNotificationCategory(state))}`,'POST',action==='undo'?{undoId}:{through});
     if(!sameWorkspace(state,token))return;
     state.notificationConfirmDelete=false;await loadNotifications(state,{force:true});
    }catch(error){if(sameWorkspace(state,token))state.notificationActionError=error.message;}
    finally{if(sameWorkspace(state,token)){state.notificationBusy=false;if(center.isConnected)updateNotificationList(root,state);}}
    return;
   }
   if(button.dataset.notification){
    const item=state.notificationData?.items.find(item=>`${item.type}:${item.id}`===button.dataset.notification&&notificationScopeKey(item)===button.dataset.notificationScope);if(!item)return;
    close(true);
    if(item.clientSummary===true){
     const detail=clientSummaryDestination(item,state);
     if(!detail){toast(i18nT('Bu bölümü görüntüleme yetkiniz yok.'));return;}
     window.dispatchEvent(new CustomEvent('omnigo-order-open',{detail}));return;
    }
    // The shared opener checks unsaved dialogs even when the store has not changed.
    if(state.user.role==='admin'&&item.companyId&&(isMarketplaceChangeNotice(item)||Number(item.companyId)!==Number(state.company))){
     window.dispatchEvent(new CustomEvent('omnigo-order-open',{detail:{...item,noticeId:item.type==='support'?item.targetId:item.id}}));return;
    }
    if(item.type==='operation')await openOperationNotification(item,state,token);
    if(item.type==='shipment')await openShipmentNotification(item,state,token);
    if(item.type==='support')await openTicket(item.targetId,state,render);
    if(item.type==='user')await openUserNotification(item,state,token,render);
    if(item.type==='resolved')await openSupportResolution(item,state,token,render);
    if(item.type==='order'){
     if(!customerCan(state,'orders')){toast(i18nT('Bu bölümü görüntüleme yetkiniz yok.'));return;}
     await openOrderNotification(state,item.id);
    }
    if(sameWorkspace(state,token)){await loadNotifications(state);if(center.isConnected)updateNotificationList(root,state);}
   }else{await loadNotifications(state,{more:button.hasAttribute('data-notification-more')});if(sameWorkspace(state,token)&&center.isConnected)updateNotificationList(root,state);}
  }catch(error){toast(error.message);}finally{button.disabled=false;}
 },options);
}
