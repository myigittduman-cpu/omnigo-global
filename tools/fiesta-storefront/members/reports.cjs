'use strict';
const assert=require('node:assert/strict');

// Reuse Omnigo's Natural Earth boundaries without a third-party request at runtime.
function loadMap(){
 const fs=require('node:fs'),path=require('node:path');
 const asset='public/sales-map-provinces.json';
 const paths=[path.resolve(__dirname,'../../../',asset),path.resolve(__dirname,'../../repo',asset),path.resolve(process.cwd(),asset)];
 try{
  const file=paths.find(p=>fs.existsSync(p));
  if(!file)throw Error('Missing map asset');
  const {width,height,provinces}=JSON.parse(fs.readFileSync(file,'utf8'));
  assert.equal(width,1120);assert.equal(height,490);
  assert.equal(provinces.length,81);assert.equal(new Set(provinces.map(p=>p.name)).size,81);
  return provinces.map(({name,path:d})=>{
   assert(/^[\p{L} ]+$/u.test(name)&&/^M[MLZ0-9.,-]+$/.test(d));
   return [name,d];
  });
 }catch(cause){throw Error('Province geometry is unavailable.',{cause});}
}

function provinceMap(place,metrics){
 const fold=s=>String(s).trim().toLocaleLowerCase('tr').replaceAll('ı','i').normalize('NFD').replace(/\p{M}/gu,'');
 const names=new Map(provinceShapes.map(([name])=>[fold(name),name]));
 const palette=['#e9eef3','#bed6e5','#79adc8','#3b7eaa','#194f78','#0d2e51'];
 const list=provinceShapes.map(([name])=>name).sort((a,b)=>a.localeCompare(b,'tr'));
 place.innerHTML='<div class="or-map-bar"><strong>Türkiye · İl dağılımı</strong>'+
  '<select aria-label="Harita ölçütü">'+metrics.map(([title],i)=>'<option value="'+i+'">'+esc(title)+'</option>').join('')+'</select>'+
  '<select aria-label="İl ayrıntısı"><option value="">İl seçin</option>'+list.map(name=>'<option>'+esc(name)+'</option>').join('')+'</select></div>'+
  '<svg viewBox="0 0 1120 490" aria-label="Türkiye satış yoğunluğu" role="img">'+
  provinceShapes.map(([name,d])=>'<path fill-rule="evenodd" d="'+d+'" data-name="'+esc(name)+'"><title></title></path>').join('')+'</svg>'+
  '<div class="or-map-footer"><span>Düşük <i></i> Yüksek</span><span data-hint></span><small>Natural Earth</small></div>'+
  '<p aria-live="polite"></p>';
 const [mode,city]=place.querySelectorAll('select');
 const paths=Array.from(place.querySelectorAll('path'));
 const out=place.querySelector('p'),hint=place.querySelector('[data-hint]');
 let grouped=new Map(),rank=[];
 function describe(name){
  const values=grouped.get(name);
  return name+' · '+(!values?'Bu seçimde kayıt yok':metrics.map(([title,,currency],i)=>title+' '+(currency?money(values[i]):values[i].toLocaleString('tr-TR'))).join(' · '));
 }
 function show(){
  out.textContent=city.value?describe(city.value):rank.length?'En yüksek · '+describe(rank[0][0]):'Bu seçimde eşleşen il yok.';
  for(const p of paths)p.classList.toggle('or-selected',p.dataset.name===city.value);
 }
 function shade(){
  const i=Number(mode.value);
  rank=[...grouped].sort((a,b)=>b[1][i]-a[1][i]);
  const max=Math.max(1,rank[0]?.[1][i]||0);
  for(const p of paths){
   const key=p.dataset.name,value=grouped.get(key)?.[i]||0;
   p.setAttribute('fill',palette[Math.ceil(5*Math.sqrt(value/max))]);
   p.firstElementChild.textContent=describe(key);
  }
  show();
 }
 mode.onchange=shade;city.onchange=show;
 place.querySelector('svg').onclick=e=>{
  const el=e.target.closest('path');
  if(el){city.value=el.dataset.name;show();}
 };
 return rows=>{
  grouped=new Map();
  let missing=0;
  for(const {cells} of rows){
   const name=names.get(fold(cells[0]));
   const vals=metrics.map(([,i,currency])=>currency?Math.round(cells[i]*100):cells[i]);
   if(!name||!vals.every(v=>Number.isSafeInteger(v)&&v>=0)){missing++;continue;}
   const totals=grouped.get(name)||metrics.map(()=>0);
   vals.forEach((v,i)=>totals[i]+=v);
   grouped.set(name,totals);
  }
  hint.textContent=grouped.size+' il'+(missing?' · Haritaya eklenemeyen satır '+missing:'');
  shade();
 };
}

