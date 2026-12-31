import {showDesktopDialog} from './desktop-dialog.js';
import {orderCenter} from './parasut-orders.js?v=fiesta10';
import {webChannel} from './marketplace-branding.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {t} from './i18n.js';
import {openFiestaHistory,prepareHistory} from './fiesta-parasut-history.js';

let styles;
function ensureStyles(){
 return styles??=new Promise((resolve,reject)=>{
  const link=document.createElement('link');
  link.rel='stylesheet';
  link.href=new URL('./parasut-connect.css?v=fiesta10',import.meta.url).href;
  link.onload=()=>resolve();
  link.onerror=()=>{link.remove();styles=null;reject(Error(t('Fatura görünümü yüklenemedi.')));};
  document.head.append(link);
 });
}

async function settingsContent(signal){
 const response=await fetch('/parasut-connect.html',{signal,redirect:'error',credentials:'same-origin'});
 if(!response.ok)throw Error('Connection form unavailable');
 const template=document.createElement('template');
 template.innerHTML=await response.text();
 const panel=template.content.querySelector('#baglanti');
 if(!panel?.querySelector('[data-parasut-connect]')||!panel.querySelector('[data-fiesta-paytr]'))throw Error('Invalid connection form');
 return panel;
}

export async function openParasutInvoices(state,launcherCurrent){
 const token=workspaceToken(state);
 const valid=()=>sameWorkspace(state,token)&&state.user?.role==='admin'&&!state.demo&&token.user!=null&&
  Number(state.company)===4&&webChannel(state.data?.company)?.id==='website';
 if(!valid())return;
 // Prepare the layout without reading invoice records before the user opens history.
 void prepareHistory().catch(()=>{});
 await ensureStyles();
 if(!launcherCurrent()||!valid()||document.querySelector('.parasut-invoices-dialog[open]'))return;
 const dialog=document.createElement('dialog'),lifetime=new AbortController();
 dialog.className='parasut-invoices-dialog';
 dialog.setAttribute('aria-labelledby','invoice-title');
 dialog.innerHTML='<div class="dialog-head"><h2 id="invoice-title" tabindex="-1"></h2><button type="button" class="btn close"></button></div>'+
  '<div class="dialog-body parasut-return"><section data-order-center></section><section data-invoice-connection hidden></section></div>';
 const title=dialog.querySelector('h2'),back=dialog.querySelector('.close');
 const orders=dialog.querySelector('[data-order-center]'),connection=dialog.querySelector('[data-invoice-connection]');
 const current=()=>dialog.open&&dialog.isConnected&&valid();
 const visible=()=>current()&&dialog.getRootNode()===document;
 let settings,request,listTop=0;
 title.textContent=t('Paraşüt · Faturalar');
 back.textContent=t('Geri');
 const center=orderCenter(orders,async()=>{
  if(visible()&&!orders.hidden)await openFiestaHistory(state,()=>visible()&&!orders.hidden);
 },{scroller:dialog,openSettings});
 function showSettings(active){
  if(active)listTop=dialog.scrollTop;
  title.textContent=t(active?'Bağlantı ayarları':'Paraşüt · Faturalar');
  connection.hidden=!active;orders.hidden=active;
  dialog.scrollTop=active?0:listTop;
  title.focus({preventScroll:true});
 }
 async function openSettings(){
  if(!visible()||!connection.hidden)return;
  showSettings(true);
  if(settings)return;
  const read=new AbortController();
  request=read;
  const status=document.createElement('p');
  status.setAttribute('role','status');status.textContent=t('Bağlantı ayarları yükleniyor…');
  connection.replaceChildren(status);
  try{
   const [panel,{mountConnection}]=await Promise.all([settingsContent(read.signal),import('./parasut-connect.js?v=fiesta10')]);
   if(!current()||request!==read)return;
   connection.replaceChildren(panel);
   settings=mountConnection(connection,state.data.company);
  }catch{
   if(current()&&request===read){
    status.textContent=t('Bağlantı ayarları yüklenemedi. Geri dönüp yeniden deneyin.');
    connection.replaceChildren(status);
   }
  }finally{if(request===read)request=null;}
 }
 function canLeave(){
  if(settings?.busy())return false;
  if(settings?.edited()&&!window.confirm(t('Kaydedilmemiş bağlantı bilgileri silinsin mi?')))return false;
  return center.canLeave();
 }
 function goBack(){
  if(!connection.hidden){
   if(settings?.busy())return;
   request?.abort();request=null;
   showSettings(false);
   return;
  }
  if(!center.back()&&canLeave())dialog.close();
 }
 dialog.canLeaveWorkspace=canLeave;
 back.onclick=goBack;
 dialog.addEventListener('cancel',event=>{
  if(event.target===dialog){event.preventDefault();goBack();}
 });
 window.addEventListener('beforeunload',event=>{
  if(settings?.edited()){event.preventDefault();event.returnValue='';}
 },{signal:lifetime.signal});
 dialog.addEventListener('close',()=>{
  lifetime.abort();request?.abort();settings?.dispose();center.activate(false);dialog.remove();
 },{once:true});
 document.body.append(dialog);
 showDesktopDialog(dialog);
 center.activate(true);
}
