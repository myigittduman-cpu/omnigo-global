'use strict';
const assert=require('node:assert/strict');

// Keep the existing request and export helpers in the panel's own scope.
function reportGrid(box,{head,rows,note,graph=false,links=[],totals=[],dateColumn=-1,more=null}){
 if(!Array.isArray(head)||!head.length||!Array.isArray(rows)){
  box.innerHTML='<p role="alert">Rapor sütunları alınamadı.</p>';return;
 }
 const clean=value=>String(value??'').toLocaleLowerCase('tr').replaceAll('ı','i').normalize('NFD').replace(/\p{M}/gu,'').trim();
 const all=head.map((_,i)=>i),compare=new Intl.Collator('tr',{numeric:true,sensitivity:'base'});
 const data=rows.map((cells,index)=>({cells,link:links[index],search:clean(cells.join(' '))}));
 const label=box.closest('.shop-body')?.querySelector('h1')?.textContent||'Rapor';
 const control=(id,title)=>'<button type="button" data-r="'+id+'">'+title+'</button>';
 const options=all.map(i=>'<option value="'+i+'">'+esc(head[i])+'</option>').join('');
 const dates=dateColumn<0?'':'<label>Başlangıç<input type="date" data-start></label><label>Bitiş<input type="date" data-end></label>';
 box.classList.add('og-report');
 box.innerHTML='<p class="or-note">'+esc(note||'')+'</p><div class="or-tools">'+
 '<input type="search" aria-label="Kayıtlarda ara" placeholder="Kayıtlarda ara" autocomplete="off">'+
 '<select aria-label="Aranacak sütun"><option value="-1">Tüm sütunlar</option>'+options+'</select>'+
 '<select aria-label="Sıralama"><option value="">Sıralama</option>'+all.map(i=>[1,-1].map(d=>'<option value="'+i+','+d+'">'+esc(head[i])+(d>0?' ↑':' ↓')+'</option>').join('')).join('')+'</select>'+
 control('filters','Filtreler')+control('columns','Sütunlar')+control('exports','Dışa Aktar')+'</div>'+
 '<div hidden class="or-panel" data-tab="filters">'+dates+'<label>Filtre sütunu<select data-field>'+options+'</select></label>'+
 '<label>Değer<select data-values></select></label>'+control('clear','Temizle')+'</div>'+
 '<div hidden class="or-panel" data-tab="columns">'+all.map(i=>'<label><input type="checkbox" data-column="'+i+'" checked> '+esc(head[i])+'</label>').join('')+'</div>'+
 '<div hidden class="or-panel" data-tab="exports">'+control('csv','CSV indir')+control('xlsx','Excel indir')+'<span>Filtrelenen kayıtlar ve görünür sütunlar</span></div>'+
 '<div class="or-meta"><span role="status"></span><span data-sum></span><select aria-label="Sayfa boyutu">'+[20,50,100,250].map(n=>'<option value="'+n+'">'+n+' kayıt</option>').join('')+'</select></div>'+
 '<div class="or-body" tabindex="0" role="region" aria-label="'+esc(label)+'"></div><nav aria-label="Rapor sayfaları">'+control('prev','Önceki')+'<span></span>'+control('next','Sonraki')+'</nav>'+
 (more?'<div class="or-more">'+control('more','Daha fazla sipariş yükle')+'<span>Filtreler ve indirme yüklenen siparişleri kapsar.</span></div>':'');
 const get=q=>box.querySelector(q),button=k=>get('[data-r="'+k+'"]'),list=q=>[...box.querySelectorAll(q)];
 const input=get('input[type=search]'),column=get('[aria-label="Aranacak sütun"]'),sort=get('[aria-label="Sıralama"]'),size=get('[aria-label="Sayfa boyutu"]');
 const field=get('[data-field]'),facet=get('[data-values]'),start=get('[data-start]'),end=get('[data-end]'),result=get('.or-body'),status=get('[role=status]');
 const checks=list('input[data-column]');
 const visible=()=>checks.filter(c=>c.checked).map(c=>Number(c.dataset.column));
 let filtered=[],page=0;
 function values(){
  const unique=[...new Set(data.map(r=>String(r.cells[field.value]??'')).filter(Boolean))].sort(compare.compare);
  facet.innerHTML='<option value="">Tümü</option>'+unique.map(v=>'<option value="'+esc(v)+'">'+esc(v)+'</option>').join('');
 }
 function day(date){
  const parts=String(date).match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})/);
  return parts?parts[3]+'-'+parts[2].padStart(2,'0')+'-'+parts[1].padStart(2,'0'):'';
 }
 const numeric=i=>totals.includes(i)||/^(sipariş sayısı|adet|ana depo adedi|tutar|tutar \(tl\))$/i.test(head[i]);
 function render(n=0){
  const query=clean(input.value),key=Number(column.value),limit=Number(size.value);
  const invalid=start?.value&&end?.value&&start.value>end.value;
  filtered=invalid?[]:data.filter(row=>{
   if(query&&!(key<0?row.search:clean(row.cells[key])).includes(query))return false;
   if(facet.value&&String(row.cells[field.value])!==facet.value)return false;
   if(start?.value||end?.value){
    const date=day(row.cells[dateColumn]);
    if(!date||start.value&&date<start.value||end.value&&date>end.value)return false;
   }
   return true;
  });
  const [idx,direction]=sort.value.split(',').map(Number);
  if(sort.value)filtered.sort((a,b)=>{
   const x=a.cells[idx],y=b.cells[idx];
   if(idx===dateColumn)return direction*compare.compare(day(x)+x,day(y)+y);
   if(Number.isFinite(Number(x))&&Number.isFinite(Number(y))&&x!==''&&y!=='')return direction*(Number(x)-Number(y));
   return direction*compare.compare(x,y);
  });
  const pages=Math.max(1,Math.ceil(filtered.length/limit));
  page=Math.min(pages-1,Math.max(0,n));
  const cols=visible(),batch=filtered.slice(page*limit,page*limit+limit);
  status.textContent=invalid?'Başlangıç tarihi bitişten sonra olamaz.':filtered.length+' / '+data.length+' kayıt';
  get('[data-sum]').textContent=totals.filter(i=>cols.includes(i)&&filtered.length).map(i=>{
   const total=filtered.reduce((s,r)=>s+Math.round(Number(r.cells[i])*100),0);
   return head[i].replace(' (TL)','')+' · '+(/\(TL\)/.test(head[i])?money(total):(total/100).toLocaleString('tr-TR'));
  }).join('   •   ');
  const max=graph?filtered.reduce((m,r)=>Math.max(m,Number(r.cells[1])||0),1):1;
  const value=(v,i)=>/\(TL\)/.test(head[i])&&v!==''&&v!=null&&Number.isFinite(Number(v))?money(Math.round(Number(v)*100)):v;
  const table='<table><thead><tr>'+cols.map(i=>'<th scope="col" class="'+(numeric(i)?'num':'')+'"><button type="button" data-order="'+i+'">'+esc(head[i])+(sort.value&&i===idx?(direction>0?' ↑':' ↓'):' ↕')+'</button></th>').join('')+'</tr></thead><tbody>'+batch.map(r=>'<tr>'+cols.map(i=>{
   const v=r.cells[i],text=esc(value(v,i));
   const graphBar=graph&&i===1&&Number.isFinite(Number(v))?'<meter value="'+Number(v)+'" max="'+max+'" aria-label="'+esc(r.cells[0])+'"></meter>':'';
   return '<td class="'+(numeric(i)?'num':'')+'">'+(i===0&&r.link?'<a href="'+esc(r.link)+'">'+text+'</a>':text)+graphBar+'</td>';
  }).join('')+'</tr>').join('')+'</tbody></table>';
  result.innerHTML=batch.length?table:'<p>Bu seçim için kayıt bulunamadı.</p>';
  get('nav span').textContent=page+1+' / '+pages;
  button('prev').disabled=!page;button('next').disabled=page+1>=pages;
  for(const k of ['xlsx','csv'])button(k).disabled=!batch.length;
  for(const c of checks)c.disabled=c.checked&&cols.length===1;
 }
 for(const k of ['filters','exports','columns']){
  const trigger=button(k);
  trigger.setAttribute('aria-expanded','false');
  trigger.onclick=()=>{
   for(const tab of list('[data-tab]')){
    tab.hidden=tab.dataset.tab!==k||!tab.hidden;
    button(tab.dataset.tab).setAttribute('aria-expanded',String(!tab.hidden));
   }
  };
 }
 field.onchange=()=>{values();render();};
 input.oninput=()=>render();
 for(const el of [column,sort,size,facet,start,end].filter(Boolean))el.onchange=()=>render();
 for(const c of checks)c.onchange=()=>render(page);
 result.onclick=e=>{
  const el=e.target.closest('[data-order]');if(!el)return;
  const asc=el.dataset.order+',1';
  sort.value=sort.value===asc?el.dataset.order+',-1':asc;render();
  result.querySelector('[data-order="'+el.dataset.order+'"]')?.focus({preventScroll:true});
 };
 button('clear').onclick=()=>{
  input.value=sort.value=facet.value='';column.value='-1';if(start)start.value=end.value='';render();
 };
 function move(delta){
  render(page+delta);result.scrollTop=0;
  if(result.getBoundingClientRect().top<0)result.scrollIntoView({block:'start'});
 }
 button('prev').onclick=()=>move(-1);button('next').onclick=()=>move(1);
 for(const k of ['csv','xlsx'])button(k).onclick=async()=>{
  const cols=visible(),titles=cols.map(i=>head[i]),lines=filtered.map(r=>cols.map(i=>r.cells[i]));
  try{
   if(k==='csv')download('rapor.csv',csv([titles,...lines]),'text/csv');
   else{
    const {saveBook}=await import('./website-workbook.js');
    if(box.isConnected)await saveBook('rapor',[['Kayıtlar',titles,lines]]);
   }
  }catch{status.textContent='Dosya hazırlanamadı. Tekrar deneyin.';}
 };
 if(more)button('more').onclick=async()=>{
  button('more').disabled=true;
  try{
   const next=await more();
   const seen=new Set(data.map(r=>r.link));
   next.rows.forEach((cells,i)=>{
    if(!seen.has(next.links[i]))data.push({cells,link:next.links[i],search:clean(cells.join(' '))});
   });
   const saved=facet.value;values();facet.value=saved;render(page);
   if(!next.more)get('.or-more').remove();
  }catch{status.textContent='Yeni kayıtlar yüklenemedi. Tekrar deneyin.';}
  finally{if(button('more'))button('more').disabled=false;}
 };
 values();render();
}

