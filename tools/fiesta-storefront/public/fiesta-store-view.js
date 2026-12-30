import {escapeWebsite as e,websiteMoney as money,websiteTarget} from './website-format.js';
import {websiteText} from './website-rich-text.js';
import {blocksFor} from './website-blocks.js';
import {photos} from './fa261230-photos.js';
import {images} from './fa261230-images.js';

import {checkoutView} from './fiesta-checkout.js';
export {fiestaSite as project} from './fiesta-shell.js';
const assets='./fa261230-';
const icons={
 find:'M19 10a8 8 0 1 1-16 0 8 8 0 1 1 16 0ZM17 16l5 5',
 heart:'M12 21C8 18 2 14 2 8.6A5.6 5.6 0 0 1 12 5a5.6 5.6 0 0 1 10 3.6C22 14 16 18 12 21Z',
 compare:'M3 7h18l-4-4M21 17H3l4 4',
 phone:'M4 3h4l2 5-3 2c1 3 4 6 7 7l2-3 5 2v4c0 1-1 2-3 2C10 21 3 14 2 6c0-2 1-3 2-3Z',
 bag:'M3 7h18v15H3zM8 8V6a4 4 0 0 1 8 0v2',
 pin:'M20 10q0 4-8 12Q4 14 4 10a8 8 0 0 1 16 0ZM15 10a3 3 0 1 0-6 0 3 3 0 0 0 6 0Z',
 next:'M9 5l7 7-7 7',prev:'M15 5l-7 7 7 7',arrow:'M3 12h18m-7-7 7 7-7 7',
 menu:'M2 5h20M2 12h20M2 19h20',close:'M5 5l14 14M5 19 19 5',
 photo:'M3 5h18v14H3ZM3 17l6-6 5 5 3-3 4 4M16 9h.1',zoom:'M3 10a7 7 0 1 0 14 0 7 7 0 1 0-14 0ZM15 15l7 7M7 10h6M10 7v6',
 pause:'M9 5v14M15 5v14',play:'M6 4v16l13-8Z'
};
export const icon=name=>`<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><path d="${icons[name]}"/></svg>`;
const safe=url=>/^(https:\/\/|#|tel:|mailto:)/i.test(url||'')?e(url):'#contact';
const link=(url,html,cls='')=>`<a class="${cls}" href="${safe(url)}"${/^https:/.test(url)?' target="_blank" rel="noopener noreferrer"':''}>${html}</a>`;
const urlFor=(kind,id)=>'#'+kind+'/'+encodeURIComponent(id);
const image=(src,alt='',priority=false)=>src?`<img src="${e(src)}" alt="${e(alt)}" ${priority?'fetchpriority="high"':'loading="lazy" decoding="async"'}>`:'';
const fold=x=>String(x??'').toLocaleLowerCase('tr').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i').replace(/[^a-z0-9]+/g,' ').trim();
export const match=(p,q)=>{const title=fold(p.title+' '+p.sku);return fold(q).split(' ').every(w=>title.includes(w));};
const bodyText=x=>e(x).split(/\n+/g).filter(Boolean).map(l=>`<p>${l}</p>`).join('');
const defaultContact={address:'Alpaslan Mah. Sivas Bulvarı No: 144/B, Melikgazi, Kayseri',phone:'0352 223 92 20',email:'info@fiestaankastre.com',mapUrl:'https://maps.app.goo.gl/wbGBFCZ96rfU3zq89'};
export function storeModel(source){
 const s=source.site,shop=s.shop,media={...source.media};
 for(const key of Object.keys(media))if(Object.hasOwn(images,key))media[key]='.'+images[key];
 const meta=new Map((shop.products||[]).map(p=>[p.key,p]));
 const products=(s.catalog||[]).map((p,index)=>({...meta.get(p.key),...p,index}));
 for(const p of products){
  const cover=photos[p.key];
  if(!cover||p.sku!==cover.sku||cover.key!==(p.imageKey||null)||!fold(p.title).startsWith('teka '))continue;
  p.cover=assets+cover.card;
  p.large=assets+cover.full;
  p.additional=(cover.gallery||[]).map(f=>assets+f);
 }
 const items=new Map(products.map(p=>[p.key,p]));
 const contact={...defaultContact,...Object.fromEntries(Object.entries(shop.contact||{}).filter(([,v])=>v))};
 const byCategory=new Map(shop.categories.map(c=>[c.id,[]]));
 for(const p of products)byCategory.get(p.categoryId)?.push(p);
 return {s,shop,products,items,byCategory,contact,data:{...source,media},media};
}
const tel=c=>'tel:'+String(c.phone).replace(/[^0-9+]/g,'');
const price=p=>p.priceCents>0?money(p.priceCents):'Fiyat için bilgi alın';
const photo=(m,p,large=false)=>image(p.cover||m.media[p.imageKey],p.title,large)||`<span class="missing">${icon('photo')}Ürün görseli yok</span>`;
const text=(s,path,value)=>websiteText(s,path,value);
const richBody=(s,path,value)=>s.richText?.[path]?text(s,path,value):bodyText(value);
const titleText=(m,p)=>text(m.s,'catalog.'+p.index+'.title',p.title);
function logo(m){
 const {s,media}=m;
 const original=s.images.logo==='496e32ef8a91c41dc8d3afc510a989493ed85c5dd18d9fc27c45d514548313ad';
 return link('#home',image(media[s.images.logo],s.brand,true)||text(s,'brand',s.brand),'logo'+(original?' light':''));
}
function header(m,widgets){
 const {s,shop}=m;
 const nav=s.navigation?.length?s.navigation:[{kind:'home',label:'Ana Sayfa'},{kind:'catalog',label:'Ürünler'}];
 const actions=[['heart','Favorilerim','favorites'],['compare','Karşılaştır','compare'],['phone','İletişim','contact'],['bag','Sepetim','cart']];
 return `${widgets.bar}<header class="web-header">
 <div class="wrap top"><button class="burger" type="button" aria-expanded="false" aria-label="Menü" aria-controls="menu">${icon('menu')}</button>${logo(m)}
 ${shop.features?.search!==false?`<form role="search" class="search"><input aria-label="Ürün ara" autocomplete="off" placeholder="${e(s.modules?.search?.[0]?.placeholder||'Hangi ürünü aramıştınız?')}" type="search" maxlength="120" name="q"><button aria-label="Ara">${icon('find')}</button><div class="results" hidden></div></form>`:'<div></div>'}
 <div class="tools">${actions.map(([glyph,label,route])=>link('#'+route,icon(glyph)+'<span class="action-label">'+label+'</span><b hidden></b>','tool '+route)).join('')}</div></div>
 <div class="nav"><nav id="menu" class="wrap" aria-label="Site menüsü">${nav.map((n,i)=>link(websiteTarget(n),text(s,'navigation.'+i+'.label',n.label))).join('')}${widgets.nav}</nav></div></header>`;
}
function footer(m,w){
 const {s,shop,contact:c,media}=m,f=shop.footer||{};
 return `<footer><div class="wrap foot"><div>${logo(m)}<p>${e(s.tagline||s.heroText)}</p></div>
 <div><h3>Bilgilendirme</h3>${link('#contact','İletişim')}${shop.pages.map(p=>link(urlFor('page',p.id),e(p.title))).join('')}${w.footer}
 ${f.registrationUrl?link(f.registrationUrl,'ETBİS'):''}${f.serviceUrl?link(f.serviceUrl,e(f.serviceTitle||'Servis')):''}${f.servicePhone?link(tel({phone:f.servicePhone}),e(f.servicePhone)):''}</div>
 <div><h3>Sayfalar</h3>${link('#home','Ana sayfa')}${link('#catalog','Tüm ürünler')}${link('#favorites','Favorilerim')}${link('#compare','Karşılaştır')}${link('#cart','Sepetim')}</div>
 <div><h3>İletişim bilgileri</h3>${link(tel(c),e(c.phone))}${link('mailto:'+c.email,e(c.email))}${link(c.mapUrl,e(c.address))}</div></div>
 <div class="wrap base"><span>© ${new Date().getFullYear()} ${e(f.legalName||s.brand)}. Tüm hakları saklıdır.</span>${image(media[f.paymentImageKey],'Ödeme yöntemleri')}${link('https://omnigoglobal.com/','Dijital iş ortağımız <strong>Omnigo Global</strong>')}</div></footer>`;
}

function showcase(m){
 const {s,shop,media}=m;
 const original=s.heroTitle==='Fiesta Ankastre'&&!s.richText?.heroTitle;
 const frames=[{img:media[s.images.banner],tag:text(s,'tagline',s.tagline||s.brand),title:original?'Mutfağınızda<br><em>kusursuz uyum</em>':text(s,'heroTitle',s.heroTitle||s.brand),label:shop.heroButton||'Ürünleri keşfet',href:'#catalog'}];
 for(const [id,name,headline] of [['schock','Eviye','Granit eviyelerin<br><em>doğal dokusu</em>'],['ivento','Mutfak Bataryaları','Mutfağınız için<br><em>ince detaylar</em>']]){
  const b=shop.brands.find(b=>b.id===id),cat=shop.categories.find(c=>c.label===name);
  if(b&&media[b.imageKey])frames.push({img:media[b.imageKey],tag:e(b.name),title:headline,label:'Koleksiyonu incele',href:cat?urlFor('category',cat.id):urlFor('brand',id)});
 }
 return `<section class="hero wrap" aria-label="Mağaza vitrini" aria-roledescription="slayt gösterisi">
 ${frames.map((f,i)=>`<a href="${e(f.href)}" class="scene" data-index="${i}" ${i?'inert':''}>${image(f.img,'',!i)}<div class="copy"><span class="overline">${f.tag}</span><strong>${f.title}</strong><span class="gold">${e(f.label)}${icon('arrow')}</span></div></a>`).join('')}
 ${frames.length>1?`<button class="direction left" data-step="-1" aria-label="Önceki görsel">${icon('prev')}</button><button class="direction right" data-step="1" aria-label="Sonraki görsel">${icon('next')}</button><div class="dots">${frames.map((_,i)=>`<button data-to="${i}" aria-label="${i+1}. görsel" aria-pressed="${!i}"></button>`).join('')}<button data-play aria-label="Durdur">${icon('pause')}</button></div>`:''}</section>
 <section class="wrap intro"><h1>${text(s,'heroText',s.heroText||s.brand)}</h1><p>${text(s,'brand',s.brand)} ürünlerini karşılaştırın, seçtiğiniz modelleri Kayseri showroomumuzda yakından inceleyin.</p></section>`;
}
function categories(m){
 const {s,shop,media}=m;
 const fallback={'kategori-5':['schock','69%'],'kategori-6':['scene','70%'],'kategori-7':['ivento','72%']};
 const cards=shop.categories.map((c,i)=>{
  const [brand,pos]=fallback[c.id]||[null,'50%'];
  const photo=media[c.imageKey]||(brand==='scene'?assets+'small.webp':media[shop.brands.find(b=>b.id===brand)?.imageKey])||media[s.images.banner];
  return link(urlFor('category',c.id),`<span style="--pos:${pos}">${image(photo)}</span><strong>${text(s,'shop.categories.'+i+'.label',c.label)}</strong>`);
 });
 return cards.length?`<section class="wrap categories"><h2>İhtiyacınıza göre keşfedin</h2><div>${cards.join('')}</div></section>`:'';
}
export function results(m,q){
 if(!q.trim())return '';
 const found=m.products.filter(p=>match(p,q));
 return found.length?found.slice(0,5).map(p=>link(urlFor('product',p.key),photo(m,p,true)+'<span>'+e(p.title)+'</span><b>'+e(price(p))+'</b>')).join('')+link('#catalog?q='+encodeURIComponent(q),'Tüm sonuçlar ('+found.length+')'+icon('arrow'),'more'):'<p>Aramanızla eşleşen ürün bulunamadı.</p>';
}
const control=(type,p,label,glyph)=>`<button class="action ${type}" data-action="${type}" data-key="${e(p.key)}" aria-label="${label}" title="${label}">${icon(glyph)}</button>`;
function grid(m,list){
 return `<div class="products">${list.map(p=>{
 const brand=m.shop.brands.find(b=>b.id===p.brandId||p.title.toUpperCase().startsWith(b.name.toUpperCase()+' '));
 return `<article class="product">
 ${link(urlFor('product',p.key),`<div class="pic">${photo(m,p)}</div><small>${e(brand?.name||p.sku)}</small><h3>${titleText(m,p)}</h3>`)}
 ${control('favorites',p,'Favorilerime ekle','heart')}<div class="amount">${e(price(p))}<small data-price="${e(p.priceCents)}"></small></div>
 <div class="line"><button class="add" data-action="add" data-key="${e(p.key)}">${icon('bag')}Sepete ekle</button>${control('compare',p,'Karşılaştırmaya ekle','compare')}</div></article>`;
 }).join('')}</div>`;
}
const heading=(label,url)=>`<div class="heading"><h2>${link(url,e(label))}</h2>${link(url,'Tümünü gör '+icon('arrow'),'more')}</div>`;
function groups(m){
 const groups=[...m.shop.categories].filter(c=>m.byCategory.get(c.id).length>=5).slice(0,4);
 if(!groups.length)return m.products.length?`<section class="wrap group">${heading('Ürünler','#catalog')}${grid(m,m.products.slice(0,20))}</section>`:'';
 return groups.map(c=>{
  const ranked=m.byCategory.get(c.id).slice().sort((a,b)=>Number(!!b.featured)-Number(!!a.featured)||Number(!!b.imageKey)-Number(!!a.imageKey));
  return `<section class="wrap group">${heading(c.label,urlFor('category',c.id))}${grid(m,ranked.slice(0,5))}</section>`;
 }).join('');
}
function brands(m){
 return `<section class="wrap group"><h2>Markalarımız</h2><div class="brands">${m.shop.brands.map((b,i)=>link(urlFor('brand',b.id),image(m.media[b.imageKey])+'<strong>'+text(m.s,'shop.brands.'+i+'.name',b.name)+'</strong>'+icon('arrow'))).join('')}</div></section>`;
}
function visit(m,p,full){
 const {s,media,contact:c}=m,idx=s.shop.pages.indexOf(p);
 const path='shop.pages.'+idx+'.';
 const title=p?text(s,path+'title',p.title):'İletişim';
 return `<section class="wrap visit"><div class="visit-copy"><span class="overline">${e(s.brand)}</span>${full?'<h1>'+title+'</h1>':'<h2>'+title+'</h2>'}
 ${p?richBody(s,path+'body',p.body):''}<p>${e(c.address)}</p>${c.hours?'<p>'+e(c.hours)+'</p>':''}
 ${full?link('mailto:'+c.email,e(c.email)):''}<div class="line">${full?link(c.mapUrl,icon('pin')+'Yol tarifi al','gold'):link(urlFor('page',p.id),'Mağazayı keşfet'+icon('arrow'),'gold')}${link(tel(c),icon('phone')+e(c.phone),'outline')}</div></div>
 <div class="facade">${image(media[p?.imageKey]||assets+'showroomcover.jpeg.webp','Kayseri mağazası',full)}${image(assets+'showroomdetail.jpeg.webp','Mağaza içi',full)}</div></section>
 ${full&&p?`<section class="wrap film"><h2>Mağazamızdan görüntüler</h2><video playsinline controls preload="none" poster="${assets}showroomcover.jpeg.webp" src="${assets}showroomfilm.mp4"></video>${gallery(m,p)}</section>`:''}`;
}
const gallery=(m,p)=>(p.galleryKeys||[]).map(k=>image(m.media[k],p.title)).join('');
const breadcrumb=(label,extra='')=>`<nav class="wrap crumbs" aria-label="Konum">${link('#home','Ana sayfa')}${icon('next')}${extra}<span>${e(label)}</span></nav>`;
function home(m,w,initial){
 const {s,shop,media}=m;
 const pct=n=>Math.max(0,Math.min(100,Number(n)||0))+'%';
 const section={
  hero:()=>showcase(m),categories:()=>categories(m),products:()=>groups(m),brands:()=>brands(m),
  featured:()=>s.sections.includes('products')?'':'<section class="wrap group">'+grid(m,m.products.filter(p=>p.featured).slice(0,20))+'</section>',
  showroom:()=>shop.pages.filter(p=>p.kind==='showroom').map(p=>visit(m,p,false)).join(''),
  benefits:()=>`<section class="wrap benefits">${shop.advantages.map(a=>'<div><h3>'+e(a.title)+'</h3>'+bodyText(a.text)+'</div>').join('')}</section>`,
  contact:()=>visit(m,null,true),
  campaigns:()=>shop.campaigns.map(c=>`<section class="wrap group">${image(media[c.imageKey],c.title)}<h2>${e(c.title)}</h2>${bodyText(c.text)}${link(websiteTarget({kind:c.targetKind==='all'?'catalog':c.targetKind,target:c.targetId}),e(c.button||'İncele'),'gold')}</section>`).join(''),
  looks:()=>shop.looks.map(l=>`<section class="wrap group"><div class="look">${image(media[l.imageKey],l.title)}${(l.points||[]).filter(p=>m.items.has(p.productKey)).map(p=>`<a style="left:${pct(p.x)};top:${pct(p.y)}" aria-label="${e(m.items.get(p.productKey).title)}" href="#product/${e(p.productKey)}">+</a>`).join('')}</div><h2>${e(l.title)}</h2>${bodyText(l.caption)}</section>`).join('')
 };
 const sections=initial?s.sections.filter(k=>k==='hero'||k==='categories'):s.sections;
 return (initial?'':w.home())+sections.map(k=>Object.hasOwn(section,k)?section[k]():'').join('');
}

function catalog(m,kind,id,params,w){
 const {shop,products,media}=m;
 const cat=shop.categories.find(c=>c.id===id),brand=shop.brands.find(b=>b.id===id);
 if((kind==='category'&&!cat)||(kind==='brand'&&!brand))return w.notFound();
 const q=shop.features?.search===false?'':(params.get('q')||'').slice(0,120);
 const sort=params.get('sort'),childIds=new Set([id,...shop.categories.filter(c=>c.parentId===id).map(c=>c.id)]);
 const min=Math.max(0,Number(params.get('min'))||0),max=Math.max(0,Number(params.get('max'))||0);
 const label=params.get('label');
 const filtered=products.filter(p=>(!min||p.priceCents>=min*100)&&(!max||p.priceCents<=max*100)&&(!label||p.title.toUpperCase().startsWith(label+' '))&&(!cat||childIds.has(p.categoryId))&&(!brand||p.brandId===id||fold(p.title).startsWith(fold(brand.name)+' '))&&(!q||match(p,q)));
 if(sort==='az')filtered.sort((a,b)=>a.title.localeCompare(b.title,'tr'));
 if(['asc','desc'].includes(sort))filtered.sort((a,b)=>(a.priceCents-b.priceCents)*(sort==='asc'?1:-1));
 const count=Math.ceil(filtered.length/20),page=Math.max(1,Math.min(count,parseInt(params.get('p'),10)||1));
 const range=filtered.slice(20*(page-1),20*page);
 const title=cat?.label||brand?.name||(q?'Arama sonuçları':'Tüm ürünler');
 const base=id?urlFor(kind,id):'#catalog';
 const pages=Array.from({length:count},(_,i)=>{
  const search=new URLSearchParams(params);
  search.set('p',i+1);
  return `<a href="${e(base+'?'+search)}" ${i+1===page?'aria-current="page"':''}>${i+1}</a>`;
 });
 const choice=(name,value,label,current)=>`<option value="${e(value)}"${current===value?' selected':''}>${e(label)}</option>`;
 const facet=shop.features?.filters===false?'':`<aside class="facets">
 <details open><summary>Kategoriler</summary>${link('#catalog','Tüm ürünler')}${shop.categories.map(c=>link(urlFor('category',c.id),e(c.label)+' <small>('+m.byCategory.get(c.id).length+')</small>',c===cat?'selected':'')).join('')}</details>
 <form class="scope"><details open><summary>Fiyat aralığı</summary><div class="range"><input name="min" type="number" aria-label="En az TL" min="0" step=".01" placeholder="En az" value="${min||''}"><input name="max" type="number" aria-label="En fazla TL" min="0" step=".01" placeholder="En fazla" value="${max||''}"></div></details>
 ${brand?'':`<details open><summary>Markalar</summary>${shop.brands.filter(b=>products.some(p=>p.title.startsWith(b.name+' '))).map(b=>`<label><input type="checkbox" name="label" value="${e(b.name)}" ${label===b.name?'checked':''}> ${e(b.name)}</label>`).join('')}</details>`}
 <button class="gold">Uygula</button> ${link(base,'Temizle','more')}</form></aside>`;
 const filters=shop.features?.filters!==false?`<div class="filters"><button type="button" class="toggle-filter" aria-expanded="false">Filtrele</button>${brand?'':`<select aria-label="Kategori" name="category">${choice('category','','Tüm kategoriler',id)}${shop.categories.map(c=>choice('category',c.id,c.label,id)).join('')}</select>`}<select name="sort" aria-label="Sıralama">${[['','Önerilen sıralama'],['asc','Fiyat artan'],['desc','Fiyat azalan'],['az','Ada göre A–Z']].map(([v,l])=>choice('sort',v,l,sort)).join('')}</select><button type="button" data-layout="grid" aria-label="Izgara görünümü">▦</button><button type="button" data-layout="list" aria-label="Liste görünümü">☰</button></div>`:'';
 return breadcrumb(title)+`<section class="wrap listing">
 ${brand?`<div class="banner">${image(media[brand.imageKey],'',true)}<strong>${e(brand.name)}</strong></div>${bodyText(brand.description)}`:' '}
 <div class="heading"><div><h1>${e(title)}</h1><span>${q?e('“'+q+'” · '):''}${filtered.length} ürün</span></div>${filters}</div><div class="listing-body">${facet}<div>
 ${w.left?'<nav class="line">'+w.left+'</nav>':''}${range.length?grid(m,range):empty(brand?'Bu marka için şu anda listelenen ürün yok.':'Eşleşen ürün bulunamadı.')}
 ${count>1?'<nav class="pages" aria-label="Ürün sayfaları">'+pages.join('')+'</nav>':''}</div></div></section>`;
}
const empty=message=>`<div class="empty"><p>${e(message)}</p>${link('#catalog','Tüm ürünleri gör'+icon('arrow'),'gold')}</div>`;
function detail(m,p,w){
 if(!p)return w.notFound();
 const c=m.shop.categories.find(c=>c.id===p.categoryId);
 const pictures=Array.from(new Set([p.large||m.media[p.imageKey],...(p.additional||[]),...(p.galleryKeys||[]).map(k=>m.media[k])])).filter(Boolean);
 const related=(m.byCategory.get(p.categoryId)||[]).filter(x=>x.key!==p.key&&x.imageKey).slice(0,5);
 const description=['description','specifications'].map(field=>{
  const path='catalog.'+p.index+'.'+field;
  if(m.s.richText?.[path])return text(m.s,path,p[field]);
  const lines=String(p[field]||'').split(/\n+/).map(t=>t.trim()).filter(v=>v&&v!=='TEKNİK ÖZELLİKLER');
  return lines.length?'<ul>'+lines.map(l=>'<li>'+e(l)+'</li>').join('')+'</ul>':'';
 }).join('');
 return breadcrumb(p.sku,c?link(urlFor('category',c.id),e(c.label))+icon('next'):'')+`<article class="wrap detail"><div>
 ${pictures.length?`<button data-zoom aria-label="Görseli büyüt">${image(pictures[0],p.title,true)}${icon('zoom')}</button>`:photo(m,p,true)}
 ${pictures.length>1?'<div class="thumbs">'+pictures.map((k,i)=>`<button data-thumb aria-label="${i+1}. fotoğraf" aria-pressed="${i===0}">${image(k)}</button>`).join('')+'</div>':''}</div>
 <div class="summary"><small>${e(c?.label||m.s.brand)} · ${e(p.sku)}</small><h1>${titleText(m,p)}</h1>
 <div class="amount">${e(price(p))}<small data-price="${e(p.priceCents)}"></small></div>
 <div class="line"><div class="quantity"><button aria-label="Adet azalt" data-count="-1">−</button><output>1</output><button aria-label="Adet artır" data-count="1">+</button></div><button class="gold" data-action="add" data-key="${e(p.key)}">${icon('bag')}Sepete ekle</button>${control('favorites',p,'Favorilerime ekle','heart')}${control('compare',p,'Karşılaştırmaya ekle','compare')}</div>
 ${link(tel(m.contact),icon('phone')+'Ürün hakkında bilgi alın','assist')}
 ${description?'<details open><summary>Açıklama</summary>'+description+'</details>':''}<details><summary>Ürün bilgileri</summary><p>Ürün kodu · ${e(p.sku)}</p>${c?link(urlFor('category',c.id),e(c.label)): ''}${w.detail()}</details></div></article>
 ${c&&related.length?'<section class="wrap group">'+heading('Benzer ürünler',urlFor('category',c.id))+grid(m,related)+'</section>':''}`;
}
export function selections(m,kind,state){
 const title={favorites:'Favorilerim',cart:'Sepetim',compare:'Karşılaştır'}[kind];
 const list=[...state[kind].keys()].map(k=>m.items.get(k)).filter(Boolean);
 const start=breadcrumb(title)+'<section class="wrap listing"><h1>'+title+'</h1>';
 if(!list.length)return start+empty({cart:'Sepetiniz boş.',compare:'Ürün kartındaki karşılaştırma simgesine dokunarak iki veya üç model seçin.',favorites:'Henüz favori ürününüz yok.'}[kind])+'</section>';
 if(kind==='favorites')return start+grid(m,list.slice(0,20))+'</section>';
 if(kind==='compare')return start+'<div class="compare-list">'+list.map(p=>`<div>${grid(m,[p])}<h3>Ürün özellikleri</h3>${bodyText(p.description||p.specifications||p.sku)}</div>`).join('')+'</div></section>';
 const total=list.reduce((sum,p)=>sum+p.priceCents*state.cart.get(p.key),0);
 return start+list.map(p=>`<div class="basket-row">${link(urlFor('product',p.key),photo(m,p)+e(p.title))}<div class="line">${control('minus',p,'Bir adet azalt','prev')}${state.cart.get(p.key)}${control('add',p,'Bir adet artır','next')}</div><b>${e(price({...p,priceCents:p.priceCents*state.cart.get(p.key)}))}</b>${control('remove',p,'Ürünü kaldır','close')}</div>`).join('')+
 `<div class="subtotal"><h2>${list.every(p=>p.priceCents)?'Ara toplam '+money(total):'Fiyat için mağazamızı arayın'}</h2>
 <div class="fa-buy">${link('#catalog','Alışverişe devam et','more')}
 ${m.canPay&&list.every(p=>p.priceCents>0)?link('#checkout','Siparişi tamamla'+icon('arrow'),'gold'):link(tel(m.contact),icon('phone')+e(m.contact.phone),'gold')}</div></div></section>`;
}
export function drawer(m,kind,state){
 const list=[...state[kind].keys()].map(k=>m.items.get(k)).filter(Boolean);
 const title=kind==='cart'?'Alışveriş sepeti':'Favorilerim';
 const glyph=kind==='cart'?'bag':'heart';
 return '<div class="drawer-title"><h2>'+title+' ('+list.length+')</h2><button data-close aria-label="Kapat">'+icon('close')+'</button></div>'+
 (!list.length?'<div class="empty">'+icon(glyph)+'<h3>'+(kind==='cart'?'Sepetiniz henüz boş':'Henüz favori ürününüz yok')+'</h3>'+link('#catalog','Ürünleri keşfet','gold')+'</div>':
 list.map(p=>'<div class="drawer-item">'+link(urlFor('product',p.key),photo(m,p,true)+'<span>'+e(p.title)+'<strong>'+(kind==='cart'?state.cart.get(p.key)+' × ':'')+e(price(p))+'</strong></span>')+control(kind==='cart'?'remove':'favorites',p,'Kaldır','close')+'</div>').join('')+
 '<div class="drawer-end">'+link('#'+kind,kind==='cart'?'Sepetime git':'Tüm favorilerim','gold')+'<button class="outline" data-close>Alışverişe devam et</button></div>');
}
export function view(m,hash='home',state={},initial=false){
 const [route,query]=hash.split('?'),[kind,encoded]=route.split('/');
 let id='';
 try{id=decodeURIComponent(encoded||'')}catch{ id='invalid'; }
 const params=new URLSearchParams(query),w=blocksFor(m.data,kind,id,m.products,rows=>grid(m,rows.slice(0,20)));
 const page=m.shop.pages.find(p=>p.id===id),product=m.items.get(id);
 const title=product?.title||page?.title||m.shop.categories.find(c=>c.id===id)?.label||m.shop.brands.find(b=>b.id===id)?.name||({home:'Ana sayfa',catalog:'Ürünler',contact:'İletişim',favorites:'Favorilerim',cart:'Sepetim',checkout:'Siparişi tamamla',compare:'Karşılaştır',blog:'Blog',faq:'Sık sorulan sorular'})[kind]||m.s.brand;
 let content;
 if(w.maintenance)return {kind,id,title,header:'',footer:'',content:`<section class="wrap empty"><h1>${e(w.maintenance.title)}</h1>${bodyText(w.maintenance.body)}</section>`};
 if(kind==='home')content=home(m,w,initial);
 else if(['catalog','category','brand'].includes(kind))content=catalog(m,kind,id,params,w);
 else if(kind==='product')content=detail(m,product,w);
 else if(kind==='checkout'){
  const ready=m.canPay&&state.cart.size&&[...state.cart.keys()].every(key=>m.items.get(key)?.priceCents>0);
  content=ready?breadcrumb(title)+checkoutView(m,state.cart,photo):selections(m,'cart',state);
 }
 else if(kind==='contact')content=breadcrumb(title)+visit(m,null,true);
 else if(['cart','compare','favorites'].includes(kind))content=selections(m,kind,state);
 else if(kind==='page'&&page){
  const path='shop.pages.'+m.shop.pages.indexOf(page);
  content=breadcrumb(title)+(page.kind==='showroom'?visit(m,page,true):`<article class="wrap listing"><h1>${text(m.s,path+'.title',title)}</h1>${image(m.media[page.imageKey],title,true)}${richBody(m.s,path+'.body',page.body)}${gallery(m,page)}</article>`);
 }else content=w.page();
 return {kind,id,title,header:header(m,w),footer:initial?'':footer(m,w),content};
}
