import {api} from './api.js';
import {calendarToday,shiftMonth,validCalendarMonth} from './calendar-date.js';
import {beginContentLoad,contentError} from './content-state.js';
import {t} from './i18n.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {esc,openDialog} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {createMonthClosingFile,shareMonthClosing} from './admin-month-share.js';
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

function summary({stats:s,admin}){
 const combined=Number.isSafeInteger(s.customer)&&Number.isSafeInteger(s.returned)?s.customer+s.returned:null;
 const adjustments=admin?[['İade / İptal',price(combined)],['Omnigo iptali',price(s.panel)]]:
  [['İade',price(s.returned)],['İptal',price(s.customer)]];
 const fields=[['Sipariş adedi',count(s.orders)],['Toplam satış',price(s.gross)],...adjustments,['Toplam ciro',price(s.revenue)]];
 return '<div class="close-meters">'+fields.map(([name,value])=>'<div><span>'+label(name)+'</span><strong>'+value+'</strong></div>').join('')+'</div>';
}

export function closingDocument(report){
 const {store,rows,stats,admin,from,to,month,partial}=report;
 const unresolved=admin&&rows.some(r=>r.unclassified>0);
 const row=(r,total=false)=>'<tr><th scope="row">'+(total?label(partial?'Aktarılmış toplam':'Genel toplam'):
  '<div class="close-market">'+marketplaceLogo(r.channel,'')+esc(r.channel)+'</div>')+'</th>'+
  '<td>'+count(r.orders)+'</td><td>'+price(r.gross)+'</td><td>'+price(r.returned)+'</td><td>'+price(r.customer)+'</td>'+
  (admin?'<td data-panel>'+price(r.panel)+'</td>':'')+(unresolved?'<td data-unclassified>'+price(r.unclassified)+'</td>':'')+
  '<td data-revenue>'+price(r.revenue)+'</td></tr>';
 const heading=name=>'<th scope="col"'+(admin?' rowspan="2"':'')+'>'+label(name)+'</th>';
 const notes=admin&&report.issues?.length?'<ul class="close-notes">'+report.issues.map(note=>'<li>'+esc(note)+'</li>').join('')+'</ul>':'';
 return '<div class="close-sub">'+esc(store)+' · '+day(from)+' – '+day(to)+(month===calendarToday().slice(0,7)?' · '+label('Devam eden ay'):'')+'</div>'+
  summary(report)+'<h3>'+label('Pazaryeri bazında aylık dağılım')+'</h3>'+
  '<div class="table-scroll" role="region" tabindex="0" aria-label="'+label('Ay kapanışı')+'"><table class="corporate-table close-grid"><thead><tr>'+
  heading('Pazaryeri')+heading('Sipariş adedi')+heading('Toplam satış')+
  (admin?'<th scope="colgroup" colspan="2">'+label('İade / İptal')+'</th>'+heading('Omnigo iptali'):heading('İade')+heading('İptal'))+
  (unresolved?heading('Kaynağı belirsiz'):'')+heading('Ciro')+'</tr>'+
  (admin?'<tr><th scope="col">'+label('İade')+'</th><th scope="col">'+label('İptal')+'</th></tr>':'')+'</thead>'+
  '<tbody>'+rows.map(r=>row(r)).join('')+'</tbody><tfoot>'+row(stats,true)+'</tfoot></table></div>'+notes;
}

export function shareable(report){
 const fields=['orders','gross','returned','customer','revenue',...(report.admin?['panel','unclassified']:[])];
 return !report.partial&&report.rows.length>0&&[...report.rows,report.stats].every(r=>
  fields.every(k=>Number.isSafeInteger(r[k])&&r[k]>=0)&&
  (report.admin||(!Object.hasOwn(r,'panel')&&!Object.hasOwn(r,'unclassified')))&&r.gross-r.returned-r.customer-(report.admin?r.panel:0)===r.revenue);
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
 let controller,loaded=false;
 async function load(){
  if(!valid()||!form.reportValidity())return;
  const month=input.value;
  state.monthlyClosing={company:token.company,month};
  controller?.abort();
  controller=new AbortController();
  const {signal}=controller;
  const current=()=>!signal.aborted&&valid()&&input.value===month;
  share.disabled=true;
  for(const move of form.querySelectorAll('[data-move]'))move.disabled=move.dataset.move==='1'?month>=input.max:month<=input.min;
  const finish=beginContentLoad(result,'Ay kapanışı hazırlanıyor…');
  try{
   const payload=await api('/admin/month-closing?'+new URLSearchParams({company:token.company,month}),'GET',undefined,{signal});
   if(!current())return;
   const {manager,customer,store,company}=payload;
   if(company!==Number(token.company)||manager.month!==month||customer.month!==month||manager.admin!==true||customer.admin!==false)
    throw new Error(t('Raporun mağaza ve dönem bilgileri doğrulanamadı.'));
   const brand=state.data?.company;
   for(const report of [manager,customer]){
    report.store=store;
    if(Number(brand?.id)===company)report.company={id:company,name:store,hasLogo:brand.hasLogo,brandingVersion:brand.brandingVersion};
   }
   const ready=shareable(manager)&&shareable(customer);
   result.innerHTML=closingDocument(manager)+(ready?'':'<p class="sales-warning">'+label('Tutarlar doğrulanana kadar paylaşım kapalı.')+'</p>');
   loaded=true;
   share.disabled=!ready;
   share.onclick=()=>{if(ready&&current())preview({manager,customer},current);};
  }catch(error){
   if(current()){loaded=false;result.innerHTML=contentError(error.message);}
  }finally{finish();}
 }
 input.oninput=()=>{share.disabled=true;};
 input.onchange=()=>void load();
 form.onsubmit=e=>{e.preventDefault();void load();};
 for(const button of form.querySelectorAll('[data-move]'))button.onclick=()=>{
  input.value=shiftMonth(input.value||today,Number(button.dataset.move));
  input.dispatchEvent(new Event('change'));
 };
 return ()=>{if(!loaded)void load();};
}
