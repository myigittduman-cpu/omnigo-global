'use strict';

// Validate all rows before constructing a saveable batch of changed contacts.
function inspectContacts(rows,known){
 const byMail=new Map(known.map(row=>[String(row[1]).trim().toLowerCase(),row]));
 const normalized=rows.map(row=>row.map(v=>String(v??'').trim()));
 const counts=new Map();
 for(const row of normalized){
  const key=(row[1]||'').toLowerCase();
  counts.set(key,(counts.get(key)||0)+1);
 }
 const changes=[],checks=[];
 let bad=0;
 for(const [index,row] of normalized.entries()){
  const contact=Array.from({length:4},(_,i)=>row[i]||'');
  const [name,email,phone]=contact,key=email.toLowerCase();
  const issues=[];
  if(row.slice(4).some(Boolean))issues.push('Fazladan sütun');
  if(!name)issues.push('Ad eksik');
  if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email))issues.push('E-posta hatalı');
  if(email&&counts.get(key)>1)issues.push('Yinelenen e-posta');
  if(phone&&(!/^[+0-9 ()-]{6,28}$/.test(phone)||phone.replace(/\D/g,'').length<6))issues.push('Telefon hatalı');
  if(contact.some((v,i)=>Array.from(v).length>[120,160,28,80][i]))issues.push('Alan çok uzun');
  if(contact.some((v,i)=>/[\x00-\x1f\x7f]/.test(v)||(i!==2&&/^[=+@-]/.test(v))))issues.push('Geçersiz karakter');
  const old=byMail.get(key);
  const changed=old?['ad','e-posta','telefon','şehir'].filter((_,i)=>contact[i]!==String(old[i]??'')):[];
  if(issues.length)bad++;
  else if(!old||changed.length)changes.push(contact);
  checks.push([index+2,...contact,issues.length?issues.join(' · '):!old?'Yeni':changed.length?'Güncelle · '+changed.join(', '):'Değişmedi']);
 }
 return {bad,checks,changes:bad?[]:changes};
}

function guestSelection(tools,grid,report,info){
 const repeat=info.rows.filter(row=>Number(row[4])>=2);
 tools.innerHTML='<div class="desk-actions"><label>Misafir siparişleri<select><option value="repeat">Birden fazla sipariş</option><option value="all">Tüm misafirler</option><option value="single">Tek sipariş</option></select></label></div>';
 const select=tools.querySelector('select');
 select.onchange=()=>{
  const rows=select.value==='repeat'?repeat:select.value==='single'?info.rows.filter(row=>Number(row[4])===1):info.rows;
  report(grid,{...info,rows,totals:[4,5],note:'Aynı e-posta ile verilen siparişler birlikte gösterilir. '+(info.note||'')});
 };
 select.onchange();
}

