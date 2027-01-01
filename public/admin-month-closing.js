import {closingCounts} from './closing-statement.js';
import {api} from './api.js';
import {calendarToday,shiftMonth,validCalendarMonth} from './calendar-date.js';
import {bindClosingRefresh} from './month-closing-refresh.js';
import {bindClosingEntries,manualPeriod} from './admin-month-entries.js';
import {t} from './i18n.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {esc,openDialog} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {closingCell,monthClosingLayout,createMonthClosingFile,shareMonthClosing,validClosingAmounts} from './admin-month-share.js';
import {downloadStatus,saveReportFile} from './report-download.js';

const money=new Intl.NumberFormat('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2});
const price=value=>Number.isSafeInteger(value)?money.format(value/100)+' ₺':'—';
const count=value=>Number.isSafeInteger(value)?value.toLocaleString('tr-TR'):'—';
const label=value=>esc(t(value));
const day=value=>esc(value.split('-').reverse().join('.'));

export function canUseAdminClosing(state){
 const allowed=state.data?.workspaceAccess?.overviewSections;
 return state.user?.role==='admin'&&!state.user.websiteOnly&&!state.demo&&!state.data?.publicDemo&&
  (!Array.isArray(allowed)||allowed.includes('summary'));
}

export function adminClosingShell(direct=false){
 return '<section class="panel close-report" data-admin-closing><div class="panel-heading">'+
  '<h2>'+label(direct?'Aylık satışlar':'Ay Kapanış Raporu')+'</h2><form class="close-filter">'+
  '<button class="btn" type="button" data-move="-1" aria-label="'+label('Önceki ay')+'">‹</button>'+
  '<input required type="month" min="2000-01" aria-label="'+label('Rapor ayı')+'">'+
  '<button class="btn" type="button" data-move="1" aria-label="'+label('Sonraki ay')+'">›</button>'+
  '<button class="btn" type="submit">'+label('Yenile')+'</button></form>'+
  '<button class="btn primary" type="button" data-close-share disabled>'+label('WhatsApp ile paylaş')+'</button></div>'+
  '<div data-close-result aria-live="polite"></div></section>';
}

const cell=(row,key)=>key==='orders'?count(row.orders):price(closingCell(row,key));

export function closingDocument(report,interactive=false){
 const {store,rows,stats,admin,from,to,month,partial}=report;
 const {columns,meters,grouped}=monthClosingLayout(report);
 const summary='<div class="close-meters">'+meters.map(([key,name])=>'<div><span>'+label(name)+'</span><strong>'+cell(stats,key)+'</strong></div>').join('')+'</div>';
 const manual=interactive&&manualPeriod(report);
 const value=(r,key,total)=>{
  if(manual&&!total&&key==='panel'&&r.panel>0)return '<td data-panel data-manual><button type="button" data-close-history="'+
   esc(r.channel)+'" title="'+esc(r.channel)+' · '+label('Omnigo iptal geçmişi')+'">'+cell(r,key)+'</button></td>';
  return '<td'+(key==='panel'||key==='revenue'?' data-'+key:'')+'>'+cell(r,key)+'</td>';
 };
 const row=(r,total=false)=>'<tr><th scope="row">'+(total?label(partial?'Aktarılmış toplam':'Genel toplam'):
  '<div class="close-market">'+marketplaceLogo(r.channel,'')+esc(r.channel)+'</div>')+'</th>'+
  columns.slice(1).map(([key])=>value(r,key,total)).join('')+'</tr>';
 const heading=([key,name])=>{
  if(grouped&&key==='returned')return '<th scope="colgroup" colspan="2">'+label('İade / İptal')+'</th>';
  if(grouped&&key==='customer')return '';
  return '<th scope="col"'+(grouped?' rowspan="2"':'')+'>'+label(name)+'</th>';
 };
 const notes=admin&&report.issues?.length?'<ul class="close-notes">'+report.issues.map(note=>'<li>'+esc(note)+'</li>').join('')+'</ul>':'';
 const counts=closingCounts(report);
 const title='<h3>'+label('Pazaryeri bazında aylık dağılım')+'</h3>';
 return '<div class="close-sub">'+esc(store)+' · '+day(from)+' – '+day(to)+(counts?' · '+esc(counts):'')+(month===calendarToday().slice(0,7)?' · '+label('Devam eden ay'):'')+'</div>'+
  summary+(manual?'<div class="close-entry-heading">'+title+'<button class="btn" type="button" data-close-add>'+
   label('Omnigo iptali ekle')+'</button></div>':title)+
  '<div class="table-scroll" role="region" tabindex="0" aria-label="'+label('Ay kapanışı')+'"><table class="corporate-table close-grid"><thead><tr>'+
  columns.map(heading).join('')+'</tr>'+
  (grouped?'<tr><th scope="col">'+label('İade')+'</th><th scope="col">'+label('İptal')+'</th></tr>':'')+'</thead>'+
  '<tbody>'+rows.map(r=>row(r)).join('')+'</tbody><tfoot>'+row(stats,true)+'</tfoot></table></div>'+notes;
}

export function shareable(report){
 return closingCounts(report)!==null&&!report.partial&&report.rows.length>0&&
  [...report.rows,report.stats].every(row=>validClosingAmounts(row,report));
}

export function matchingRevenue(manager,customer){
 if(!manualPeriod(manager))return true;
 const storeRows=new Map(customer.rows.map(row=>[row.channel,row]));
 return manager.stats.revenue===customer.stats.revenue&&manager.rows.length===storeRows.size&&
  manager.rows.every(row=>row.revenue===storeRows.get(row.channel)?.revenue);
}

function preview({manager,customer},current){
 const choice=(key,name,checked='')=>'<label><input type="radio" name="close-filter" value="'+key+'" '+checked+'><span>'+label(name)+'</span></label>';
 const dialog=openDialog(t('WhatsApp paylaşım önizlemesi'),
  '<div class="close-preview"><div class="close-options"><b id="close-choice">'+label('Omnigo iptalleri')+'</b>'+
  '<div role="radiogroup" aria-labelledby="close-choice">'+choice('hide','Gizle','checked')+choice('show','Göster')+'</div>'+
  '<output></output></div><div class="close-paper"></div><div class="close-send">'+
  '<span role="status"></span><button type="button" class="btn" data-save disabled>'+label('PDF olarak kaydet')+'</button>'+
  '<button type="button" class="btn primary" data-send disabled>'+label('WhatsApp ile paylaş')+'</button></div></div>',{className:'close-dialog'});
 const box=dialog.querySelector('.close-preview'),status=box.querySelector('[role=status]');
 const send=box.querySelector('[data-send]'),save=box.querySelector('[data-save]');
 const radios=box.querySelectorAll('input');
 let revision=0;
 async function update(){
  const version=++revision;
  const active=()=>current()&&version===revision&&box.isConnected&&dialog.open;
  if(!active())return;
  const report=box.querySelector(':checked').value==='show'?manager:customer;
  send.disabled=save.disabled=true;
  box.querySelector('output').textContent=t(report.admin?'Yönetici raporu':'Mağaza raporu')+' · '+price(report.stats.revenue);
  const paper=box.querySelector('.close-paper');
  paper.innerHTML=closingDocument(report);
  paper.scrollTop=0;
  status.textContent=t('PDF hazırlanıyor…');
  try{
   if(!shareable(report))throw new Error(t('Tutarlar doğrulanana kadar paylaşım kapalı.'));
   const file=await createMonthClosingFile(report);
   if(!active())return;
   status.textContent='';
   send.disabled=save.disabled=false;
   async function perform(sharing){
    if(!active()||send.disabled||save.disabled)return;
    for(const input of radios)input.disabled=true;
    save.disabled=true;
    send.disabled=!sharing;
    status.textContent=t(sharing?'Paylaşım açılıyor…':'Kaydediliyor…');
    try{
     const result=sharing?await shareMonthClosing(report,send,active):
      await saveReportFile(file.blob,file.filename,active,globalThis,null,{browserDownload:true});
     if(active())status.textContent=sharing?t(result==='cancelled'?'Paylaşım iptal edildi.':'Dosya paylaşım ekranına aktarıldı.'):downloadStatus(result);
    }catch(error){if(active())status.textContent=error.message;}
    finally{
     if(active()){
      for(const input of radios)input.disabled=false;
      send.disabled=save.disabled=false;
     }
    }
   }
   send.onclick=()=>perform(true);
   save.onclick=()=>perform(false);
  }catch(error){if(active())status.textContent=error.message;}
 }
 for(const input of radios)input.onchange=update;
 void update();
}

export function bindAdminClosing(root,state){
 const panel=root.querySelector('[data-admin-closing]');
 if(!panel||!canUseAdminClosing(state))return ()=>{};
 const token=workspaceToken(state),view=state.view;
 const result=panel.querySelector('[data-close-result]'),form=panel.querySelector('form'),input=form.querySelector('input');
 const share=panel.querySelector('[data-close-share]');
 const valid=()=>panel.isConnected&&sameWorkspace(state,token)&&state.view===view&&canUseAdminClosing(state);
 const today=calendarToday().slice(0,7);
 input.max=today;
 const saved=state.monthlyClosing;
 input.value=saved?.company===token.company&&validCalendarMonth(saved.month)&&saved.month<=today?saved.month:today;
 input.dispatchEvent(new Event('change'));
 const disable=()=>{
  share.disabled=true;share.onclick=null;
  for(const control of result.querySelectorAll('[data-close-add],[data-close-history]')){
   control.disabled=true;control.onclick=null;
  }
 };
 const {open,load,reload}=bindClosingRefresh({
  panel,form,input,result,valid,disable,
  select(month){
   state.monthlyClosing={company:token.company,month};
   for(const move of form.querySelectorAll('[data-move]'))move.disabled=move.dataset.move==='1'?month>=input.max:month<=input.min;
  },
  read:(month,signal)=>api('/admin/month-closing?'+new URLSearchParams({company:token.company,month}),'GET',undefined,{signal}),
  render({manager:{manualEntries,...manager},customer,store,company},month,current){
   if(company!==Number(token.company)||manager.month!==month||customer.month!==month||manager.admin!==true||customer.admin!==false)
    throw Object.assign(new Error(t('Raporun mağaza ve dönem bilgileri doğrulanamadı.')),{status:403});
   const brand=state.data?.company;
   for(const report of [manager,customer]){
    report.store=store;
    if(Number(brand?.id)===company)report.company={id:company,name:store,hasLogo:brand.hasLogo,brandingVersion:brand.brandingVersion};
   }
   const ready=shareable(manager)&&shareable(customer)&&matchingRevenue(manager,customer);
   const markup=closingDocument(manager,Array.isArray(manualEntries))+(ready?'':'<p class="sales-warning">'+label('Tutarlar doğrulanana kadar paylaşım kapalı.')+'</p>');
   return {markup,commit(){
    share.disabled=!ready;
    share.onclick=()=>{if(ready&&current())preview({manager,customer},current);};
    bindClosingEntries(result,manager,manualEntries,company,current,()=>{disable();return reload();});
   }};
  }
 });
 input.oninput=disable;
 input.onchange=()=>void load();
 for(const button of form.querySelectorAll('[data-move]'))button.onclick=()=>{
  input.value=shiftMonth(input.value||today,Number(button.dataset.move));
  input.dispatchEvent(new Event('change'));
 };
 return open;
}
