'use strict';

// Derive previews from the current store draft. Do not publish or modify catalog rows.
function catalogAssistant(ctx,list,rows,limit,paint,note){
 const {tool,data,guard}=ctx,seo=tool==='productSeo';
 if(!seo&&tool!=='filters')return;
 const {shop,catalog,brand:store}=data.site;
 const categories=new Map(shop.categories.map(c=>[c.id,c.label]));
 const brands=shop.brands||[];
 const products=catalog.map(p=>{
  const brand=brands.find(b=>b.id===p.brandId)||brands.find(b=>p.title.toUpperCase().startsWith(b.name.toUpperCase()+' '));
  return {p,brand:brand?.name||'',category:categories.get(p.categoryId)||'',search:[p.title,p.sku].join(' ').toLocaleLowerCase('tr')};
 });
 const panel=document.createElement('details');panel.className='og-assist';
 panel.innerHTML='<summary>'+(seo?'Toplu SEO şablonu':'Katalogda filtreleri dene')+'</summary>'+
 '<div class="desk-fields"><label>Kategori<select name="category"></select></label><label>Marka<select name="brand"></select></label>'+
 '<label>Ürün adı veya kodu<input type="search"></label>'+
 (seo?'<label>Başlık şablonu<input name="heading" maxlength="180" value="{ürün} | {mağaza}"></label>'+
 '<label>Açıklama şablonu<textarea maxlength="500">{ürün} · {kategori} · {mağaza}</textarea></label>':
 '<label>En fazla fiyat (TL)<input type="number" min="0" step=".01"></label><label><input type="checkbox"> Yalnız görselli ürünler</label>')+
 '</div><p>'+(seo?'Şablon alanları · {ürün}, {kod}, {marka}, {kategori}, {mağaza}. Mevcut kayıtlar korunur.':'Deneme seçimleri vitrini değiştirmez. Filtre seçeneklerini aşağıdaki listeden düzenleyin.')+'</p>'+
 '<output></output><div class="desk-actions"><button type="button">Excel için CSV indir</button>'+
 (seo?'<button type="button">Eksikleri listeye ekle</button>':'')+'</div>';
 list.prepend(panel);
 const pick=s=>panel.querySelector(s),[category,brand]=panel.querySelectorAll('select');
 const [exportButton,addButton]=panel.querySelectorAll('button');
 const matches=()=>products.filter(r=>(!category.value||r.category===category.value)&&r.search.includes(pick('[type=search]').value.trim().toLocaleLowerCase('tr')));
 function refresh(){
  const selected=brand.value;
  for(const [el,options] of [[category,products.map(r=>r.category)],[brand,matches().map(r=>r.brand)]]){
   if(el===category&&category.length)continue;
   el.replaceChildren(new Option('Tümü',''));
   for(const name of [...new Set(options.filter(Boolean))].sort((a,b)=>a.localeCompare(b,'tr')))el.add(new Option(name,name));
  }
  if([...brand.options].some(o=>o.value===selected))brand.value=selected;
  const price=pick('[type=number]')?.value;
  const filtered=matches().filter(({p,brand:name})=>(!brand.value||name===brand.value)&&(!price||(Number.isInteger(p.priceCents)&&p.priceCents<=Math.round(Number(price)*100)))&&(!pick('[type=checkbox]')?.checked||p.imageKey));
  const existing=new Set(rows.map(r=>r.product));
  const available=[],sheet=[seo?['Kod','Başlık','Açıklama','Durum']:['Kod','Ürün','Kategori','Marka','Fiyat (TL)']];
  for(const {p,brand,category} of filtered){
   if(!seo){sheet.push([p.sku,p.title,category,brand,Number.isInteger(p.priceCents)?(p.priceCents/100).toFixed(2).replace('.',','):'']);continue;}
   const fields={'ürün':p.title,kod:p.sku,marka:brand,kategori:category,'mağaza':store};
   let valid=true;
   const fill=(value,max)=>{
    const text=value.replace(/\{([^{}]+)\}/gu,(_,key)=>{
     if(!Object.hasOwn(fields,key)||!fields[key]){valid=false;return '';}
     return fields[key];
    }).replace(/\s+/g,' ').trim();
    if(!text||text.length>max||/[{}]/.test(text))valid=false;
    return text;
   };
   const title=fill(pick('[name=heading]').value,180),description=fill(pick('textarea').value,500);
   const known=existing.has(p.key);
   sheet.push([p.sku,title,description,known?'Mevcut kayıt korunacak':valid?'Hazır':'Eksik alan veya uzun metin']);
   if(valid&&!known&&p.key){available.push({product:p.key,title,description});existing.add(p.key);}
  }
  const capacity=Math.max(0,limit-rows.length);
  const ready=available.slice(0,capacity);
  pick('output').textContent=filtered.length+' ürün'+(seo?' · '+available.length+' yeni öneri · '+capacity+' kayıtlık boş yer':'')+'\n'+
   sheet.slice(1,4).map(r=>r.filter(v=>v!=='').join(' · ')).join('\n');
  exportButton.disabled=!filtered.length;exportButton.onclick=()=>download(seo?'seo-onizleme.csv':'filtre-sonucu.csv',csv(sheet),'text/csv');
  if(addButton){
   addButton.disabled=!ready.length;addButton.textContent=ready.length+' öneriyi listeye ekle';
   addButton.onclick=()=>{
    if(available.length>capacity&&!confirm('İlk '+capacity+' öneri eklenecek. Kalan önerileri CSV olarak indirebilirsiniz. Devam edilsin mi?'))return;
    rows.push(...ready);guard(true);paint();note(ready.length+' başlık ve açıklama eklendi. Kontrol edip taslağı kaydedin.');
   };
  }
 }
 panel.oninput=refresh;panel.ontoggle=()=>{if(panel.open)refresh();};
 return ()=>{if(panel.open)refresh();};
}
function setupChoice(form,tool,rows,index){
 const field=name=>form.elements.namedItem(name);
 if(tool==='locations'||tool==='regions'){
  const city=tool==='locations',input=field(city?'city':'cities');
  const select=document.createElement('select');
  select.setAttribute('aria-label','İl seçin');select.add(new Option('İl seçin',''));
  for(const name of provinces)select.add(new Option(name,name));
  input.before(select);
  select.onchange=()=>{
   if(!select.value)return;
   const names=new Set(input.value.split(',').map(x=>x.trim()).filter(Boolean));
   names.add(select.value);input.value=city?select.value:[...names].join(', ');
   select.value='';input.dispatchEvent(new Event('input',{bubbles:true}));
  };
 }
 if(tool==='currencies'){
  const input=field('currency');input.pattern='[A-Za-z]{3}';input.maxLength=3;input.placeholder='USD, EUR, GBP…';
  const validate=()=>input.setCustomValidity(input.value.toUpperCase()==='TRY'?'TL zaten ana para birimi.':rows.some((row,i)=>i!==index&&row.currency===input.value.toUpperCase())?'Bu para birimi zaten listede.':'');
  input.oninput=validate;validate();
 }
}

