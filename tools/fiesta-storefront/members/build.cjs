'use strict';
const fs=require('node:fs/promises');
const path=require('node:path');
const assert=require('node:assert/strict');
const crypto=require('node:crypto');
const JSZip=require('jszip');
const filters=require('./store-filters.cjs');
const campaigns=require('./campaigns.cjs');
const {checkout}=require('./commerce.cjs');
const digest=b=>crypto.createHash('sha256').update(b).digest('hex');
const extras={
  storeTheme:['2-3','tema-yonetimi'],connection:['3-1','omnigo-yonetimi'],localPrices:['3-4','bolgesel-fiyat-yonetimi'],
  customs:['3-4','gumruk-vergisi'],geo:['3-4','ip-yonlendirme'],words:['3-4','dil-kelime-yonetimi']
};
function addPaths(s) {
  const marker='"/admin":"/website-management.html"';
  const pairs=Object.entries(extras).map(([tool,[section,slug]])=>{
    if(tool==='storeTheme')return '"/admin/tasarim/tema-ve-gorunum/tema-yonetimi":"/website-management.html?desk=storeTheme&section=2-3"';
    const folder=section==='3-1'?'entegrasyon-ve-otomasyon':'kargo-bolge-ve-dil';
    return '"/admin/interaktif/'+folder+'/'+slug+'":"/website-management.html?desk='+tool+'&section='+section+'"';
  });
  return contentNavigation(once(s,marker,marker+','+pairs.join(',')));
}
function once(text,before,after){
  assert.equal(text.split(before).length,2,'Changed source near '+before.slice(0,50));
  return text.replace(before,()=>after);
}
function contentNavigation(s){
  return once(s,'"/admin/urunler":"/website-builder.html?area=products"',
    '"/admin/urunler":"/website-management.html?desk=productList&section=1-0","/admin/urunler/duzenle":"/website-builder.html?area=products"');
}
function contentDirectory(text){
  return once(text,"   const desk=id?.startsWith('desk-');",
    "   if(title==='Ürünler'&&routes.products)return {title,id,href:hub+'&section='+key+'&desk=productList'};\n   const desk=id?.startsWith('desk-');");
}
function sectionNavigation(text){
  let s="import {sectionCards,pinKey,serviceBadge,syncCardStatus} from './sections.js';\n"+text;
  const start=s.indexOf('  const unavailable=title=>{');
  const end=s.indexOf('  main.innerHTML=',start);
  assert(start>=0&&end>start,'Section boundary missing');
  s=once(s,s.slice(start,end),
    "  if(!section.key.startsWith('1-')){\n"+
    "   const back='<a class=\"fa-back\" href=\"'+esc(siteLink(hub))+'\">← Geri</a>';\n"+
    "   main.innerHTML='<p>'+back+esc(menu.find(g=>g.sections.includes(section)).label)+'</p><h1>'+esc(section.name)+'</h1>'+sectionCards(section,actionIcon);\n"+
    "   void syncCardStatus(main,session,scope);\n"+
    "   return;\n  }\n"+
    "  const cards=section.items.map(item=>contentCard(item,actionIcon(item)));\n");
  s=once(s,"main.innerHTML='<p>'+link(hub,data.site.brand)+' / '+link(section.url,section.name)",
    "main.innerHTML='<p><a class=\"fa-back\" href=\"'+esc(siteLink(section.url))+'\">← Geri</a>'+link(hub,data.site.brand)+' / '+link(section.url,section.name)+serviceBadge(action.id)");
  s=once(s,"  document.body.classList.toggle('fa-content-admin',!!selected?.key.startsWith('1-'));",
    "  document.body.classList.toggle('fa-content-admin',!!selected);\n  draw();");
  s=once(s," let pins=[];",[
    " for(const group of menu)for(const section of group.sections){",
    "  if(section.key.startsWith('1-'))continue;",
    "  for(const item of section.items)if(item.href)allowed.set(pinKey(section,item),{url:item.href,name:item.title,id:item.id});",
    " }",
    " let pins=[];"
  ].join('\n'));
  s=once(s,"side.querySelectorAll('[data-pin]')","workspace.querySelectorAll('[data-pin]')");
  s=once(s,'link(allowed.get(k).url,allowed.get(k).name)','link(allowed.get(k).url,allowed.get(k).name,allowed.get(k).id)');
  s=once(s,"  for(const b of workspace.querySelectorAll('[data-pin]'))", "  void syncCardStatus(rail,session,scope);\n  for(const b of workspace.querySelectorAll('[data-pin]'))");
  s=once(s,"link(row.href,row.title)","link(row.href,row.title,row.id)");
  s=once(s,"  list.hidden=false;","  list.hidden=false;\n  void syncCardStatus(list,session,scope);");
  s=once(s,"const index=[...allowed.values()].flatMap","const index=menu.flatMap(group=>group.sections).flatMap");
  const lookup=s.indexOf(" if(index.some(row=>row.id==='products'))");
  const results=s.indexOf(" const list=box.querySelector('.og-results');",lookup);
  assert(lookup>=0&&results>lookup,'Catalog search boundary missing');
  s=once(s,s.slice(lookup,results),'');
  s=once(s,"const entries=index.map(row=>({...row,term:normalize(row.title)}));",
    "const entries=panelSearch(index,session,scope,data,menuSearch,list,normalize);");
  s=once(s,'const hits=entries.filter','const hits=entries().filter');
  const star=s.indexOf('   star.onclick=()=>{'),tail=s.indexOf('   row.append(star);',star);
  assert(star>=0&&tail>star);
  s=once(s,s.slice(star,tail),'');
  s=once(s," const draw=()=>{",[
    " workspace.addEventListener('click',event=>{",
    "  const button=event.target.closest('button[data-pin]');",
    "  const key=button?.dataset.pin;",
    "  if(!key||!allowed.has(key))return;",
    "  if(pins.includes(key))pins=pins.filter(value=>value!==key);",
    "  else if(pins.length<8)pins.push(key);",
    "  else{rail.querySelector('b').textContent='En fazla 8 kısayol';return;}",
    "  try{localStorage.setItem(cacheKey,JSON.stringify(pins));}catch{button.title='Yalnızca bu sayfa açıkken saklanır.';}",
    "  draw();",
    " });",
    " const draw=()=>{"
  ].join('\n'));
  const sections=s.indexOf("  '0-0':",s.indexOf('function groupActions(section,cards)'));
  const content=s.indexOf("  '1-0':",sections);
  const design=s.indexOf("  '2-0':",content);
  const finish=s.indexOf(' };',design);
  assert(sections>=0&&content>sections&&design>content&&finish>design);
  return once(s,s.slice(sections,finish),s.slice(content,design));
}

