import {api} from './api.js';
import {esc} from './ui.js';
import {openManagementScreen} from './management-screen.js';

const column=name=>String(name??'').trim().toLocaleLowerCase('tr').replace(/[\s_-]+/g,'');
const skuNames=['sku','stokkodu','ürünkodu','urunkodu'];
const quantityNames=['adet','sayılanadet','sayilanadet','stokadedi','quantity','stock'];

function countRow(sku,amount,index){
 if(typeof sku!=='string'&&!Number.isSafeInteger(sku))throw Error(index+'. satırda stok kodu geçersiz.');
 const value=String(amount??'').trim();
 if(!String(sku).trim()||!/^\d+$/.test(value)||Number(value)>100000000)throw Error(index+'. satırda stok kodu veya adet geçersiz.');
 return {sku:String(sku).trim(),quantity:Number(value)};
}

export async function parseCountFile(file){
 if(file.size>5*1024*1024)throw Error('Dosya en fazla 5 MB olabilir.');
 let rows=[];
 if(/\.xlsx$/i.test(file.name)){
  const {Workbook}=await import('./vendor/report-xlsx-070.js');
  const book=new Workbook();await book.xlsx.load(await file.arrayBuffer());
  const sheets=book.worksheets.filter(sheet=>sheet.actualRowCount>0);
  if(sheets.length!==1)throw Error('Sayım verilerini tek bir dolu çalışma sayfasında yükleyin.');
  const sheet=sheets[0],headers=sheet.getRow(1).values.map(column);
  const sku=headers.reduce((a,v,i)=>skuNames.includes(v)?a.concat(i):a,[]);
  const qty=headers.reduce((a,v,i)=>quantityNames.includes(v)?a.concat(i):a,[]);
  if(sku.length!==1||qty.length!==1)throw Error('İlk satırda Stok kodu ve Adet başlıkları olmalı.');
  if(sheet.rowCount>10001)throw Error('Bir dosyada en fazla 10.000 ürün olabilir.');
  sheet.eachRow((row,i)=>{if(i>1)rows.push(countRow(row.getCell(sku[0]).value,row.getCell(qty[0]).value,i));});
 }else if(/\.xml$/i.test(file.name)){
  const source=await file.text();
  if(/<!DOCTYPE|<!ENTITY/i.test(source))throw Error('XML dış kaynak tanımları desteklenmez.');
  const doc=new DOMParser().parseFromString(source,'application/xml');
  if(doc.querySelector('parsererror'))throw Error('XML biçimi geçersiz.');
  for(const parent of doc.getElementsByTagName('*')){
   const children=Array.from(parent.children);
   const skus=children.filter(el=>skuNames.includes(column(el.localName)));
   const amounts=children.filter(el=>quantityNames.includes(column(el.localName)));
   if(!skus.length&&!amounts.length)continue;
   if(skus.length!==1||amounts.length!==1)throw Error('Her XML ürününde tek bir SKU ve Adet alanı bulunmalı.');
   rows.push(countRow(skus[0].textContent,amounts[0].textContent,rows.length+1));
  }
 }else throw Error('Excel (.xlsx) veya XML dosyası seçin.');
 if(!rows.length||rows.length>10000)throw Error('Dosyada 1 ile 10.000 arasında ürün olmalı.');
 return rows;
}

