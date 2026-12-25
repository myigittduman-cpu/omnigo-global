import {esc,money} from './ui.js';

const labels={late:'Geç gönderim',cancel:'İptal cezası',return:'İade kargosu',service:'Ek hizmet',other:'Diğer ceza'};
export function expenseSummary(totals){
  if(!totals)return '';
  const values=Object.keys(labels).filter(k=>Number.isSafeInteger(totals[k])&&totals[k]);
  return '<section class="report-note"><strong>Ek belgeler · Sipariş dönemi</strong><p>'+
    (values.length?values.map(k=>labels[k]+' '+money(totals[k])).join(' · ')+' · Net gider '+money(values.reduce((a,k)=>a+totals[k],0)):'Bu dönemde kayıtlı ek gider yok.')+
    '</p>Yalnızca eklenen belgeleri kapsar. Pazaryeri hakedişinden tekrar düşülmez.</section>';
}
export function expenseLines(order,index){
  const rows=order.expenses||[];
  const total=rows.reduce((n,r)=>n+r.amount,0);
  const cancelled=['cancelled','returned'].includes(order.status);
  const detail=rows.map(r=>'<small>'+labels[r.kind]+' · '+esc(r.date.split('-').reverse().join('/'))+(r.doc?' · '+esc(r.doc):'')+' · '+money(r.amount)+'</small>').join('');
  const net=cancelled?'<strong>Belgeli net gider '+money(total)+'</strong>':Number.isSafeInteger(order.profitCents)?'<strong>Ek gider sonrası '+money(order.profitCents-total)+'</strong>':'';
  const linked=(order.linkedInvoices||[]).map(row=>'<small>Trendyol · '+esc(row.type)+' · '+money(row.amount)+'</small>').join('');
  return linked+(rows.length?'<div>'+detail+net+'</div>':'')+(order.expenseTarget?'<button type="button" class="btn" data-expense="'+index+'">Belge ekle</button>':'');
}
export function recordExpense(document,order,save){
  const dialog=document.createElement('dialog');
  dialog.className='panel';
  dialog.style.cssText='width:min(440px,92vw);max-height:90dvh;overflow:auto;padding:22px;color:inherit;background:var(--panel,#212c3d);border:1px solid #95825c;border-radius:16px';
  dialog.innerHTML='<form style="display:grid;gap:14px"><strong>Ek gider · '+esc(order.orderNumber)+'</strong><small>Ekstreye dahil olmayan belgeleri girin. Düzeltmeler için alacak belgesini eksi tutarla kaydedin.</small>'+
    '<label>Kesinti türü<select name="kind">'+Object.entries(labels).map(([k,label])=>'<option value="'+k+'">'+label+'</option>').join('')+'</select></label>'+
    '<label>Belge tarihi<input type="date" name="date" required></label><label>Fatura veya belge numarası<input name="document" maxlength="64" required></label>'+
    '<label>Tutar (TL)<input name="amount" inputmode="decimal" required placeholder="0,00"></label><small role="alert"></small><div><button class="btn" type="button">Vazgeç</button> <button class="btn primary" type="submit">Kaydet</button></div></form>';
  document.body.append(dialog);
  dialog.addEventListener('close',()=>dialog.remove(),{once:true});
  dialog.querySelector('button').onclick=()=>dialog.close();
  const form=dialog.querySelector('form');
  form.onsubmit=async e=>{
    e.preventDefault();
    const data=Object.fromEntries(new FormData(form));
    const feedback=form.querySelector('[role=alert]');
    if(!/^-?\d{1,8}([.,]\d{1,2})?$/.test(data.amount)||!Number(data.amount.replace(',','.'))){feedback.textContent='Tutarı binlik ayırıcı olmadan girin.';return;}
    data.amount=Math.round(Number(data.amount.replace(',','.'))*100);
    const submit=form.querySelector('[type=submit]');
    submit.disabled=true;
    try{await save({...data,...order.expenseTarget});dialog.close();}
    catch(error){feedback.textContent=error.message||'Kaydedilemedi.';submit.disabled=false;}
  };
  dialog.showModal();
}
export function linkInvoice(document,row,save){
  const dialog=document.createElement('dialog');
  dialog.className='panel';
  dialog.style.cssText='width:min(440px,92vw);max-height:90dvh;overflow:auto;padding:22px;color:inherit;background:var(--panel,#212c3d);border:1px solid #95825c;border-radius:16px;overflow-wrap:anywhere';
  dialog.innerHTML='<form style="display:grid;gap:14px"><strong>Trendyol · '+esc(row.type)+' · '+money(row.amount)+'</strong>'+
    '<span>'+esc(row.doc||'—')+' · '+esc(row.date.split('-').reverse().join('/'))+'</span>'+
    '<label>Sipariş numarası<input name="order" inputmode="numeric" pattern="[1-9][0-9]{2,39}" value="'+esc(row.order)+'" required></label>'+
    '<small>Yalnızca belgeden doğruladığınız numarayı girin. Eşleştirme ek gider oluşturmaz.</small>'+
    '<small role="alert"></small><div><button class="btn" type="button">Vazgeç</button> '+
    '<button class="btn primary" type="submit">Eşleştir</button> '+
    (row.manual?'<button class="btn" type="submit" formnovalidate value="remove">Bağı kaldır</button>':'')+'</div></form>';
  document.body.append(dialog);
  dialog.addEventListener('close',()=>dialog.remove(),{once:true});
  dialog.querySelector('button').onclick=()=>dialog.close();
  const form=dialog.querySelector('form');
  form.onsubmit=async event=>{
    event.preventDefault();
    const order=event.submitter?.value==='remove'?'':form.elements.order.value;
    if(!window.confirm(order?'Belge '+order+' numaralı siparişle eşleştirilsin mi?':'Sipariş bağlantısı kaldırılsın mı?'))return;
    const buttons=form.querySelectorAll('[type=submit]');
    buttons.forEach(b=>b.disabled=true);
    try{await save({...row.target,order});dialog.close();}
    catch(error){form.querySelector('[role=alert]').textContent=error.message||'Kaydedilemedi.';buttons.forEach(b=>b.disabled=false);}
  };
  dialog.showModal();
}

