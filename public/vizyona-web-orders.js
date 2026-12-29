import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {customerCan} from './customer-access.js';
import {showDesktopDialog} from './desktop-dialog.js';
import {currentLocale,html,t} from './i18n.js';
import {isVizyonaStore} from './marketplace-branding.js';
import {salesTurnoverVisible} from './sales-turnover.js';
import {esc,money} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

export function canReadVizyonaWeb(state){
 const {company,user,data}=state;
 return !state.demo&&!data?.publicDemo&&isVizyonaStore(data?.company)&&Number(company)===Number(data.company.id)
  &&(user?.role==='admin'||(user?.role==='client'&&Number(user.companyId)===Number(company)))&&customerCan(state,'orders');
}

export function webOrdersEntry(state){
 return canReadVizyonaWeb(state)?html`<button type="button" class="btn" data-vizyona-web-orders title="Son 7 günlük web siparişleri">Vizyona Web</button>`:'';
}

export function bindWebOrdersEntry(root,state){
 for(const entry of root.querySelectorAll('[data-vizyona-web-orders]')){
  const token=workspaceToken(state);
  entry.onclick=()=>{if(sameWorkspace(state,token)&&canReadVizyonaWeb(state))openVizyonaWebOrders(state);};
 }
}

export function filterWebOrders(rows,term,approval){
 const key=value=>String(value??'').toLocaleLowerCase('tr-TR').replaceAll('ı','i');
 const needle=key(term).trim();
 return rows.filter(row=>(!approval||row.status===approval)&&(!needle||
  [row.orderNo,row.date?.slice(0,10),orderDate(row.date),...row.items.flatMap(item=>[item.sku,item.name])].some(value=>key(value).includes(needle))));
}

function orderDate(value){
 if(typeof value!=='string'||!/^\d{4}-\d{2}-\d{2}/.test(value))return '—';
 const day=new Date(value.length===10?value+'T12:00:00Z':value);
 return Number.isFinite(day.getTime())?day.toLocaleDateString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
}

function orderRow(row,amounts){
 const status=row.status==='approved'?'Onaylandı':row.status==='pending'?'Onay bekliyor':'Doğrulanamadı';
 const products=row.items.map(item=>html`<div><strong>${esc(item.name||'—')}</strong><br>
  <bdi dir="ltr" translate="no">${esc(item.sku||'—')}</bdi> · ${esc(item.quantity??'—')} adet</div>`).join('');
 return html`<tr><td>${products||'—'}</td><td><bdi dir="ltr" translate="no">${esc(row.orderNo||'—')}</bdi></td>
  <td>${orderDate(row.date)}</td><td>${esc(t(status))}</td>
  ${amounts?'<td class="market-number">'+(Number.isSafeInteger(row.totalCents)?esc(money(row.totalCents)):'—')+'</td>':''}</tr>`;
}

export function webOrdersTable(data,amounts,now=Math.floor(Date.now()/1000)){
 if(data?.configured===false)return html`<p>Vizyona Web · XML bağlantısı kurulmadı</p>`;
 if(data?.configured===true&&data.checkedAt===0&&data.sourceState==='waiting')
  return html`<p role="status">Son 7 gün için XML kaydı bekleniyor.</p>`;
 if(data?.configured===true&&data.sourceState==='unavailable'&&!data.checkedAt)
  return contentError('XML kaynağına ulaşılamıyor. Henüz doğrulanmış sipariş kaydı yok.');
 if(data?.configured!==true||!Array.isArray(data.rows)||!Number.isSafeInteger(data.checkedAt)||data.checkedAt<=0)
  return contentError('Web siparişleri henüz doğrulanamadı.');
 const stale=data.sourceState==='unavailable'||now-data.checkedAt>7200;
 if(stale&&!data.rows.length)return contentError('Güncel XML aktarımı doğrulanamadı. Son kontrolde sipariş kaydı bulunamadı.');
 if(!data.rows.length)return html`<p>Son 7 günlük XML aktarımında sipariş kaydı bulunamadı.</p>`;
 const warning=stale?html`<p role="alert"><strong>Güncel XML aktarımı doğrulanamadı.</strong> Son doğrulanan kayıtlar gösteriliyor.</p>`:'';
 return warning+html`<table><thead><tr><th scope="col">Ürün ve stok kodu</th><th scope="col">Sipariş no</th>
  <th scope="col">Tarih</th><th scope="col">Sipariş onayı</th>${amounts?html`<th class="market-number" scope="col">Sipariş tutarı</th>`:''}
  </tr></thead><tbody>${data.rows.map(row=>orderRow(row,amounts)).join('')}</tbody></table>`;
}