function contentManagement(text){
  let s="import {contentCard,contentAudit} from './content.js';\nimport {mountProducts} from './products.js';\n"+text;
  s="import {catalogFeed,watchDashboard} from './catalog-feed.js';\n"+s;
  s=once(s,' const rows=catalogAudit(data.site,data.media||{});',[
    ' const feed=catalogFeed(session,scope,data);',
    ' const audit=project=>contentAudit(catalogAudit(project.site,project.media||{}),project.site);',
    ' let rows=audit(data);'
  ].join('\n'));
  s=once(s,'<p>Taslak ${esc(data.version)}','<p data-version>Taslak ${esc(data.version)}');
  s=once(s,'<h2 id="catalog-audit">','<p data-stock-link hidden></p><h2 id="catalog-audit">');
  s=once(s,'  body.innerHTML=filtered.slice((page-1)*20,page*20)',"  page=Math.max(1,Math.min(page,Math.ceil(filtered.length/20)));\n  body.innerHTML=filtered.slice((page-1)*20,page*20)");
  s=once(s,' return mountMainWarehouse(main,data);',[
    " const warehouse=mountMainWarehouse(main,data);",
    " const counts=main.querySelectorAll(':scope > .management-grid > li > strong');",
    " const extra=main.querySelector('[data-stock-link]');",
    " const products=menu.flatMap(g=>g.sections.flatMap(s=>s.items)).find(t=>t.id==='products'&&t.href);",
    " let last;",
    " const refresh=watchDashboard(main,feed,view=>{",
    "  if(view===last)return;",
    "  const project=view.project;",
    "  rows=audit(project);",
    "  const page=Number(pager.querySelector('[aria-current]')?.textContent)||1;",
    "  main.querySelector('[data-version]').textContent='Taslak '+project.version+' · '+(project.publishedVersion?'Yayında · '+project.publishedVersion:'Henüz yayımlanmadı');",
    "  [rows.length,project.site.shop.categories.length,rows.filter(row=>row.issues.length).length].forEach((value,i)=>counts[i].textContent=value);",
    "  extra.hidden=!products||!view.extras.length;",
    "  extra.innerHTML=extra.hidden?'':link(products.href,'Omnigo Stok Kartları · Web taslağında olmayan '+view.extras.length+' ürün');",
    "  paint(page);last=view;",
    " });",
    " return ()=>{void refresh();return warehouse?.();};"
  ].join('\n'));
  s=once(s,' const valid=result=>result?.company===company', ' const feed=catalogFeed(session,scope,project);\n const valid=result=>result?.company===company');
  s=once(s,'   const result=await session.request(\'/websites?\'+scope);',
    '   const result=(await feed.read(fresh)).project;');
  s=once(s,'  if(disposed||(!fresh&&reload.disabled))return;',
    '  if(disposed||editor.open||(!fresh&&reload.disabled))return;');
  s=once(s,'   if(!valid(result)){remove();return;}',
    '   if(editor.open||!box.isConnected||result!==feed.current?.project)return;\n   if(!valid(result)){remove();return;}');
  s=once(s,'   if([401,403,404].includes(error?.status)){remove();return;}',
    '   if(editor.open||!box.isConnected)return;\n   if([401,403,404].includes(error?.status)){remove();return;}');
  s=once(s,' function visibility(){if(visible())void refresh(true);}', ' function visibility(){if(visible()&&!editor.open)void refresh();}');
  s=once(s,' return ()=>refresh(true);',' return ()=>{if(visible())void refresh();};');
  s=once(s,"  const action=section.items.find(item=>item.href&&item.id==='desk-'+tool);",
    "  if(tool==='productList'&&section.key==='1-0'&&section.items.some(t=>t.id==='products'&&t.href)){\n"+
    "   document.title='Ürünler · '+data.site.brand;\n"+
    "   const tools=section.items.filter(t=>t.href&&t.title!=='Ürünler').map(t=>({...t,href:siteLink(t.href)}));\n"+
    "   const editHref=key=>siteLink('/website-builder.html?'+scope+'&area=products#item-'+key);\n"+
    "   const box=document.createElement('div'); main.replaceChildren(box);\n"+
    "   return mountProducts({box,session,scope,data,hub:siteLink(section.url),section,editHref,tools});\n"+
    "  }\n  const action=section.items.find(item=>item.href&&item.id==='desk-'+tool);");
  // The section renderer replaces the original flat directory.
  s=once(s," const highlight=selected=>{"," const highlight=selected=>{\n  document.body.classList.toggle('fa-content-admin',!!selected?.key.startsWith('1-'));");
  s=once(s,"   if(url.pathname==='/website-management.html'&&url.searchParams.has('report')){",
    "   if(url.searchParams.get('desk')==='productList')destinations.set(key(url),{section,tool:'productList'});\n   if(url.pathname==='/website-management.html'&&url.searchParams.has('report')){");
  s=once(s,'if(target.section)openSection(next,target.section);','if(target.section)openSection(next,target.section,target.tool);');
  for(const [a,b] of Object.entries({'Ürün listesi ve kontrol':'Ürün Listesi','Varyantlar ve özellikler':'Varyant & Özellikler','Satış seçenekleri':'Satış Seçenekleri','Yorum ve video':'Yorum & Video','Kategori ve marka':'Kategori & Marka','Koleksiyonlar ve dosyalar':'Koleksiyonlar','Veri aktarımı':'Excel & XML','Toplu güncelleme':'Toplu Güncelleme','Sayfalar ve yönlendirmeler':'Sayfalar'})){
   s=once(s,"['"+a+"',","['"+b+"',");
  }
  return s;
}


