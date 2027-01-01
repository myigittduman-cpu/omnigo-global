import {closingShell,bindMonthlyClosing} from './monthly-closing.js';
import {adminClosingShell,bindAdminClosing,canUseAdminClosing} from './admin-month-closing.js';
import {customerTurnover,isVizyonaReport,salesPolicyActive} from './sales-turnover.js';
import {analysisMeasures,formatSalesMeasure,visibleSalesBreakdown} from './analysis-metrics.js';
import {html,t} from './i18n.js';
import {esc} from './ui.js';
import {api} from './api.js';
import {workspaceRange} from './workspace-date-range.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {rankBestsellers} from './report-bestsellers.js';
import {productImage,bindProductImages} from './top-products.js';
import {beginContentLoad,contentError} from './content-state.js';
import {attentionShell,bindAttentionCenter} from './attention-center.js';
import {customerPageVisible} from './customer-access.js';
import {customerOverviewMenu} from './customer-overview-menu.js';
import {usesCustomerOverviewTabs} from './customer-overview-layout.js';
import {bindOverviewSalesDistribution} from './balanced-overview.js';
import {marketplaceLogo,webChannel} from './marketplace-branding.js';
import {webOrdersEntry,bindWebOrdersEntry,canReadWebOrders,filterWebOrders,hasClosingWebSale} from './vizyona-web-orders.js';

const overviewMeasureVisits=new WeakMap();

export function overviewSectionOptions(state){
 const sections=state.user?.role==='client'&&!usesCustomerOverviewTabs(state)?{summary:'Özet'}:usesCustomerOverviewTabs(state)
  ?{summary:'Özet',...Object.fromEntries(Object.entries(customerOverviewMenu).filter(([page])=>customerPageVisible(state,page)).map(([,entry])=>[entry.section,entry.label]))}
  :{summary:'Özet',sales:'Pazaryeri Satışları',top:'En Çok Satan 10',...(state.user?.role==='admin'?{attention:'İlgilenilmesi gerekenler'}:{})};
 const ordered={};for(const [key,label] of Object.entries(sections)){ordered[key]=label;if(key==='summary'&&state.data?.publicDemo!==true)ordered.closing='Ay Kapanışı';}
 const allowed=state.data?.workspaceAccess?.overviewSections;
 return Array.isArray(allowed)?Object.fromEntries(Object.entries(ordered).filter(([key])=>allowed.includes(key==='closing'?'summary':key))):ordered;
}
export function overviewSections(state,{summary,sales,header=''}){
 const sections=overviewSectionOptions(state);
 const selected=state.overviewSections?.company===state.company?state.overviewSections.tab:'summary';
 const active=Object.hasOwn(sections,selected)?selected:Object.keys(sections)[0];
 const tabs=Object.entries(sections).map(([key,label])=>html`<button class="btn" type="button" role="tab" id="overview-tab-${key}" data-overview-tab="${key}" aria-selected="${active===key}" aria-controls="overview-panel-${key}" tabindex="${active===key?0:-1}">${t(label)}${key==='attention'?'<span class="attention-count" data-attention-count hidden></span>':''}</button>`).join('');
 const contents={closing:()=>canUseAdminClosing(state)?adminClosingShell():closingShell(),summary:()=>summary,sales:()=>sales,top:()=>topShell(state),attention:()=>attentionShell(state)};
 const panels=Object.keys(sections).map(key=>html`<div id="overview-panel-${key}" role="tabpanel" aria-labelledby="overview-tab-${key}" ${key===active?'':'hidden'}>${contents[key]()}</div>`).join('');
 const web=webOrdersEntry(state);
 return html`<section class="overview-sections" data-overview-sections>${header}${web?html`<div class="toolbar">${web}${salesPolicyActive(state.data)||hasClosingWebSale(state)?'':html`<span class="form-help">Seçili dönemin web siparişleri pazaryeri toplamlarına dahil değildir.</span>`}</div>`:''}<nav class="overview-section-tabs ${state.user?.role==='admin'?'overview-section-tabs--admin':usesCustomerOverviewTabs(state)?'overview-section-tabs--customer':''}" role="tablist" aria-label="Genel bakış bölümleri">${tabs}</nav>${panels}</section>`;
}
export function webTopProducts(rows,from,to){
 const products=new Map();
 for(const order of filterWebOrders(rows,'','',from,to)){
  if(!['completed','approved'].includes(order.status))continue;
  for(const item of order.items){
   const key=item.sku||item.name;
   const entry=products.get(key)||{name:item.name,sku:item.sku,quantity:0};
   entry.quantity+=item.quantity;
   products.set(key,entry);
  }
 }
 return [...products.values()].sort((a,b)=>b.quantity-a.quantity).slice(0,10);
}

