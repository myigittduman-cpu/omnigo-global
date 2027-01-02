import {escapeWebsite as esc,websiteMoney} from './website-format.js';

const collator=new Intl.Collator('tr',{numeric:true,sensitivity:'base'});
const format=new Intl.NumberFormat('tr-TR');
const normalize=value=>String(value??'').toLocaleLowerCase('tr').replaceAll('ı','i').normalize('NFD').replace(/\p{M}/gu,'');
const code=row=>String(row.sku??'').trim().toUpperCase();
const states={in:'Stokta',low:'Az kaldı',out:'Tükendi',unknown:'Belirsiz'};
const columns={item:'Ürün',category:'Kategori & Marka',price:'Fiyat',stock:'Stok',variant:'Varyant',tags:'Etiketler',availability:'Durum',updated:'Güncelleme'};
const options=values=>Object.entries(values).map(([key,label])=>`<option value="${esc(key)}">${esc(label)}</option>`).join('');
const menu=(title,body)=>`<details><summary>${title}</summary><div class="fp-pop">${body}</div></details>`;
function local(value){
 if(!value)return '';
 try{
  const url=new URL(value,location.href);
  return url.origin===location.origin&&/^https?:$/.test(url.protocol)?esc(url.pathname+url.search+url.hash):'';
 }catch{return '';}
}
function imageSource(src){
 if(typeof src!=='string')return '';
 if(/^data:image\/(png|jpe?g|webp|avif|gif);base64,/i.test(src)||/^https:\/\//i.test(src))return esc(src);
 return local(src);
}
function uniqueRows(list){
 const index=new Map();
 for(const row of list){
  const key=code(row);
  if(key)index.set(key,index.has(key)?null:row);
 }
 return index;
}
function inventory(project,scope){
 const query=new URLSearchParams(scope);
 if(project?.company!==4||project.key!=='911adc486e89d8de30d32593c3d41066'||query.get('company')!=='4'||query.get('site')!==project.key)return null;
 return Array.isArray(project.mainWarehouse?.rows)?project.mainWarehouse:null;
}
function products(data,warehouse,flags=data.stockFlags){
 const checked=new Date(warehouse?.checkedAt||NaN);
 const updated=Number.isFinite(checked.valueOf())?checked.toLocaleString('tr-TR',{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'}):'—';
 const {catalog,shop,modules}=data.site;
 const bySku=uniqueRows(catalog),depot=uniqueRows(warehouse?.rows||[]);
 const categories=new Map(shop.categories.map(c=>[c.id,c.label]));
 const brands=new Map((shop.brands||[]).map(b=>[b.id,b.name]));
 const extra=new Map((shop.products||[]).map(p=>[p.key,p]));
 const linked=new Map(catalog.map(p=>[p.key,new Set()]));
 for(const {product,related} of modules?.variants||[]){
  if(product===related||!linked.has(product)||!linked.has(related))continue;
  linked.get(product).add(related);
  linked.get(related).add(product);
 }
 return catalog.map((entry,index)=>{
  const p={...extra.get(entry.key),...entry};
  const title=p.title||'İsimsiz ürün',sku=String(p.sku||'').trim();
  const barcode=String(p.barcode||'').trim();
  const match=bySku.get(code(p))===entry&&depot.get(code(p));
  const card=match&&match.archived===false&&String(match.sku).trim()===sku&&(!match.depot||match.depot==='ANA DEPO')&&
    (!barcode||!match.barcode||barcode===String(match.barcode).trim())?match:null;
  const quantity=warehouse?.current===true&&card&&!card.review&&Number.isSafeInteger(card.quantity)&&card.quantity>=0?card.quantity:null;
  const state=quantity==null?'unknown':quantity===0?'out':quantity<=5?'low':'in';
  const price=Number.isSafeInteger(p.priceCents)&&p.priceCents>0?p.priceCents:null;
  const brand=brands.get(p.brandId)||[...brands.values()].find(name=>name&&normalize(title).startsWith(normalize(name)+' '))||'—';
  const category=categories.get(p.categoryId)||'—';
  const count=linked.get(p.key).size;
  const variant=count?count+' varyant':'Varyantsız';
  const tags=[...new Set([...(Array.isArray(p.tags)?p.tags.filter(t=>typeof t==='string'):[]),
   p.featured&&'Öne çıkan',price&&p.compareAtCents>price&&'İndirimli'].filter(Boolean))];
  const bar=barcode||String(card?.barcode||'');
  const photo=imageSource(data.media?.[p.imageKey]);
  const availability=quantity==null||typeof flags?.[p.key]!=='boolean'?'—':flags[p.key]&&price&&quantity>0?'Aktif':'Pasif';
  return {availability,updated,index,key:p.key,title,sku,bar,brand,category,quantity,state,price,variant,count,tags,photo,
   text:normalize([title,sku,bar,brand,category,...tags].join(' '))};
 });
}

export function mountProducts({box,session,scope,data,hub,section,editHref,tools=section.items}){
 let rows=products(data,inventory(data,scope));
 let page=1,result=[],batch=[];
 const selected=new Set();
 const facets=field=>Object.fromEntries([...new Set(rows.map(p=>p[field]))].sort(collator.compare).map(v=>[v,v]));
 const filters={state:['Stok',states],category:['Kategori',facets('category')],brand:['Marka',facets('brand')],price:['Fiyat',{yes:'Fiyatı var',no:'Fiyatı yok'}],
  photo:['Görsel',{yes:'Görseli var',no:'Görseli yok'}],variant:['Varyant',{yes:'Varyantlı',no:'Varyantsız'}],
  tag:['Etiket',Object.fromEntries([...new Set(rows.flatMap(p=>p.tags))].map(v=>[v,v]))]};
 const buttons=tools.filter(t=>t.href&&local(t.href)).map(t=>`<a href="${local(t.href)}">${esc(t.title)}</a>`).join('');
 const sorts={'':'Sıralama',title:'Ürün adı A → Z','-title':'Ürün adı Z → A',sku:'Ürün kodu',price:'Fiyat artan','-price':'Fiyat azalan',quantity:'Stok artan','-quantity':'Stok azalan'};
 box.classList.add('fp-products');
 box.innerHTML=`<div class="fp-head">
  <a href="${local(hub)}" class="fp-back" aria-label="Geri" title="Geri">←</a>
  <span class="fp-icon"><svg width="22" height="22" viewBox="0 0 24 24" stroke="currentColor" fill="none" stroke-width="1.7" aria-hidden="true"><path d="M4 7h16l1 14H3L4 7Zm4 3V6a4 4 0 0 1 8 0v4"/></svg></span>
  <div><h1>Ürünler</h1><small>Toplam ${format.format(rows.length)} ürün</small></div>
  <div class="fp-source">Stok · Paraşüt Ana Depo &nbsp;|&nbsp; Durum · Sepete eklenebilirlik</div>
  <div class="fp-tools">
   ${menu('Yardım','Stok, Ana Depo’daki fiziksel adettir. 1–5 adet “Az kaldı” olarak gösterilir. Belirsiz stokta ürün kodunu ve depo bağlantısını kontrol edin. Düzenlemek için ürün adına tıklayın. Seçimler sayfa değişiminde korunur.')}
   ${menu('İşlemler','<button type="button" data-refresh>Stokları yenile</button>'+buttons)}
   ${menu('Dışa Aktar','<button type="button" data-download="table">Mevcut Tabloyu Aktar</button><button type="button" data-download="all">Detaylı Excel Tablosu</button><button type="button" data-download="selected">Seçilenleri indir · Excel</button>')}
  </div></div>
 <div class="fp-search">
  <input type="search" autocomplete="off" aria-label="Ürün ara" placeholder="Ürün adı, stok kodu veya barkod ara">
  <select aria-label="Durum" data-status><option value="">Durum: Tümü</option><option>Aktif</option><option>Pasif</option></select>
  ${menu('<span data-filter-label>Filtreler</span>','<label>Filtre şablonları<select data-templates><option value="">Şablon seç</option></select></label><button type="button" data-new-template>Yeni şablon</button>'+Object.entries(filters).map(([field,[label,values]])=>`<label>${label}<select data-filter="${field}"><option value="">Tümü</option>${options(values)}</select></label>`).join('')+'<button type="button" data-clear>Temizle</button><button type="button" data-apply>Filtreleri uygula</button>')}
  ${menu('Sütunlar',Object.entries(columns).slice(1).map(([key,name])=>`<label><input type="checkbox" data-column="${key}" checked>${name}</label>`).join(''))}
  <select aria-label="Sıralama" data-sort>${options(sorts)}</select>
 </div>
 <div class="fp-notes"><span role="status"></span><button type="button" data-uncheck hidden></button></div>
 <div class="fp-sheet"><table aria-label="Ürünler"><thead><tr><th><input type="checkbox" data-all aria-label="Sayfadaki ürünleri seç"></th>
 ${Object.entries(columns).map(([key,name])=>`<th scope="col" data-col="${key}">${name}</th>`).join('')}<th aria-label="İşlemler">İşlemler</th></tr></thead><tbody></tbody></table></div>
 <div class="fp-pages"><span data-total></span><select aria-label="Sayfa boyutu" data-size>${options({20:'20 ürün',50:'50 ürün',100:'100 ürün',500:'500 ürün',1000:'1000 ürün'})}</select><button type="button" data-prev>Önceki</button><span data-page></span><button type="button" data-next>Sonraki</button></div>`;
 box.addEventListener('error',e=>{if(e.target instanceof HTMLImageElement)e.target.hidden=true;},true);
 const one=s=>box.querySelector(s),many=s=>[...box.querySelectorAll(s)];
 const search=one('input[type=search]'),sort=one('[data-sort]'),status=one('[data-status]'),size=one('[data-size]'),all=one('[data-all]');
 const notice=one('[role=status]'),tbody=one('tbody'),uncheck=one('[data-uncheck]');
 const close=()=>many('details[open]').forEach(d=>d.open=false);
 box.addEventListener('click',e=>{
  const current=e.target.closest('details');
  for(const d of many('details[open]'))if(d!==current)d.open=false;
 });
 box.addEventListener('keydown',e=>{if(e.key==='Escape'){one('details[open] summary')?.focus();close();}});
 function selection(){
  const n=batch.filter(p=>selected.has(p.index)).length;
  all.checked=n>0&&n===batch.length;all.indeterminate=n>0&&n<batch.length;all.disabled=!batch.length;
  uncheck.hidden=!selected.size;
  uncheck.textContent=selected.size+' seçili · Seçimi temizle';
  one('[data-download=selected]').disabled=!selected.size;
  one('[data-download=all]').disabled=one('[data-download=table]').disabled=!result.length;
  for(const input of many('tbody input')){
   input.checked=selected.has(Number(input.dataset.pick));
   input.closest('tr').classList.toggle('fp-selected',input.checked);
  }
 }
 function render(){
  const terms=normalize(search.value.trim()).split(/\s+/);
  const active=many('[data-filter]').filter(s=>s.value);
  one('[data-filter-label]').textContent='Filtreler'+(active.length?' ('+active.length+')':'');
  result=rows.filter(p=>terms.every(t=>p.text.includes(t))&&(!status.value||p.availability===status.value)&&active.every(s=>{
   const k=s.dataset.filter;
   if(k==='tag')return p.tags.includes(s.value);
   if(['price','photo','variant'].includes(k))return Boolean(k==='variant'?p.count:p[k])===(s.value==='yes');
   return p[k]===s.value;
  }));
  const field=sort.value.replace(/^-/,'');
  if(field)result.sort((a,b)=>{
   const x=a[field],y=b[field];
   if(x==null||y==null)return Number(x==null)-Number(y==null);
   return (sort.value.startsWith('-')?-1:1)*(typeof x==='number'?x-y:collator.compare(x,y));
  });
  const length=Number(size.value),pages=Math.max(1,Math.ceil(result.length/length));
  page=Math.min(page,pages);
  batch=result.slice((page-1)*length,page*length);
  const hidden=new Set(many('[data-column]:not(:checked)').map(i=>i.dataset.column));
  many('th[data-col]').forEach(h=>h.hidden=hidden.has(h.dataset.col));
  tbody.innerHTML=batch.map(p=>{
   const href=local(editHref(p.key));
   const cells={
    item:`<a class="fp-item" href="${href}">${p.photo?`<img loading="lazy" src="${p.photo}" width="46" height="46" alt="">`:'<span class="fp-missing">—</span>'}<span>${esc(p.title)}<small>${esc([p.sku,p.bar].filter(Boolean).join(' • ')||'—')}</small></span></a>`,
    category:esc(p.category)+'<small>'+esc(p.brand)+'</small>',
    price:p.price==null?'—':websiteMoney(p.price),
    stock:`${p.quantity==null?'—':format.format(p.quantity)+' adet'}<span class="fp-flag fp-${p.state}">${states[p.state]}</span>`,
    availability:'<span class="fp-flag '+(p.availability==='Aktif'?'fp-in':'')+'">'+p.availability+'</span>',updated:esc(p.updated)+'<small>Stok kontrolü</small>',variant:p.variant,tags:p.tags.map(t=>'<span class="fp-tag">'+esc(t)+'</span>').join(' ')||'—'};
   return `<tr><td><input type="checkbox" data-pick="${p.index}" aria-label="${esc(p.title)} seç"></td>${Object.keys(columns).filter(k=>!hidden.has(k)).map(k=>`<td data-col="${k}" data-label="${columns[k]}">${cells[k]}</td>`).join('')}<td><a class="fp-edit" href="${href}" aria-label="${esc(p.title)} düzenle" title="Düzenle">✎</a></td></tr>`;
  }).join('')||'<tr><td class="fp-empty" colspan="'+(Object.keys(columns).length+2-hidden.size)+'">Ürün bulunamadı.</td></tr>';
  one('[data-total]').textContent=format.format(result.length)+' ürün';
  one('[data-page]').textContent=page+' / '+pages;
  one('[data-prev]').disabled=page===1;one('[data-next]').disabled=page===pages;
  selection();
 }
 const reset=()=>{page=1;render();};
 search.oninput=reset;
 for(const el of [sort,status,size,...many('[data-filter]')])el.onchange=reset;
 for(const el of many('[data-column]'))el.onchange=render;
 const templates=new Map(),template=one('[data-templates]'),fields=[search,status,...many('[data-filter]')];
 one('[data-new-template]').onclick=()=>{
  const name=window.prompt('Şablon adı (bu sayfa açıkken kullanılabilir)')?.trim();
  if(!name)return;
  if(!templates.has(name))template.add(new Option(name,name));
  templates.set(name,fields.map(i=>i.value));template.value=name;
 };
 template.onchange=()=>{templates.get(template.value)?.forEach((v,i)=>fields[i].value=v);reset();};
 one('[data-apply]').onclick=()=>{reset();close();};
 one('[data-clear]').onclick=()=>{for(const input of [template,...fields])input.value='';reset();close();};
 all.onchange=()=>{for(const p of batch)all.checked?selected.add(p.index):selected.delete(p.index);selection();};
 tbody.onchange=e=>{const i=Number(e.target.dataset.pick);e.target.checked?selected.add(i):selected.delete(i);selection();};
 uncheck.onclick=()=>{selected.clear();selection();};
 function move(step){
  page+=step;render();
  const top=box.getBoundingClientRect().top-window.document.querySelector('body>header')?.offsetHeight;
  if(top<0)window.scrollBy({top:top-12,behavior:'instant'});
 }
 one('[data-prev]').onclick=()=>move(-1);
 one('[data-next]').onclick=()=>move(1);
 for(const button of many('[data-download]'))button.onclick=async()=>{
  const list=button.dataset.download==='selected'?rows.filter(p=>selected.has(p.index)):result;
  if(!list.length)return;
  close();notice.textContent='Excel hazırlanıyor…';
  try{
   const {saveBook}=await import('./website-workbook.js');
   if(!box.isConnected)return;
   if(button.dataset.download==='table'){
    const visible=Object.keys(columns).filter(k=>!one('[data-column="'+k+'"]')||one('[data-column="'+k+'"]').checked);
    await saveBook('urunler',[['Ürünler',visible.map(k=>columns[k]),list.map(p=>{
     const cells={item:[p.title,p.sku,p.bar].filter(Boolean).join(' • '),category:p.category+' / '+p.brand,price:p.price==null?'':p.price/100,
       stock:p.quantity??'',variant:p.variant,tags:p.tags.join(', '),availability:p.availability,updated:p.updated};
     return visible.map(k=>cells[k]);
    })]]);
   }else await saveBook('urunler',[['Ürünler',['Ürün','Stok kodu','Barkod','Kategori','Marka','Fiyat (TL)','Ana Depo adedi','Stok durumu','Varyant','Etiketler','Sepete eklenebilirlik','Stok kontrolü'],
    list.map(p=>[p.title,p.sku,p.bar,p.category,p.brand,p.price==null?'':p.price/100,p.quantity??'',states[p.state],p.variant,p.tags.join(', '),p.availability,p.updated])]]);
   notice.textContent='Excel dosyası hazır.';
  }catch{notice.textContent='Excel hazırlanamadı. Tekrar deneyin.';}
 };
 const refresh=one('[data-refresh]');
 async function reload(){
  if(refresh.disabled||!box.isConnected)return;
  refresh.disabled=true;
  let current=null,flags={},live=data;
  try{
   const project=await session.request('/websites?'+scope);
   current=inventory(project,scope);if(current){flags=project.stockFlags||{};
    if(project.site.catalog.length===rows.length&&project.site.catalog.every((p,i)=>p.key===rows[i].key))live=project;
   }
  }catch{current=null;}
  if(!box.isConnected)return;
  rows=products(live,current,flags);
  notice.textContent=current?.current===true?'':'Ana Depo stokları doğrulanamadı.';
  refresh.disabled=false;
  render();
 }
 refresh.onclick=()=>{close();void reload();};
 render();
 const interval=setInterval(()=>{
  if(!box.isConnected){clearInterval(interval);return;}
  if(!document.hidden)void reload();
 },55000);
 queueMicrotask(()=>void reload());
}

