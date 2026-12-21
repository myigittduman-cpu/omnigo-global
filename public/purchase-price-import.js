import {tableSizeControl} from './table-size.js';
import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {displayMoneyAmount} from './money-value.js';
import {esc,openDialog} from './ui.js';

const title='Alış fiyatı aktarımı';
const states={ready:'Aktarıma hazır',review:'Onay bekliyor',invalid:'Dosyada düzeltilecek',applied:'Tamamlandı'};
const price=value=>value===null?'—':esc(displayMoneyAmount(value))+' ₺';
const cardName=card=>[card.title,card.sku,card.barcode].filter(Boolean).join(' · ');

function cardOptions(cards){
 return '<option value="">Stok kartı seçin</option>'+[...cards.values()].map(card=>'<option value="'+esc(card.key)+'">'+esc(cardName(card))+'</option>').join('');
}

function rowView(row,canApply){
 const card=row.appliedProduct??row.candidate;
 const name=row.title||row.sku||row.barcode||'Ürün bilgisi boş';
 const matched=card?'<span class="purchase-import-match">'+esc(cardName(card))+'</span>':'';
 return `<article class="purchase-import-row" data-import-row="${row.id}" data-state="${esc(row.state)}">
 <div><small>${esc(row.source)}</small><strong>${esc(name)}</strong><small>${esc([row.sku,row.barcode].filter(Boolean).join(' · '))}</small></div>
 <div class="purchase-import-price">
  <div><small>Excel · KDV dahil</small> <strong>${price(row.amountCents)}</strong></div>
  ${Object.hasOwn(row,'currentPurchasePriceCents')?`<div><small>Stok Kartı · KDV dahil</small> <strong>${price(row.currentPurchasePriceCents)}</strong></div>`:''}
 </div>
 <div><strong>${states[row.state]}</strong><small>${esc(row.reason)}</small>${matched}</div>
 ${row.state==='review'&&canApply?`<div class="purchase-import-review">
 <form data-import-search><label>Stok kartı ara<input type="search" name="query" minlength="2" maxlength="180" placeholder="Stok kodu, barkod veya ürün adı" required></label><button class="btn secondary">Ara</button></form>
 <form data-import-approve><label>Eşleşen stok kartı<select name="productKey" required>${cardOptions(new Map(row.suggestions.map(card=>[card.key,card])))}</select></label>
 <button class="btn secondary" type="submit">Onayla ve aktar</button></form></div>`:''}
 </article>`;
}

export function openPurchasePriceImport({company,current,onApplied}){
 const dialog=openDialog(title,'',{className:'purchase-price-import-dialog'});
 const body=dialog.querySelector('.dialog-body');
 return mountPurchasePriceImport(body,{company,current:()=>current()&&dialog.open&&body.isConnected,onApplied});
}