function webTopTable(rows,label){
 if(!rows.length)return html`<p class="sales-blank">Seçili aralıkta satış adedi doğrulanmış ürün bulunmuyor.</p>`;
 return html`<div class="table-scroll"><table class="overview-top-table"><thead><tr><th>Sıra</th><th>Ürün / stok kodu</th><th>Pazaryeri</th><th>Satış adedi</th></tr></thead>
 <tbody>${rows.map((row,index)=>html`<tr><td>${index+1}</td><td><strong>${esc(row.name)}</strong><br>${esc(row.sku)}</td><td>${marketplaceLogo(label)}</td><td>${row.quantity}</td></tr>`).join('')}</tbody></table></div>`;
}

function topShell(state){
 const channel=canReadWebOrders(state)?webChannel(state.data.company):null;
 return html`<section class="panel overview-top-products"><div class="panel-heading"><h2>En Çok Satan 10</h2><label class="overview-top-filter">Pazaryeri<select data-overview-top-channel><option value="all">Tüm pazaryerleri</option>${state.data.channels.filter(c=>c.status==='active').map(c=>html`<option value="${esc(c.name)}">${esc(c.name)}</option>`).join('')}${channel?html`<option value="${esc(channel.id)}">${esc(channel.label)}</option>`:''}</select></label></div><p class="panel-note">${t(!isVizyonaReport(state.data)&&state.data.turnoverDisplayBasis==='after_cancellations'?'Üstte seçtiğiniz tarih aralığı · İptal sonrası satış adedine göre ilk 10 ürün':isVizyonaReport(state.data)||state.data.turnoverDisplayBasis==='before_cancellations'?'Üstte seçtiğiniz tarih aralığı · Satış adedine göre ilk 10 ürün':'Üstte seçtiğiniz tarih aralığı · Net satış adedine göre ilk 10 ürün')}</p><div data-overview-top-result></div></section>`;
}
export function overviewTopContent(state){
 return html`<section class="overview-sections" data-overview-sections>${topShell(state)}</section>`;
}
export function overviewTopResult(data,canViewReport=false){
 const rows=rankBestsellers(data.products),raw=customerTurnover(data);
 const visible=visibleSalesBreakdown(data,{orders:false});
 const fields=canViewReport?visible.filter(([key])=>key===(data.closingBreakdown===true?'afterReturns':'turnover')):visible;
 const more=rows.length>3?html`<button type="button" class="btn" data-overview-top-more aria-expanded="false">Tümünü göster</button>`:'';
 const hint=canViewReport?html`<p class="panel-note">Ayrıntılar için Analiz ve Raporlar bölümünde En çok satanlar listesini açın.</p>`:'';
 const values=rows.map(row=>analysisMeasures(row,data.refundsVerified!==false&&row.refundsVerified!==false));
 return (data.notes||[]).map(note=>html`<p class="sales-warning">${esc(note)}</p>`).join('')+(rows.length?html`<div class="table-scroll"><table class="overview-top-table"><thead><tr><th>Sıra</th><th>Ürün / stok kodu</th><th>Pazaryerleri</th><th>${t(raw?'Satış adedi':'Net satış adedi')}</th>${fields.map(([,label])=>html`<th>${t(label)}</th>`).join('')}</tr></thead><tbody>${rows.map((p,index)=>html`<tr${index>=3?' data-top-extra hidden':''}><td>${p.rank}</td><td><div class="sales-product-name">${productImage(p)}<div><strong>${esc(p.title)}</strong><small>${esc(p.sku)}</small></div></div></td><td>${esc(p.channels.join(', '))}</td><td>${p.netQuantity}</td>${fields.map(([field,,amount])=>html`<td>${formatSalesMeasure(values[index][field],amount)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>${more}${hint}`:html`<p class="sales-blank">Seçili aralıkta satış adedi doğrulanmış ürün bulunmuyor.</p>`);
}
export function bindOverviewSections(root,state,options={}){
 bindAttentionCenter(root,state,options);
 const loadClosing=canUseAdminClosing(state)?bindAdminClosing(root,state):bindMonthlyClosing(root,state);
 bindOverviewSalesDistribution(root);
 const workspace=root.querySelector('[data-overview-sections]');
 if(state.view!=='overview'||!workspace)overviewMeasureVisits.delete(root);
 else if(!sameWorkspace(state,overviewMeasureVisits.get(root)??{})&&workspace.querySelector('.overview-measure-track')){
  overviewMeasureVisits.set(root,workspaceToken(state));
  workspace.classList.add('overview-measures-entering');
 }
 if(!workspace){
  if(['channels','overviewSales'].includes(state.view))bindWebOrdersEntry(root,state,()=>workspaceRange(state),options.navigate);
  return;
 }
 bindWebOrdersEntry(workspace,state,()=>workspaceRange(state),options.navigate);
 const sections=overviewSectionOptions(state);
 const token=workspaceToken(state),view=state.view,result=workspace.querySelector('[data-overview-top-result]'),filter=workspace.querySelector('[data-overview-top-channel]');
 if(filter&&state.overviewSections?.company===state.company&&[...filter.options].some(o=>o.value===state.overviewSections.channel))filter.value=state.overviewSections.channel;
 let request=0,loaded=false;
 const valid=()=>workspace.isConnected&&sameWorkspace(state,token)&&state.view===view;
 async function load(){
  if(!valid()||!result||!filter)return;const sequence=++request,{from,to}=workspaceRange(state),complete=beginContentLoad(result,'En çok satanlar hazırlanıyor…');
  try{
   const channel=webChannel(state.data?.company);
   if(channel&&filter.value===channel.id){
    if(!canReadWebOrders(state))return;
    const web=await api(channel.ordersPath+'?company='+token.company+'&view=history');
    if(!valid()||sequence!==request||!canReadWebOrders(state))return;
    result.innerHTML=web.configured&&web.sourceState!=='unavailable'&&Array.isArray(web.rows)?webTopTable(webTopProducts(web.rows,from,to),channel.label):contentError('Web siparişleri doğrulanamadı.');
    loaded=true;
    return;
   }
   const data=await api('/sales/top-products?'+new URLSearchParams({company:token.company,from,to,channel:filter.value}));
   if(!valid()||sequence!==request)return;
   result.innerHTML=overviewTopResult({...data,workspaceAccess:state.data.workspaceAccess},customerPageVisible(state,'analytics'));
   const more=result.querySelector('[data-overview-top-more]');
   if(more)more.onclick=()=>{
    const expand=more.getAttribute('aria-expanded')!=='true';
    for(const row of result.querySelectorAll('[data-top-extra]'))row.hidden=!expand;
    more.setAttribute('aria-expanded',String(expand));
    more.textContent=t(expand?'İlk 3 ürünü göster':'Tümünü göster');
   };
   bindProductImages(result);loaded=true;
  }
  catch(error){if(valid()&&sequence===request)result.innerHTML=contentError(error.message);}
  finally{complete();}
 }
 function select(key){
  if(!Object.hasOwn(sections,key)||!valid())return;
  state.overviewSections={company:state.company,tab:key,channel:filter?.value||'all'};
  if(key!=='attention'&&key!=='closing'&&workspace.dataset.refreshPending==='true'&&options.render){options.render();return;}
  workspace.querySelectorAll('[data-overview-tab]').forEach(b=>{b.setAttribute('aria-selected',String(b.dataset.overviewTab===key));b.tabIndex=b.dataset.overviewTab===key?0:-1;});
  for(const name of Object.keys(sections))workspace.querySelector('#overview-panel-'+name).hidden=name!==key;
  if(key==='closing')loadClosing();
  if(key==='top'&&!loaded)void load();
  if(key==='attention')void workspace.querySelector('[data-attention-center]')?.attentionRefresh?.();
 }
 workspace.querySelectorAll('[data-overview-tab]').forEach(button=>{
  button.onclick=()=>select(button.dataset.overviewTab);
  button.onkeydown=event=>{const keys=Object.keys(sections),at=keys.indexOf(button.dataset.overviewTab),next=event.key==='ArrowRight'?keys[(at+1)%keys.length]:event.key==='ArrowLeft'?keys[(at+keys.length-1)%keys.length]:event.key==='Home'?keys[0]:event.key==='End'?keys.at(-1):null;if(next){event.preventDefault();select(next);workspace.querySelector('[data-overview-tab="'+next+'"]').focus({preventScroll:true});}};
 });
 if(filter)filter.onchange=()=>{state.overviewSections={company:state.company,tab:'top',channel:filter.value};void load();};
 if(state.overviewSections?.company===state.company&&state.overviewSections.tab==='closing')loadClosing();
 if(view==='overviewTop'||(state.overviewSections?.company===state.company&&state.overviewSections.tab==='top'))void load();
}
