import {api} from './api.js';
import {validClosingAmounts} from './admin-month-share.js';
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
const orderPattern=/^(?=.*[A-Za-z0-9])[A-Za-z0-9._/-]{1,80}$/;

export function manualPeriod(report){
 return report.admin===true&&validCalendarMonth(report.month)&&report.month>='2027-01';
}

// An uncertain response can be retried with the same key. A second intentional entry gets a new form.
export function entryRequest(report,companyId,entries=report.manualEntries??[]){
 let last;
 return ({channel,orderNumber,amount,note})=>{
  const row=report.rows.find(item=>item.channel===channel);
  if(!manualPeriod(report)||!Number.isSafeInteger(companyId)||companyId<1||!validClosingAmounts(row,report))
   throw new Error(t('Tutarları doğrulanmış bir pazaryeri seçin.'));
  orderNumber=typeof orderNumber==='string'?orderNumber.trim():'';
  if(!orderPattern.test(orderNumber))
   throw new Error(t('Sipariş numarası 1–80 karakter olmalı. En az bir harf veya rakam kullanın. A-Z, a-z, 0-9 ve . _ / - geçerlidir.'));
  orderNumber=orderNumber.toUpperCase();
  if(entries.some(item=>item.channel===channel&&(!item.month||item.month===report.month)&&
    item.orderNumber?.trim().toUpperCase()===orderNumber))
   throw new Error(t('Bu sipariş için seçilen ayda ve pazaryerinde zaten kayıt var.'));
  const amountCents=parseMoneyAmount(amount);
  if(amountCents<1)throw new Error(t('Tutar sıfırdan büyük olmalı.'));
  note=typeof note==='string'?note.trim():'';
  if(!/[^\s\p{Cf}]/u.test(note)||Array.from(note).length>500)throw new Error(t('Açıklama 1 ile 500 karakter arasında olmalı.'));
  if(last?.channel===channel&&last.orderNumber===orderNumber&&last.amountCents===amountCents&&last.note===note)return last;
  last=Object.freeze({companyId,month:report.month,channel,orderNumber,amountCents,note,requestId:crypto.randomUUID()});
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
  ['Kayıt tarihi','Tutar','Sipariş no / Açıklama'].map(key=>'<th scope="col">'+label(key)+'</th>').join('')+'</tr></thead><tbody>'+
  matching.map(item=>'<tr><td>'+esc(timestamp.format(new Date(item.createdAt)))+'</td><td>'+price(item.amountCents)+
   '</td><td><strong>'+esc(item.orderNumber||'—')+'</strong><br>'+esc(item.note)+'</td></tr>').join('')+'</tbody></table></div>';
}

function editEntry(report,entries,company,current,refresh){
 const request=entryRequest(report,company,entries);
 const dialog=openDialog(t('Omnigo iptali ekle'),scope(report)+
  '<form class="form-grid close-entry" autocomplete="off"><label><span>'+label('Pazaryeri')+'</span>'+
  '<select name="channel" required><option value="">'+label('Pazaryeri seçin')+'</option>'+
  report.rows.map(row=>'<option value="'+esc(row.channel)+'"'+(validClosingAmounts(row,report)?'':' disabled')+'>'+esc(row.channel)+'</option>').join('')+
  '</select></label><label><span>'+label('İptal tutarı (₺)')+'</span>'+
  '<input name="amount" required data-money-input inputmode="decimal" placeholder="0,00" aria-describedby="closeLimit"></label>'+
  '<output id="closeLimit">'+label('Satışta bulunan tutar tekrar eklenmez. Eksik tutar iki rapora da yansır.')+'</output>'+
  '<label><span>'+label('Sipariş numarası')+'</span><input name="orderNumber" required spellcheck="false" autocapitalize="off"></label>'+
  '<label><span>'+label('Açıklama')+'</span>'+
  '<textarea name="note" rows="3" required placeholder="'+label('İptal nedenini yazın')+'"></textarea></label>'+
  '<div class="form-error" role="alert"></div><div class="dialog-actions"><button type="button" class="btn" data-dismiss-entry>'+
  label('Vazgeç')+'</button><button class="btn primary" type="submit">'+label('Kaydet')+'</button></div></form>',
  {className:'close-entry-dialog'});
 const form=dialog.querySelector('.close-entry'),error=form.querySelector('[role=alert]');
 const {channel,orderNumber,amount,note}=form.elements;
 const active=()=>current()&&dialog.open&&form.isConnected;
 const fields=form.querySelectorAll('button,textarea,input,select');
 let busy=false;
 enhanceMoneyInputs(form);
 form.querySelector('[data-dismiss-entry]').onclick=()=>{if(!busy)dialog.querySelector('.close').click();};
 form.onsubmit=async event=>{
  event.preventDefault();
  if(busy||!active()||!form.reportValidity())return false;
  busy=true;
  try{
   const body=request({channel:channel.value,orderNumber:orderNumber.value,amount:amount.value,note:note.value});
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
 add.disabled=!report.rows.some(row=>validClosingAmounts(row,report));
 add.onclick=()=>{if(!add.disabled&&current())editEntry(report,entries,company,current,refresh);};
 for(const button of root.querySelectorAll('[data-close-history]')){
  button.disabled=false;
  button.onclick=()=>{
   if(!button.disabled&&current())openDialog(t('Omnigo iptal geçmişi'),
    entryHistory(report,entries,button.dataset.closeHistory),{className:'close-history-dialog'});
  };
 }
}
