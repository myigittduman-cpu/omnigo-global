import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {paintContent} from './content-paint.js';
import {currentLocale,t as translate} from './i18n.js';
import {date,esc,money,now,openDialog} from './ui.js';

const hues=[186,212,158,273,35,7,233,145,320];
let geometry;
const boundMaps=new WeakMap();

function loadGeometry(){
 geometry??=fetch('/sales-map-provinces.json').then(response=>{
  if(!response.ok)throw new Error(translate('İl sınırları yüklenemedi.'));
  return response.json();
 }).catch(error=>{geometry=null;throw error;});
 return geometry;
}

const number=value=>Number.isSafeInteger(value)?value.toLocaleString(currentLocale()):'—';
const amount=value=>Number.isSafeInteger(value)?money(value):'—';
const channels=row=>Object.entries(row?.channels??{}).sort((a,b)=>b[1].orders-a[1].orders||a[0].localeCompare(b[0],currentLocale()));
const showMoney=report=>report.sensitiveVisibility?.turnover!==false;
const stat=(label,value)=>`<div><dt>${esc(translate(label))}</dt><dd>${esc(value)}</dd></div>`;

export function salesMapContent(report,shape){
 const rows=shape.provinces.map(province=>[province,report.cities?.[province.name]??null]);
 const maximum=Math.max(1,...rows.map(([,data])=>data?.orders??0));
 const total=report.totals?.orders??0;
 const unknown=report.unlocated?.orders??0;
 const available=(report.unavailableChannels?.length??0)>0?(report.unavailableChannels??[]).join(', '):'';
 const partial=(report.partialChannels??[]).join(', ');
 const sorted=[...rows].sort((a,b)=> (b[1]?.orders??0)-(a[1]?.orders??0)||a[0].name.localeCompare(b[0].name,currentLocale()));
 const currency=showMoney(report);
 const paths=rows.map(([province,data])=>{
  const count=data?.orders??0,hue=hues[(province.plate-1)%hues.length];
  const intensity=Math.sqrt(count/maximum);
  const fill=count?`hsl(${hue} ${Math.round(43+17*intensity)}% ${Math.round(34+23*intensity)}%)`:`var(--sales-map-empty,hsl(${hue} 31% 25%))`;
  return `<path d="${esc(province.path)}" fill="${fill}" fill-rule="evenodd" data-map-province="${esc(province.name)}" role="button" tabindex="0" aria-label="${esc(province.name+' · '+number(count)+' '+translate('sipariş'))}"></path>`;
 }).join('');
 const labels=rows.filter(([,data])=>data?.orders>0).map(([province,data])=>
  `<text x="${province.x}" y="${province.y}" aria-hidden="true">${esc(number(data.orders))}</text>`).join('');
 const rowsMarkup=sorted.filter(([,data])=>data?.orders>0).slice(0,6).map(([province,data])=>
  `<button type="button" class="sales-map-city" data-map-province="${esc(province.name)}"><span>${esc(province.name)}</span><strong>${esc(number(data.orders))}</strong></button>`).join('');
 return `<section class="report-panel sales-map" aria-labelledby="sales-map-title">
  <header class="report-section-title sales-map-header"><h2 id="sales-map-title">${esc(translate('Satış haritası'))}</h2><span>${esc(date(report.from)+' – '+date(report.to))}</span></header>
  <div class="sales-map-layout">
   <div class="sales-map-figure"><svg viewBox="0 0 ${shape.width} ${shape.height}" aria-label="${esc(translate('Türkiye illerine göre siparişler'))}">${paths}<g class="sales-map-labels">${labels}</g></svg><div class="sales-map-tooltip" role="tooltip" hidden></div></div>
   <aside class="sales-map-sidebar" aria-label="${esc(translate('Satış özeti'))}">
    <dl class="sales-map-stats">${stat('Haritadaki sipariş',number(total-unknown))}${currency?stat('Haritadaki ciro',report.totals?.turnoverCents==null||(unknown&&report.unlocated?.turnoverCents==null)?'—':amount(report.totals.turnoverCents-(report.unlocated?.turnoverCents??0))):''}</dl>
    <label class="sales-map-select">${esc(translate('İl ayrıntısı'))}<select data-sales-map-select><option value="">${esc(translate('İl seçin'))}</option>${[...rows].sort((a,b)=>a[0].name.localeCompare(b[0].name,'tr')).map(([p])=>`<option>${esc(p.name)}</option>`).join('')}</select></label>
    ${rowsMarkup?`<div class="sales-map-cities">${rowsMarkup}</div>`:''}
   </aside>
  </div>
  <footer class="sales-map-footer"><span class="sales-map-legend"><i></i>${esc(translate('Sipariş yok'))}<i></i>${esc(translate('Düşük'))}<i></i>${esc(translate('Yoğun'))}</span><a href="https://www.naturalearthdata.com/about/terms-of-use/" target="_blank" rel="noopener noreferrer">Natural Earth</a></footer>
  ${unknown?`<p class="report-note">${esc(number(unknown)+' '+translate('siparişin ili doğrulanamadı.'))}</p>`:''}
  ${partial?`<p class="report-note">${esc(translate('Seçilen dönemde kısmi veri')+' · '+partial)}</p>`:''}
  ${available?`<p class="report-note">${esc(translate('İl raporunda satış verisi yok')+' · '+available)}</p>`:''}
 </section>`;
}

