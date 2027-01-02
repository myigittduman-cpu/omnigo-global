'use strict';

// Keep row indices tied to the draft or inbox, even when the view is sorted.
function deskView(records,state) {
 const fold=text=>String(text??'').toLocaleLowerCase('tr-TR').normalize('NFD').replace(/[\u0300-\u036f]/g,'').replaceAll('ı','i');
 const words=fold(state.search).split(/\s+/).filter(Boolean);
 const view=records.filter(record=>{
  if(state.status&&record.status!==state.status)return false;
  if(!words.length)return true;
  const text=fold(state.column<0?record.values.join(' '):record.values[state.column]);
  return words.every(word=>text.includes(word));
 });
 if(state.sort>=0){
  const collation=new Intl.Collator('tr-TR',{numeric:true,sensitivity:'base'});
  view.sort((a,b)=>{
   const left=a.order[state.sort],right=b.order[state.sort];
   const result=typeof left==='number'&&typeof right==='number'?left-right:collation.compare(left,right);
   return result*state.direction||a.index-b.index;
  });
 }
 const pages=Math.max(1,Math.ceil(view.length/state.size));
 const page=Math.min(pages-1,Math.max(0,state.page));
 return {view,pages,page,slice:view.slice(page*state.size,(page+1)*state.size)};
}

function deskGrid(host,heading,columns,renderRow,inbox=false) {
 const state={search:'',column:-1,status:'',sort:-1,direction:1,page:0,size:20};
 host.classList.add('og-records');
 const title=esc(heading);
 const options=columns.map((text,i)=>'<option value="'+i+'">'+esc(text)+'</option>').join('');
 host.innerHTML='<div class="og-records-head"><h2>'+title+'</h2><span aria-live="polite"></span></div>'+
  '<div class="og-records-tools"><input type="search" autocomplete="off" aria-label="'+title+' içinde ara" placeholder="Kayıtlarda ara">'+
  '<select aria-label="Arama alanı"><option value="-1">Tüm alanlar</option>'+options+'</select>'+
  (inbox?'<select aria-label="Durum" data-state></select>':'')+
  '<button type="button" data-clear>Temizle</button>'+
  (!inbox?'<button type="button" data-book>Excel indir</button>':'')+'</div>'+
  '<div class="og-records-scroll" tabindex="0" role="region" aria-label="'+title+'"><table aria-label="'+title+'"><thead><tr>'+
  columns.map((text,i)=>'<th scope="col"><button type="button" data-sort="'+i+'">'+esc(text)+'</button></th>').join('')+
  '<th scope="col">İşlemler</th></tr></thead><tbody></tbody></table></div>'+
  '<div class="og-records-page"><select aria-label="Sayfadaki kayıt sayısı">'+[20,50,100].map(size=>'<option value="'+size+'">'+size+' kayıt</option>').join('')+'</select>'+
  '<button type="button" data-prev>Önceki</button><span></span><button type="button" data-next>Sonraki</button></div><div class="og-grid-error" role="alert"></div>';
 const pick=selector=>host.querySelector(selector);
 const input=pick('[type=search]'),column=pick('select'),status=pick('[data-state]'),clear=pick('[data-clear]'),book=pick('[data-book]');
 const headers=Array.from(host.querySelectorAll('[data-sort]')),body=pick('tbody'),counter=pick('.og-records-head span');
 const size=pick('.og-records-page select'),prev=pick('[data-prev]'),next=pick('[data-next]'),pageLabel=pick('.og-records-page span');
 const problem=pick('.og-grid-error');
 let records=[],visible=[],exporting=false;
 function paint(page=0){
  state.page=page;
  const result=deskView(records,state);
  state.page=result.page;
  visible=result.view;
  const ordered=state.sort===-1&&!state.search.trim()&&!state.status;
  headers.forEach((button,i)=>button.parentElement.setAttribute('aria-sort',state.sort===i?(state.direction===1?'ascending':'descending'):'none'));
  body.innerHTML=result.slice.map(record=>renderRow(record,ordered)).join('')||
   '<tr><td class="og-no-records" colspan="'+(columns.length+1)+'">'+(records.length?'Aramanızla eşleşen kayıt yok.':'Henüz kayıt yok.')+'</td></tr>';
  counter.textContent=visible.length===records.length?records.length+' kayıt':visible.length+' / '+records.length+' kayıt';
  prev.disabled=result.page===0;
  next.disabled=result.page+1===result.pages;
  clear.disabled=ordered&&state.column===-1;
  pageLabel.textContent=(result.page+1)+' / '+result.pages;
  if(book)book.disabled=exporting||!visible.length;
 }
 function reset(){
  input.value=state.search='';
  column.value=state.column=-1;
  state.status='';
  if(status)status.value='';
  state.sort=-1;
  state.direction=1;
 }
 input.oninput=()=>{state.search=input.value;paint();};
 column.onchange=()=>{state.column=Number(column.value);paint();};
 if(status)status.onchange=()=>{state.status=status.value;paint();};
 size.onchange=()=>{state.size=Number(size.value);paint();};
 clear.onclick=()=>{reset();paint();input.focus();};
 headers.forEach((button,i)=>button.onclick=()=>{
  if(state.sort!==i){state.sort=i;state.direction=1;}
  else if(state.direction===1)state.direction=-1;
  else state.sort=-1;
  paint();
 });
 const advance=direction=>{
  paint(state.page+direction);
  if(host.getBoundingClientRect().top<0)host.scrollIntoView({block:'start'});
 };
 prev.onclick=()=>advance(-1);
 next.onclick=()=>advance(1);
 if(book)book.onclick=async()=>{
  const rows=visible.map(r=>r.values);
  exporting=book.disabled=true;
  problem.textContent='';
  try{await (await import('./website-workbook.js')).saveBook('liste',[['Kayıtlar',columns,rows]]);}
  catch(error){problem.textContent=error.message;}
  finally{exporting=false;book.disabled=!visible.length;}
 };
 return (nextRecords,reveal=-1)=>{
  records=nextRecords;
  if(status){
   const states=new Set(records.map(record=>record.status).filter(Boolean));
   if(state.status)states.add(state.status);
   status.innerHTML='<option value="">Tüm durumlar</option>'+Array.from(states,text=>'<option value="'+esc(text)+'">'+esc(text)+'</option>').join('');
   status.value=state.status;
  }
  if(reveal>=0){reset();paint(Math.floor(reveal/state.size));}
  else paint(state.page);
 };
}

