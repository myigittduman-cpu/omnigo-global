import {api} from './api.js';
import {esc} from './ui.js';

export const publicationChannelIds=new Set(['hepsiburada','n11','idefix','pttavm','pazarama','koctas','trendyol']);


export function mountListingGalleryPicker(trigger,{company,item,imageField,channel,current,signal}){
 trigger.onclick=async()=>{
  if(!current()||trigger.disabled)return;
  const section=trigger.closest('form, section');
  const status=section.querySelector('[role=status]');
  trigger.disabled=true;
  try{
   const content=await api('/inventory/product-content?'+new URLSearchParams({company,productKey:item.key}),'GET',undefined,{signal});
   if(!current())return;
   if(!content.images.length){status.textContent='Önce Görseller ve Açıklamalar bölümüne görsel yükleyin.';return;}
   const isSingle=channel.direct;
   const cap=isSingle?1:channel.id==='n11'?10:8;
   const existing=new Set(imageField.value.split(/\r?\n/).map(value=>value.trim().replace(/^gallery:/,'')));
   const dialog=document.createElement('dialog');
   dialog.className='action-confirm-dialog new-product-publication-dialog';
   dialog.setAttribute('aria-label','İlan görsellerini seç');
   dialog.innerHTML=`<header><h2>${esc(channel.label)} görselleri</h2><button type="button" class="btn" data-close>Vazgeç</button></header>
    <p>${isSingle?'Ana ürün görselini seçin.':'En fazla '+cap+' görsel seçin. Gönderimde galeri sırası kullanılır.'}</p>
    <div class="new-product-gallery">${content.images.map((image,index)=>`<label><img src="${esc(image.url)}" alt="Ürün görseli ${index+1}">
     <span><input type="${isSingle?'radio':'checkbox'}" name="galleryChoice" value="${esc(image.id)}" ${existing.has(image.id)?'checked':''}> ${index+1}. görsel</span></label>`).join('')}</div>
    <p class="form-error" role="alert"></p><button type="button" class="btn primary" data-use>Seçimi kullan</button>`;
   const close=()=>{if(dialog.open)dialog.close();};
   dialog.querySelector('[data-close]').onclick=close;
   dialog.querySelector('[data-use]').onclick=()=>{
    const selected=[...dialog.querySelectorAll('input:checked')].map(input=>'gallery:'+input.value);
    if(!selected.length||selected.length>cap){dialog.querySelector('[role=alert]').textContent='Görsel adedini kontrol edin.';return;}
    imageField.value=selected.join('\n');
    imageField.dispatchEvent(new Event('input',{bubbles:true}));
    status.textContent=selected.length+' galeri görseli seçildi. İlan taslağını kaydedin.';
    close();
   };
   signal.addEventListener('abort',close,{once:true});
   dialog.addEventListener('close',()=>{
    signal.removeEventListener('abort',close);dialog.remove();if(current())trigger.focus();
   },{once:true});
   document.body.append(dialog);dialog.showModal();
  }catch(failure){if(current())status.textContent=failure.message;}
  finally{if(current())trigger.disabled=false;}
 };
}
