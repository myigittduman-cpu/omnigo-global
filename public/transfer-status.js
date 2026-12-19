import {api} from './api.js';
import {esc,money,platform} from './ui.js';
import {loadingState,contentError} from './content-state.js';
import {paginationButtons} from './pagination-controls.js';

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
const date=new Intl.DateTimeFormat('tr-TR',{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Istanbul'});
export const transferBadge='<span class="transfer-count" data-transfer-count hidden></span>';

export function transferState(line){
 const tone=line.state==='succeeded'?'success':waiting.has(line.state)?'waiting':'error';
 const label=line.state==='missing'&&line.closed?'İlan satışa kapalı':labels[line.state]??'Sonuç doğrulanamadı';
 return '<span class="transfer-state"><span class="transfer-state-icon" data-tone="'+tone+'"><svg viewBox="0 0 16 16" aria-hidden="true">'+glyphs[tone]+'</svg></span><span>'+label+'</span></span>';
}
function detailMarkup(line,key,expanded){
 const details=(line.details??[]).filter(operation=>operation.message||operation.sku);
 if(!details.length&&!line.message)return '—';
 return '<details data-transfer-detail="'+esc(key)+'" '+(expanded.has(key)?'open':'')+'><summary>Ayrıntıları göster</summary>'+
  (line.message?'<p>'+esc(line.message)+'</p>':'')+(details.length?'<ul>'+details.map(item=>
   '<li><strong>'+(item.kind==='stock'?'Stok':'Satış fiyatı')+'</strong>'+
   (item.sku?' · '+esc(item.sku):'')+'<small>'+esc([labels[item.state],item.message].filter(Boolean).join(' · '))+'</small></li>').join('')+'</ul>':'')+'</details>';
}
export function transferTable(data,{card=false,expanded=new Set()}={}){
 if(!data.items.length)return '<p class="form-help transfer-empty">Kayıtlı stok veya fiyat aktarımı bulunmuyor.</p>';
 const items=data.items.map(item=>{
  const when=esc(date.format(item.created));
  const product='<strong>'+esc(item.title||'Ürün kaydı')+'</strong><small>'+esc(item.sku||item.requestId)+'</small>';
  const heading=!card?'<th scope="rowgroup" rowspan="'+Math.max(1,item.lines.length)+'">'+product+'</th>':'';
  if(!item.lines.length)return '<tbody><tr>'+heading+'<td>'+when+'</td><td colspan="5">Gönderime alınan pazaryeri bulunamadı.</td></tr></tbody>';
  return '<tbody>'+item.lines.map((line,index)=>'<tr>'+(index===0?heading+
   '<td rowspan="'+item.lines.length+'">'+when+'</td>':'')+'<td><span class="transfer-provider">'+platform(line.provider)+
   '<span>'+esc(line.provider)+'</span></span></td><td class="transfer-number">'+(line.quantity??'—')+
   '</td><td class="transfer-number">'+(line.priceCents==null?'—':esc(money(line.priceCents)))+'</td><td>'+transferState(line)+
   '</td><td>'+detailMarkup(line,item.requestId+'-'+index,expanded)+'</td></tr>').join('')+'</tbody>';
 }).join('');
 return '<table class="corporate-table"><thead><tr>'+(card?'':'<th scope="col">Ürün / stok kodu</th>')+
  '<th scope="col">İşlem tarihi</th><th scope="col">Pazaryeri</th><th scope="col">Stok adedi</th><th scope="col">Satış fiyatı</th>'+
  '<th scope="col">Durum</th><th scope="col">Açıklama</th></tr></thead>'+items+'</table>';
}

function styles(){
 if(document.querySelector('link[href="/transfer-status.css"]'))return;
 const link=document.createElement('link');link.rel='stylesheet';link.href='/transfer-status.css';document.head.append(link);
}
export function mountTransferStatus(button,{company,card,current,visible,content}){
 styles();
 button.classList.add('transfer-trigger');
 const badge=button.querySelector('[data-transfer-count]');
 let opened=false,timer,request,page=0,pending=0,signature='',disposed=false;
 function paintCount(count){
  pending=count;
  badge.hidden=count===0;
  badge.textContent=count===0?'':count.toLocaleString('tr-TR');
  badge.title=count+' bekleyen aktarım';
  badge.setAttribute('aria-label',badge.title);
 }
 function schedule(){
  if(!disposed&&current())timer=setTimeout(()=>void refresh(),opened&&visible()||pending?3000:15000);
 }
 async function refresh(){
  clearTimeout(timer);
  if(disposed||!current()||document.hidden){schedule();return;}
  request?.abort();const own=new AbortController();request=own;
  const query=new URLSearchParams({company});
  if(card)query.set('card',card);
  const detail=opened&&visible();
  if(detail)query.set('page',page);
  try{
   const data=await api('/inventory/transfer-status?'+query,'GET',undefined,{signal:own.signal});
   if(disposed||own.signal.aborted||!current())return;
   paintCount(data.pending);
   if(!detail||!visible())return;
   page=data.page;
   const next=JSON.stringify([page,data.pages,data.items]);
   if(next===signature)return;
   signature=next;
   const table=content.querySelector('[data-transfer-table]');
   const focused=table.contains(document.activeElement)?document.activeElement.closest('details')?.dataset.transferDetail:null;
   const expanded=new Set([...table.querySelectorAll('details[open]')].map(node=>node.dataset.transferDetail));
   table.innerHTML=transferTable(data,{card:Boolean(card),expanded});
   if(focused)[...table.querySelectorAll('details')].find(node=>node.dataset.transferDetail===focused)?.querySelector('summary').focus({preventScroll:true});
   const pages=content.querySelector('[data-transfer-pages]');
   pages.innerHTML=data.pages>1?paginationButtons({page,count:data.pages,attribute:'data-transfer-page'}):'';
  }catch(error){
   if(detail&&!signature&&!disposed&&current()&&!own.signal.aborted)content.querySelector('[data-transfer-table]').innerHTML=contentError(error.message);
  }finally{if(request===own)schedule();}
 }
 content.onclick=event=>{
  const selected=event.target.closest('[data-transfer-page]');
  if(selected){page=Number(selected.dataset.transferPage);void refresh();}
  if(event.target.closest('[data-transfer-refresh]'))void refresh();
 };
 void refresh();
 return {
  open(){opened=true;void refresh();},
  close(){if(!opened)return;opened=false;request?.abort();clearTimeout(timer);schedule();},
  refresh,
  dispose(){disposed=true;clearTimeout(timer);request?.abort();}
 };
}

export const transferContents='<div class="transfer-table" data-transfer-table tabindex="0" role="region" aria-label="Stok ve fiyat aktarım durumu">'+
 loadingState('Aktarımlar yükleniyor…',{compact:true})+'</div><nav class="transfer-pages" data-transfer-pages aria-label="Aktarım sayfaları"></nav>';

export function mountFileCenterTransfer(button,{company,current}){
 const dialog=document.createElement('dialog');
 dialog.className='transfer-status-dialog';dialog.setAttribute('aria-label','Aktarım Durumu');
 dialog.innerHTML='<header><h2>Aktarım Durumu</h2><button type="button" class="btn secondary" data-transfer-close>Kapat</button></header>'+
  '<div class="transfer-dialog-body">'+transferContents+'</div>';
 button.closest('[data-file-center]').append(dialog);
 const content=dialog.querySelector('.transfer-dialog-body');
 const close=dialog.querySelector('[data-transfer-close]');
 const report=mountTransferStatus(button,{company,current,visible:()=>dialog.open,content});
 button.onclick=()=>{if(!current()||dialog.open)return;dialog.showModal();close.focus({preventScroll:true});report.open();};
 close.onclick=()=>dialog.close();
 dialog.addEventListener('close',()=>{report.close();if(current())button.focus({preventScroll:true});});
 return report;
}
