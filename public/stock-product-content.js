import {api,upload} from './api.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';
import {contentError,loadingState} from './content-state.js';
import {esc} from './ui.js';
import {bindProductDescriptionEditor,productDescriptionEditor} from './product-description-editor.js';
import {downloadStockContent,readStockContentXml} from './stock-content-xml.js';

const maxImages=12;
const labels=['Ana açıklama',...Array.from({length:5},(_,i)=>'Ek açıklama '+(i+1))];

export async function mountStockProductContent(panel,item,{company,current,signal,continueListing=null,onChanged=()=>{}}){
 const endpoint='/inventory/product-content?'+new URLSearchParams({company,productKey:item.key});
 panel.innerHTML=loadingState('Ürün içeriği yükleniyor…',{compact:true});
 try{
  let data=await api(endpoint,'GET',undefined,{signal});
  if(!current())return;
  let images=[...data.images],busy=false;
  const detailed=Boolean(data.publication)&&!item.removed;
  panel.addEventListener('stock-content-version',event=>{data.version=Math.max(data.version,event.detail);},{signal});
  panel.innerHTML=`<div class="stock-content-layout">
   <section aria-labelledby="product-gallery-heading"><h4 id="product-gallery-heading">Görseller</h4>
    ${item.imageUrl?`<p>Mevcut kapak görseli</p><div class="inventory-image-preview"><img src="${esc(item.imageUrl)}" alt="${esc(item.title)}"></div>`:''}
    <ol class="stock-content-gallery" data-content-gallery></ol>
    ${item.removed?'':`<label>Galeriye görsel yükle<input type="file" data-gallery-upload accept="image/png,image/jpeg,image/webp"></label>`}
   </section>
   <form class="form-grid" data-stock-product-form aria-labelledby="product-description-heading">
    <h4 class="full-width" id="product-description-heading">Ürün açıklamaları</h4>
    ${detailed?productDescriptionEditor(labels,{values:data.descriptions,required:false}):labels.map((label,index)=>`<label class="full-width">${label}<textarea name="description${index}" maxlength="8000" rows="${index===0?5:2}" ${item.removed?'readonly':''}>${esc(data.descriptions[index])}</textarea></label>`).join('')}
    <textarea name="galleryOrder" hidden>${esc(images.map(image=>image.id).join(','))}</textarea>
    ${item.removed?'':`<div class="stock-cards-sections full-width">
     <label>Ürün XML dosyası<input type="file" data-content-xml accept=".xml,application/xml,text/xml"></label>
     <button type="button" class="btn secondary" data-content-export>XML indir</button>
     <button type="submit" class="btn primary">İçeriği kaydet</button>
    </div>`}
    <p class="form-error full-width" role="alert"></p><p role="status" data-content-result></p>
   </form></div>
   ${continueListing?'<div class="product-editor-actions"><button type="button" class="btn primary" data-continue-listing>Pazaryeri ilanlarına devam et</button></div>':''}`;
  const form=panel.querySelector('form'),gallery=panel.querySelector('[data-content-gallery]');
  const error=form.querySelector('.form-error'),result=form.querySelector('[data-content-result]');
  const fields=labels.map((_,i)=>form.elements.namedItem('description'+i));
  if(detailed)bindProductDescriptionEditor(form);
  function setDescriptions(descriptions){
   fields.forEach((field,index)=>{field.value=descriptions[index];});
   if(detailed)fields[0].dispatchEvent(new Event('input',{bubbles:true}));
  }
  const order=form.elements.namedItem('galleryOrder'),file=panel.querySelector('[data-gallery-upload]');
  const paint=()=>{
   order.value=images.map(image=>image.id).join(',');
   gallery.innerHTML=images.map((image,index)=>`<li><img src="${esc(image.url)}" alt="${esc(item.title)} – ${index+1}">
    ${item.removed?'':`<div class="stock-cards-sections"><button type="button" class="btn secondary" data-gallery-move="-1" data-index="${index}" aria-label="${index+1}. görseli yukarı taşı" ${index?'':'disabled'}>↑</button>
    <button type="button" class="btn secondary" data-gallery-move="1" data-index="${index}" aria-label="${index+1}. görseli aşağı taşı" ${index+1===images.length?'disabled':''}>↓</button>
    <button type="button" class="btn secondary" data-gallery-remove="${index}">Kaldır</button></div>`}</li>`).join('');
   if(file)file.disabled=busy||images.length>=maxImages;
  };
  panel.addEventListener('stock-gallery-appended',event=>{
   const existing=new Set(data.images.map(image=>image.id));
   const cleanOrder=order.value===data.images.map(image=>image.id).join(',');
   images.push(...event.detail.filter(image=>!existing.has(image.id)));
   data.images=event.detail;
   paint();
   if(cleanOrder)acceptDialogFieldDefaults(form,['galleryOrder']);
  },{signal});
  const lock=value=>{
   busy=value;
   panel.querySelectorAll('button').forEach(button=>{if(button.dataset.enabledBeforeBusy!==undefined){button.disabled=false;delete button.dataset.enabledBeforeBusy;}if(value&&!button.disabled){button.disabled=true;button.dataset.enabledBeforeBusy='';}});
   for(const field of fields)field.disabled=value;
   if(file)file.disabled=value||images.length>=maxImages;
  };
  paint();
  const next=panel.querySelector('[data-continue-listing]');
  if(next)next.onclick=()=>{if(!busy&&current())continueListing();};
  if(item.removed)return;
  gallery.onclick=event=>{
   const button=event.target.closest('button');if(!button||busy||!current())return;
   if(button.dataset.galleryMove){
    const index=Number(button.dataset.index),next=index+Number(button.dataset.galleryMove);
    if(!images[next])return;
    [images[index],images[next]]=[images[next],images[index]];
    paint();gallery.querySelector(`[data-gallery-move="${button.dataset.galleryMove}"][data-index="${next}"]:not(:disabled)`)?.focus();
   }else if(button.hasAttribute('data-gallery-remove')){images.splice(Number(button.dataset.galleryRemove),1);paint();}
  };
  file.onchange=async()=>{
   const image=file.files[0];if(!image||busy||!current())return;
   if(order.value!==data.images.map(image=>image.id).join(',')){error.textContent='Yeni görsel yüklemeden önce galeri sırasını kaydedin.';file.value='';return;}
   const body=new FormData();body.set('image',image);body.set('version',String(data.version));
   lock(true);error.textContent='';
   try{
    const saved=await upload(endpoint,body,{signal});
    if(current()){data=saved;images=[...data.images];onChanged(data.version);paint();acceptDialogFieldDefaults(form,['galleryOrder']);result.textContent='Görsel galeriye eklendi.';}
   }catch(failure){if(current())error.textContent=failure.message;}
   finally{file.value='';lock(false);paint();}
  };
  form.onsubmit=async event=>{
   event.preventDefault();if(busy||!current())return false;
   const descriptions=fields.map(field=>field.value);
   lock(true);error.textContent='';
   try{
    data=await api(endpoint,'PUT',{version:data.version,descriptions,images:images.map(image=>image.id)});
    if(current()){images=[...data.images];setDescriptions(data.descriptions);onChanged(data.version);result.textContent='Ürün içeriği kaydedildi.';}
    return true;
   }catch(failure){if(current())error.textContent=failure.message;return false;}
   finally{lock(false);paint();}
  };
  form.querySelector('[data-content-export]').onclick=()=>downloadStockContent(item.sku,fields.map(field=>field.value));
  const xml=form.querySelector('[data-content-xml]');
  xml.onchange=async()=>{
   const selected=xml.files[0];if(!selected||busy||!current())return;
   const before=JSON.stringify(fields.map(field=>field.value));error.textContent='';
   try{
    const descriptions=await readStockContentXml(selected,item.sku);
    if(!current())return;
    if(JSON.stringify(fields.map(field=>field.value))!==before)return;
    setDescriptions(descriptions);
    result.textContent='XML açıklamaları forma alındı. Uygulamak için kaydedin.';
   }catch(failure){if(current())error.textContent=failure.message;}
   finally{xml.value='';}
  };
 }catch(error){if(current()&&error.name!=='AbortError')panel.innerHTML=contentError(error.message);}
}