async function shopReport(panel,type){
 if(type==='customers')return customerPage({box:panel,session,scope,hub});
 const titles={finance:'Finansal Satış Raporu',returnChart:'İadeler Grafik Raporu',pending:'Sonuçlanmamış Siparişler',items:'Ürün Bazlı Satış Raporu',cities:'Şehir Bazlı Sipariş Raporu',allOrders:'Detaylı Sipariş Raporu',chart:'Siparişler Grafik Raporu'};
 if(!Object.hasOwn(titles,type)){panel.innerHTML=link(hub,'Site yönetimine dön');return;}
 const target=type==='items'?'4-1':type==='pending'?'0-0':'4-0';
 panel.innerHTML='<p>'+link(hub+'&section='+target,'← Geri')+'</p><h1>'+esc(titles[type])+'</h1><div data-table>'+loadingState('Rapor hazırlanıyor…')+'</div>';
 const box=panel.querySelector('[data-table]');
 const labels={awaiting_card:'PayTR bekliyor',awaiting_transfer:'Havale bekliyor',due_on_delivery:'Kapıda ödeme',paid:'Ödendi',cancelled:'İptal',returned:'İade'};
 const path='/websites/orders?'+scope;
 try{
  const {reportGrid}=await import('./website-desk.js?v=og-count1');
  if(['chart','returnChart','finance'].includes(type)){
   const {statuses}=await session.request(path+'&summary=1');
   const groups=type==='returnChart'?['cancelled','returned']:Object.keys(labels);
   const rows=groups.map(k=>[labels[k],statuses[k]?.count??0,(statuses[k]?.totalCents??0)/100]);
   return reportGrid(box,{head:['Durum','Sipariş sayısı','Tutar (TL)'],rows,graph:type!=='finance',
    note:'Tüm dönemler · Durumlara göre sipariş sayısı ve tutarı. İade kaydı banka geri ödemesini doğrulamaz.'});
  }
  const detail=type==='pending'||type==='allOrders';
  let page=0;
  async function read(){
   const {rows,more,truncated}=await session.request(path+'&breakdown='+type+'&page='+page);
   if(!Array.isArray(rows))throw Error('Sipariş bilgileri alınamadı.');
   const cells=rows.map(r=>{
    const amount=r.totalCents/100;
    if(detail)return [r.reference,new Date(r.created).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}),labels[r.status]||r.status,amount];
    return type==='items'?[r.label,r.code,r.count,amount]:[r.label,r.count,amount];
   });
   page++;
   return {rows:cells,links:detail?rows.map(r=>siteLink(orders+'&order='+encodeURIComponent(r.key))):[],more,truncated};
  }
  const source=await read();
  const head=detail?['Sipariş','Tarih','Durum','Tutar (TL)']:type==='items'?['Ürün','Ürün kodu','Adet','Tutar (TL)']:['Şehir','Sipariş sayısı','Tutar (TL)'];
  reportGrid(box,{...source,head,dateColumn:detail?1:-1,totals:detail?[]:[head.length-2,head.length-1],
   more:detail&&source.more?read:null,note:detail?'Sipariş detayını açmak için sipariş numarasına tıklayın.':(source.truncated?'Son 500 sipariş. ':'')+'İptal ve iadeler hariç.'});
 }catch(error){box.innerHTML=contentError(error.message);}
}

