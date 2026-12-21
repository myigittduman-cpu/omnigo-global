import {showDesktopDialog} from './desktop-dialog.js';
import {api} from './api.js';
import {esc,platform} from './ui.js';
import {loadingState,contentError} from './content-state.js';
import {tableSizeControl} from './table-size.js';
import {paginationButtons} from './pagination-controls.js';
import {confirmAction} from './action-confirmation.js';

const labels={waiting:'Sırada',queued:'Sırada',sending:'Gönderiliyor',accepted:'Onay bekleniyor',
 checking:'Doğrulanıyor',approval_required:'Gönderim onayı bekleniyor',succeeded:'Aktarıldı',failed:'Aktarılamadı',
 rejected:'Reddedildi',uncertain:'Sonuç doğrulanamadı',missing:'Aktif ilan bulunamadı',
 unconnected:'Bağlantı kapalı',ineligible:'İlan güncellemeye uygun değil',unverified:'İlan doğrulanamadı',unsupported:'Gönderim desteklenmiyor'};
const waiting=new Set(['waiting','queued','sending','accepted','checking','approval_required']);
const glyphs={
 success:'<path d="m4 8 2.6 2.6 5.4-5.4"/>',
 error:'<path d="m5 5 6 6m0-6-6 6"/>',
 waiting:'<circle cx="8" cy="8" r="5"/><path d="M8 5v3l1.9 1.2"/>'
};
const transferRank=line=>waiting.has(line.state)?0:line.state==='succeeded'?2:1;
const date=new Intl.DateTimeFormat('tr-TR',{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Istanbul'});
const transferGroups={completed:'Aktarım Tamamlananlar',incomplete:'Aktarım Tamamlanamayanlar'};
const loadingTransfers=loadingState('Aktarımlar yükleniyor…',{compact:true});
export const transferBadge='<span class="transfer-count" data-transfer-count hidden></span>';

export function transferState(line,key=''){
 const tone=line.state==='succeeded'?'success':waiting.has(line.state)?'waiting':'error';
 const label=line.state==='missing'&&line.closed?'İlan satışa kapalı':labels[line.state]??'Sonuç doğrulanamadı';
 const icon='<svg viewBox="0 0 16 16" aria-hidden="true">'+glyphs[tone]+'</svg>';
 const mark=tone==='error'&&key?'<button type="button" class="transfer-state-icon transfer-reason-button" data-tone="error" data-transfer-reason="'+
  esc(key)+'" aria-label="'+esc(line.provider+' · '+label+' · Ayrıntılar')+'">'+icon+'</button>':
  '<span class="transfer-state-icon" data-tone="'+tone+'">'+icon+'</span>';
 const reason=shortReason(line);
 return '<span class="transfer-state">'+mark+'<span class="transfer-state-text"><span>'+label+'</span>'+
  (reason?'<small class="transfer-short-reason" title="'+esc(reason)+'">'+esc(reason)+'</small>':'')+'</span></span>';
}
const cleanReason=message=>String(message||'').replace(/\s+/g,' ').trim();
function shortReason(line){
 const specific=(line.details??[]).find(item=>item.message)?.message;
 return cleanReason(specific||line.message);
}
const lineKey=(item,line)=>item.requestId+'|'+line.provider;
const issue=line=>line.state!=='succeeded'&&!waiting.has(line.state);
const recoveryLabel=line=>line.state==='unconnected'?'Bağlantıyı kontrol et':'Güncel stok kartını aç';
function protectTransfer(node){
 node.setAttribute('data-transfer-protected','');
 for(const event of ['copy','dragstart','selectstart'])node.addEventListener(event,action=>action.preventDefault());
}
function showReason(item,line,trigger,review){
 const modal=document.createElement('dialog');
 modal.className='transfer-reason-dialog';
 modal.setAttribute('aria-label','Aktarım açıklaması');
 protectTransfer(modal);
 const summary=cleanReason(line.message);
 const hasDetails=line.details?.length>0;
 const description=summary&&!line.details?.some(detail=>cleanReason(detail.message)===summary)?summary:
  !hasDetails?'Pazaryeri ayrıntılı bir açıklama iletmedi.':'';
 modal.innerHTML='<header><h3>Aktarım açıklaması</h3><button type="button" class="btn" data-reason-close>Kapat</button></header>'+
  '<div class="transfer-reason-body"><strong>'+esc(line.provider)+' · '+esc(item.sku||item.title||'Ürün')+'</strong>'+
  (description?'<p>'+esc(description)+'</p>':'')+
  (line.details?.length?'<ul>'+line.details.map(detail=>{
   const title=detail.kind==='stock'?'Stok':detail.kind==='sale'?'Satış durumu':'Satış fiyatı';
   return '<li><strong>'+title+'</strong>'+(detail.sku?' · '+esc(detail.sku):'')+
    '<small>'+esc([labels[detail.state],detail.message].filter(Boolean).join(' · '))+'</small></li>';
  }).join('')+'</ul>':'')+
  (review?'<p class="form-help">'+(line.retryMode==='verify'?'Önce mevcut talebin sonucunu doğrulayın.':
   line.state==='unconnected'?'Bağlantı ve yetki düzeldikten sonra güncel kaydı kontrol edin.':
   'İlanın durumunu ve güncel stok veya fiyatı stok kartından kontrol edin.')+'</p>'+
   '<button type="button" class="btn secondary" data-transfer-review-open>'+recoveryLabel(line)+'</button>':'')+'</div>';
 document.body.append(modal);
 const close=modal.querySelector('[data-reason-close]');
 close.onclick=()=>modal.close();
 const reviewButton=modal.querySelector('[data-transfer-review-open]');
 if(reviewButton)reviewButton.onclick=()=>{modal.close();void review();};
 modal.addEventListener('close',()=>{modal.remove();if(trigger.isConnected)trigger.focus({preventScroll:true});},{once:true});
 modal.showModal();close.focus();
}

export function transferTable(data,{card=false,group}={}){
 if(!data.items.length){
  const empty=group==='completed'?'Tamamlanan aktarım bulunmuyor.':group==='incomplete'?'Tamamlanamayan veya bekleyen aktarım bulunmuyor.':'Kayıtlı stok veya fiyat aktarımı bulunmuyor.';
  return '<p class="form-help transfer-empty">'+empty+'</p>';
 }
 const items=data.items.map(item=>{
  const when=esc(date.format(item.created));
  const product='<strong>'+esc(item.title||'Ürün kaydı')+'</strong><small>'+esc(item.sku||item.requestId)+'</small>';
  const heading=!card?'<th class="transfer-product" scope="rowgroup" rowspan="'+Math.max(1,item.lines.length)+'">'+product+'</th>':'';
  if(!item.lines.length)return '<tbody><tr>'+heading+'<td class="transfer-date">'+when+'</td><td colspan="4">Gönderime alınan pazaryeri bulunamadı.</td></tr></tbody>';
  return '<tbody>'+[...item.lines].sort((a,b)=>transferRank(a)-transferRank(b)).map((line,index)=>{
   const key=lineKey(item,line);
   return '<tr>'+(index===0?heading+'<td class="transfer-date" rowspan="'+item.lines.length+'">'+when+'</td>':'')+
    '<td class="transfer-market"><span class="transfer-provider">'+platform(line.provider)+'<span>'+esc(line.provider)+'</span></span></td>'+
    '<td class="transfer-number" data-label="Güncellenen adet">'+(line.quantity??'—')+'</td><td class="transfer-result">'+transferState(line,key)+
    '</td><td class="transfer-actions">'+(line.retryable?'<button type="button" class="btn" data-transfer-retry="'+esc(key)+'">'+
     (line.retryMode==='verify'?'Sonucu doğrula':'Tekrar dene')+'</button>':issue(line)&&item.productKey?
     '<button type="button" class="btn" data-transfer-review="'+esc(key)+'">'+recoveryLabel(line)+'</button>':'—')+
    '</td></tr>';
  }).join('')+'</tbody>';
 }).join('');
 return '<table class="transfer-report" data-local-sticky-head><colgroup>'+(card?'':'<col class="transfer-col-product">')+
  '<col class="transfer-col-date"><col class="transfer-col-market"><col class="transfer-col-stock"><col class="transfer-col-result">'+
  '<col class="transfer-col-actions"></colgroup><thead><tr>'+(card?'':'<th scope="col">Ürün/SKU</th>')+
  '<th scope="col">İşlem Tarih/Saati</th><th scope="col">Pazaryeri</th><th scope="col" class="transfer-stock-heading">Güncellenen adet</th>'+
  '<th scope="col">Aktarım Durumu</th><th scope="col">İşlemler</th></tr></thead>'+items+'</table>';
}

function styles(){
 if(document.querySelector('link[href="/transfer-status.css"]'))return;
 const link=document.createElement('link');link.rel='stylesheet';link.href='/transfer-status.css';document.head.append(link);
}

// Capture only the local table and its dialog. The page underneath is not a scroll owner.
function transferScroll(table,reset){
 const dialog=table.closest('dialog');
 const positions=[];
 for(let node=table;node;node=node.parentElement){
  positions.push([node,reset?0:node.scrollTop,reset&&node===table?0:node.scrollLeft]);
  if(!dialog||node===dialog)break;
 }
 return ()=>{
  for(const [node,top,left] of positions){
   if(node.scrollTop!==top)node.scrollTop=top;
   if(node.scrollLeft!==left)node.scrollLeft=left;
  }
  if(!reset||!dialog?.matches('.transfer-status-dialog[data-workspace-page]'))return;
  const firstRow=table.querySelector('tbody tr');
  if(!firstRow)return;
  const top=dialog.getBoundingClientRect().top+dialog.clientTop;
  if(top+dialog.clientHeight-firstRow.getBoundingClientRect().top<48){
   const bar=dialog.querySelector?.(':scope > [data-workspace-heading]');
   dialog.scrollTop=Math.max(0,table.getBoundingClientRect().top-(bar?.getBoundingClientRect().bottom??top));
  }
 };
}

export function mountTransferStatus(button,{company,card,current,visible,content,onReview}){
 styles();
 button.classList.add('transfer-trigger');
 const badge=button.querySelector('[data-transfer-count]');
 const table=content.querySelector('[data-transfer-table]');
 const pages=content.querySelector('[data-transfer-pages]');
 const note=content.querySelector('[data-transfer-note]');
 const readError=content.querySelector('[data-transfer-error]');
 const groups=content.querySelectorAll('[data-transfer-group]');
 protectTransfer(content);
 let opened=false,timer,request,page=0,pending=0,signature='',disposed=false,items=[],retrying=false;
 let group='completed',pageSize=20,displayedSize=20,displayedPage=0,navigation=0,jump=false;
 const retryRequests=new Map();
 async function reviewTransfer(item,line){
  if(!current()||disposed)return;
  try{
   if(line.state==='unconnected'){
    content.closest('.transfer-status-dialog')?.close();
    window.dispatchEvent(new CustomEvent('omnigo-order-open',{detail:{type:'operation',companyId:Number(company),view:'connections'}}));
    return;
   }
   if(onReview){onReview();return;}
   if(!item.productKey)return;
   const {openProductWorkspace}=await import('./product-workspace.js');
   if(!current()||disposed||!visible())return;
   openProductWorkspace({key:item.productKey,sku:item.sku,title:item.title},{company,current,initialTab:'prices',stockCard:true,provider:line.provider});
  }catch(error){if(current()&&!disposed)note.textContent=error.message;}
 }
 function paintCount(count){
  pending=count;
  badge.hidden=count===0;
  badge.textContent=count===0?'':count.toLocaleString('tr-TR');
  badge.title=count+' bekleyen aktarım';
  badge.setAttribute('aria-label',badge.title);
 }
 function schedule(){
  clearTimeout(timer);
  if(!disposed&&current())timer=setTimeout(()=>void refresh(),opened&&visible()||pending?3000:15000);
 }
 function navigate(nextGroup,nextPage,nextSize=pageSize){
  if(!Object.hasOwn(transferGroups,nextGroup)||!Number.isSafeInteger(nextPage)||nextPage<0)return;
  if(pageSize===nextSize&&group===nextGroup&&page===nextPage&&(signature||jump))return;
  navigation++;
  jump=true;
  page=nextPage;pageSize=nextSize;
  note.textContent=readError.textContent='';
  table.inert=true;
  table.setAttribute('aria-busy','true');
  if(group!==nextGroup){
   group=nextGroup;
   for(const tab of groups)tab.setAttribute('aria-pressed',String(tab.dataset.transferGroup===group));
   signature='';
   items=[];
   pages.innerHTML='';
   table.innerHTML=loadingTransfers;
  }
  void refresh();
 }
 async function refresh(){
  clearTimeout(timer);
  request?.abort();
  if(disposed||!current()||document.hidden){schedule();return;}
  const own=new AbortController();request=own;
  const active=()=>request===own&&!own.signal.aborted&&!disposed&&current();
  const query=new URLSearchParams({company});
  if(card)query.set('card',card);
  const detail=opened&&visible();
  if(detail){query.set('page',page);query.set('group',group);if(pageSize!==20)query.set('pageSize',pageSize);}
  try{
   const data=await api('/inventory/transfer-status?'+query,'GET',undefined,{signal:own.signal});
   if(!active())return;
   paintCount(data.pending);
   if(!detail||!opened||!visible())return;
   const next=JSON.stringify([group,pageSize,data.page,data.pages,data.items]);
   if(next===signature&&!jump&&!readError.textContent)return;
   const restore=transferScroll(table,jump);
   readError.textContent='';
   if(next!==signature){
    const focused=document.activeElement?.dataset?.transferReason;
    table.innerHTML=transferTable(data,{card:Boolean(card),group});
    if(focused)[...table.querySelectorAll('[data-transfer-reason]')].find(node=>node.dataset.transferReason===focused)?.focus({preventScroll:true});
    const pager=tableSizeControl(pageSize)+(data.pages>1?paginationButtons({page:data.page,count:data.pages,attribute:'data-transfer-page'}):'');
    if(pages.innerHTML!==pager)pages.innerHTML=pager;
    items=data.items;
    signature=next;
   }
   page=displayedPage=data.page;displayedSize=pageSize;
   restore();
  }catch(error){
   if(!detail||!active()||!opened||!visible())return;
   if(!signature||[401,403,404].includes(error.status)){
    signature='';
    items=[];
    pages.innerHTML='';
    table.innerHTML=contentError(error.message)+'<button class="btn" type="button" data-transfer-refresh>Yeniden dene</button>';
   }else{
    page=displayedPage;pageSize=displayedSize;
    const size=pages.querySelector?.('select[data-table-size]');
    if(size)size.value=String(pageSize);
    readError.textContent=error.message;
   }
  }finally{
   if(request===own){
    request=null;
    if(detail){jump=false;table.inert=false;table.removeAttribute('aria-busy');}
    schedule();
   }
  }
 }
 pages.onchange=event=>{
  if(!current()||disposed||!opened||!visible()||!event.target.matches('select[data-table-size]'))return;
  navigate(group,0,Number(event.target.value));
 };
 content.onclick=async event=>{
  if(!current()||disposed||!opened||!visible())return;
  const tab=event.target.closest('[data-transfer-group]');
  if(tab){if(tab.dataset.transferGroup!==group)navigate(tab.dataset.transferGroup,0);return;}
  const selected=event.target.closest('[data-transfer-page]');
  if(selected){navigate(group,Number(selected.dataset.transferPage));return;}
  if(event.target.closest('[data-transfer-refresh]')){void refresh();return;}
  if(jump)return;
  const reason=event.target.closest('[data-transfer-reason]');
  const retry=event.target.closest('[data-transfer-retry]');
  const review=event.target.closest('[data-transfer-review]');
  const key=reason?.dataset.transferReason??retry?.dataset.transferRetry??review?.dataset.transferReview;
  if(!key)return;
  const item=items.find(entry=>entry.lines.some(line=>lineKey(entry,line)===key));
  const line=item?.lines.find(entry=>lineKey(item,entry)===key);
  if(!line)return;
  if(reason){showReason(item,line,reason,item.productKey?()=>reviewTransfer(item,line):null);return;}
  if(review){await reviewTransfer(item,line);return;}
  if(retrying||!line.retryable)return;
  retrying=true;
  const revision=navigation;
  const sameList=()=>revision===navigation&&current()&&!disposed&&opened&&visible();
  try{
   const verify=line.retryMode==='verify';
   const action=verify?' stok talebinin sonucu tekrar kontrol edilsin mi?':' üzerindeki başarısız işlemleri tekrar sıraya alınsın mı?';
   const approved=await confirmAction((item.sku||item.title)+' ürününün '+line.provider+action,
    {approveLabel:verify?'Sonucu doğrula':'Tekrar dene'});
   if(!approved||!sameList())return;
   retry.disabled=true;
   const query=new URLSearchParams({company,...(card?{card}:{})});
   const requestId=retryRequests.get(key)??crypto.randomUUID();
   retryRequests.set(key,requestId);
   const result=await api('/inventory/transfer-status?'+query,'POST',{
    previousId:item.requestId,provider:line.provider,requestId,confirmed:true,verifyOnly:verify,
   });
   retryRequests.delete(key);
   if(sameList()){
    if(page!==0)navigate(group,0);else void refresh();
    note.textContent=result.readback?'Pazaryerindeki sonucun doğrulanması sıraya alındı.':'Tekrar gönderim sıraya alındı.';
   }
  }catch(error){if(sameList())note.textContent=error.message;}
  finally{retry.disabled=false;retrying=false;}

 };
 void refresh();
 return {
  canLeave:()=>!retrying,
  open(){opened=true;void refresh();},
  close(){if(!opened)return;opened=false;navigation++;request?.abort();request=null;schedule();},
  refresh,
  dispose(){disposed=true;clearTimeout(timer);request?.abort();}
 };
}

export const transferContents='<div class="transfer-groups" role="group" aria-label="Aktarım durumu filtresi">'+
 Object.entries(transferGroups).map(([id,label])=>'<button type="button" class="btn" data-transfer-group="'+id+'" aria-pressed="'+(id==='completed')+'">'+label+'</button>').join('')+
 '</div><p data-transfer-note class="transfer-note" role="status"></p><p data-transfer-error class="transfer-note" role="alert"></p>'+
 '<div class="transfer-table" data-transfer-table tabindex="0" role="region" aria-label="Stok ve fiyat aktarım durumu">'+
 loadingTransfers+'</div><nav class="transfer-pages" data-transfer-pages aria-label="Aktarım sayfaları"></nav>';

export function mountFileCenterTransfer(button,{company,current}){
 const dialog=document.createElement('dialog');
 dialog.className='transfer-status-dialog';dialog.setAttribute('aria-label','Aktarım Durumu');
 dialog.innerHTML='<header><h2>Aktarım Durumu</h2><button type="button" class="btn secondary" data-transfer-close>Kapat</button></header>'+
  '<div class="transfer-dialog-body">'+transferContents+'</div>';
 button.closest('[data-file-center]').append(dialog);
 const content=dialog.querySelector('.transfer-dialog-body');
 const close=dialog.querySelector('[data-transfer-close]');
 const report=mountTransferStatus(button,{company,current,visible:()=>dialog.open&&!dialog.inert,content});
 button.onclick=()=>{if(!current()||dialog.open)return;showDesktopDialog(dialog);close.focus({preventScroll:true});report.open();};
 dialog.canLeaveWorkspace=report.canLeave;
 close.onclick=()=>{if(report.canLeave())dialog.close();};
 dialog.addEventListener('cancel',event=>{if(event.target===dialog&&!report.canLeave())event.preventDefault();});
 dialog.addEventListener('close',()=>{report.close();if(current())button.focus({preventScroll:true});});
 return report;
}