// The cart report only knows product titles. Ambiguous or unpublished matches
// cannot be priced. Never use draft, warehouse or fallback amounts.
async function cartPrices(data,scope){
 const query=new URLSearchParams(scope),id='911adc486e89d8de30d32593c3d41066';
 if(data?.company!==4||data?.key!==id||query.get('site')!==id||query.get('company')!=='4')return null;
 try{
  const response=await fetch('/api/website-public?site='+id,{cache:'no-store',credentials:'omit',redirect:'error',signal:AbortSignal.timeout(8000)});
  if(!response.ok)return null;
  const snapshot=await response.json();
  if(snapshot.key!==id||!Array.isArray(snapshot.site?.catalog))return null;
  const byTitle=new Map(),skus=new Set(),duplicates=new Set();
  for(const item of snapshot.site.catalog){
   const sku=String(item.sku||'').trim();
   const normalized=sku.toUpperCase();
   if(skus.has(normalized))duplicates.add(normalized);
   skus.add(normalized);
   byTitle.set(item.title,byTitle.has(item.title)?null:{sku,price:item.priceCents});
  }
  return key=>{
   const item=byTitle.get(key);
   return item?.sku&&!duplicates.has(item.sku.toUpperCase())&&Number.isSafeInteger(item.price)&&item.price>0?item:null;
  };
 }catch{return null;}
}

function visitorTimeline(box,info){
 const shell=document.createElement('section'),view=document.createElement('div');
 shell.className='og-report';
 shell.innerHTML='<div class="or-panel"><label>Ziyaret aralığı<select aria-label="Ziyaret aralığı"><option value="day">Günlük</option><option value="month">Aylık</option></select></label></div>';
 shell.append(view);box.replaceChildren(shell);
 const select=shell.querySelector('select');
 function draw(){
  const months=select.value==='month',groups=new Map();
  for(const [label,count] of info.rows){
   const key=months&&/^\d{4}-\d{2}-\d{2}$/.test(label)?label.slice(0,7):label;
   groups.set(key,(groups.get(key)||0)+Number(count));
  }
  const total=[...groups.values()].reduce((a,b)=>a+b,0);
  const rows=[...groups].sort((a,b)=>String(b[0]).localeCompare(String(a[0]))).map(([date,count])=>[date,count,total?(count*100/total).toLocaleString('tr-TR',{maximumFractionDigits:2})+'%':'—']);
  reportGrid(view,{head:[months?'Ay (UTC)':'Gün (UTC)','Ziyaret olayı','Pay'],rows,graph:true,totals:[1],dateColumn:months?-1:0,
   note:[info.note,'Yalnızca izinli olaylar gösterilir. Tekil ziyaretçi, oturum ve bot ayrımı bu kayıtlardan hesaplanamaz.'].filter(Boolean).join(' ')});
 }
 select.onchange=draw;draw();
}