export async function mountPurchasePriceImport(body,{company,current,id=null,onApplied}){
 const endpoint='/inventory/purchase-price-import?company='+encodeURIComponent(company);
 const reportUrl=key=>endpoint+'&importId='+encodeURIComponent(key);
 let report=null,working=false,retryCommand=null,page=0;
 let pageSize=25;
 body.addEventListener('change',event=>{if(!working&&event.target.matches('[data-table-size]')){pageSize=Number(event.target.value);page=0;render();}});
 const result=()=>body.querySelector('[data-import-result]');
 const changeStatus=(message,error=false)=>{
  const status=body.querySelector('[data-import-message]');
  if(!status)return;
  status.textContent=message;
  status.setAttribute('role',error?'alert':'status');
 };
 function render(){
  const content=result();
  const rows=report?[...report.rows].sort((a,b)=>['review','invalid','ready','applied'].indexOf(a.state)-['review','invalid','ready','applied'].indexOf(b.state)):[];
  const pages=Math.ceil(rows.length/pageSize);
  page=Math.max(0,Math.min(page,pages-1));
  content.innerHTML=report?`<header class="purchase-import-summary">
   <div><h3>${esc(report.filename)}</h3><div class="purchase-import-counts">
    ${Object.entries(states).map(([key,label])=>'<span>'+esc(label)+' <strong>'+report.counts[key]+'</strong></span>').join('')}
   </div></div>
   ${report.canApply&&(report.counts.ready||!report.revision)?'<button class="btn primary" type="button" data-price-import-save>Kaydet ve aktar</button>':''}
   </header><div class="purchase-import-rows">${rows.slice(page*pageSize,(page+1)*pageSize).map(row=>rowView(row,report.canApply)).join('')}</div>
   ${rows.length>20?`<nav class="purchase-import-pages" aria-label="Aktarım sayfaları">
    ${tableSizeControl(pageSize,25)}<button type="button" class="btn secondary" data-import-page="${page-1}" ${page===0?'disabled':''}>Önceki</button>
    <span>${page+1} / ${pages}</span>
    <button type="button" class="btn secondary" data-import-page="${page+1}" ${page===pages-1?'disabled':''}>Sonraki</button>
   </nav>`:''}`:'';
 }
 async function run(task,form,message){
  if(working||!current())return;
  working=true;
  body.setAttribute('aria-busy','true');
  const controls=[...(form?.querySelectorAll('button,input,select')??[])];
  if(form instanceof HTMLButtonElement)controls.push(form);
  controls.forEach(control=>{control.disabled=true;});
  changeStatus(message);
  try{await task();}
  catch(error){if(current())changeStatus(error.message,true);}
  finally{
   working=false;
   controls.forEach(control=>{control.disabled=false;});
   if(current())body.removeAttribute('aria-busy');
  }
 }
 async function apply(command){
  retryCommand=null;
  body.querySelector('[data-import-retry]').hidden=true;
  let updated;
  try{
   do{
    updated=await api(reportUrl(report.id),'POST',command);
    if(!current())return;
    if(updated.continue)changeStatus(updated.counts.applied+' satır tamamlandı · '+updated.counts.ready+' satır bekliyor.');
   }while(updated.continue);
  }
  catch(error){
   if(current()&&(!error.status||error.status===429||error.status>=500)){
    retryCommand=command;
    body.querySelector('[data-import-retry]').hidden=false;
   }
   throw error;
  }
  if(!current())return;
  report=updated;
  render();
  changeStatus('Aktarım kaydedildi. Onay bekleyen satırları bu sayfadan inceleyebilirsiniz.');
  body.querySelector('[data-import-message]').focus({preventScroll:true});
  onApplied?.();
 }
 body.innerHTML=`<section class="purchase-import-screen">
  ${id?'':`<form class="purchase-import-upload" data-import-upload>
   <label>Alış fiyatı Excel dosyası<input name="workbook" type="file" accept=".xlsx" required></label>
   <button class="btn secondary">Dosyayı incele</button>
   </form><p class="muted">KDV Dahil Alış Fiyatı sütunuyla birlikte Stok Kodu, Barkod veya Ürün Adı sütununu kullanın.</p>`}
   <div class="purchase-import-feedback"><p tabindex="-1" role="status" data-import-message></p>
   <button type="button" class="btn secondary" data-import-retry hidden>Tekrar dene</button></div>
   <div data-import-result>${id?loadingState('Aktarım ayrıntıları yükleniyor…'):''}</div>
  </section>`;
 const upload=body.querySelector('[data-import-upload]');
 if(upload)upload.onsubmit=event=>{
  event.preventDefault();
  const file=upload.elements.workbook.files[0];
  void run(async()=>{
   const {readPurchasePriceWorkbook}=await import('./purchase-price-workbook.js');
   const data=await readPurchasePriceWorkbook(file);
   if(!current())return;
   const preview=await api(endpoint,'POST',data);
   if(!current())return;
   report=preview;
   upload.reset();
   page=0;
   retryCommand=null;
   body.querySelector('[data-import-retry]').hidden=true;
   render();
   changeStatus('Önizleme hazır.');
  },upload,'Dosya inceleniyor…');
 };
 if(id){
  try{const data=await api(reportUrl(id));if(!current())return;report=data;render();}
  catch(error){if(current())result().innerHTML=contentError(error.message);return;}
 }
 const rowCards=new WeakMap();
 body.onclick=event=>{
  const buttonPage=event.target.closest('[data-import-page]');
  if(buttonPage&&!working){page=Number(buttonPage.dataset.importPage);render();return;}
  const retry=event.target.closest('[data-import-retry]');
  if(retry&&retryCommand){void run(()=>apply(retryCommand),retry,'Aktarım yeniden deneniyor…');return;}
  const button=event.target.closest('[data-price-import-save]');
  if(button)void run(()=>apply({automatic:true}),button,'Doğrulanan alış fiyatları aktarılıyor…');
 };
 result().onsubmit=event=>{
  event.preventDefault();
  const form=event.target;
  const row=report?.rows.find(item=>item.id===Number(form.closest('[data-import-row]')?.dataset.importRow));
  if(!row||!report.canApply)return;
  const approve=form.closest('article').querySelector('[data-import-approve]');
  const candidates=()=>rowCards.get(approve)??new Map(row.suggestions.map(card=>[card.key,card]));
  if(form.matches('[data-import-search]')){
   const query=form.elements.query.value;
   void run(async()=>{
    const {items}=await api(reportUrl(report.id)+'&query='+encodeURIComponent(query));
    if(!current())return;
    const cards=new Map(items.map(card=>[card.key,card]));
    rowCards.set(approve,cards);
    approve.elements.productKey.innerHTML=cardOptions(cards);
    changeStatus(cards.size?cards.size+' stok kartı bulundu.':'Bu aramaya uygun stok kartı bulunamadı.');
    approve.elements.productKey.focus();
   },form,'Stok kartı aranıyor…');
  }else if(form.matches('[data-import-approve]')){
   const card=candidates().get(form.elements.productKey.value);
   if(card)void run(()=>apply({approval:{row:row.id,productKey:card.key,priceVersion:card.priceVersion,fingerprint:card.fingerprint}}),form,'Onaylanan alış fiyatı aktarılıyor…');
  }
 };
}
