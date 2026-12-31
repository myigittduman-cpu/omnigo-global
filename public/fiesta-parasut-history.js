import {api} from './api.js';
import {esc,openDialog} from './ui.js';
import {contentError,loadingState} from './content-state.js';
import {t} from './i18n.js';
import {webChannel} from './marketplace-branding.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

const sources={sales:'Satış faturaları',purchases:'Alış faturaları',offers:'Teklifler',movements:'Stok hareketleri',local:'Omnigo stok kayıtları'};
const kinds={
 invoice:'Satış faturası',export:'İhracat faturası',estimate:'Proforma fatura',cancelled:'İptal edildi',refund:'İade faturası',
 recurring_invoice:'Düzenli satış faturası',recurring_estimate:'Düzenli proforma fatura',recurring_export:'Düzenli ihracat faturası',
 purchase_bill:'Alış faturası',recurring_purchase_bill:'Düzenli alış faturası',offer:'Teklif'
};
const statuses={
 accepted:'Kabul edildi',rejected:'Reddedildi',waiting:'Yanıt bekliyor',paid:'Ödendi',overdue:'Vadesi geçti',
 unpaid:'Ödenmedi',partially_paid:'Kısmen ödendi',not_due:'Vadesi gelmedi',unscheduled:'Vade belirlenmedi'
};
const movements={shipment_documents:'İrsaliye',sales_invoice_details:'Satış faturası',purchase_bill_details:'Alış faturası'};
const directions={in:'Giriş',out:'Çıkış'};
const label=(options,code)=>Object.hasOwn(options,code)?esc(t(options[code])):'—';
const canArchive=resource=>['sales','offers'].includes(resource);
const currencies=new Map(['TRY','USD','EUR','GBP'].map(currency=>[currency,new Intl.NumberFormat('tr-TR',{style:'currency',currency})]));
const money=(cents,currency)=>Number.isSafeInteger(cents)?currencies.get(currency)?.format(cents/100)??'—':'—';
const amount=value=>Number.isFinite(value)?value.toLocaleString('tr-TR',{maximumFractionDigits:8}):'—';
const localDate=new Intl.DateTimeFormat('tr-TR',{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'});
const date=value=>typeof value==='string'&&/^\d{4}-\d\d-\d\d$/.test(value)?value.split('-').reverse().join('.'):'—';
function ledgerTime(value){
 const time=typeof value==='string'?Date.parse(value):NaN;
 return Number.isFinite(time)?localDate.format(time):'—';
}

let styles;
export function prepareHistory(){
 return styles??=new Promise((resolve,reject)=>{
  const link=document.createElement('link');
  link.rel='stylesheet';
  link.href=new URL('./fiesta-parasut-history.css',import.meta.url).href;
  link.onload=()=>resolve();
  link.onerror=()=>{link.remove();styles=null;reject(new Error('History styles unavailable'));};
  document.head.append(link);
 });
}

function paymentDetails(items){
 if(!Array.isArray(items))return esc(t('Bilgi alınamadı'));
 if(!items.length)return esc(t('Kayıt yok'));
 return `<details><summary>${items.length} ${esc(t('kayıt'))}</summary>
  <ul>${items.map(item=>`<li><small>${date(item.date)}</small> ${money(item.amountCents,item.currency)}</li>`).join('')}</ul></details>`;
}

function columns(resource){
 const sku=['Stok kodu',row=>esc(row.sku||'—'),'fiesta-history-code'];
 if(resource==='local')return [
  ['Değişim zamanı',row=>ledgerTime(row.date),'fiesta-history-date'],sku,
  ['Fark',row=>(row.quantity>0?'+':'')+amount(row.quantity),'fiesta-history-amount'],['Son miktar',row=>amount(row.after),'fiesta-history-amount']
 ];
 if(resource==='movements')return [
  ['Tarih',row=>date(row.date),'fiesta-history-date'],sku,['Kaynak',row=>label(movements,row.type)],
  ['Depo',row=>typeof row.mainWarehouse==='boolean'?esc(t(row.mainWarehouse?'Ana depo':'Diğer depo')):'—'],
  ['Yön',row=>label(directions,row.direction)],['Miktar',row=>amount(row.quantity),'fiesta-history-amount']
 ];
 return [
  ['Tarih',row=>date(row.date),'fiesta-history-date'],['Vade',row=>date(row.dueDate),'fiesta-history-date'],
  ['Belge no',row=>esc(row.number||'—'),'fiesta-history-code'],
  [resource==='purchases'?'Tedarikçi firma':'Müşteri firması',row=>esc(row.individual===true
   ?t(resource==='purchases'?'Bireysel tedarikçi':'Bireysel müşteri'):row.companyName||'—'),'fiesta-history-company'],
  ['Belge türü',row=>label(kinds,row.kind)],
  ['Durum',row=>label(statuses,row.status)],['Toplam',row=>money(row.totalCents,row.currency),'fiesta-history-amount'],
  ...(resource==='offers'?[]:[
   ['Kalan',row=>money(row.remainingCents,row.currency),'fiesta-history-amount'],
   [resource==='sales'?'Tahsilatlar':'Ödemeler',row=>paymentDetails(row.payments)]
  ])
 ];
}

function historyTable(resource,rows){
 const fields=columns(resource);
 return `<table class="corporate-table" aria-label="${label(sources,resource)}">
  <thead><tr>${fields.map(([title,,kind])=>`<th scope="col" class="${kind||''}">${esc(t(title))}</th>`).join('')}</tr></thead>
  <tbody>${rows.map(row=>`<tr>${fields.map(([,render,kind])=>`<td class="${kind||''}">${render(row)}</td>`).join('')}</tr>`).join('')}</tbody>
 </table>`;
}

function historyPanel(remote){
 return `<section data-fiesta-panel>
  ${remote?`<div role="group" class="fiesta-sources" aria-label="${esc(t('Kayıt türü'))}">
   ${Object.entries(sources).map(([code,title])=>`<button class="btn" type="button" data-source="${code}">${esc(t(title))}</button>`).join('')}
  </div>`:`<p class="fiesta-note">${esc(t('Paraşüt geçmişini listeleme desteği henüz etkinleştirilmedi.'))}</p>`}
  <div class="fiesta-filter">
   <strong data-source-label></strong>
   <button type="button" class="btn" data-refresh>${esc(t('Yenile'))}</button>
   <button type="button" class="btn" data-archive>${esc(t('Arşiv'))}</button>
  </div>
  <div class="corporate-table-viewport" role="region" tabindex="0" data-results data-workspace-tab-scroll aria-label="${esc(t('Geçmiş kayıtları'))}"></div>
  <div class="fiesta-pages">
   <button type="button" class="btn" data-previous>${esc(t('Önceki'))}</button>
   <span data-page-info role="status"></span>
   <button type="button" class="btn" data-next>${esc(t('Sonraki'))}</button>
  </div>
 </section>`;
}

function failureMessage(resource,error){
 if(resource==='local')return 'Omnigo stok kayıtları okunamadı.';
 if(error?.status===429)return 'Paraşüt istek sınırına ulaşıldı. Biraz sonra tekrar deneyin.';
 if(error?.status===409)return 'Başka bir Paraşüt okuması sürüyor. Biraz sonra tekrar deneyin.';
 return 'Paraşüt kayıtları okunamadı. Omnigo stok kayıtlarını ayrı olarak açabilirsiniz.';
}

export async function openFiestaHistory(state,current,remote=true){
 const token=workspaceToken(state);
 const app=document.querySelector('#app[data-workspace-tabs]');
 const tabs=app?.openWorkspaceReport;
 const allowed=()=>!state.demo&&token.user!=null&&state.user?.role==='admin'&&Number(state.company)===4&&
  webChannel(state.data?.company)?.id==='website'&&sameWorkspace(state,token)&&(Boolean(tabs)||current());
 if(!allowed()||!current())return;
 await prepareHistory();
 if(!allowed()||!current()||document.querySelector('#dialog[open]:not([data-workspace-page])'))return;
 function open(resource){
  if(!allowed()||!Object.hasOwn(sources,resource))return;
  if(tabs){
   tabs('fiesta-history:'+resource,previous=>showReport(resource,allowed,remote,open,previous));
  }else if(!document.getElementById('dialog')?.open)showReport(resource,allowed,remote);
 }
 open(remote?'sales':'local');
}

function showReport(initial,allowed,remote,openTab,previous){
 const dialog=openDialog(t(sources[initial]),historyPanel(remote),{className:'fiesta-history-dialog'});
 const body=dialog.querySelector('.dialog-body'),heading=dialog.querySelector('h2'),back=dialog.querySelector('.close');
 const views=new Map(),trail=[];
 let active;
 function select(resource){
  if(active){
   const results=active.panel.querySelector('[data-results]');
   active.offset=[results.scrollLeft,results.scrollTop];
   active.panel.hidden=true;
  }
  if(!views.has(resource)){
   if(active)body.insertAdjacentHTML('beforeend',historyPanel(remote));
   const panel=body.lastElementChild;
   views.set(resource,{panel,offset:[0,0]});
   bindReport(dialog,panel,resource,allowed,remote,openTab||visit);
  }
  active=views.get(resource);
  active.panel.hidden=false;
  heading.textContent=t(sources[resource]);
  const results=active.panel.querySelector('[data-results]');
  [results.scrollLeft,results.scrollTop]=active.offset;
 }
 function visit(resource){
  trail.push(resource);
  select(resource);
 }
 function goBack(){
  if(!allowed()){dialog.close();return;}
  if(previous){previous();return;}
  if(trail.length===1){dialog.close();return;}
  trail.pop();
  select(trail.at(-1));
 }
 if(!previous){
  back.textContent=t('Geri');
  back.setAttribute('aria-label',t('Geri'));
  back.classList.add('btn');
 }
 back.onclick=goBack;
 dialog.oncancel=event=>{event.preventDefault();goBack();};
 dialog.addEventListener('close',()=>{
  if(dialog.open||!dialog.contains(body))return;
  dialog.oncancel=null;
  body.replaceChildren();
  views.clear();
 },{once:true});
 visit(initial);
 return dialog;
}

function bindReport(dialog,panel,resource,allowed,remote,select){
 const results=panel.querySelector('[data-results]'),caption=panel.querySelector('[data-source-label]');
 const archive=panel.querySelector('[data-archive]'),previous=panel.querySelector('[data-previous]'),next=panel.querySelector('[data-next]');
 const info=panel.querySelector('[data-page-info]');
 let archived=false,page=1,request;
 const refresh=panel.querySelector('[data-refresh]');
 const alive=()=>dialog.open&&dialog.contains(panel);
 // The shared dialog may reopen before the previous close event fires.
 const observer=new MutationObserver(()=>{if(!alive())dispose();});
 function dispose(){
  request?.abort();
  observer.disconnect();
  panel.removeEventListener('click',onAction);
 }
 function valid(){
  if(!alive())return false;
  if(allowed())return true;
  dispose();
  results.replaceChildren();
  dialog.close();
  return false;
 }
 async function load(){
  if(!valid())return;
  request?.abort();
  const {signal}=request=new AbortController();
  for(const button of panel.querySelectorAll('[data-source]')){
   button.setAttribute('aria-pressed',String(button.dataset.source===resource));
  }
  caption.textContent=t(archived?'Arşiv':'Paraşüt geçmişi');
  archive.hidden=!canArchive(resource);
  archive.setAttribute('aria-pressed',String(archived));
  archive.textContent=t(archived?'Güncel':'Arşiv');
  previous.disabled=next.disabled=refresh.disabled=true;
  info.textContent=t('Yükleniyor…');
  results.setAttribute('aria-busy','true');
  results.innerHTML=historyTable(resource,[])+loadingState('Kayıtlar yükleniyor…',{compact:true});
  results.scrollTop=results.scrollLeft=0;
  try{
   const query=new URLSearchParams({company:'4',resource,page:String(page)});
   if(archived)query.set('archived','1');
   const read=()=>api('/admin/fiesta-history?'+query,'GET',undefined,{signal});
   let data;
   try{data=await read();}catch(error){
    if(error?.status!==409||resource==='local')throw error;
    await new Promise(resolve=>setTimeout(resolve,450));
    if(signal.aborted||!valid())return;
    data=await read();
   }
   if(signal.aborted||!valid())return;
   if(data?.resource!==resource||data.page!==page||!Array.isArray(data.rows)||data.rows.length>25||
      !Number.isSafeInteger(data.pages)||data.pages<0||!Number.isSafeInteger(data.total)||data.total<0||
      data.rows.length>data.total||archived&&data.rows.some(row=>row.archived!==true))throw new Error('Invalid history response');
   results.innerHTML=historyTable(resource,data.rows)+(data.rows.length?'':`<p role="status">${esc(t('Kayıt bulunamadı.'))}</p>`);
   info.textContent=`${amount(data.total)} ${t('kayıt')}`+(data.pages?` · ${page} / ${data.pages}`:'');
   previous.disabled=page<=1;
   next.disabled=page>=data.pages;
  }catch(error){
   if(signal.aborted||!valid())return;
   results.innerHTML=contentError(failureMessage(resource,error))+`<button type="button" class="btn" data-retry>${esc(t('Tekrar dene'))}</button>`;
   previous.disabled=page<=1;
   info.textContent='';
  }finally{
   if(!signal.aborted){refresh.disabled=false;results.removeAttribute('aria-busy');}
  }
 }
 function onAction(event){
  const button=event.target.closest('button');
  if(!button||button.disabled||!valid())return;
  if(button.dataset.source){
   if(!remote||!Object.hasOwn(sources,button.dataset.source)||resource===button.dataset.source)return;
   select(button.dataset.source);
   return;
  }else if(button===archive&&canArchive(resource)){
   archived=!archived;
   page=1;
  }else if(button===previous&&page>1)page--;
  else if(button===next)page++;
  else if(button!==refresh&&!button.hasAttribute('data-retry'))return;
  void load();
 }
 observer.observe(dialog,{childList:true,attributes:true,attributeFilter:['open']});
 panel.addEventListener('click',onAction);
 void load();
}