async function optimizeImages({box,upload}){
 box.innerHTML='<section class="og-assist"><p>Orijinal dosyalar korunur. En fazla 30 görsel seçin. Her dosya en fazla 12 MB olabilir.</p>'+
 '<div class="desk-fields"><label>Uzun kenar (px)<select><option>1920</option><option>1600</option><option>1200</option><option>800</option></select></label>'+
 '<label>WebP kalitesi<select><option value=".9">Yüksek · %90</option><option value=".8">Dengeli · %80</option><option value=".7">Küçük dosya · %70</option></select></label>'+
 '<label>Görseller<input type="file" multiple accept="image/jpeg,image/png,image/webp"></label></div>'+
 '<p role="status"></p><div data-output></div></section>';
 const [size,quality]=box.querySelectorAll('select'),picker=box.querySelector('[type=file]'),status=box.querySelector('[role=status]'),output=box.querySelector('[data-output]');
 const kb=n=>Math.ceil(n/1024).toLocaleString('tr')+' KB';
 picker.onchange=async()=>{
  const files=[...picker.files];picker.value='';
  if(files.length>30){status.textContent='En fazla 30 görsel seçin.';return;}
  if(!files.length)return;
  output.replaceChildren();picker.disabled=size.disabled=quality.disabled=true;
  let done=0,source=0,result=0;
  try{
   for(const file of files){
    if(!box.contains(output))break;
    const row=document.createElement('div'),label=document.createElement('span');row.className='desk-actions';
    label.textContent=file.name;row.append(label);output.append(row);
    let bitmap,canvas;
    try{
     status.textContent=output.childElementCount+' / '+files.length+' işleniyor…';
     if(!['image/jpeg','image/png','image/webp'].includes(file.type)||file.size>12000000)throw Error('JPG, PNG veya WebP seçin. Dosya sınırı 12 MB.');
     bitmap=await createImageBitmap(file);
     const ratio=Math.min(1,Number(size.value)/Math.max(bitmap.width,bitmap.height));
     canvas=document.createElement('canvas');
     canvas.width=Math.max(1,Math.round(bitmap.width*ratio));canvas.height=Math.max(1,Math.round(bitmap.height*ratio));
     const drawing=canvas.getContext('2d');drawing.imageSmoothingQuality='high';
     drawing.drawImage(bitmap,0,0,canvas.width,canvas.height);
     const blob=await new Promise(resolve=>canvas.toBlob(resolve,'image/webp',Number(quality.value)));
     if(blob?.type!=='image/webp')throw Error('WebP dönüştürme desteklenmiyor.');
     const name=file.name.replace(/\.[^.]+$/,'')+'.webp';
     label.textContent=name+' · '+canvas.width+' × '+canvas.height+' · '+kb(file.size)+' → '+kb(blob.size);
     const save=document.createElement('button'),send=document.createElement('button'),info=document.createElement('span');
     info.role='status';save.type=send.type='button';save.textContent='WebP indir';save.onclick=()=>download(name,blob,'image/webp');
     send.textContent='Kitaplığa ekle';send.disabled=blob.size>5242880;
     if(send.disabled)info.textContent='Kitaplık için en fazla 5 MB seçin.';
     send.onclick=async()=>{
      send.disabled=true;info.textContent='Yükleniyor…';
      try{await upload(new File([blob],name,{type:blob.type}));info.textContent='Kitaplığa eklendi. Ürün görseli değişmedi.';}
      catch(e){info.textContent=e.message||'Yükleme başarısız.';send.disabled=false;}
     };
     row.append(save,send,info);done++;source+=file.size;result+=blob.size;
    }catch(e){label.textContent+=' · '+(e.message||'Görsel okunamadı.');}
    finally{bitmap?.close();if(canvas)canvas.width=canvas.height=0;}
   }
  }finally{
   status.textContent=done+' / '+files.length+' görsel hazır.'+(done?' '+kb(source)+' → '+kb(result):'');
   picker.disabled=size.disabled=quality.disabled=false;
  }
 };
}
function previewDraft({data,tool},list,rows){
 if(!['dealerHome','dealerMenu','regions','locations','currencies','cod'].includes(tool))return;
 const el=document.createElement('section');el.className='og-assist';
 const label=document.createElement('strong'),summary=document.createElement('output');
 el.append(label,summary);list.prepend(el);
 const split=value=>String(value||'').split(',').map(s=>s.trim()).filter(Boolean);
 const input=document.createElement('input');
 if(tool==='cod'){
  input.type='number';input.step='0.01';input.min='0';input.placeholder='Örnek sepet tutarı (TL)';
  input.setAttribute('aria-label',input.placeholder);el.insertBefore(input,summary);
 }
 function refresh(){
  el.hidden=!rows.length;
  label.textContent='Taslak önizlemesi';
  if(tool==='dealerMenu'||tool==='dealerHome'){
   summary.textContent=rows.map(r=>r.label?r.label+' → '+r.target:[r.title,r.body].join('\n')).join('\n');
  }else if(tool==='currencies'){
   label.textContent='Gösterim kurları · Tahsilat TL';
   summary.textContent=rows.map(r=>{
    const rate=data.site.modules?.rates?.find(t=>t.currency===r.currency)?.rateTry;
    return r.currency+' · '+(rate>0?(rate/10000).toLocaleString('tr',{minimumFractionDigits:4})+' TL':'Kur bekliyor');
   }).join('\n');
  }else if(tool==='cod'){
   label.textContent='Kapıda ödeme önizlemesi · Telefon onayı bağlı değil';
   const amount=Math.round(input.valueAsNumber*100),r=rows[0];
   summary.textContent=!r||!Number.isSafeInteger(amount)||amount<0?'Kapıda ödeme yönteminin ayrıca açılması gerekir.':
    r.threshold>0&&amount>r.threshold?'Üst sınır aşılıyor.':'Hizmet ücretiyle '+money(amount+r.fee)+' · Kargo hariç';
  }else{
   const seen=new Set(),issues=new Set();
   for(const r of rows)for(const city of tool==='locations'?[r.city]:split(r.cities)){
    const name=provinces.find(p=>p.toLocaleLowerCase('tr')===city.trim().toLocaleLowerCase('tr'));
    if(!name)issues.add('İl adı kontrol edilmeli · '+city);
    else if(seen.has(name))issues.add('Birden fazla kayıt · '+name);
    else seen.add(name);
   }
   label.textContent=seen.size+' il tanımlandı';
   summary.textContent=[...issues].join('\n')||'İl adlarında çakışma bulunmadı.';
  }
 }
 input.oninput=refresh;return refresh;
}

