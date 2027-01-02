'use strict';
// Keep the six-column workbook readable. New exports add an immutable web key
// so that empty or non-unique master SKUs never select an arbitrary product.
function batch(source,replace){
  let s=replace(source,"'Özellikler'];","'Özellikler','WebKimliği'];");
  s=replace(s,"'description','specifications'];","'description','specifications','webKey'];");
  s=replace(s,"p.description,p.specifications];","p.description,p.specifications,p.key];");
  s=replace(s,"if(!rows.length||rows.length>250)throw Error('1–250 ürün satırı seçin.');",
    "if(!rows.length||rows.length>1000)throw Error('1–1.000 ürün satırı seçin.');");
  s=replace(s,"  if(row.length!==columns.length)throw Error('Şablondaki altı sütunu koruyun.');",
    "  if(![6,7].includes(row.length))throw Error('Şablonun sütunlarını koruyun.');");
  const start=s.indexOf('  const [sku,title,price,categoryId,description,specifications]=');
  const end=s.indexOf('\n }\n}',start);
  if(start<0||end<=start)throw Error('Unexpected product import layout');
  s=replace(s,s.slice(start,end),String.raw`  const [sku,title,price,categoryId,description,specifications,webKey='']=row.map(v=>v.trim());
  const p=webKey?draft.catalog[positions.get(webKey)]:index.get(normalize(sku));
  const number=seen.size+2;
  if(!p||p.sku!==sku||seen.has(p.key))throw Error('Eşsiz ürün eşleşmesi gerekli. Güncel şablondaki WebKimliği sütununu koruyun. Satır '+number);
  if(!categories.has(categoryId)||!/^\d{1,7}([.,]\d{1,2})?$/.test(price))throw Error('Kategori veya fiyat geçersiz. Satır '+number);
  if(p.title!==title||Math.round(Number(price.replace(',','.'))*100)!==p.priceCents)throw Error('Ad ve fiyatı ana ürün kartından güncelleyin. Satır '+number);
  seen.add(p.key);
  const fields={categoryId,description,specifications};
  for(const field of ['description','specifications']){
   if(fields[field]!==p[field]&&draft.richText)delete draft.richText['catalog.'+positions.get(p.key)+'.'+field];
  }
  Object.assign(p,fields);
  const meta=metadata.get(p.key);
  if(meta)meta.categoryId=categoryId||null;`);
  s=replace(s," const positions=new Map(draft.catalog"," const metadata=new Map(draft.shop.products.map(item=>[item.key,item]));\n const positions=new Map(draft.catalog");
  s=replace(s,'const rows=xml?readXml(raw):parseSheet(raw);',String.raw`const rows=xml?readXml(raw):parseSheet(raw);
    if(!xml)for(const row of rows)for(const i of [0,1,4,5]){
     if(/^'(?=\s*[=+@-]|[\t\r\n])/.test(row[i]))row[i]=row[i].slice(1);
    }`);
  s=replace(s,"if(!xml&&JSON.stringify(rows.shift())!==JSON.stringify(columns))","if(!xml&&!matchesHeader(rows.shift(),columns))");
  s=replace(s,'function readXml(raw){',String.raw`function matchesHeader(actual,expected){
 return Array.isArray(actual)&&(actual.length===expected.length||expected===columns&&actual.length===6)&&actual.every((v,i)=>v===expected[i]);
}
function readXml(raw){`);
  s=replace(s,'if(JSON.stringify(table[0])!==JSON.stringify(head))','if(!matchesHeader(table[0],head))');
  s=replace(s,'Şablondaki sütunları koruyun. Kod eşleşirse güncellenir, yeni kod eklenir. Dosyada olmayan ürünler silinmez.','Güncel şablonda kategori, açıklama ve özellikleri düzenleyin. WebKimliği sütununu koruyun. Yeni ürünler Paraşüt üzerinden gelir.');
  s=replace(s,"const url=new URL(data.publicUrl,location.origin);","const url=new URL('/',location.origin);");
  s=replace(s,"url.href+'#product/'+p.key","url.href+'urun/'+p.key");
  s=replace(s,"Kategori seçerek veya tüm ürünlere yüzdesel fiyat değişimi uygulayın.","Kategori, marka veya vitrin durumunu güncelleyin. Fiyatlar ana ürün kartından yönetilir.");
  s=replace(s,'<label>Fiyat değişimi (%)<input name="percent" type="number" min="-99" max="500" value="0" step=".01" required></label>','');
  s=replace(s,',rate=Number(form.elements.percent.value)','');
  s=replace(s,'!featured&&!rate','!featured');
  const rateStart=s.indexOf('     const next=Math.round(p.priceCents');
  const rateEnd=s.indexOf('     if(move||brand||featured)',rateStart);
  if(rateStart<0||rateEnd<=rateStart)throw Error('Unexpected bulk form');
  s=replace(s,s.slice(rateStart,rateEnd),'     const delta=[];\n');
  s=replace(s,'KOD__6.webp arasında dosya adları kullanın.', 'KOD__6.webp arasında dosya adları kullanın. Kodu boş veya ortak olan ürünlerde KOD yerine web- ve şablondaki WebKimliği değerini kullanın.');
  s=replace(s,'const byName=unique(targets,p=>p[kind]),seen=new Set(),jobs=[];',`const byName=unique(targets,p=>p[kind]),seen=new Set(),jobs=[];
 if(kind==='sku')for(const product of targets){
  if(!product.key)continue;
  const alias='web-'+normalize(product.key);
  byName.set(alias,byName.has(alias)&&byName.get(alias)!==product?null:product);
 }`);
  s=replace(s,'if(!row||seen.has(id+',`const identity=kind==='sku'&&row?.key?row.key:id;
  if(!row||seen.has(identity+`);
  s=replace(s,"seen.add(id+':'+slot)","seen.add(identity+':'+slot)");
  s=replace(s,"file.name+' → '+row[kind]+","file.name+' → '+(kind==='sku'?row.title:row[kind])+");
  return s;
}
function builder(s,replace){
  // Master cards cannot be inserted, deleted or renamed outside the inventory editor.
  return replace(s,' host.innerHTML=websiteFields(site,data.media,data.publishedVersion,key,selectedKey);',String.raw` host.innerHTML=websiteFields(site,data.media,data.publishedVersion,key,selectedKey);
 const insert=host.querySelector('[data-web-add="catalog"]');
 if(insert){
  if(!selectedKey)insert.previousElementSibling.textContent='Ürün ekleme ve kaldırma Paraşüt üzerinden yapılır. Ad, kod ve fiyat ana ürün kartından gelir.';
  if(!selectedKey)insert.remove();
 }
 for(const button of host.querySelectorAll('[data-web-remove="catalog"]'))button.remove();
 for(const field of host.querySelectorAll('[data-web-field^="catalog."][data-web-field$=".sku"],[data-web-field^="catalog."][data-web-field$=".priceCents"]'))field.readOnly=true;
 for(const field of host.querySelectorAll('[data-rich-field^="catalog."][data-rich-field$=".title"]')){
  field.querySelector('.web-rich-toolbar')?.remove();
  field.querySelector('[data-rich-input]')?.setAttribute('contenteditable','false');
 }`);
}
module.exports={batch,builder};