// Keep the existing request and export helpers in the panel's own scope.
function reportGrid(box,{head,rows,note,graph=false,metrics=null,links=[],totals=[],dateColumn=-1,more=null}){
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
 let updateMap;
 if(metrics){
  const place=document.createElement('div');place.className='or-map';
  get('.or-meta').before(place);updateMap=provinceMap(place,metrics);
 }
 const visible=()=>checks.filter(c=>c.checked).map(c=>Number(c.dataset.column));
 let filtered=[],page=0;
 function values(){
  const unique=[...new Set(data.map(r=>String(r.cells[field.value]??'')).filter(Boolean))].sort(compare.compare);
  facet.innerHTML='<option value="">Tümü</option>'+unique.map(v=>'<option value="'+esc(v)+'">'+esc(v)+'</option>').join('');
 }
 function day(date){
  if(/^\d{4}-\d{2}-\d{2}$/.test(String(date)))return String(date);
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
  if(updateMap)updateMap(filtered);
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
   const priced=filtered.filter(r=>r.cells[i]!=null&&r.cells[i]!==''&&Number.isFinite(Number(r.cells[i])));
   if(!priced.length)return head[i].replace(' (TL)','')+' · —';
   const total=priced.reduce((s,r)=>s+Math.round(Number(r.cells[i])*100),0);
   const value=/\(TL\)/.test(head[i])?money(total):(total/100).toLocaleString('tr-TR');
   const coverage=priced.length===filtered.length?'':' ('+priced.length+'/'+filtered.length+' satır)';
   return head[i].replace(' (TL)','')+' · '+value+coverage;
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


function reportMonth(value){
 const fmt=new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Istanbul',year:'numeric',month:'2-digit'});
 return fmt.format(value);
}

function periodBounds(month){
 if(!/^[1-9]\d{3}-(0[1-9]|1[0-2])$/.test(month))throw Error('Geçerli bir ay seçin.');
 const [year,n]=month.split('-').map(Number);
 return [month+'-01',month+'-'+new Date(Date.UTC(year,n,0)).getUTCDate()];
}

// A calendar month uses Turkey time, including the current partial month.
// The endpoint returns totals for the entire period, irrespective of page size.
async function yearlyChart(box,session,path,statuses){
 const [year,n]=reportMonth(new Date()).split('-').map(Number);
 const months=Array.from({length:12},(_,i)=>new Date(Date.UTC(year,n-12+i,1)).toISOString().slice(0,7));
 const summary=Object.values(statuses);
 if(!summary.every(v=>Number.isSafeInteger(v.count)&&v.count>=0))throw Error('Siparişler doğrulanamadı.');
 const total=summary.reduce((sum,v)=>sum+v.count,0);
 // Small shops can render all twelve periods with one list request.
 const groups=new Map(months.map(month=>[month,{count:0,paid:0,pending:0,cancelled:0,returned:0}]));
 let compact=!total;
 if(total>0&&total<=100){
  const source=await session.request(path+'&page=0&pageSize=100');
  compact=Array.isArray(source.items)&&source.items.length===total&&!source.more;
  if(compact)for(const order of source.items){
   const item=groups.get(reportMonth(new Date(order.created)));
   if(!item)continue;
   const bucket=['awaiting_card','awaiting_transfer','due_on_delivery'].includes(order.status)?'pending':order.status;
   if(!['paid','pending','cancelled','returned'].includes(bucket)||!Number.isSafeInteger(order.totalCents))throw Error('Geçersiz sipariş kaydı.');
   item.count++;item[bucket]+=order.totalCents;
  }
 }
 const rows=[];
 for(const month of months){
  if(!box.isConnected)return;
  const [first,last]=periodBounds(month);
  const {amounts,total:count}=compact?{amounts:groups.get(month),total:groups.get(month).count}:
    await session.request(path+'&from='+first+'&until='+last+'&page=0&pageSize=20');
  if(!Number.isSafeInteger(count))throw Error('Sipariş sayısı doğrulanamadı.');
  if(!amounts||!['paid','pending','cancelled','returned'].every(k=>Number.isSafeInteger(amounts[k])))throw Error('Aylık toplamlar doğrulanamadı.');
  const {paid,pending,cancelled,returned}=amounts;
  rows.push([month,(paid+pending)/100,paid/100,pending/100,cancelled/100,returned/100,count]);
 }
 reportGrid(box,{rows,head:['Ay','Geçerli satış (TL)','Tahsilat (TL)','Bekleyen (TL)','İptal (TL)','İade (TL)','Tüm siparişler'],totals:[1,2,3,4,5,6],graph:true,
 note:'Son 12 ay · Sipariş tarihine göre tahsilat ve bekleyen ödemeler. İptal ve iadeler satışa dahil edilmez. Adede tüm durumlar dahildir. Bu ay devam ediyor.'});
}

// Avoid unbounded requests. Only a deliberate report action reads the next page.
// Do not retain customer contact details, shipping addresses or payment documents.
function periodDetail(box,type,session,scope){
 const host=document.createElement('section');
 host.className='og-report or-period';
 const now=reportMonth(new Date());
 const cities=type==='cities',returns=type==='returnChart',ads=type==='adReport'||type==='adChart';
 const monthInput=(label,value)=>'<label>'+label+'<input required type="month" value="'+value+'" max="'+now+'"></label>';
 const [year,n]=now.split('-').map(Number);
 const prev=new Date(Date.UTC(year,n-2,1)).toISOString().slice(0,7);
 const title=cities?'İki ayı il bazında karşılaştır':returns?'Ürünler ve iade nedenleri':ads?'Reklam etiketleri ve siparişler':type==='finance'?'Siparişlerin finansal dökümü':'Promosyonlu siparişler';
 host.innerHTML='<h2>'+title+'</h2><div class="or-panel">'+monthInput(cities?'İlk ay':'Başlangıç ayı',prev)+monthInput(cities?'İkinci ay':'Bitiş ayı',now)+
 '<button type="button" data-run>Dökümü aç</button><button type="button" data-continue hidden>Sonraki kayıtları ekle</button></div>'+
 '<p class="or-note" role="status">Sipariş tarihine göre her adımda en fazla 20 kayıt incelenir.</p><div data-detail></div>';
 box.append(host);
 const inputs=[...host.querySelectorAll('input')],start=host.querySelector('[data-run]'),next=host.querySelector('[data-continue]');
 const content=host.querySelector('[data-detail]'),status=host.querySelector('[role=status]');
 const path='/websites/orders?'+scope;
 let pages=[],seen=new Set(),lines=[],busy=false;
 function reset(){
  pages=[];seen=new Set();lines=[];content.replaceChildren();next.hidden=true;
  status.textContent='Sipariş tarihine göre her adımda en fazla 20 kayıt incelenir.';
 }
 inputs.forEach(i=>i.onchange=reset);
 const names={bankTransfer:'Havale/EFT',cashOnDelivery:'Kapıda ödeme',paytr:'PayTR'};
 const states={paid:'Ödendi',awaiting_card:'PayTR bekliyor',awaiting_transfer:'Havale bekliyor',due_on_delivery:'Kapıda ödeme',returned:'İade',cancelled:'İptal'};
 const amount=v=>Number.isSafeInteger(v)?v/100:'—';
 const extract=order=>{
  const {status:s,reference,created,totalCents:t,pricing:p={}}=order;
  const month=reportMonth(new Date(created));
  if(!Object.hasOwn(states,s)||!Number.isSafeInteger(t))throw Error();
  if(returns){
   if(!Array.isArray(order.lines)||!order.lines.length||order.lines.some(line=>!Number.isSafeInteger(line.quantity)||line.quantity<1))throw Error();
   if(!['cancelled','returned'].includes(s))throw Error();
   return order.lines.map(l=>[states[s],l.sku,l.title,s==='returned'?(order.returnReason||'Belirtilmedi'):'—',l.quantity]);
  }
  if(cities)return [[order.buyer.city||'Belirtilmedi',month,t]];
  if(type==='finance')return [[reference,month,states[s],names[order.method]||'Diğer',amount(p.subtotalCents),amount(p.discountCents),amount(p.shippingCents),amount(t)]];
  const label=ads?p.campaign:p.offer;
  return label?[[label,month,reference,states[s],amount(p.discountCents),amount(t)]]:[];
 };
 function render(first,last,part){
  const note=(part?'Kısmi döküm · Yalnızca incelenen siparişler. ':'')+(returns?'Tam iadeler ve iptaller satır bazında. İade nedeni kaydedilmediyse belirtilmez.':type==='finance'?'Sipariş anındaki tutarlar. Bilinmeyen alanlar çizgiyle gösterilir.':'İptal ve iadeler hariç. Ödeme bekleyen siparişler dahildir.');
  let grid;
  if(cities&&part){
   content.textContent='İki dönemin farkı, tüm kayıtlar incelendiğinde hesaplanır.';
   return;
  }
  if(cities){
   const groups=new Map();
   for(const [city,month,total] of lines){
    const row=groups.get(city)||[city,0,0,0,0];
    const idx=month===first?1:3;
    row[idx]++;row[idx+1]+=total;groups.set(city,row);
   }
   grid={metrics:[[first+' adet',1],[last+' adet',3],[first+' satış',2,true],[last+' satış',4,true]],head:['İl',first+' adet',first+' (TL)',last+' adet',last+' (TL)','Fark (TL)'],rows:[...groups.values()].map(([city,n,a,m,b])=>[city,n,a/100,m,b/100,(b-a)/100]),totals:[1,2,3,4,5]};
  }else if(type==='adChart'){
   const groups=new Map();
   for(const [label,month,,,,value] of lines){
    const id=JSON.stringify([month,label]),row=groups.get(id)||[month+' · '+label,0,0];
    row[1]+=Math.round(value*100);row[2]++;groups.set(id,row);
   }
   grid={head:['Ay · Reklam etiketi','Satış (TL)','Sipariş sayısı'],rows:[...groups.values()].map(([label,total,count])=>[label,total/100,count]),graph:true,totals:[1,2]};
  }else if(returns){
   const groups=new Map();
   for(const [state,sku,title,reason,count] of lines){
    const id=JSON.stringify([state,sku,title,reason]),row=groups.get(id)||[title,0,sku,state,reason];
    row[1]+=Number(count);groups.set(id,row);
   }
   grid={head:['Ürün','Adet','Ürün kodu','Karar','İade nedeni'],rows:[...groups.values()],graph:true,totals:[1]};
  }else if(type==='finance'){
   grid={head:['Sipariş','Ay','Durum','Ödeme','Ara toplam (TL)','İndirim (TL)','Kargo ve hizmet (TL)','Sipariş tutarı (TL)'],rows:lines};
  }else grid={head:[ads?'Reklam':'Promosyon','Ay','Sipariş','Durum','Sipariş indirimi (TL)','Satış (TL)'],rows:lines,totals:[5]};
  reportGrid(content,{...grid,note});
 }
 async function run(restart){
  if(busy)return;
  busy=true;
  const controls=[...inputs,start,next];
  controls.forEach(i=>i.disabled=true);
  try{
   const [first,last]=inputs.map(i=>i.value);
   if(restart)reset();
   if(!first||!last||first>last||last>now||cities&&first===last){
    status.textContent='Ayları kronolojik sırada seçin.';return;
   }
   if(restart){
    const a=periodBounds(first),b=periodBounds(last);
    pages=(cities?[a,b]:[[a[0],b[1]]]).map(([from,until])=>({from,until,page:0}));
   }
   const range=pages[0];
   status.textContent='Kayıtlar inceleniyor…';
   const source=await session.request(path+'&from='+range.from+'&until='+range.until+'&pageSize=20&page='+range.page+(returns?'&view=returns':''));
   if(!Array.isArray(source.items)||source.items.length>20||source.more&&!source.items.length)throw Error();
   const batch=new Set(),fresh=[];
   for(const item of source.items){
    if(!host.isConnected)return;
    const month=reportMonth(new Date(item.created));
    if(month<range.from.slice(0,7)||month>range.until.slice(0,7))throw Error();
    if(!/^[a-f0-9]{24}$/.test(item.key)||seen.has(item.key)||batch.has(item.key))throw Error();
    batch.add(item.key);
    if(!returns&&type!=='finance'&&['cancelled','returned'].includes(item.status))continue;
    const o=await session.request(path+'&order='+item.key);
    if(o.key!==item.key||o.status!==item.status||o.totalCents!==item.totalCents||o.created!==item.created)throw Error();
    fresh.push(...extract(o));
   }
   if(!host.isConnected)return;
   lines.push(...fresh);batch.forEach(k=>seen.add(k));
   if(source.more)range.page++;
   else pages.shift();
   next.hidden=!pages.length;
   status.textContent=seen.size+' sipariş incelendi. '+(pages.length?'Döküm henüz tamamlanmadı.':'Seçilen dönem tamamlandı.');
   render(first,last,pages.length>0);
  }catch{
   reset();status.textContent='Döküm doğrulanamadı. Dönemi kontrol edip yeniden deneyin.';
  }finally{busy=false;controls.forEach(i=>i.disabled=false);}
 }
 start.onclick=()=>run(true);next.onclick=()=>run(false);
}

async function audienceReport(ctx,box,info){
 const {tool,session,scope,data}=ctx;
 if(['likes','compared','postViews','searches','cartItems','visits'].includes(tool)&&info.head.length===2){
  if(tool==='visits')return visitorTimeline(box,info);
  const cart=tool==='cartItems';
  const total=info.rows.reduce((sum,row)=>sum+Number(row[1]),0);
  const find=cart&&info.rows.length?await cartPrices(data,scope):null;
  const pricing=cart&&info.rows.length?(find?'Tahmin, tekil ürün adı ve koduyla eşleşen güncel vitrin liste fiyatını kullanır. Bölge ve bayi fiyatı, indirim ve kargo hariç. Eşleşmeyen satırlar toplama dahil edilmez.':'Vitrin fiyatları doğrulanamadı. Tutarlar hesaplanmadı.'):'';
  const note=[info.note,'Pay, kaydedilen tüm işlemler üzerinden hesaplanır.',pricing].filter(Boolean).join(' ');
  const rows=info.rows.map(([key,count])=>{
   const row=[key,count,total?(100*count/total).toLocaleString('tr-TR',{maximumFractionDigits:2})+'%':'—'];
   if(cart){
    const item=find?.(key),value=item?.price*count;
    const valid=Number.isSafeInteger(count)&&Number.isSafeInteger(value)&&value>0;
    row.push(valid?item.sku:'—',valid?item.price/100:'—',valid?value/100:'—');
   }
   return row;
  });
  return reportGrid(box,{head:[...info.head,'Pay',...(cart?['Ürün kodu','Vitrin fiyatı (TL)','Tahmini tutar (TL)']:[])],rows,graph:true,totals:cart?[1,5]:[1],note});
 }

 const campaign=['offerReport','couponReport','adChart','adReport'].includes(tool);
 const totals=campaign&&info.head.length===4?[1,2,3]:[];
 reportGrid(box,{...info,graph:campaign,totals});
 if(['offerReport','adChart','adReport'].includes(tool))periodDetail(box,tool,session,scope);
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
  const {reportGrid,periodDetail,yearlyChart}=await import('./website-desk.js?v=og-count1');
  if(['chart','returnChart','finance'].includes(type)){
   const {statuses}=await session.request(path+'&summary=1');
   if(type==='chart'){
    const chart=document.createElement('div'),summary=document.createElement('div');
    box.replaceChildren(chart,summary);
    reportGrid(summary,{head:['Durum','Sipariş sayısı','Tutar (TL)'],graph:true,note:'Tüm dönemler · Sipariş durumları',
      rows:Object.keys(labels).map(k=>[labels[k],statuses[k]?.count??0,(statuses[k]?.totalCents??0)/100])});
    chart.innerHTML=loadingState('Son 12 ay hazırlanıyor…');
    try{await yearlyChart(chart,session,path,statuses);}
    catch{chart.innerHTML=contentError('Aylık toplamlar doğrulanamadı.');}
    return;
   }
   const groups=type==='returnChart'?['cancelled','returned']:Object.keys(labels);
   const rows=groups.map(k=>[labels[k],statuses[k]?.count??0,(statuses[k]?.totalCents??0)/100]);
   reportGrid(box,{head:['Durum','Sipariş sayısı','Tutar (TL)'],rows,graph:type!=='finance',
    note:'Tüm dönemler · Durumlara göre sipariş sayısı ve tutarı. İade kaydı banka geri ödemesini doğrulamaz.'});
   return periodDetail(box,type,session,scope);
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
  reportGrid(box,{...source,head,metrics:type==='cities'?[['Sipariş',1],['Satış',2,true]]:null,graph:type==='cities',dateColumn:detail?1:-1,totals:detail?[]:[head.length-2,head.length-1],
   more:detail&&source.more?read:null,note:detail?'Sipariş detayını açmak için sipariş numarasına tıklayın.':(source.truncated?'Son 500 sipariş. ':'')+'İptal ve iadeler hariç.'});
  if(type==='cities')periodDetail(box,type,session,scope);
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
.og-report .or-map{margin:12px 0 4px;padding:clamp(10px,2vw,20px);border:1px solid #d9e3ee;border-radius:14px;background:#fbfcfe;min-width:0}
.og-report .or-map-bar,.og-report .or-map-footer{display:flex;gap:10px;align-items:center;flex-wrap:wrap;justify-content:space-between}
.og-report .or-map-bar strong{margin-right:auto;font-size:15px}
.og-report .or-map-bar select{min-width:0;max-width:100%;width:auto;font-size:16px}
.og-report .or-map svg{display:block;width:100%;max-width:880px;height:auto;margin:8px auto}
.og-report .or-map path{stroke:#fff;stroke-width:1.4;cursor:pointer}
.og-report .or-map path:hover,.og-report .or-map path.or-selected{stroke:#b87f19;stroke-width:3;fill:#e6b85e}
.og-report .or-map-footer{font-size:13px;color:#516577}
.og-report .or-map-footer i{display:inline-block;height:8px;width:66px;border-radius:4px;background:linear-gradient(90deg,#bed6e5,#0d2e51)}
.og-report .or-map p{color:#153a64;font-weight:600;font-size:14px;margin:8px 0 0;overflow-wrap:anywhere}

.og-report .or-period{margin:24px 0 0;padding-top:16px;border-top:1px solid #d9e3ee}
.og-report .or-period h2{font-size:17px;margin:0 0 8px}
.og-report .or-period [hidden]{display:none!important}
.og-report .or-period .or-panel>*{max-width:100%;min-width:0}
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
  const helpers='const provinceShapes='+JSON.stringify(loadMap())+';\n'+[provinceMap,cartPrices,visitorTimeline,reportMonth,periodBounds,audienceReport].map(fn=>fn.toString()).join('\n\n');
  s=once(s,'export function reportTable(', helpers+'\n\nexport '+periodDetail.toString()+'\n\nexport '+yearlyChart.toString()+'\n\nexport '+reportGrid.toString()+'\n\n'+stockGrid.toString()+'\n\nexport function reportTable(');
  s=once(s,"reportTable(box,{head:['Şehir','Sipariş','Tutar (TL)'],rows:groups,note:truncated?'Son 500 sipariş.':'İptal ve iadeler hariç.'},true);",
    "reportGrid(box,{head:['Şehir','Sipariş sayısı','Tutar (TL)'],rows:groups,totals:[1,2],graph:true,metrics:[['Sipariş',1],['Satış',2,true]],note:(truncated?'Son 500 sipariş. ':'')+'İptal ve iadeler hariç.'});");
  s=once(s,'if(info.rows)reportTable(logs,info,true);',"if(info.rows){if(ctx.section?.key.startsWith('4-'))await audienceReport(ctx,logs,info);else reportTable(logs,info,true);}");
  return once(s," box.toggleAttribute('data-stock-report',tool==='stock'||tool==='variantStock');",
   " if(['history','notifications'].includes(tool))return reportGrid(box,info);\n"+
   " if(ctx.section?.key.startsWith('4-')){\n"+
   "  if((tool==='stock'||tool==='variantStock')&&data.company===4&&data.key==='911adc486e89d8de30d32593c3d41066')return stockGrid(ctx);\n"+
   "  return audienceReport(ctx,box,info);\n }\n"+
   " box.toggleAttribute('data-stock-report',tool==='stock'||tool==='variantStock');");
 });
};