async function stockGrid({box,scope,session,tool}){
 const {products,inventory}=await import('./products.js');
 const project=await session.request('/websites?'+scope);
 const warehouse=inventory(project,scope);
 if(!warehouse){
  box.innerHTML='<p role="alert">Ana Depo stokları doğrulanamadı.</p>';
  return;
 }
 const variant=tool==='variantStock';
 const rows=products(project,warehouse).filter(p=>!variant||p.count).map(p=>[
  p.title,p.sku,p.bar||'—',p.brand,p.category,p.variant,p.quantity??'—',
  ({unknown:'Belirsiz',in:'Stokta',low:'Az kaldı',out:'Tükendi'})[p.state],p.updated
 ]);
 const head=['Ürün','Ürün kodu','Barkod','Marka','Kategori','Varyant','Ana Depo adedi','Stok durumu','Kontrol'];
 reportGrid(box,{head,rows,note:'Paraşüt Ana Depo · '+(variant?'Bağlantılı ürün kartları. ':'')+'Doğrulanamayan adetler çizgiyle gösterilir.'});
}

const style=`
.shop-body .og-report{display:block;min-width:0;max-width:100%;color:#163354}
.og-report .or-tools,.og-report .or-meta,.og-report .or-panel,.og-report .or-more,.og-report nav{display:flex;align-items:center;gap:9px;flex-wrap:wrap;padding:9px 0}
.og-report .or-tools>*{flex:0 1 auto}
.og-report .or-tools>input{flex:1 1 220px}
.og-report .or-tools select,.og-report .or-meta select,.og-report .or-panel select,.og-report .or-panel label,.og-report input,.og-report button{min-width:0;max-width:100%;width:auto}
.og-report .or-tools select,.og-report .or-panel select{width:min(192px,100%)}
.og-report .or-panel{padding:12px;background:#f3f7fb;border-radius:12px;border:1px solid #d9e3ee}
.og-report .or-panel label{display:flex;gap:6px;align-items:center;flex-wrap:wrap;font-size:13px}
.og-report .or-panel input[type=checkbox]{width:17px;height:17px;min-height:0}
.og-report .or-panel[hidden]{display:none!important}
.og-report .or-meta [role=status]{margin:0 auto 0 0}
.og-report .or-meta [data-sum]{color:#174674;font-weight:650}
.og-report .or-note,.og-report .or-meta,.og-report .or-more{font-size:13px;overflow-wrap:anywhere}
.og-report .or-body{overflow:auto;max-width:100%;border-radius:12px;border:1px solid #dfe6ef;background:white;scroll-margin-top:calc(var(--og-head-height,70px) + 12px)}
.og-report .or-body table{display:table;width:100%;min-width:530px;border-spacing:0;table-layout:auto}
.og-report .or-body thead{display:table-header-group}
.og-report .or-body tbody{display:table-row-group}
.og-report .or-body tr{display:table-row}
.og-report .or-body td,.og-report .or-body th{display:table-cell;min-width:94px;max-width:380px;padding:13px 15px;font-size:13px;color:#173556;background:white;overflow-wrap:anywhere;border-bottom:1px solid #e6ebf0}
.og-report .or-body th{background:#f4f7fb}
.og-report .or-body td.num,.og-report .or-body th.num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.og-report .or-body th button{font-size:12px;letter-spacing:.02em;font-weight:650;padding:3px 0;background:none;box-shadow:none;color:#455e7b;border:none;text-align:inherit;white-space:nowrap}
.og-report .or-body tr:hover td{background:#f6f9fd}
.og-report .or-body meter{display:block;width:100%;height:13px;min-width:100px;max-width:360px}
.og-report .or-body p{padding:14px}
.og-report nav{justify-content:flex-end}
@media(max-width:750px){
 .og-report .or-tools input,.og-report .or-tools select,.og-report .or-panel select,.og-report .or-panel input,.og-report .or-meta select{font-size:16px}
 .og-report .or-body td{font-size:14px}
 .og-report .or-body th button{font-size:13px}
 .og-report .or-tools select{flex:1 1 125px;width:0}
 .og-report .or-tools button{flex:1 1 90px}
}
`;

