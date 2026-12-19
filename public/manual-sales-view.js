import {esc,money} from './ui.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {companyIdentity} from './workspace-entry.js';
import {customerCan} from './customer-access.js';

const vizyonaCompanyId=1;
const websiteTurnover=4399000;
const presets=Object.freeze({turnover:925454910,deductions:101297670});
const markets=Object.freeze([
 ['Hepsiburada',396362676],['n11',85191800],['idefix',39831038],
 ['PTT AVM',3798000],['Pazarama',41172000],['Koçtaş',160379019],
]);
const weightTotal=markets.reduce((sum,[,weight])=>sum+BigInt(weight),0n);
const activeViews=new Set(['overview','overviewSales','analytics','channels']);
const drafts=new WeakMap();

export function manualSalesAvailable(state,range){
 const company=state.data?.company;
 const name=String(company?.name||'').normalize('NFD').replace(/\p{M}/gu,'').trim().toLowerCase();
 const canView=state.user?.role==='admin'||(state.user?.role==='client'&&customerCan(state,state.view==='overview'?'overviewSales':state.view));
 return canView&&!state.demo&&Number(company?.id)===vizyonaCompanyId&&Number(state.company)===vizyonaCompanyId&&activeViews.has(state.view)
  &&/^vizyona(?: beyaz esya)?$/u.test(name)&&range?.from==='2026-11-01'&&range?.to==='2026-11-30'
  &&(!range.channel||range.channel==='all'||markets.some(([name])=>name===range.channel));
}

export function distributeManualSales(total){
 const amount=BigInt(total);
 const rows=markets.map(([,weight],index)=>{
  const weighted=amount*BigInt(weight);
  return {index,cents:Number(weighted/weightTotal),remainder:weighted%weightTotal};
 });
 const leftover=total-rows.reduce((sum,row)=>sum+row.cents,0);
 for(const row of [...rows].sort((a,b)=>a.remainder>b.remainder?-1:a.remainder<b.remainder?1:a.index-b.index).slice(0,leftover))row.cents++;
 return rows.map(row=>row.cents);
}

const formatInput=cents=>(cents/100).toFixed(2);
function parseInput(input){
 const [whole,fraction='']=input.trim().replace(',','.').split('.');
 if(!/^\d{1,10}(?:[.,]\d{1,2})?$/.test(input.trim()))return null;
 return Number(whole)*100+Number(fraction.padEnd(2,'0'));
}

export function manualSalesTotals(state,range){
 if(!manualSalesAvailable(state,range))return null;
 const editable=state.user?.role==='admin';
 const totals=(editable?drafts.get(state):null)??{...presets,open:true};
 return {...totals,afterCancellations:totals.turnover-totals.deductions};
}

export function manualSalesReport(state,range){
 const totals=manualSalesTotals(state,range);
 if(!totals?.open)return null;
 const {turnover,deductions,afterCancellations}=totals;
 const sales=distributeManualSales(turnover-websiteTurnover),refunds=distributeManualSales(deductions);
 const channelIndex=markets.findIndex(([name])=>name===range.channel);
 const allChannels=channelIndex===-1;
 const table=`<div class="table-scroll sales-distribution-scroll" tabindex="0" role="region" aria-label="Pazaryeri satış dağılımı">
 <table class="sales-distribution-table"><thead><tr><th scope="col">Pazaryeri</th><th scope="col">Ciro</th><th scope="col">İade / iptal</th><th scope="col">İptal/iade sonrası ciro</th></tr></thead>
 <tbody>${markets.map(([channel],index)=>allChannels||index===channelIndex?`<tr><th scope="row"><span class="sales-distribution-identity"><span aria-hidden="true">${marketplaceLogo(channel)}</span><span>${esc(channel)}</span></span></th><td>${money(sales[index])}</td><td>${money(refunds[index])}</td><td>${money(sales[index]-refunds[index])}</td></tr>`:'').join('')}
 ${allChannels?`<tr><th scope="row"><span class="sales-distribution-identity"><span class="marketplace-mark manual-website-mark" aria-hidden="true">${companyIdentity(state.data.company)}</span><span>Vizyona.com</span></span></th>
 <td>${money(websiteTurnover)}</td><td>—</td><td>${money(websiteTurnover)}</td></tr>`:''}</tbody></table></div>`;
 return allChannels?{turnover,deductions,afterCancellations,allChannels,table}:{
  turnover:sales[channelIndex],deductions:refunds[channelIndex],afterCancellations:sales[channelIndex]-refunds[channelIndex],allChannels,table
 };
}