function editableDeskGrid({list,tool,data,rows,fields,media,label}) {
 const columns=Object.entries(fields).map(([key,type])=>[key,type.replace('?','')]);
 const headings=columns.map(([key])=>deskFieldLabel(key,tool));
 const show=deskGrid(list,'Taslak kayıtları',headings,({row,index:i,values},ordered)=>{
  const url=shareUrl(data,tool,row);
  const cells=columns.map(([key,kind],n)=>{
   if(kind==='image')return '<td>'+(row[key]?'<img src="'+esc(media(row[key]))+'" loading="lazy" width="64" height="52" alt="'+esc(headings[n])+'">':'—')+'</td>';
   const text=values[n];
   const value=kind==='money'&&row[key]!=null?money(row[key]):text;
   return '<td>'+(String(value).length>145?'<details><summary>'+esc(String(value).slice(0,98))+'…</summary>'+esc(value)+'</details>':esc(value)||'—')+'</td>';
  }).join('');
  const moves=ordered?((i?'<button type="button" data-action="up" aria-label="Yukarı taşı">↑</button>':'')+
   (i+1<rows.length?'<button type="button" data-action="down" aria-label="Aşağı taşı">↓</button>':'')):'';
  return '<tr data-row="'+i+'">'+cells+'<td><div class="desk-actions">'+moves+action('edit','Düzenle')+action('remove','Kaldır')+'</div>'+
   (url?'<input readonly aria-label="Paylaşım bağlantısı" value="'+esc(url)+'">':'')+'</td></tr>';
 });
 return reveal=>show(rows.map((row,index)=>{
  const values=columns.map(([key,kind])=>row[key]==null?'':label(kind,row[key]));
  return {row,index,values,order:values};
 }),reveal);
}