module.exports=function reports({change,once}){
 change('website-management.css',s=>s+'\n'+style);
 change('products.js',s=>s+'\nexport {products,inventory};\n');
 change('website-management.js',s=>{
  const start=s.indexOf('async function shopReport('),end=s.indexOf('async function showOverview(',start);
  assert(start>=0&&end>start,'Report source not found');
  s=once(s,s.slice(start,end),shopReport.toString()+'\n\n');
  s=once(s," panel.textContent='Sipariş kayıtları okunuyor…';"," if(!panel.firstElementChild)panel.textContent='Sipariş kayıtları okunuyor…';");
  s=once(s,"  panel.innerHTML='<p>'+esc(data.site.brand)+'</p><h1>Site satış raporu</h1>","  panel.innerHTML='<p>'+link(hub+'&section=4-0','← Geri')+' · '+esc(data.site.brand)+'</p><h1>Canlı Rapor</h1>");
  s=once(s,"+'</dl><p>Son okuma '","+'</dl><p>'+link(hub+'&report=finance','Finansal Satış Raporu')+' · '+link(hub+'&report=allOrders','Detaylı Sipariş Raporu')+'</p><p>Son okuma '");
  return s.replaceAll('selectSection(target.section);',"selectSection(target.section||((target.report||target.sales)&&menu.flatMap(group=>group.sections).find(s=>s.items.some(i=>i.href&&i.id===(target.report||'reports'))))||undefined);");
 });
 change('website-desk.js',s=>{
  s=once(s,'export function reportTable(', 'export '+reportGrid.toString()+'\n\n'+stockGrid.toString()+'\n\nexport function reportTable(');
  s=once(s,"reportTable(box,{head:['Şehir','Sipariş','Tutar (TL)'],rows:groups,note:truncated?'Son 500 sipariş.':'İptal ve iadeler hariç.'},true);",
    "reportGrid(box,{head:['Şehir','Sipariş sayısı','Tutar (TL)'],rows:groups,totals:[1,2],graph:true,note:(truncated?'Son 500 sipariş. ':'')+'İptal ve iadeler hariç.'});");
  s=once(s,'if(info.rows)reportTable(logs,info,true);',"if(info.rows){if(ctx.section?.key.startsWith('4-'))reportGrid(logs,{...info,graph:tool==='visits'});else reportTable(logs,info,true);}");
  return once(s," box.toggleAttribute('data-stock-report',tool==='stock'||tool==='variantStock');",
   " if(['history','notifications'].includes(tool))return reportGrid(box,info);\n"+
   " if(ctx.section?.key.startsWith('4-')){\n"+
   "  if((tool==='stock'||tool==='variantStock')&&data.company===4&&data.key==='911adc486e89d8de30d32593c3d41066')return stockGrid(ctx);\n"+
   "  return reportGrid(box,{...info,graph:['couponReport','adChart'].includes(tool)});\n }\n"+
   " box.toggleAttribute('data-stock-report',tool==='stock'||tool==='variantStock');");
 });
};