function display(state,range){
 const sales=manualSalesReport(state,range);
 if(!sales)return `<button type="button" class="btn secondary" data-manual-sales-open>Satış dağılımına dön</button>`;
 const {turnover,deductions,afterCancellations,allChannels,table}=sales;
 const editable=state.user?.role==='admin'&&allChannels;
 return `<section class="panel monthly-sales" data-manual-sales-active>
 <div class="monthly-sales-heading sales-distribution-heading"><h2 tabindex="-1">Satış dağılımı</h2>
 <div class="sales-distribution-totals">
 <div class="monthly-sales-total"><span>Ciro</span><strong>${money(turnover)}</strong></div>
 <div class="monthly-sales-total"><span>İade / iptal</span><strong>${money(deductions)}</strong></div>
 <div class="monthly-sales-total"><span>İptal/iade sonrası ciro</span><strong>${money(afterCancellations)}</strong></div>
 </div></div>
 ${table}
 ${editable?`<form class="report-filter" data-manual-sales-form><label>Ciro (TL)<input name="turnover" inputmode="decimal" value="${formatInput(turnover)}" required></label>
 <label>İade / iptal (TL)<input name="deductions" inputmode="decimal" value="${formatInput(deductions)}" required></label>
 <button type="submit" class="btn">Görünüme uygula</button><button type="button" class="btn secondary" data-manual-sales-close>Canlı tutarlara dön</button></form>`:''}
 </section>`;
}

export function manualSalesView(state,range){
 return manualSalesAvailable(state,range)?`<div data-manual-sales>${display(state,range)}</div>`:'';
}

export function salesWithManualDetail(state,range,live){
 const manual=manualSalesView(state,range);
 return manual?manual+`<div data-live-sales-detail>${live}</div>`:live;
}

export function bindManualSales(root,state,range){
 const hosts=[...root.querySelectorAll('[data-manual-sales]')].filter(host=>!host.dataset.manualSalesBound);
 for(const host of hosts)bindManualSalesPanel(host,state,range,hosts);
}

function bindManualSalesPanel(host,state,range,hosts){
 if(state.user?.role!=='admin'||!host||!manualSalesAvailable(state,range)||host.dataset.manualSalesBound)return;
 host.dataset.manualSalesBound='true';
 const render=()=>{for(const panel of hosts)panel.innerHTML=display(state,range);};
 const save=(value,focusSelector)=>{
  drafts.set(state,value);
  render();
  host.querySelector(focusSelector)?.focus();
 };
 host.addEventListener('input',clearFieldError);
 host.addEventListener('submit',event=>{
  if(!event.target.matches('[data-manual-sales-form]'))return;
  event.preventDefault();
  if(state.user?.role!=='admin'||!manualSalesAvailable(state,range))return;
  const inputs=['turnover','deductions'].map(name=>event.target.elements[name]);
  const values=inputs.map(field=>parseInput(field.value));
  inputs.forEach((field,index)=>field.setCustomValidity(values[index]===null?'Tutarı binlik ayırıcı kullanmadan, en fazla iki ondalık basamakla girin.':''));
  if(values[0]!==null&&values[0]<websiteTurnover)inputs[0].setCustomValidity('Toplam ciro, Vizyona.com tutarından düşük olamaz.');
  if(event.target.reportValidity())save({turnover:values[0],deductions:values[1],open:true},'[data-manual-sales-form] [type="submit"]');
 });
 host.addEventListener('click',event=>{
  if(state.user?.role!=='admin'||!manualSalesAvailable(state,range))return;
  if(event.target.closest('[data-manual-sales-close]'))save({...presets,open:false},'[data-manual-sales-open]');
  if(event.target.closest('[data-manual-sales-open]'))save({...presets,open:true},'[data-manual-sales-active] h2');
 });
}

function clearFieldError(event){
 if(event.target.matches('[data-manual-sales-form] input'))event.target.setCustomValidity('');
}