function navigation(text){
  return once(once(once(text,'Tema Özelleştirme@theme','Tema Düzenleyici@components|Tema Yönetimi@desk-storeTheme|Tema Özelleştirme@theme'),
    'XML İşlemleri@desk-xml','Omnigo Yönetimi@desk-connection|XML İşlemleri@desk-xml'),
    'Bölge Yönetimi@desk-regions|Para Birimi Yönetimi@desk-currencies|Döviz Kurları@desk-rates',
    'Bölge Yönetimi@desk-regions|Bölgesel Fiyat Yönetimi@desk-localPrices|Gümrük Vergisi@desk-customs|IP Adresine göre Yönlendirme@desk-geo|Para Birimi Yönetimi@desk-currencies|Döviz Kurları@desk-rates|Dil Kelime Yönetimi@desk-words');
}
function management(text){
  let s="import {attachTools,liveStats} from './console.js';\nimport {customerPage} from './customers.js';\n"+text;
  s=once(s,' const titles={finance:'," if(type==='customers')return customerPage({box:panel,session,scope,hub});\n const titles={finance:");
  s=once(s,' highlight(section);', ' attachTools({bar,nav,side,session,scope,data,menu,box,menuSearch,normalize,list,hub,orders});\n highlight(section);');
  s=s.replaceAll('Ürün, menü veya ayar ara','Ürün, sipariş, müşteri veya ayar ara');
  s=once(s," const refresh=panel.querySelector('button'),report=panel.querySelector('[data-report]');"," liveStats(panel,session,scope);\n  const refresh=panel.querySelector('button'),report=panel.querySelector('[data-report]');");
  return s.replace("['Tema ve marka',2]","['Tema ve marka',4]").replace("['Veri akışı',1]","['Veri akışı',2]").replace("['Para birimi ve kur',2]","['Bölgesel ayarlar',3],['Para birimi ve dil',3]");
}
function desk(s){
  s=once(s,'Bağımsız yayın paketi için kalıcı 301 yönlendirmeleri. Yalnız aynı alan adındaki yolları girin. Apache mod_rewrite gerekir.','Yayımlanınca aynı alan adındaki yollar arasında 301 yönlendirmesi yapılır. Yönetim, ödeme, dosya ve API yolları ayrılmıştır.');
  s=once(s,'Bağımsız yayın paketindeki robots.txt içeriği. Ortak panel alan adını değiştirmez.','Yayın sonrası mağazanın /robots.txt adresinde gösterilir. Boş bırakırsanız standart içerik kullanılır.');
  s=once(s,'Bağımsız yayın paketinin kök dizinindeki llms.txt içeriğini Markdown olarak düzenleyin.','Yayın sonrası mağazanın /llms.txt adresinde gösterilecek metni Markdown biçiminde hazırlayın.');
  s="import {syncCardStatus} from './sections.js';\nimport {setupService,mediaControl} from './diagnostics.js';\n"+s;
  s=once(s,"  editor(ctx,info);","  editor(ctx,info);\n  if(tool==='cache')await mediaControl(ctx);");
  s=once(s," if(studio)mountFiestaStudio", " const extra=setupService({form,session,endpoint,tool,draft,values,guard});\n if(studio)mountFiestaStudio");
  s=once(s,"{revision:draft.revision,values:input}","{revision:draft.revision,values:input,...extra()}");
  s=once(s,"status.textContent='Taslak kaydedildi.';", "status.textContent=tool==='servicecardOffer'?(draft.enabled?'Kampanya etkin.':'Kampanya kapalı.'):'Taslak kaydedildi.';");
  s=s.replaceAll("tool==='smsDraft'","tool==='servicesmsDraft'").replaceAll("tool==='cardOffer'","tool==='servicecardOffer'").replaceAll("['openCampaign','iyzCampaign']","['serviceopenCampaign','serviceiyzCampaign']");
  s=once(s,"const version=()=>{form.querySelector('.og-version')","const version=()=>{if(tool==='servicecardOffer'&&box.isConnected)void syncCardStatus(document,session,scope,draft);const clear=form.querySelector('[data-clear-draft]');if(clear)clear.hidden=!draft.values.length;form.querySelector('.og-version')");
  return once(s,'export async function mountDesk(ctx){',"export async function mountDesk(ctx){\n if(ctx.tool==='storeTheme')return (await import('./diagnostics.js')).themePage(ctx);\n if(ctx.tool==='connection')return (await import('./console.js')).connection(ctx);\n if(['localPrices','customs','geo','words'].includes(ctx.tool))return (await import('./settings.js')).rules(ctx);");
}
async function build(source,target) {
  assert(source&&target&&path.resolve(source)!==path.resolve(target));
  const input=await fs.readFile(source);
  assert.equal(digest(input),'42e3e8ca6a2f3c03eb4346f10dc22dbceb29cad6baa81756232633d47688b7bc','Reconcile the deployed source before building.');
  const zip=await JSZip.loadAsync(input,{checkCRC32:true});
  const read=async file=>(await fs.readFile(path.join(__dirname,file),'utf8')).replace(/\r\n/g,'\n');
  let worker=await zip.file('_worker.js').async('string'), index=await zip.file('index.html').async('string');
  const oldApp='admin/ui/panel-99faccbe86/',oldShop='vitrin-723a2a1814e0/';
  const files=new Map();
  for(const [name,item] of Object.entries(zip.files)){
    if(item.dir)continue;
    assert.equal(item.unsafeOriginalName,name);
    if(name.startsWith(oldApp)) files.set(name.slice(oldApp.length),await item.async('nodebuffer'));
  }
  const change=(file,fn)=>files.set(file,Buffer.from(fn(files.get(file).toString('utf8'))));
  change('panel-navigation.js',s=>once(addPaths(s),'export async function panelParams(){',
   "export async function panelParams(){\n if(location.pathname==='/admin/urunler'&&/^#item-[a-f0-9]{64}$/.test(location.hash)){\n  location.replace('/admin/urunler/duzenle'+location.hash);\n  return new Promise(()=>{});\n }"));
  change('website-builder-fields.js',s=>once(once(s,
    'export function websiteFields(s,media,published,project){',
    'export function websiteFields(s,media,published,project,selectedKey=null){'),
    "s.catalog.map((p,i)=>row('catalog',","s.catalog.map((p,i)=>selectedKey&&p.key!==selectedKey?'':row('catalog',"));
  change('website-builder.js',s=>{
    s=once(s,"guard?.dispose();location.assign('/admin');",
      "guard?.dispose();location.assign(areaName==='products'?'/admin/urunler':'/admin');");
    return once(s," host.innerHTML=websiteFields(site,data.media,data.publishedVersion,key);",
      " const selectedKey=areaName==='products'&&!view&&/^#item-[a-f0-9]{64}$/.test(location.hash)?location.hash.slice(6):null;\n"+
      " host.innerHTML=websiteFields(site,data.media,data.publishedVersion,key,selectedKey);\n"+
      " if(selectedKey){\n"+
      "  const add=host.querySelector('[data-web-add=catalog]');\n"+
      "  const info=add?.previousElementSibling;\n"+
      "  if(info)info.textContent=site.catalog.some(p=>p.key===selectedKey)?'Ürün bilgilerini düzenleyin. Stok kaynağı Paraşüt Ana Depo.':'Bu ürün katalogda bulunamadı. Ürünler listesine geri dönün.';\n"+
      "  add?.remove();\n"+
      "  for(const button of host.querySelectorAll('[data-web-remove=catalog],[data-web-move=catalog]'))button.remove();\n"+
      " }");
  });

  change('website-directory.js',s=>contentDirectory(navigation(s)));
  change('website-management.js',s=>sectionNavigation(contentManagement(management(s))));
  change('website-desk.js',desk);
  const catalog=require('./catalog-import.cjs');
  change('website-batch.js',s=>catalog.batch(s,once));
  change('website-builder.js',s=>catalog.builder(s,once));
  change('website-basket.js',s=>{
    s=once(s,"const url=new URL(data.publicUrl,location.origin);","const url=new URL('/',location.origin);");
    s=once(s,"  if(tool==='orderEntry'){",`  if(methods.includes('paytr')&&cart.size&&(methods.length===1||tool==='cartLinks')){
   link.innerHTML='<label>Güvenli sepet bağlantısı<input readonly value="'+esc(url.href)+'"></label><button type="button" data-copy>Bağlantıyı kopyala</button> <a target="_blank" rel="noopener" href="'+esc(url.href)+'">Sepeti aç →</a><p role="status">Teslimat bilgilerini müşteri tamamlar. Kart bilgileri yönetim paneline girilmez.</p>';
   link.querySelector('button').onclick=async()=>{
    try{await navigator.clipboard.writeText(url.href);link.querySelector('p').textContent='Bağlantı kopyalandı.';}
    catch{link.querySelector('input').select();link.querySelector('p').textContent='Bağlantı seçildi. Kopyalamak için Ctrl+C kullanın.';}
   };
   return;
  }
  if(tool==='orderEntry'){`);
    return once(s,"renderOrder(link,cart,settings,methods,scope,session,guard,box);",
      "renderOrder(link,cart,settings,methods.filter(m=>m!=='paytr'),scope,session,guard,box);");
  });
  change('website-customers.js',s=>once(s," const columns=info.head.slice(0,4);"," if(tool==='guests')return;\n const columns=info.head.slice(0,4);"));
  const provinces=(await read('WebsiteShoppers.php')).match(/const PROVINCES='([^']+)'/)[1].split(',');
  assert.equal(new Set(provinces).size,81);
  files.set('provinces.js',Buffer.from('export const provinces='+JSON.stringify(provinces)+';'));
  change('fiesta-checkout.js',s=>checkout(s,once,provinces));
  const storeView=s=>{
    const marker='const items=new Map(products.map(p=>[p.key,p]));';
    s=once(s,marker,`if(typeof document!=='undefined'&&document.getElementById('app')){
  document.documentElement.dataset.ogTheme=['graphite','ocean'].includes(source.storeTheme)?source.storeTheme:'classic';
 }
 if(Number.isSafeInteger(source.mediaEpoch)&&source.mediaEpoch>0){
  const refresh=url=>typeof url==='string'&&url&&!url.startsWith('data:')?url+(url.includes('?')?'&':'?')+'ogv='+source.mediaEpoch:url;
  for(const key of Object.keys(media))media[key]=refresh(media[key]);
  for(const item of products){
    if(item.cover)item.cover=refresh(item.cover);
    if(item.large)item.large=refresh(item.large);
    if(item.additional)item.additional=item.additional.map(refresh);
  }
 }
 `+marker);
    return "import {applyVariantMedia} from './variant-media.js';\n"+once(s,marker,marker+'\n applyVariantMedia(items,media,s.modules?.variants,source.mediaRules);');
  };
  change('fiesta-store-view.js',storeView);
  const themes=await read('themes.css');
  if(files.has('fa261230-store.css'))change('fa261230-store.css',s=>s+'\n'+themes);
  function withPanel(file,marker,call){
    change(file,s=>"import {mountPanel} from './panel-shell.js';\n"+once(s,marker,marker+"\n "+call));
  }
  withPanel("website-orders.js","const data=await session.request('/websites'+scope);","mountPanel(session,data,company,site);");
  withPanel("website-builder.js","addWebLogout(session,async()=>!loading&&!uploads&&await guard.canLeave());",
    "refreshPanel=mountPanel(session,data,company,key,async()=>{if(uploads||loading||!await guard.canLeave()||uploads||loading)return false;guard.dispose();return true;});");
  const scripts=['sections.js','content.js','products.js','catalog-feed.js','diagnostics.js','terms.js','customers.js','console.js','settings.js','panel-shell.js','variant-media.js'];
  for(const file of scripts)files.set(file,Buffer.from(await read(file)));
  const css=(await Promise.all(['console.css','content-nav.css','products.css','sections.css'].map(read))).join('\n');
  change('website-management.css',s=>s+'\n'+css+'\n'+themes);
  for(const extend of [require('./desks.cjs'),require('./reports.cjs'),require('./sales.cjs'),campaigns.panel,require('./sales-extra.cjs'),require('./design-extra.cjs')])extend({change,once,files});
  const layout=require('./panel-layout.cjs');
  layout.installPanel({files,change,once});
  const panelCss=await read('panel-layout.css');
  change('website-management.css',s=>s+'\n'+panelCss);
  const app='admin/ui/panel-'+digest(Buffer.concat([...files.values()])).slice(0,10)+'/';
  const put=(name,content)=>zip.file(name,content,{date:new Date('2026-01-01T00:00:00Z'),createFolders:false});
  zip.remove(oldApp);
  for(const [file,bytes] of files)put(app+file,file.endsWith('.js')?bytes.toString('utf8').replaceAll(oldApp,app):bytes);
  worker=layout.panelDocuments(addPaths(worker.replaceAll(oldApp,app)),app,once);
  worker=once(worker,'adminFiles=new Set([','adminFiles=new Set(['+[...scripts,'provinces.js'].map(v=>JSON.stringify(v)).join(',')+',');
  worker=once(worker,"  if(pathname==='/api/website-public'&&['GET','HEAD'].includes(request.method))",
    "  if(pathname==='/api/shop-account')return shopperAccount(request);\n  if(pathname==='/api/website-public'&&['GET','HEAD'].includes(request.method))");
  const publicKeys='site,media,stockFlags,checkoutMethods';
  assert.equal(worker.split(publicKeys).length,3);
  worker=worker.replaceAll(publicKeys,publicKeys+',mediaRules,mediaEpoch,storeTheme');
  worker=once(worker,'cf:{cacheTtl:90,cacheEverything:true}',"cache:'no-store'");
  const routes=JSON.parse(await zip.file('_routes.json').async('string'));
  assert.deepEqual(routes.include,['/admin','/admin/*','/api','/api/*','/parasut-oauth-live','/parasut-oauth-live.html']);
  // Never fall back to the old one-URL file when the dynamic route is unavailable.
  zip.remove('sitemap.xml');
  const accountRoute="  if(pathname==='/api/shop-account')return shopperAccount(request);";
  worker=once(worker,accountRoute,
    "  if(pathname==='/sitemap.xml'||pathname.startsWith('/urun/'))return fiestaProductPage(request,env);\n"+accountRoute);
  worker=once(worker,"Number(request.headers.get('Content-Length'))>1024","Number(request.headers.get('Content-Length'))>9999");
  worker=once(worker,"   return forwardProductInquiry(await request.json().catch(()=>null),festApi);",`   const event=await request.json().catch(()=>null);
   if(event?.channel==='product-inquiry')return forwardProductInquiry(event,festApi);
   return shopEvent(event);`);
  worker=once(worker,"  try{return await env.ASSETS.fetch(request);}",`  const published=await shopPublication(request,pathname);
  if(published)return published;
  try{return await env.ASSETS.fetch(request);}`);
  put('_worker.js',worker+'\n'+await read('edge.js')+'\n'+await read('public-actions.js')+'\n'+await read('product-pages.js'));
  const script=await zip.file(oldShop+'fiesta-store.js').async('string');
  const direct="const directKey=()=>/^\\/urun\\/([a-f0-9]{64})$/.exec(location.pathname)?.[1];";
  const routing=direct+"\nconst route=()=>preview?selection:location.hash.slice(1)||(directKey()?'product/'+directKey():'home');";
  let storefront=once(script,"const route=()=>preview?selection:location.hash.slice(1)||'home';",routing);
  storefront=once(storefront,' let hash=route();',
    " if(!preview&&directKey()&&location.hash)history.replaceState(history.state,'','/'+location.search+location.hash);\n let hash=route();");
  const setTitle=" document.title=model.s.brand+' | '+result.title;";
  storefront=once(storefront,setTitle,setTitle+
    "\n if(!preview){\n  const item=result.kind==='product'&&model.items.get(result.id);\n"+
    "  const seo=item&&model.s.modules?.productSeo?.find(r=>r.product===item.key);\n  if(seo?.title)document.title=seo.title;\n  const canonical=location.origin+(item?'/urun/'+item.key:'/');\n"+
    "  find('link[rel=canonical]')?.setAttribute('href',canonical);\n"+
    "  find('meta[property=\"og:url\"]')?.setAttribute('content',canonical);\n"+
    "  find('meta[property=\"og:title\"]')?.setAttribute('content',document.title);\n"+
    "  find('meta[name=description]')?.setAttribute('content',String(seo?.description||item?.description||item?.title||model.s.heroTitle||model.s.brand).slice(0,180));\n"+
    "  const photo=find('meta[property=\"og:image\"]');\n  if(photo)photo.content=model.media[item?.imageKey]||model.media[model.s.images.banner]||'';\n }");
  put(oldShop+'fiesta-store.js',filters.storefront(campaigns.storefront(storefront,once),once));
  const baseStyle=oldShop+'fa261230-store.css';
  put(baseStyle,(await zip.file(baseStyle).async('string'))+'\n'+await read('catalog.css')+'\n.fa-shipping-target{margin:12px auto;padding:12px 16px;border:1px solid #e7d9b5;background:#fffaf0;color:#15233a;text-align:center;border-radius:10px;font-size:14px;max-width:100%;box-sizing:border-box}');
  const dictionary=(await read('terms.js')).replaceAll('export ','');
  const store=once(await read('account.js'),"  'use strict';","  'use strict';\n"+dictionary),style=await read('account.css');
  const assets=oldShop+'account-'+digest(store+style).slice(0,12);
  put(assets+'.js',store);put(assets+'.css',style);
  index=once(index,'</head>','<link rel="stylesheet" href="/'+assets+'.css"><script defer src="/'+assets+'.js"></script></head>');
  put(oldShop+'fa261230-store.css',(await zip.file(oldShop+'fa261230-store.css').async('string'))+'\n'+themes);
  put(oldShop+'variant-media.js',await read('variant-media.js'));
  put(oldShop+'fiesta-checkout.js',checkout(await zip.file(oldShop+'fiesta-checkout.js').async('string'),once,provinces));
  let listing=storeView(await zip.file(oldShop+'fiesta-store-view.js').async('string'));
  listing=once(listing,"!label||p.title.toUpperCase().startsWith(label+' ')",
    "!label||p.title.toUpperCase().startsWith(label+' ')||shop.brands.some(b=>b.name===label&&p.brandId===b.id)");
  put(oldShop+'fiesta-store-view.js',filters.listing(campaigns.listing(listing,once),once));
  const shopFiles=new Map();
  for(const [name,item] of Object.entries(zip.files)){
    if(!item.dir&&name.startsWith(oldShop))shopFiles.set(name.slice(oldShop.length),await item.async('nodebuffer'));
  }
  const shop='vitrin-'+digest(Buffer.concat([...shopFiles.values()])).slice(0,12)+'/';
  put('_routes.json',JSON.stringify({version:1,include:['/*'],exclude:['/','/'+shop+'*','/belgeler/*','/fiesta-logo.webp','/fiesta-fa.svg','/fonts.css','/display-*','/inter-*']}));
  zip.remove(oldShop);
  for(const [file,bytes] of shopFiles)put(shop+file,/\.(js|css)$/.test(file)?bytes.toString('utf8').replaceAll(oldShop,shop):bytes);
  put('_headers',(await zip.file('_headers').async('string')).replaceAll(oldShop,shop));
  put('index.html',index.replaceAll(oldShop,shop));
  const output=await zip.generateAsync({type:'nodebuffer',compression:'DEFLATE',compressionOptions:{level:7}});
  await fs.writeFile(target,output);
  console.log({app,shop,hash:digest(output),bytes:output.length});
}
if(require.main===module)build(...process.argv.slice(2)).catch(e=>{console.error(e.message);process.exitCode=1;});
module.exports={build,navigation,management,desk,addPaths};