function incomingDeskGrid(logs,messages,tool,dealerActions) {
 const headings=['Tarih','Durum','Başlık','E-posta','Ayrıntılar'];
 const show=deskGrid(logs,'Gelen kayıtlar',headings,({row:r,index,values})=>{
  const order=/^[a-f0-9]{24}$/.test(r.order)?'<a href="/admin/siparisler/'+esc(r.order)+'">Siparişi incele</a>':'';
  const controls=tool==='dealers'?dealerActions(r):tool==='reviews'?action('Onaylı','Yayımla')+action('Gizli','Gizle'):r.state==='Yeni'?action('İşlendi','İşlendi'):action('Yeni','Geri al');
  return '<tr>'+values.map((value,i)=>'<td>'+(esc(value)||'—')+(i===4?order:'')+'</td>').join('')+
    '<td><div class="desk-actions" data-idx="'+index+'">'+action('archive','Arşivle')+controls+'</div></td></tr>';
 },true);
 return ()=>show(messages.map((row,index)=>{
  const date=new Date(row.created),stamp=date.valueOf();
  const detail=[row.check,row.amountCents!=null?money(row.amountCents):'',row.rating?row.rating+'/5':'',row.message].filter(Boolean).join(' · ');
  const values=[Number.isFinite(stamp)?date.toLocaleString('tr-TR'):'',row.state??'',row.title??'',row.email??'',detail];
  return {row,index,status:row.state,values,order:[stamp,...values.slice(1)]};
 }));
}

// Scoped to the secondary screens, leaving product and report controls untouched.
const style=`
.og-console .desk[data-og-desk]{min-width:0;max-width:100%}
.og-console .desk[data-og-desk] :is(.desk-fields,.og-fields){display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr));gap:16px;align-items:start}
.og-console .desk[data-og-desk] :is(.desk-fields,.og-fields)>:is(fieldset,label){min-width:0;max-width:100%;line-height:1.45}
.og-console .desk[data-og-desk] :is(.desk-fields,.og-fields)>label:has(textarea){grid-column:1/-1}
.og-console .desk[data-og-desk] .desk-actions button{min-height:40px;max-width:100%;white-space:normal}
.og-console .desk[data-og-desk] :is(.desk-fields,.og-fields) :is(select,input:not([type=checkbox]),textarea){box-sizing:border-box;font-size:14px;min-height:44px;border-radius:10px}
.og-console .desk[data-og-desk] :is(.desk-fields,.og-fields) :is(select,input,textarea):focus-visible,.og-console .og-records :focus-visible{outline:2px solid #896124;outline-offset:2px}
.og-console .desk[data-og-desk] form.og-service>.og-version{font-size:13px;color:#566b82}
.og-console .og-records{background:#fff;border:1px solid var(--og-border);border-radius:14px;min-width:0;max-width:100%;box-sizing:border-box;scroll-margin-top:calc(var(--og-head-height,66px) + 16px);margin:12px 0 16px;box-shadow:var(--og-shadow)}
.og-console .og-records :is(.og-records-tools,.og-records-head,.og-records-page){display:flex;align-items:center;flex-wrap:wrap;gap:10px;padding:14px 16px}
.og-console .og-records .og-records-head{justify-content:space-between;padding-bottom:0;color:#50657e}
.og-console .og-records h2{font-size:16px;line-height:1.45;margin:0;color:var(--og-ink)}
.og-console .desk .og-records :is(input:not([type=checkbox]),select,button){font-size:14px;min-width:0;max-width:100%;width:auto;min-height:40px;box-sizing:border-box;border-radius:9px;padding:8px 12px}
.og-console .desk .og-records input[type=search]{flex:1 1 280px}
.og-console .desk .og-records .og-records-tools select{flex:0 1 185px}
.og-console .og-records-scroll{overflow:auto;max-width:100%;overscroll-behavior-x:contain;border-block:1px solid var(--og-border)}
.og-console .og-records table{width:100%;border-collapse:collapse;min-width:610px}
.og-console .og-records table :is(th,td){text-align:left;vertical-align:middle;padding:12px 16px;border-bottom:1px solid var(--og-border);font-size:13px;color:var(--og-ink);min-width:95px;max-width:380px;overflow-wrap:anywhere}
.og-console .og-records tr:last-child td{border-bottom:0}
.og-console .og-records tr:hover td{background:#f8fafd}
.og-console .og-records table th{padding-block:5px;background:#f4f7fb;color:#455c77;font-weight:600;text-transform:none;white-space:nowrap}
.og-console .desk .og-records th button{background:none;color:#455c77;padding:6px 0;font-size:13px;text-align:left;border:0;box-shadow:none;font-weight:600;white-space:nowrap}
.og-console .og-records th button::after{content:' ↕';font-size:13px;color:#627b97}
.og-console .og-records th[aria-sort=ascending] button::after{content:' ↑'}
.og-console .og-records th[aria-sort=descending] button::after{content:' ↓'}
.og-console .desk .og-records button:is([data-clear],[data-action=up],[data-action=down],[data-prev],[data-next],[data-action=remove],[data-action=archive]){background:white;color:#294564;border:1px solid var(--og-border)}
.og-console .desk .og-records button:is([data-action=remove],[data-action=archive]){color:#942d2d}
.og-console .desk .og-records button:enabled:hover{background:#f5e7c6;color:#102f55}
.og-console .og-records td .desk-actions{margin:0;gap:6px;min-width:204px;width:max-content;max-width:300px}
.og-console .desk .og-records td .desk-actions button{font-size:13px;padding:6px 10px}
.og-console .desk .og-records td select{max-width:180px}
.og-console .desk .og-records td input[readonly]{margin-top:8px;width:100%}
.og-console .og-records .og-no-records{text-align:center;padding:36px 16px;color:#50657e}
.og-console .og-records td summary{cursor:pointer;color:#21486e}
.og-console .og-records td a{display:block;text-decoration:underline;margin-top:6px}
.og-console .og-records-page{justify-content:flex-end}
.og-console .og-records-page select{margin-right:auto}
.og-console .og-records .og-grid-error:not(:empty){padding:12px 16px;color:#942d2d}
@media(max-width:800px){
 .og-console .desk[data-og-desk] :is(.desk-fields,.og-fields,.og-records) :is(select,input:not([type=checkbox]),textarea){font-size:16px}
 .og-console .desk .og-records .og-records-tools select{flex:1 1 150px}
 .og-console .desk .og-records td{font-size:14px}
 .og-console .desk .og-records button{min-height:44px}
 .og-console .desk .og-records .og-records-page{justify-content:center;gap:6px}
}
@media(max-width:480px){
 .og-console .desk .og-records .og-records-page select{width:100%}
 .og-console .desk .og-records :is(.og-records-head,.og-records-tools,.og-records-page){padding-inline:10px}
 .og-console .desk .og-records .og-records-page button{padding-inline:7px}
}
`;

