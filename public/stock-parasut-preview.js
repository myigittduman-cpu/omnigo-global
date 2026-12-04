import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {esc} from './ui.js';

const labels={matched:'Ürün eşleşti',card_missing:'Omnigo kartı bulunamadı',product_missing:'Paraşüt ürün kaydı bulunamadı',identity_mismatch:'SKU veya barkod eşleşmedi',tracking_disabled:'Paraşüt stok takibi kapalı'};

export async function mountStockParasutPreview(panel,item,{company,current,signal}){
 const endpoint=(path,parameters={})=>'/commerce/'+path+'?'+new URLSearchParams({company,...parameters});
 panel.innerHTML=loadingState('Paraşüt test bağlantısı kontrol ediliyor…',{compact:true});
 try{
  const {items}=await api(endpoint('connections'),'GET',undefined,{signal});
  if(!current())return;
  const provider=items.find(connection=>connection.provider==='parasut');
  const ready=provider?.authorized===true;
  const link=`<a class="btn secondary" href="/commerce-setup.html?${new URLSearchParams({company})}" target="_blank" rel="noopener">Paraşüt test bağlantısını aç</a>`;
  panel.innerHTML=`<section class="product-editor-section"><p>${esc(provider?.message||'Paraşüt test bağlantısı bulunamadı.')}</p>${link}
   ${ready?`<form data-parasut-stock-check class="inventory-toolbar" autocomplete="off">
    <label>Paraşüt ürün numarası<input name="productId" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="24" required></label>
    <label>Paraşüt depo numarası<input name="warehouseId" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="24" required></label>
    <button type="submit" class="btn primary">Test deposunu oku</button>
   </form><p data-parasut-result role="status"></p><button type="button" class="btn secondary" data-parasut-refresh hidden>Sonucu yenile</button>`:''}</section>`;
  if(!ready)return;
  const form=panel.querySelector('[data-parasut-stock-check]'),result=panel.querySelector('[data-parasut-result]'),refresh=panel.querySelector('[data-parasut-refresh]'),submit=form.querySelector('button[type=submit]');
  let key='',busy=false,attempt;
  const isPending=job=>['pending','retry','running'].includes(job.state);
  const show=job=>{
   key=job.key;const pending=isPending(job);
   submit.disabled=pending;refresh.hidden=!pending;
   const row=job.result?.items?.[0];
   if(row){result.textContent=(labels[row.state]||'Ürün eşleştirmesi tamamlandı')+(Number.isSafeInteger(row.quantity)?' · '+row.quantity.toLocaleString('tr-TR')+' adet':'');return;}
   result.textContent=job.error||(pending?'Test isteği sırada. Sonucu yenileyebilirsiniz.':'Test isteği tamamlandı.');
  };
  form.onsubmit=async event=>{
   event.preventDefault();if(busy||!current()||!form.reportValidity())return;
   busy=true;submit.disabled=true;
   try{
    const warehouseId=form.elements.warehouseId.value,productId=form.elements.productId.value;
    const selection=warehouseId+'/'+productId;
    if(attempt?.selection!==selection)attempt={selection,requestKey:Array.from(crypto.getRandomValues(new Uint8Array(32)),byte=>byte.toString(16).padStart(2,'0')).join('')};
    const job=await api(endpoint('parasut/stock-preview'),'POST',{requestKey:attempt.requestKey,warehouseId,products:[{productKey:item.key,productId}]},{signal});
    attempt=null;
    if(current())show(job);
   }catch(error){if(current()){submit.disabled=false;result.textContent=error.message;}}
   finally{busy=false;}
  };
  refresh.onclick=async()=>{
   if(busy||!current()||!key)return;busy=true;refresh.disabled=true;
   try{const job=await api(endpoint('jobs',{key}),'GET',undefined,{signal});if(current())show(job);}
   catch(error){if(current())result.textContent=error.message;}
   finally{busy=false;refresh.disabled=false;}
  };
 }catch(error){
  if(current()&&error.name!=='AbortError')panel.innerHTML=contentError(error.status===404?'Paraşüt test bağlantısı bu ortamda etkin değil.':error.message);
 }
}