export function deductionInvoices(source){
  if(source===undefined)return '';
  if(!source)return '<p class="report-note">Trendyol kesinti faturaları için tam aktarım bekleniyor.</p>';
  const date=day=>esc(day.split('-').reverse().join('/'));
  const rows=source.items.map((row,index)=>'<tr><td>'+date(row.date)+'</td><td>'+esc(row.type)+'</td><td>'+esc(row.doc||'—')+'</td><td>'+esc(row.order||'Sipariş eşleşmedi')+(row.manual?' · Yönetici eşleştirmesi':'')+(row.target?' <button type="button" class="btn" data-link-invoice="'+index+'">'+(row.manual?'Düzenle':'Siparişle eşleştir')+'</button>':'')+'</td><td>'+money(row.amount)+'</td></tr>').join('');
  const at=new Date(source.checkedAt*1000).toLocaleString('tr-TR',{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Istanbul'});
  return '<details class="report-note" open><summary><strong>Trendyol · Kesinti faturaları</strong> · '+source.items.length+' belge · Tanımlanan cezalar '+money(source.penalties)+'</summary>'+
    '<p>İşlem tarihine göre · Kaynak kapsamı '+date(source.first)+' – '+date(source.last)+' · Son kontrol '+esc(at)+'</p>'+
    (rows?'<div style="overflow:auto;max-height:19rem" tabindex="0"><table><thead><tr><th>Tarih</th><th>İşlem</th><th>Belge</th><th>Sipariş</th><th>Net kesinti</th></tr></thead><tbody>'+rows+'</tbody></table></div>':'Örtüşen tarihlerde belge bulunamadı.')+
    '<small>Komisyon ve diğer ekstre kalemleri bilgi amaçlıdır. Aynı faturayı ek gider olarak tekrar girmeyin.</small></details>';
}