module.exports=function({change,once}){
 change('website-desk.js',s=>{
  s=once(s,' editorTools(ctx,bar,rows,paint,note,limit);',
   ' editorTools(ctx,bar,rows,paint,note,limit);\n const clearExchange=grid&&draftExchange(ctx,list,rows,limit,paint,note);\n const updateAssistant=grid&&(catalogAssistant(ctx,list,rows,limit,paint,note)||previewDraft(ctx,list,rows));');
  s=once(s,'  if(grid)grid(reveal);','  if(grid){grid(reveal);clearExchange?.();updateAssistant?.();}');
  s=once(s,"  const file=form.querySelector('[type=file]');","  setupChoice(form,tool,rows,index);\n  if(tool==='dealerMenu')addMenuTargets(form,data.site);\n  const file=form.querySelector('[type=file]');");

  const message="  out.textContent=lines.join('\\n')||'Alanları doldurdukça özet burada görünür.';";
  s=once(s,message,message+"\n  providerPreview({tool,input,out,catalog,form});");
  return "import {provinces} from './provinces.js';\n"+[catalogAssistant,previewDraft,setupChoice,providerPreview,draftExchange,addMenuTargets,addMessageDraft].join('\n')+'\n'+s;
 });
 change('website-batch.js',s=>{
  const start=s.indexOf(" if(tool==='optimize'){"),end=s.indexOf(' if(!kind&&!',start);
  if(start<0||end<=start)throw Error('Unexpected media editor layout');
  return optimizeImages.toString()+'\n'+once(s,s.slice(start,end)," if(tool==='optimize'){await optimizeImages(ctx);return true;}\n");
 });
 change('website-management.css',s=>s+
  '\n.desk .og-assist{min-width:0;max-width:100%;box-sizing:border-box;border:1px solid #cfdae7;background:#f7f9fc;color:#19334d;border-radius:12px;padding:14px;margin:0 0 14px;overflow-wrap:anywhere}'+
  '.desk .og-exchange{max-width:100%;margin-top:14px}.desk .og-assist summary{font-weight:650;cursor:pointer}.desk .og-assist output{display:block;white-space:pre-line;font-size:14px;line-height:1.55;margin:10px 0}'+
  '.desk .og-assist :is(input,select,textarea,span){min-width:0;max-width:100%;box-sizing:border-box}.desk .og-assist .desk-actions{flex-wrap:wrap;gap:8px}'+
  '.desk .og-assist .desk-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:10px;margin:12px 0}.desk .og-assist label{min-width:0}'+
  '.desk .og-assist :is(button,strong){white-space:normal;overflow-wrap:anywhere;max-width:100%}@media(max-width:600px){.desk .og-assist :is(input,select,textarea){font-size:16px}}\n');
};
function providerPreview({tool,input,out,catalog,form}){
 const names={serviceopenCampaign:'reklam-plani',servicereviewsLink:'yorum-rozeti',serviceaiRules:'yazim-kurallari',servicemailingDraft:'eposta-taslagi'};
 if(!Object.hasOwn(names,tool))return;
 const controls=form.querySelector('.desk-actions');
 if(!controls.querySelector('[data-plan]')){
  const button=document.createElement('button');button.type='button';button.dataset.plan='local';
  button.textContent='Önizlemeyi indir';
  button.onclick=()=>download(names[tool]+'.txt',out.textContent,'text/plain');
  controls.append(button);
 }
 if(tool==='serviceopenCampaign'){
  const product=catalog.find(p=>p.key===input[1]);
  if(product&&/^[a-f0-9]{64}$/.test(product.key)){
   out.textContent+='\nÜrün kodu · '+(product.sku||'—');
   if(location.hostname==='www.fiestaankastre.com')out.textContent+='\nÜrün bağlantısı · '+location.origin+'/urun/'+product.key;
  }
 }
 if(tool==='servicereviewsLink'){
  let sample=form.querySelector('[data-sample-badge]');
  if(!sample){
   sample=document.createElement('div');sample.dataset.sampleBadge='position';out.after(sample);
   sample.innerHTML='<span>Örnek rozet</span>';
  }
  sample.hidden=!['Sağ alt','Sol alt'].includes(input[1]);sample.style.textAlign=input[1]==='Sağ alt'?'right':'left';
 }
 if(tool==='servicemailingDraft')addMessageDraft(form,input);
 if(tool==='servicemailingDraft'&&input[2]){
  out.textContent+='\nMesaj uzunluğu · '+Array.from(input[2]).length+' karakter';
 }
}

