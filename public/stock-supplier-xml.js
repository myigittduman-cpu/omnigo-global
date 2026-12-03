import {api} from './api.js';
import {esc,openDialog} from './ui.js';
import {loadingState} from './content-state.js';

const labels={matched:'Eşleşti',sku_missing:'Stok kodu boş',duplicate_sku:'Dosyada tekrar eden stok kodu',card_missing:'Stok kartı bulunamadı',card_removed:'Stok kartı kaldırılmış',barcode_conflict:'Barkod kontrolü gerekli'};

export async function readSupplierXml(file,mapping){
 if(file.size>1048576)throw new Error('XML dosyası en fazla 1 MB olabilir.');
 const source=await file.text();
 if(/<!DOCTYPE|<!ENTITY/i.test(source))throw new Error('XML belge türü ve dış kaynak tanımları desteklenmez.');
 const document=new DOMParser().parseFromString(source,'application/xml');
 if(document.querySelector('parsererror'))throw new Error('XML biçimi geçersiz.');
 const field=(row,name)=>name?[...row.children].find(el=>el.localName===name)?.textContent.trim()||'':'';
 const elements=Array.from(document.getElementsByTagNameNS('*',mapping.record));
 if(!elements.length)throw new Error('Girdiğiniz ürün etiketi dosyada bulunamadı.');
 if(!elements.some(row=>[...row.children].some(el=>el.localName===mapping.sku)))throw new Error('Stok kodu etiketi ürün satırlarında bulunamadı.');
 return {total:elements.length,items:elements.slice(0,50).map(row=>({
  sku:field(row,mapping.sku),barcode:field(row,mapping.barcode),quantity:field(row,mapping.quantity),price:field(row,mapping.price)
 }))};
}

export function openSupplierXmlPreview({endpoint,current}){
 const dialog=openDialog('Tedarikçi XML önizlemesi',`<form class="stock-xml-fields" data-supplier-xml>
  <label>XML dosyası<input type="file" name="file" accept=".xml,application/xml,text/xml" required></label>
  <label>Ürün etiketi<input name="record" value="Product" maxlength="60" required></label>
  <label>Stok kodu etiketi<input name="sku" value="SKU" maxlength="60" required></label>
  <label>Barkod etiketi<input name="barcode" value="Barcode" maxlength="60"></label>
  <label>Stok etiketi<input name="quantity" value="Stock" maxlength="60"></label>
  <label>Fiyat etiketi<input name="price" value="Price" maxlength="60"></label>
  <button type="submit" class="btn primary">Eşleşmeleri kontrol et</button><p class="form-error" role="alert"></p>
 </form><section data-supplier-xml-result></section>`,{className:'inventory-dialog'});
 const form=dialog.querySelector('[data-supplier-xml]'),output=dialog.querySelector('[data-supplier-xml-result]'),error=form.querySelector('.form-error');
 const controller=new AbortController();
 dialog.addEventListener('close',()=>controller.abort(),{once:true});
 const active=()=>dialog.open&&form.isConnected&&current()&&!controller.signal.aborted;
 let busy=false;
 form.onsubmit=async event=>{
  event.preventDefault();if(!active()||busy||!form.reportValidity())return;
  const mapping=Object.fromEntries([...new FormData(form)].filter(([name])=>name!=='file').map(([name,value])=>[name,value.trim()]));
  const file=form.elements.file.files[0];
  busy=true;for(const element of form.elements)element.disabled=true;
  error.textContent='';output.innerHTML=loadingState('XML satırları karşılaştırılıyor…',{compact:true});
  try{
   const {items,total}=await readSupplierXml(file,mapping);
   if(!active())return;
   const {items:matches}=await api(endpoint('/supplier-xml-preview'),'POST',{items:items.map(({sku,barcode})=>({sku,barcode}))},{signal:controller.signal});
   if(!active())return;
   output.innerHTML=`<p role="status">${total>50?'İlk 50 satır kontrol edildi. Toplam satır: '+total:total+' satır kontrol edildi.'}</p>
    <div class="inventory-table-wrap" tabindex="0" aria-label="Tedarikçi XML karşılaştırması"><table class="corporate-table">
    <thead><tr><th scope="col">Stok kodu</th><th scope="col">Barkod</th><th scope="col">XML stok</th><th scope="col">XML fiyat</th><th scope="col">Omnigo kartı</th><th scope="col">Eşleşme</th></tr></thead>
    <tbody>${items.map((item,index)=>`<tr><th scope="row">${esc(item.sku||'—')}</th><td>${esc(item.barcode||'—')}</td><td>${esc(item.quantity||'—')}</td><td>${esc(item.price||'—')}</td><td>${esc(matches[index]?.title||'—')}</td><td>${esc(labels[matches[index]?.state]||'Kontrol edilemedi')}</td></tr>`).join('')}</tbody>
    </table></div>`;
  }catch(failure){if(active()){output.replaceChildren();error.textContent=failure.message;}}
  finally{busy=false;for(const element of form.elements)element.disabled=false;}
 };
}