function activeCarts(box,info){
 const format=new Intl.DateTimeFormat('tr-TR',{timeZone:'Europe/Istanbul',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit'});
 const rows=info.rows.map(([cart,time,name,qty])=>{
  const date=new Date(time);
  return [cart,Number.isFinite(date.getTime())?format.format(date):'—',name,qty];
 });
 reportGrid(box,{...info,rows,totals:[3],dateColumn:1,note:[info.note,'Saatler Türkiye saatidir. Anonim sepetlere hatırlatma gönderilmez.'].filter(Boolean).join(' · ')});
}

function dealerSummary(box,tool,modules,rows,info){
 const data={...modules,[tool]:rows};
 const prices=new Map((data.priceTypes||[]).map(p=>[p.name,p.rate]));
 const groups=data.dealerGroups||[],fields=data.dealerFields||[];
 const counts=new Map();
 for(const row of data.dealerPrices||[])counts.set(row.tariff,1+(counts.get(row.tariff)||0));
 const summary=document.createElement('details');
 const label=document.createElement('summary');
 label.textContent='Bayi taslağı · '+groups.length+' grup · '+prices.size+' fiyat tipi · '+fields.length+' özel alan';
 summary.append(label);
 const description=document.createElement('p');
 description.textContent='Taslak bayi koşulları kaydedilip yayımlandıktan sonra geçerli olur.';
 summary.append(description);
 const records=groups.map(g=>[g.name,g.tariff,prices.has(g.tariff)?'%'+prices.get(g.tariff):'Fiyat tipi eksik',counts.get(g.tariff)||0]);
 const assigned=new Set(groups.map(g=>g.tariff));
 for(const [name,rate] of prices)if(!assigned.has(name))records.push(['Atanmamış',name,'%'+rate,counts.get(name)||0]);
 if(records.length){
  const table=document.createElement('div');
  table.className='shop-scroll';
  table.innerHTML='<table><thead><tr><th>Grup</th><th>Fiyat tipi</th><th>İndirim</th><th>Özel fiyatlı ürün</th></tr></thead><tbody>'+
    records.map(record=>'<tr>'+record.map(v=>'<td>'+esc(String(v))+'</td>').join('')+'</tr>').join('')+'</tbody></table>';
  summary.append(table);
 }
 if(fields.length){
  const list=document.createElement('p');
  list.textContent='Başvuru alanları · '+fields.map(field=>field.label).join(' · ');
  summary.append(list);
 }
 if(tool==='dealers'){
  const live=document.createElement('p');
  live.textContent='Onay için yayımlanmış gruplar · '+(info.groups?.join(' · ')||'Henüz grup yok');
  summary.append(live);
 }
 const previous=box.querySelector('[data-sales-summary]');
 summary.dataset.salesSummary='';
 summary.open=!!previous?.open;
 if(previous)previous.replaceWith(summary);
 else box.querySelector('[data-list]').before(summary);
}

function basketSearch(form){
 const select=form.elements.namedItem('item');
 const label=document.createElement('label'),input=document.createElement('input');
 label.textContent='Ürün ara';input.type='search';input.placeholder='Ürün adı veya kodu';input.autocomplete='off';
 label.append(input);form.prepend(label);
 const fold=v=>v.toLocaleLowerCase('tr-TR').replaceAll('ı','i').normalize('NFD').replace(/\p{M}/gu,'');
 const options=Array.from(select.options,o=>[o,fold(o.text)]);
 select.required=true;
 input.oninput=()=>{
  const terms=fold(input.value).trim().split(/\s+/);
  const previous=select.value;
  const matches=options.filter(([,v])=>terms.every(t=>v.includes(t))).map(([o])=>o);
  select.replaceChildren(...matches);
  if(!matches.length)select.add(new Option('Eşleşen ürün yok',''));
  else if(matches.some(o=>o.value===previous))select.value=previous;
  else select.selectedIndex=0;
  form.querySelector('button').disabled=!matches.length;
 };
}

module.exports=function salesExtra({change,once}){
 change('website-customers.js',s=>{
  s=once(s,' report(grid,info);', " if(tool==='guests')return guestSelection(tools,grid,report,info);\n report(grid,info);");
  s=once(s," if(tool==='guests')return;",'');
  s=once(s,'İlk dört sütun e-posta adresine göre işlenir.','Ad soyad, e-posta, telefon ve şehir alanları e-posta adresine göre işlenir. Yalnızca şablon sütunlarını yükleyin. Boş telefon ve şehir alanları mevcut iletişim kaydındaki değerleri temizler.');
  const start=s.indexOf("   if(head?.slice(0,4)"),end=s.indexOf("  }catch(err)",start);
  if(start<0||end<0)throw Error('Customer upload changed');
  s=once(s,s.slice(start,end),`   if(head?.slice(0,4).map(v=>v.trim()).join('|')!==columns.join('|')||head.slice(4).some(Boolean)||!rows.length||rows.length>1000)throw Error('Dört sütunlu şablonu koruyun ve 1–1.000 satır seçin.');
   const {bad,changes,checks}=inspectContacts(rows,info.rows);
   report(preview,{head:['Satır',...columns,'İşlem'],rows:checks,note:'Önizleme · Henüz kaydedilmedi.'});
   pending=changes;
   msg.textContent=bad?bad+' satır hatalı. Dosyayı düzeltip yeniden seçin.':pending.length?pending.length+' kayıt değişecek.':'Yeni veya değişmiş kayıt yok.';
   apply.hidden=!pending.length;guard(!!pending.length);
`);
  return s+'\n'+inspectContacts.toString()+'\n'+guestSelection.toString()+'\n';
 });
 change('website-desk.js',s=>{
  s=once(s,'customerDesk(ctx,info,reportTable);return;', "customerDesk(ctx,info,tool==='receivables'?reportTable:reportGrid);return;");
  s=once(s," if(tool==='cartLinks'||tool==='orderEntry'){"," if(tool==='openCarts')return activeCarts(box,info);\n if(tool==='cartLinks'||tool==='orderEntry'){");
  s=once(s,'function editor(ctx,{spec:[limit,fields],library}){','function editor(ctx,details){\n const {spec:[limit,fields],library}=details;');
  s=once(s,' function paint(reveal=-1){',` function paint(reveal=-1){
  if(['dealers','dealerGroups','dealerFields','priceTypes','dealerPrices'].includes(tool))dealerSummary(box,tool,modules,rows,details);`);
  return s+'\n'+activeCarts.toString()+'\n'+dealerSummary.toString()+'\n';
 });
 change('website-basket.js',s=>{
  s=once(s,' const draw=()=>{'," if(tool==='cartLinks')basketSearch(form);\n const draw=()=>{");
  s=once(s,"if(methods.includes('paytr')&&cart.size&&(methods.length===1||tool==='cartLinks'))", "if(cart.size&&(tool==='cartLinks'||(methods.includes('paytr')&&methods.length===1)))");
  s=once(s,'  cart.set(id,Number(form.elements.quantity.value));draw();',`  if(!byKey.has(id))return;
  const qty=Number(form.elements.quantity.value);
  if(!Number.isInteger(qty)||qty<1||qty>99)return;
  cart.set(id,qty);draw();`);
  s=once(s,'<button>Sepete ekle</button>',"<button>\${tool==='cartLinks'?'Ekle / adedi güncelle':'Sepete ekle'}</button>");
  return s+'\n'+basketSearch.toString()+'\n';
 });
};