function tooltipContent(name,row,report){
 const currency=showMoney(report);
 const distribution=channels(row).slice(0,5).map(([channel,data])=>`<li><span>${esc(channel)}</span><strong>${esc(number(data.orders))}</strong></li>`).join('');
 return `<strong class="sales-map-tooltip-name">${esc(name)}</strong><dl>${stat('Sipariş',number(row?.orders??0))}${currency?stat('Ciro',amount(row?row.turnoverCents:0)):''}</dl>${distribution?`<ul>${distribution}</ul>`:''}`;
}

function openProvince(name,report){
 const row=report.cities?.[name],currency=showMoney(report);
 const orders=row?.orders??0;
 const average=orders&&Number.isSafeInteger(row.turnoverCents)?Math.round(row.turnoverCents/orders):null;
 const details=channels(row).map(([channel,data])=>`<tr><th scope="row">${esc(channel)}</th><td>${esc(number(data.orders))}</td><td>${esc(number(data.units))}</td>${currency?`<td>${esc(amount(data.turnoverCents))}</td>`:''}</tr>`).join('');
 openDialog(name,`<p class="report-note">${esc(date(report.from)+' – '+date(report.to))}</p>
  <dl class="sales-map-stats sales-map-detail-stats">${stat('Sipariş',number(orders))}${stat('Ürün adedi',number(row?row.units:0))}${currency?stat('Ciro',amount(row?row.turnoverCents:0))+stat('Sipariş başına ciro',amount(average)):''}</dl>
  ${details?`<div class="report-table-scroll"><table class="sales-map-detail-table"><thead><tr><th>${esc(translate('Pazaryeri'))}</th><th>${esc(translate('Sipariş'))}</th><th>${esc(translate('Ürün adedi'))}</th>${currency?`<th>${esc(translate('Ciro'))}</th>`:''}</tr></thead><tbody>${details}</tbody></table></div>`:`<p class="report-note">${esc(translate('Seçilen dönemde bu ile ait doğrulanmış sipariş bulunamadı.'))}</p>`}`,
 {className:'sales-map-dialog'});
}