module.exports=({change,once})=>{
 const source=[deskView,deskGrid,editableDeskGrid,incomingDeskGrid].join('\n').replaceAll('\r\n','\n');
 change('website-desk.js',text=>{
  let s=once(text,'export async function mountDesk(ctx){',source+'\nexport async function mountDesk(ctx){\n ctx.box.toggleAttribute("data-og-desk",/^[0235]-/.test(ctx.section?.key));');
  const start=s.indexOf(" let label=titles[key],field='';"),end=s.indexOf(' if(opts[kind]){',start);
  if(start<0||end<=start)throw Error('Field labels changed');
  const labels=s.slice(start,end).replace(",field=''","");
  s=once(s,s.slice(start,end)," const label=deskFieldLabel(key,tool);let field='';\n");
  s=once(s,'function inputControl(key,type,value,opts,tool){',"function deskFieldLabel(key,tool){\n"+labels+" return label||key;\n}\nfunction inputControl(key,type,value,opts,tool){");
  s=once(s,' editorTools(ctx,bar,rows,paint,note,limit);',
   " const grid=box.hasAttribute('data-og-desk')?editableDeskGrid({list,tool,data,rows,fields,media,label}):null;\n editorTools(ctx,bar,rows,paint,note,limit);");
  s=once(s,' function paint(){\n  list.innerHTML=rows.length?rows.map((row,i)=>{',' function paint(reveal=-1){\n  if(grid)grid(reveal);\n  else list.innerHTML=rows.length?rows.map((row,i)=>{');
  s=once(s,'rows[index]=row;guard(true);paint();','rows[index]=row;guard(true);paint(index);');
  s=once(s,'  if(cmd===\'remove\')rows.splice(i,1);',"  if(cmd==='remove'){if(grid&&!confirm('Bu kaydı taslak listesinden kaldırmak istiyor musunuz?'))return;rows.splice(i,1);}");
  s=once(s,'    function paintInbox(){',"    const inboxGrid=box.hasAttribute('data-og-desk')?incomingDeskGrid(logs,messages,tool,dealerActions):null;\n    function paintInbox(){\n     if(inboxGrid){inboxGrid();return;}");
  return s;
 });
 change('website-management.css',s=>s+'\n'+style);
};