export function openCountList({endpoint,current}){
 const dialog=openManagementScreen({},'Sayım Listesi',`
  <div class="count-workspace">
   <section class="count-import-panel" aria-label="Dosyadan sayım">
    <form data-import><label>Excel veya XML yükle<input type="file" accept=".xlsx,.xml" required></label><button class="btn">Önizle</button></form>
    <p class="form-help">Excel sütunları: Stok kodu ve Adet. XML alanları: SKU ve Adet.</p>
    <section data-preview></section>
   </section>
   <section class="count-products" aria-label="Sayım ürünleri">
    <header><h3>Ürünler</h3><p role="status">Liste yükleniyor…</p></header>
    <p class="form-help">Boş adet, ürünün henüz sayılmadığını gösterir.</p>
    <div class="inventory-table-wrap" data-list></div>
   </section>
  </div>`,{className:'count-list-screen'});
 const status=dialog.querySelector('[role=status]'),list=dialog.querySelector('[data-list]'),preview=dialog.querySelector('[data-preview]'),form=dialog.querySelector('form[data-import]');
 const active=()=>dialog.open&&current();
 const controller=new AbortController();dialog.addEventListener('close',()=>controller.abort(),{once:true});
 const options={signal:controller.signal},url=endpoint('/stock-count');
 let view,pending=[],busy=false;
 function draw(){
  pending=[];preview.replaceChildren();
  list.innerHTML='<table class="corporate-table"><thead><tr><th>Stok kodu</th><th>Ürün</th><th>Sayım adedi</th><th>İşlem</th></tr></thead><tbody>'+view.items.map(item=>'<tr data-card="'+esc(item.card)+'"><td>'+esc(item.sku)+'</td><td>'+esc(item.title)+'</td><td><input aria-label="Sayım adedi" type="number" min="0" max="100000000" step="1" value="'+(item.quantity??'')+'"></td><td><button class="btn" data-save>Kaydet</button> <button class="btn secondary" data-remove>Listeden sil</button></td></tr>').join('')+'</tbody></table>';
 }
 async function save(rows,action){
  if(busy||!active())return;
  busy=true;
  try{
   const result=await api(url,'PUT',{version:view.version,rows,action},options);
   if(active()){view=result;draw();status.textContent=action==='remove'?'Ürün sayım listesinden kaldırıldı.':rows.length+' ürünün sayım adedi kaydedildi.';}
  }catch(error){if(active())status.textContent=error.message;}finally{busy=false;}
 }
 list.onclick=e=>{
  const button=e.target.closest('button'),row=button?.closest('[data-card]');if(!row||busy)return;
  const item=view.items.find(v=>v.card===row.dataset.card);
  if(button.hasAttribute('data-remove')){
   if(window.confirm(item.sku+' sayım listesinden kaldırılsın mı?'))void save([{sku:item.sku,card:item.card}],'remove');
  }else{
   const input=row.querySelector('input');if(!input.value||!input.reportValidity())return;
   void save([{sku:item.sku,card:item.card,quantity:Number(input.value)}],'count');
  }
 };
 form.onchange=()=>{pending=[];preview.replaceChildren();};
 form.onsubmit=async e=>{
  e.preventDefault();if(!view||busy||!active())return;
  busy=true;pending=[];preview.replaceChildren();
  try{
   const rows=await parseCountFile(form.querySelector('input').files[0]);if(!active())return;
   const cards=new Map();for(const item of view.items){const items=cards.get(item.sku)??[];items.push(item);cards.set(item.sku,items);}
   const seen=new Set();const html=rows.map(({sku,quantity})=>{
    const items=cards.get(sku);if(items?.length!==1||seen.has(sku))throw Error(sku+' için ürün kodu eşleşmesi yok, belirsiz veya dosyada tekrarlı. Dosyayı düzeltip yeniden yükleyin.');
    seen.add(sku);const before=items[0].quantity;
    return '<tr><td>'+esc(sku)+'</td><td>'+(before??'—')+'</td><td>'+quantity+'</td><td>'+(before===null?'—':quantity-before)+'</td></tr>';
   }).join('');
   pending=rows;preview.innerHTML='<div class="inventory-table-wrap"><table class="corporate-table"><thead><tr><th>Stok kodu</th><th>Önceki sayım</th><th>Yeni adet</th><th>Fark</th></tr></thead><tbody>'+html+'</tbody></table></div><button class="btn primary">Sayıma işle</button>';
   preview.querySelector('button').onclick=()=>void save(pending,'count');status.textContent=rows.length+' ürün eşleşti.';
  }catch(error){if(active())status.textContent=error.message;}finally{busy=false;}
 };
 api(url,'GET',undefined,options).then(result=>{if(active()){view=result;draw();status.textContent=view.items.length+' ürün';}}).catch(error=>{if(active())status.textContent=error.message;});
}