// Import only typed rows for the current module. A preview never writes a site or a product.
function draftExchange({data,tool,guard},list,rows,limit,paint,note){
 const specs={
  productSeo:['Ürün SEO',['Ürün kimliği','Ürün kodu','Başlık','Açıklama'],['product','sku','title','description']],
  dealerMenu:['Bayi menüsü',['Hedef','Menü adı'],['target','label']],
  dealerHome:['Bayi anasayfası',['Başlık','İçerik'],['title','body']],
  locations:['Teslimat illeri',['İl','İlçeler'],['city','districts']],
  regions:['Bölgeler',['Bölge','İller','Kargo TL'],['name','cities','fee']],
  currencies:['Para birimleri',['Para kodu','Ad'],['currency','name']]
 };
 if(!Object.hasOwn(specs,tool))return;
 const [name,header,fields]=specs[tool],site=data.site;
 const products=new Map(site.catalog.map(p=>[p.key,p]));
 const key=r=>tool==='dealerHome'?'home':r[fields[0]];
 const decode=(cells,index)=>{
  const invalid=msg=>{throw Error((index+2)+'. satır · '+msg);};
  const result={};
  fields.forEach((field,i)=>{
   const value=cells[i]||'';
   if(!value&&!['districts','sku'].includes(field))invalid(header[i]+' eksik.');
   if(value.length>({title:180,body:2400,target:600,description:500,cities:500,districts:500,sku:500}[field]||80))invalid(header[i]+' çok uzun.');
   result[field]=value;
  });
  if(tool==='productSeo'){
   const product=products.get(result.product);
   if(!product||(product.sku||'')!==result.sku)invalid('Ürün kimliği ve kodu bu katalogla eşleşmiyor.');
   if(/[{}]/.test(result.title+result.description))invalid('Şablondaki değişkenleri metne dönüştürün.');
   delete result.sku;
  }
  if(tool==='dealerMenu'){
   const target=result.target;
   if(target.startsWith('https://')){
    let url;
    try{url=new URL(target);}catch{invalid('Adres geçersiz.');}
    if(url.username||url.password||/[\s\\]/u.test(target))invalid('Yalnızca açık HTTPS bağlantısı girin.');
   }else{
    const destinations=['#home','#catalog','#contact','#blog','#faq','#cart',...site.shop.pages.map(p=>'#page/'+p.id),...site.shop.categories.map(c=>'#category/'+c.id)];
    if(!destinations.includes(target)&&!(target.startsWith('#product/')&&products.has(target.slice(9))))invalid('Hedef bu mağazada bulunamadı.');
   }
  }
  if(tool==='currencies'){
   result.currency=result.currency.toUpperCase();
   if(!/^[A-Z]{3}$/.test(result.currency)||result.currency==='TRY')invalid('TL dışında üç harfli para kodu girin.');
  }
  if(tool==='regions'){
   if(!/^\d{1,7}([.,]\d{1,2})?$/.test(result.fee))invalid('Kargo bedeli geçersiz.');
   result.fee=Math.round(Number(result.fee.replace(',','.'))*100);
   const cities=result.cities.split(',').map(x=>x.trim());
   if(cities.some(c=>!provinces.includes(c))||new Set(cities).size!==cities.length)invalid('İl adlarını veya tekrar eden illeri kontrol edin.');
   result.cities=cities.join(', ');
  }
  if(tool==='locations'&&!provinces.includes(result.city))invalid('İl adını kontrol edin.');
  return result;
 };
 const panel=document.createElement('details');panel.className='og-assist og-exchange';
 panel.innerHTML='<summary>Excel ile toplu düzenleme</summary><p>Şablonu indirip tek sayfa olarak yükleyin. Dosyada olmayan kayıtlar korunur. Mevcut kayıtlar yalnızca değişiklikleri onayladığınızda güncellenir.</p>'+
 '<div class="desk-actions"><button type="button">Şablonu indir</button><label>Excel dosyası<input type="file" accept=".xlsx"></label></div><output role="status"></output><button type="button" hidden>Listeye uygula</button>';
 list.append(panel);
 const input=panel.querySelector('input'),[save,apply]=panel.querySelectorAll('button'),status=panel.querySelector('output');
 const message=e=>status.textContent=e.message||'Excel işlemi tamamlanamadı.';
 save.onclick=async()=>{
  save.disabled=true;
  try{
   const {saveBook}=await import('./website-workbook.js');
   let values=rows.map(r=>fields.map(k=>k==='fee'?r.fee/100:r[k]));
   if(tool==='productSeo'){
    const current=new Map(rows.map(r=>[r.product,r]));
    values=site.catalog.map(p=>[p.key,p.sku,current.get(p.key)?.title||'',current.get(p.key)?.description||'']);
   }
   await saveBook(name,[[name,header,values]]);
   status.textContent=tool==='productSeo'?'Başlık ve açıklama birlikte boş bırakılırsa satır atlanır.':'Şablon hazır.';
  }catch(e){message(e);}finally{save.disabled=false;}
 };
 let revision=0;
 const clear=()=>{revision++;apply.hidden=true;apply.onclick=null;status.textContent='';};
 input.onchange=async()=>{
  const file=input.files[0];input.value='';if(!file)return;
  clear();const epoch=revision;input.disabled=true;
  try{
   if(file.size>4194304||!file.name.toLowerCase().endsWith('.xlsx'))throw Error('En fazla 4 MB XLSX seçin.');
   const {readBook}=await import('./website-workbook.js');
   const sheets=await readBook(await file.arrayBuffer());
   if(revision!==epoch)return;
   const [columns,...records]=sheets.values().next().value||[];
   if(sheets.size!==1||JSON.stringify(columns)!==JSON.stringify(header))throw Error('İndirilen şablonun başlıklarını koruyun.');
   const before=new Map(rows.map(r=>[key(r),r])),merged=new Map(before),seen=new Set(),changes=[];
   if(before.size!==rows.length)throw Error('Listedeki tekrarlanan kayıtları kontrol edin.');
   let updated=0;
   records.forEach((cells,i)=>{
    if(tool==='productSeo'&&!cells[2]&&!cells[3])return;
    const row=decode(cells,i),id=key(row);
    if(seen.has(id))throw Error((i+2)+'. satır · Yinelenen kayıt.');
    seen.add(id);
    if(before.has(id)){
     if(Object.keys(row).every(k=>before.get(id)[k]===row[k]))return;
     updated++;
    }
    merged.set(id,row);
    changes.push((before.has(id)?'Güncelle':'Yeni')+' · '+cells.join(' · '));
   });
   if(merged.size>limit)throw Error('Bu bölümde en fazla '+limit+' kayıt destekleniyor.');
   if(!changes.length)throw Error('Yeni veya değişen kayıt yok.');
   const summary=(merged.size-before.size)+' yeni kayıt · '+updated+' güncelleme';
   status.textContent=[summary,...changes.slice(0,4)].join('\n');
   apply.hidden=false;
   apply.onclick=()=>{
    if(revision!==epoch||!confirm(summary+'\nDeğişiklikler yalnızca düzenleme listesine eklenecek. Devam edilsin mi?'))return;
    rows.splice(0,rows.length,...merged.values());guard(true);paint();note(summary+' · Kontrol edip taslağı kaydedin.');
   };
  }catch(e){if(revision===epoch)message(e);}finally{input.disabled=false;}
 };
 return clear;
}
function addMenuTargets(form,site){
 const choices=document.createElement('select');
 choices.setAttribute('aria-label','Mağaza bağlantısı');
 choices.add(new Option('Mağazadan bir sayfa seçin',''));
 for(const [label,target] of [['Ana sayfa','#home'],['Ürünler','#catalog'],['İletişim','#contact'],['Blog','#blog'],['Sepet','#cart'],
  ...site.shop.pages.map(p=>[p.title,'#page/'+p.id]),
  ...site.shop.categories.map(c=>[c.label,'#category/'+c.id]),
  ...site.catalog.map(p=>[(p.sku?p.sku+' · ':'')+p.title,'#product/'+p.key])]){
  const option=new Option(label,target);option.dataset.label=label;choices.add(option);
 }
 const {target,label}=Object.fromEntries(['target','label'].map(k=>[k,form.elements.namedItem(k)]));
 choices.onchange=()=>{
  if(!choices.value)return;
  target.value=choices.value;
  if(!label.value.trim())label.value=choices.selectedOptions[0].dataset.label.slice(0,80);
  target.dispatchEvent(new Event('input',{bubbles:true}));
 };
 target.before(choices);
}
function addMessageDraft(form,input){
 const controls=form.querySelector('.desk-actions');
 let button=controls.querySelector('[data-eml]');
 if(!button){
  button=document.createElement('button');button.type='button';button.dataset.eml='local';button.textContent='E-posta taslağını indir';
  controls.append(button);
 }
 button.onclick=()=>{
  if(!form.reportValidity())return;
  // No recipients or sender are preset. Clients should open this file as an unsent draft.
  const encode=text=>{
   const bytes=new TextEncoder().encode(text);
   return btoa(String.fromCharCode(...bytes));
  };
  const chunks=[];let part='';
  for(const character of input[1].replace(/[\r\n]/g,' ')){
   if(encode(part+character).length>52){chunks.push(part);part='';}
   part+=character;
  }
  chunks.push(part);
  const subject=chunks.map(text=>'=?UTF-8?B?'+encode(text)+'?=').join('\r\n ');
  const body=encode(input[2].replace(/\r?\n/g,'\r\n')).match(/.{1,76}/g)?.join('\r\n')||'';
  download('eposta-taslagi.eml',['X-Unsent: 1','MIME-Version: 1.0','Subject: '+subject,
   'Content-Type: text/plain; charset=utf-8','Content-Transfer-Encoding: base64','',body,''].join('\r\n'),'message/rfc822');
 };
}
