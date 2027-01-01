import {api} from './api.js';
import {validCalendarMonth} from './calendar-date.js';
import {contentError} from './content-state.js';
import {t} from './i18n.js';
import {enhanceMoneyInputs} from './money-inputs.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {esc,openDialog} from './ui.js';

const label=text=>esc(t(text));
const price=cents=>displayMoneyAmount(cents)+' ₺';
const timestamp=new Intl.DateTimeFormat('tr-TR',{dateStyle:'short',timeStyle:'medium',timeZone:'Europe/Istanbul'});
const scope=report=>'<p class="close-entry-scope">'+esc(report.store)+' · '+esc(report.month.split('-').reverse().join('.'))+'</p>';
const positive=row=>Number.isSafeInteger(row.revenue)&&row.revenue>0;

export function manualPeriod(report){
 return report.admin===true&&validCalendarMonth(report.month)&&report.month>='2027-01';
}

// An uncertain response can be retried with the same key. A second intentional entry gets a new form.
export function entryRequest(report,companyId){
 let last;
 return ({channel,amount,note})=>{
  const row=report.rows.find(item=>item.channel===channel);
  if(!manualPeriod(report)||!Number.isSafeInteger(companyId)||companyId<1||!row||!positive(row))
   throw new Error(t('Cirosu bulunan bir pazaryeri seçin.'));
  const amountCents=parseMoneyAmount(amount);
  if(amountCents<1||amountCents>row.revenue)throw new Error(t('Tutar sıfırdan büyük olmalı ve kalan ciroyu aşmamalı.'));
  note=note.trim();
  if(!note||Array.from(note).length>500)throw new Error(t('Açıklama 1 ile 500 karakter arasında olmalı.'));
  if(last?.channel===channel&&last.amountCents===amountCents&&last.note===note)return last;
  last=Object.freeze({companyId,month:report.month,channel,amountCents,note,requestId:crypto.randomUUID()});
  return last;
 };
}

export function entryHistory(report,entries,channel){
 const row=report.rows.find(item=>item.channel===channel);
 if(!manualPeriod(report)||!row)return '';
 const matching=entries.filter(item=>item.channel===channel&&(!item.month||item.month===report.month))
  .sort((a,b)=>Date.parse(b.createdAt)-Date.parse(a.createdAt));
 if(!matching.length||matching.some(item=>!Number.isSafeInteger(item.amountCents)||item.amountCents<=0||
    !Number.isFinite(Date.parse(item.createdAt)))||matching.reduce((total,item)=>total+item.amountCents,0)!==row.panel)
  return contentError('Kayıtlar doğrulanamadı. Raporu yenileyin.');
 return scope(report)+'<div class="close-history-total"><strong>'+esc(channel)+'</strong><b>'+label('Toplam')+' · '+price(row.panel)+'</b></div>'+
  '<div class="table-scroll" tabindex="0"><table class="corporate-table close-history-grid"><thead><tr>'+
  ['Kayıt tarihi','Tutar','Açıklama'].map(key=>'<th scope="col">'+label(key)+'</th>').join('')+'</tr></thead><tbody>'+
  matching.map(item=>'<tr><td>'+esc(timestamp.format(new Date(item.createdAt)))+'</td><td>'+price(item.amountCents)+
   '</td><td>'+esc(item.note)+'</td></tr>').join('')+'</tbody></table></div>';
}

function editEntry(report,company,current,refresh){
 const request=entryRequest(report,company);
 const dialog=openDialog(t('Omnigo iptali ekle'),scope(report)+
  '<form class="form-grid close-entry" autocomplete="off"><label><span>'+label('Pazaryeri')+'</span>'+
  '<select name="channel" required><option value="">'+label('Pazaryeri seçin')+'</option>'+
  report.rows.map(row=>'<option value="'+esc(row.channel)+'"'+(positive(row)?'':' disabled')+'>'+esc(row.channel)+'</option>').join('')+
  '</select></label><label><span>'+label('İptal tutarı (₺)')+'</span>'+
  '<input name="amount" required data-money-input inputmode="decimal" placeholder="0,00" aria-describedby="closeLimit"></label>'+
  '<output id="closeLimit" aria-live="polite"></output><label><span>'+label('Açıklama')+'</span>'+
  '<textarea name="note" rows="3" required placeholder="'+label('İptal nedenini yazın')+'"></textarea></label>'+
  '<div class="form-error" role="alert"></div><div class="dialog-actions"><button type="button" class="btn" data-dismiss-entry>'+
  label('Vazgeç')+'</button><button class="btn primary" type="submit">'+label('Kaydet')+'</button></div></form>',
  {className:'close-entry-dialog'});
 const form=dialog.querySelector('.close-entry'),error=form.querySelector('[role=alert]');
 const {channel,amount,note}=form.elements;
 const active=()=>current()&&dialog.open&&form.isConnected;
 const available=form.querySelector('output');
 const fields=form.querySelectorAll('button,textarea,input,select');
 let busy=false;
 enhanceMoneyInputs(form);
 channel.onchange=()=>{
  const row=report.rows.find(item=>item.channel===channel.value);
  available.textContent=row&&positive(row)?t('Kalan ciro')+' · '+price(row.revenue):'';
 };
 form.querySelector('[data-dismiss-entry]').onclick=()=>{if(!busy)dialog.querySelector('.close').click();};
 form.onsubmit=async event=>{
  event.preventDefault();
  if(busy||!active()||!form.reportValidity())return false;
  busy=true;
  try{
   const body=request({channel:channel.value,amount:amount.value,note:note.value});
   for(const control of fields)control.disabled=true;
   const result=await api('/admin/month-closing/entries','POST',body);
   if(result?.ok!==true)throw new Error(t('Kayıt doğrulanamadı. Aynı bilgileri tekrar deneyin.'));
   if(active())dialog.close();
   if(current())await refresh();
   return true;
  }catch(reason){
   if(active()){
    if([401,403,423].includes(reason.status)){
     dialog.close();
     await refresh();
    }else error.innerHTML=contentError(reason.message);
   }
   return false;
  }finally{
   busy=false;
   if(active())for(const control of fields)control.disabled=false;
  }
 };
}

export function bindClosingEntries(root,report,entries,company,current,refresh){
 const add=root.querySelector('[data-close-add]');
 if(!add||!manualPeriod(report)||!Array.isArray(entries))return;
 add.disabled=!report.rows.some(positive);
 add.onclick=()=>{if(!add.disabled&&current())editEntry(report,company,current,refresh);};
 for(const button of root.querySelectorAll('[data-close-history]')){
  button.disabled=false;
  button.onclick=()=>{
   if(!button.disabled&&current())openDialog(t('Omnigo iptal geçmişi'),
    entryHistory(report,entries,button.dataset.closeHistory),{className:'close-history-dialog'});
  };
 }
}
