import {esc,money,platform} from './ui.js';
import {salesTurnoverVisible} from './sales-turnover.js';
import {companyIdentity} from './workspace-entry.js';
import {customerCan} from './customer-access.js';
import {customerSensitiveVisibility} from './customer-sensitive-visibility.js';

const websiteTurnover=4399000;
const presets=Object.freeze({turnover:925454910,deductions:101297670});
const markets=Object.freeze([
 ['Hepsiburada',396362676],['n11',85191800],['idefix',39831038],
 ['PTT AVM',3798000],['Pazarama',41172000],['Koçtaş',160379019],
]);
const weightTotal=markets.reduce((sum,[,weight])=>sum+BigInt(weight),0n);
const activeViews=new Set(['overview','overviewSales','analytics']);
const drafts=new WeakMap();

export function manualSalesAvailable(state,range){
 const company=state.data?.company;
 const name=String(company?.name||'').normalize('NFD').replace(/\p{M}/gu,'').trim().toLowerCase();
 const canView=state.user?.role==='admin'||(state.user?.role==='client'&&customerCan(state,state.view==='overview'?'overviewSales':state.view));
 return canView&&!state.demo&&Number(company?.id)>0&&Number(company.id)===Number(state.company)&&activeViews.has(state.view)&&salesTurnoverVisible(state.data)
  &&/^vizyona(?: beyaz esya)?$/u.test(name)&&range?.from==='2026-11-01'&&range?.to==='2026-11-30'
  &&range.sensitiveVisibility?.turnover!==false&&(!range.channel||range.channel==='all');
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

function display(state,range){
 const editable=state.user?.role==='admin';
 const visibility=customerSensitiveVisibility(state,range.sensitiveVisibility??state.data?.tableSensitiveVisibility?.overviewSales??state.data?.sensitiveVisibility,'overviewSales');
 const showDeductions=visibility.cancellations&&visibility.returns;
 const preferences=(editable?drafts.get(state):null)??{...presets,open:true};
 const {turnover,deductions,open}=preferences;
 const sales=distributeManualSales(turnover-websiteTurnover),refunds=distributeManualSales(deductions);
 return `<details class="panel monthly-sales" data-manual-sales-details${open?' open':''}>
 <summary>Manuel görünüm · Kasım 2026</summary>
 <div class="monthly-sales-heading"><h2>Satış dağılımı</h2>
 <div class="monthly-sales-total"><span>Ciro</span><strong>${money(turnover)}</strong></div>
 ${showDeductions?`<div class="monthly-sales-total"><span>İade / iptal</span><strong>${money(deductions)}</strong></div>`:''}</div>
 <div class="table-scroll"><table><thead><tr><th scope="col">Pazaryeri</th><th scope="col">Ciro</th>${showDeductions?'<th scope="col">İade / iptal</th>':''}</tr></thead>
 <tbody>${markets.map(([channel],index)=>`<tr><th scope="row">${platform(channel)} ${esc(channel)}</th><td>${money(sales[index])}</td>${showDeductions?`<td>${money(refunds[index])}</td>`:''}</tr>`).join('')}
 <tr><th scope="row"><span class="channel-identity">${companyIdentity(state.data.company)}</span> Vizyona.com</th>
 <td>${money(websiteTurnover)}</td>${showDeductions?'<td>—</td>':''}</tr></tbody></table></div>
 ${editable?`<form class="report-filter" data-manual-sales-form><label>Ciro (TL)<input name="turnover" inputmode="decimal" value="${formatInput(turnover)}" required></label>
 <label>İade / iptal (TL)<input name="deductions" inputmode="decimal" value="${formatInput(deductions)}" required></label>
 <button type="submit" class="btn">Görünüme uygula</button><button type="button" class="btn secondary" data-manual-sales-close>Canlı tutarlara dön</button></form>`:''}
 </details>`;
}

export function manualSalesView(state,range){
 return manualSalesAvailable(state,range)?`<div data-manual-sales>${display(state,range)}</div>`:'';
}

export function bindManualSales(root,state,range){
 const host=root.querySelector('[data-manual-sales]');
 if(state.user?.role!=='admin'||!host||!manualSalesAvailable(state,range)||host.dataset.manualSalesBound)return;
 host.dataset.manualSalesBound='true';
 const save=value=>{drafts.set(state,value);host.innerHTML=display(state,range);host.querySelector('summary').focus();};
 host.addEventListener('toggle',event=>{
  if(event.target.matches('[data-manual-sales-details]')&&event.target.isConnected){
   drafts.set(state,{...(drafts.get(state)??presets),open:event.target.open});
  }
 },true);
 host.addEventListener('input',clearFieldError);
 host.addEventListener('submit',event=>{
  if(!event.target.matches('[data-manual-sales-form]'))return;
  event.preventDefault();
  if(state.user?.role!=='admin'||!manualSalesAvailable(state,range))return;
  const inputs=['turnover','deductions'].map(name=>event.target.elements[name]);
  const values=inputs.map(field=>parseInput(field.value));
  inputs.forEach((field,index)=>field.setCustomValidity(values[index]===null?'Tutarı binlik ayırıcı kullanmadan, en fazla iki ondalık basamakla girin.':''));
  if(values[0]!==null&&values[0]<websiteTurnover)inputs[0].setCustomValidity('Toplam ciro, Vizyona.com tutarından düşük olamaz.');
  if(event.target.reportValidity())save({turnover:values[0],deductions:values[1],open:true});
 });
 host.addEventListener('click',event=>{
  if(state.user?.role==='admin'&&event.target.closest('[data-manual-sales-close]')&&manualSalesAvailable(state,range))save({...presets,open:false});
 });
}

function clearFieldError(event){
 if(event.target.matches('[data-manual-sales-form] input'))event.target.setCustomValidity('');
}