export function bindSalesMap(root,{company,current,snapshot}){
 const attached=boundMaps.get(root);
 if(attached){attached.setSnapshot(snapshot);return attached;}
 let request,report,shownRange,pendingKey;
 const active=()=>current()&&!root.hidden;
 const tooltip=()=>root.querySelector('.sales-map-tooltip');
 function show(event,element){
  const panel=tooltip();if(!panel||!active()||!report)return;
  const name=element.dataset.mapProvince;
  panel.innerHTML=tooltipContent(name,report.cities?.[name],report);
  panel.hidden=false;
  const frame=panel.parentElement.getBoundingClientRect(),region=element.getBoundingClientRect();
  const left=event.type==='focusin'?(region.left+region.right)/2:event.clientX;
  const top=event.type==='focusin'?(region.top+region.bottom)/2:event.clientY;
  panel.style.left=Math.max(6,Math.min(left-frame.left+12,frame.width-panel.offsetWidth-6))+'px';
  const below=top-frame.top+12;
  panel.style.top=Math.max(6,below+panel.offsetHeight<=frame.height?below:top-frame.top-panel.offsetHeight-12)+'px';
 }
 const hide=()=>{const panel=tooltip();if(panel)panel.hidden=true;};
 const path=event=>event.target.closest('path[data-map-province]');
 root.addEventListener('pointerover',event=>{const shape=path(event);if(shape&&event.pointerType!=='touch')show(event,shape);});
 root.addEventListener('pointerout',event=>{if(path(event))hide();});
 root.addEventListener('focusin',event=>{const shape=path(event);if(shape)show(event,shape);});
 root.addEventListener('focusout',hide);
 function open(name){if(active()&&report&&name){hide();openProvince(name,report);}}
 root.addEventListener('click',event=>{const item=event.target.closest('[data-map-province]');if(item)open(item.dataset.mapProvince);});
 root.addEventListener('keydown',event=>{const shape=path(event);if(shape&&['Enter',' '].includes(event.key)){event.preventDefault();open(shape.dataset.mapProvince);}else if(event.key==='Escape')hide();});
 root.addEventListener('change',event=>{if(event.target.matches('[data-sales-map-select]')){open(event.target.value);event.target.value='';}});

 const map={
  setSnapshot(value){snapshot=value;},
  cancel(){request?.abort();request=null;pendingKey=null;hide();root.removeAttribute('aria-busy');},
  async refresh(range,{force=false}={}){
   if(!active())return;
   if(range.from>now()){
    map.cancel();
    report=null;root.innerHTML=`<p class="report-note">${esc(translate('Seçilen dönem henüz başlamadı.'))}</p>`;return;
   }
   const query=new URLSearchParams({company,...range});
   const key=query.toString();
   if(request&&pendingKey===key)return;
   request?.abort();
   const pending=new AbortController();request=pending;pendingKey=key;
   const remembered={};
   snapshot?.restore(remembered);
   if(!report&&remembered.rangeKey===key){
    const shape=await loadGeometry().catch(()=>null);
    if(!active()||request!==pending)return;
    if(shape){report=remembered.report;shownRange=key;paintContent(root,salesMapContent(report,shape));}
   }
   if(!force&&report&&shownRange===key&&remembered.rangeKey===key&&Date.now()-remembered.receivedAt<15000){
    request=null;root.removeAttribute('aria-busy');return;
   }
   if(!report)root.innerHTML=loadingState('Satış haritası hazırlanıyor…');
   root.setAttribute('aria-busy','true');
   try{
    const [data,shape]=await Promise.all([api('/analytics/sales-map?'+query,'GET',null,{signal:pending.signal}),loadGeometry()]);
    if(active()&&request===pending){
     report=data;shownRange=key;paintContent(root,salesMapContent(data,shape));
     snapshot?.save({report,rangeKey:key,receivedAt:Date.now()});
    }
   }catch(error){
    if(active()&&request===pending&&error.name!=='AbortError'&&!report)root.innerHTML=contentError(error.message);
   }finally{
    if(request===pending){request=null;pendingKey=null;root.removeAttribute('aria-busy');}
   }
  },
 };
 boundMaps.set(root,map);
 return map;
}