export function openVizyonaWebOrders(state){
 if(!canReadVizyonaWeb(state))return;
 const token=workspaceToken(state),controller=new AbortController();
 const dialog=document.createElement('dialog');
 dialog.className='inventory-dialog home-marketplace-products';
 dialog.setAttribute('aria-labelledby','vizyona-orders-heading');
 dialog.innerHTML=html`<div class="dialog-head"><h2 id="vizyona-orders-heading">Vizyona Web · Siparişler</h2>
  <button type="button" class="btn close">Geri</button></div>
  <div class="dialog-body" data-page-scope>
   <div class="market-product-summary"><span role="status"></span><button type="button" class="btn" data-refresh>Yenile</button></div>
   <div class="market-product-summary" data-web-filters hidden>
    <input type="search" placeholder="Sipariş no, ürün, stok kodu veya tarih" aria-label="Web siparişi ara">
    <select aria-label="Sipariş onayı"><option value="">Tüm durumlar</option><option value="approved">Onaylandı</option><option value="pending">Onay bekliyor</option><option value="unknown">Doğrulanamadı</option></select>
    <span data-web-count aria-live="polite"></span>
   </div>
   <div class="market-product-scroll" tabindex="0" role="region" aria-label="Web siparişleri"></div>
   <p class="form-help" hidden>XML aktarımı son 7 günü kapsar. Sipariş onayı ödeme kanıtı değildir. İptal, iade ve ödeme bilgileri bu kaynaktan doğrulanamaz.</p>
  </div>`;
 const refresh=dialog.querySelector('[data-refresh]'),caption=dialog.querySelector('[role="status"]');
 const frame=dialog.querySelector('.market-product-scroll'),note=dialog.querySelector('.form-help');
 const current=()=>dialog.open&&dialog.isConnected&&sameWorkspace(state,token)&&canReadVizyonaWeb(state);
 const filters=dialog.querySelector('[data-web-filters]'),search=filters.querySelector('input'),approval=filters.querySelector('select');
 let source=null;
 function paint(){
  if(!source||!current())return;
  const rows=filterWebOrders(source.rows,search.value,approval.value);
  const amounts=salesTurnoverVisible(state.data);
  const total=amounts&&rows.length&&rows.every(row=>Number.isSafeInteger(row.totalCents))?money(rows.reduce((n,row)=>n+row.totalCents,0)):null;
  filters.querySelector('[data-web-count]').textContent=rows.length+' / '+source.rows.length+' '+t('sipariş')+(total?' · '+t('Sipariş tutarı')+' '+total:'');
  frame.innerHTML=rows.length?webOrdersTable({...source,rows},amounts):html`<p>Filtreye uygun web siparişi bulunamadı.</p>`;
  frame.scrollTop=0;
 }
 search.oninput=approval.onchange=paint;
 async function load(){
  source=null;
  filters.hidden=true;
  if(!current()){dialog.close();return;}
  refresh.disabled=true;
  caption.textContent='';
  note.hidden=true;
  frame.innerHTML=loadingState('Siparişler yükleniyor…');
  try{
   const result=await api('/vizyona-web/orders?company='+encodeURIComponent(token.company),'GET',undefined,{signal:controller.signal});
   if(!current())return;
   if(result?.configured&&result.checkedAt>0&&Array.isArray(result.rows)&&result.rows.length){
    source=result;
    filters.hidden=false;
    paint();
   }else frame.innerHTML=webOrdersTable(result,salesTurnoverVisible(state.data));
   note.hidden=result?.configured!==true;
   const checked=result?.attemptedAt||result?.checkedAt;
   if(!note.hidden&&Number.isSafeInteger(checked)&&checked>0){
    const stamp=new Date(checked*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'});
    caption.textContent=t('Son kontrol')+' · '+stamp;
   }
  }catch{
   if(current())frame.innerHTML=contentError('Web siparişleri yüklenemedi. Yeniden deneyin.');
  }finally{
   refresh.disabled=false;
   if(dialog.open&&!current())dialog.close();
  }
 }
 refresh.onclick=()=>void load();
 dialog.querySelector('.close').onclick=()=>dialog.close();
 dialog.addEventListener('close',()=>{controller.abort();dialog.remove();},{once:true});
 document.body.append(dialog);
 showDesktopDialog(dialog);
 void load();
 return dialog;
}
