import {api} from './api.js';
import {calendarToday} from './calendar-date.js';
import {customerCan} from './customer-access.js';
import {inventoryCapabilities} from './inventory-capabilities.js';
import {isVizyonaReport,salesTurnoverVisible} from './sales-turnover.js';
import {esc,money} from './ui.js';
import {html} from './i18n.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';

const permitted=(state,r)=>state.view==='analytics'&&!state.demo&&!state.data?.publicDemo&&
 ['admin','client'].includes(state.user?.role)&&!isVizyonaReport(state.data)&&!isVizyonaReport(r)&&
 (state.user.role==='admin'||Number(state.user.companyId)===Number(state.company))&&
 Number(state.company)>0&&Number(state.data?.company?.id)===Number(state.company)&&Number(r?.company?.id)===Number(state.company)&&
 salesTurnoverVisible(state.data)&&salesTurnoverVisible(r)&&customerCan(state,'analytics')&&inventoryCapabilities(state).viewSales;
const index=report=>{
 const channels=new Set(report.series.filter(s=>s.available&&!s.days.some(d=>d.coverageLimited)).map(s=>s.channel));
 const map=new Map();
 for(const p of report.products){
  if(!channels.has(p.channel)||!p.sku?.trim()||p.refundsVerified!==true)continue;
  const key=JSON.stringify([p.channel,p.sku]);
  if(map.has(key)){map.set(key,null);continue;}
  if(!Number.isSafeInteger(p.netQuantity)||p.netQuantity<=0||!Number.isSafeInteger(p.netCents)||p.netCents<=0)continue;
  map.set(key,{...p,price:Math.round(p.netCents/p.netQuantity)});
 }
 return map;
};

export function volumeComparison(r,before){
 const span=o=>Date.parse(o.to)-Date.parse(o.from);
 if(!r.comparisonAvailable||r.channel!==before.channel||r.company.id!==before.company.id||
    r.previousFrom!==before.from||r.previousTo!==before.to||span(r)!==span(before)||
    Date.parse(r.from)-Date.parse(before.to)!==86400000||r.to>=calendarToday())return [];
 const prior=index(before),rows=[];
 for(const [key,p] of index(r)){
  const old=prior.get(key);
  if(!p||!old||old.price===p.price||old.panelBasis!==p.panelBasis)continue;
  rows.push({channel:p.channel,sku:p.sku,old:old.price,price:p.price,previous:old.netQuantity,recent:p.netQuantity});
 }
 return rows.sort((a,b)=>Math.abs(b.recent-b.previous)-Math.abs(a.recent-a.previous));
}

export function mountPriceVolume(root,state,r,current){
 if(!root?.querySelector||!permitted(state,r)||!r.comparisonAvailable||!r.previousFrom||!r.previousTo||r.to>=calendarToday())return;
 const anchor=root.querySelector('[data-stock-insights]')||root.querySelector('[data-manager-summary]');
 if(!anchor?.after)return;
 const panel=document.createElement('details'),token=workspaceToken(state);
 panel.className='report-panel';
 panel.dataset.volumeAnalysis='';
 panel.innerHTML=html`<summary><strong>Fiyat ve satış adedi</strong> · Önceki eşit dönemle karşılaştır</summary><div role="status"></div>`;
 anchor.after(panel);
 const host=panel.querySelector('div');
 const active=()=>panel.isConnected&&panel.open&&sameWorkspace(state,token)&&current()&&permitted(state,r);
 let pending=false,loaded=false;
 panel.ontoggle=async()=>{
  if(!active()||pending||loaded)return;
  pending=true;
  host.textContent='Önceki dönem yükleniyor…';
  try{
   const prior=await api('/analytics/report?'+new URLSearchParams({company:token.company,from:r.previousFrom,to:r.previousTo,channel:r.channel}));
   if(!active()||!permitted(state,prior))return;
   const rows=volumeComparison(r,prior);
   host.innerHTML=rows.length?html`<p class="report-note">${esc(r.previousFrom)} – ${esc(r.previousTo)} ve ${esc(r.from)} – ${esc(r.to)}. İki dönemde de satılan aynı kodlu ürünlerin net tutarı adede bölünür. Değişim tek başına fiyatın satışa neden olduğunu göstermez.</p>
   <div class="price-volume-table-scroll"><table><thead><tr><th>Pazaryeri</th><th>Stok kodu</th><th>Önceki birim</th><th>Son birim</th><th>Önceki adet</th><th>Son adet</th></tr></thead><tbody>${rows.map(p=>`<tr><td>${esc(p.channel)}</td><td>${esc(p.sku)}</td><td>${money(p.old)}</td><td>${money(p.price)}</td><td>${p.previous}</td><td>${p.recent}</td></tr>`).join('')}</tbody></table></div>`:html('<p>İki dönemde de doğrulanan ve ortalama birim fiyatı değişen ürün bulunamadı.</p>');
   host.firstElementChild.dataset.volumeReady='';
   loaded=true;
  }catch{if(active())host.textContent='Önceki dönem doğrulanamadı. Tekrar açarak deneyin.';}
  finally{pending=false;}
 };
}
