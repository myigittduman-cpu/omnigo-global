import {bindDetailedPrices} from './detailed-product-prices.js';
import {bindProductDescriptionEditor} from './product-description-editor.js';
import {api,upload} from './api.js';
import {esc} from './ui.js';
import {displayMoneyAmount} from './money-value.js';
import {detailedChannelPrices,detailedPlatformOptions,detailedPlatformPreview} from './detailed-product-view.js';
import {productRequirements} from './detailed-product-requirements.js';
import {publicationChannelIds} from './new-product-publication.js';

export const detailedDetails={
 secondarySubtitle:'İkinci alt başlık',secondaryShippingPrice:'İkinci ürün kargo fiyatı (₺)',expiry:'Son kullanma tarihi',
 packageCount:'Kargo paket adedi',packageType:'Kargo paket tipi',rackNumber:'Raf numarası',hsCode:'GTİP'
};

export function bindDetailedProduct(form,{endpoint,alive,signal}){
 const file=form.querySelector('[data-detailed-images]'),gallery=form.querySelector('[data-detailed-gallery]');
 const status=form.querySelector('[data-source-status]'),result=form.querySelector('[data-source-result]');
 const focusDescription=bindProductDescriptionEditor(form);
 const imageLink=form.querySelector('[data-image-link]');
 const imageButton=form.querySelector('[data-add-image-link]');
 const importButton=form.querySelector('[data-source-preview]'),platforms=form.querySelector('[data-detailed-platforms]');
 const platformPreview=form.querySelector('[data-platform-preview]'),platformStatus=form.querySelector('[data-platform-status]');
 const prices=form.querySelector('[data-channel-prices]');
 const openRequirements=form.querySelector('[data-open-requirements]');
 let images=[],channels=[],loading=false;
 const pricing=bindDetailedPrices(form,{endpoint,alive,signal,channels:()=>channels});
 const selected=()=>[...new FormData(form).getAll('listingProvider')];
 const productField=name=>form.querySelector('#detailed-'+CSS.escape(name));
 const showTab=id=>form.querySelector('[data-manual-tab="'+id+'"]').click();
 openRequirements.onclick=()=>showTab('marketplaces');
 platformPreview.onclick=event=>{
  if(event.target.closest('[data-select-platforms]')){
   showTab('general');
   (platforms.querySelector('input')??productField('categoryId')).focus();
   return;
  }
  const name=event.target.closest('[data-correct-field]')?.dataset.correctField;
  if(!name)return;
  const field=productField(name);
  if(!field)return;
  showTab(field.closest('[data-manual-panel]').dataset.manualPanel);
  focusDescription(field);
  field.focus();
 };
 let previousPreview='';
 function showPlatforms(){
  const data=new FormData(form);
  const enabled=new Set(data.getAll('listingProvider'));
  const selectedChannels=channels.filter(channel=>enabled.has(channel.id));
  const plain=document.createElement('textarea');
  plain.innerHTML=String(data.get('description0')??'').replace(/<[^>]*>/g,'').replaceAll('<','&lt;');
  const check=productRequirements(Object.fromEntries(data),selectedChannels,images.length,plain.value.trim());
  const preview=detailedPlatformPreview(check);
  if(previousPreview===preview)return;
  previousPreview=preview;
  platformPreview.innerHTML=preview;
  openRequirements.hidden=!selectedChannels.length;
  const needed=new Set(check.rows.flatMap(row=>row.missing.map(issue=>issue.field)));
  const count=needed.size+check.common.length;
  openRequirements.innerHTML=count?'<span class="publication-missing">Eksikleri gör ('+count+')</span>':'Pazaryeri koşullarını gör';
  for(const mark of form.querySelectorAll('[data-publication-required]'))mark.remove();
  for(const name of needed){
   const label=productField(name)?.closest('.detailed-product-field')?.querySelector('label');
   if(label&&!label.querySelector('.listing-required-mark'))
    label.insertAdjacentHTML('beforeend','<span class="listing-required-mark" data-publication-required> * Yayın için gerekli</span>');
  }
 }
 const paint=()=>{
  gallery.innerHTML=images.map((image,index)=>'<li class="detailed-gallery-item">'+
   (image.bitmap?'<canvas width="120" height="96" aria-hidden="true"></canvas>':'')+
   '<span>'+esc(index===0?'Kapak · '+image.name:image.name)+'</span><div class="product-editor-actions">'+
   '<button type="button" class="btn" data-move="-1" data-index="'+index+'" aria-label="Görseli öne taşı" '+(index===0?'disabled':'')+'>↑</button>'+
   '<button type="button" class="btn" data-move="1" data-index="'+index+'" aria-label="Görseli arkaya taşı" '+(index===images.length-1?'disabled':'')+'>↓</button>'+
   '<button type="button" class="btn" data-remove="'+index+'">Kaldır</button></div></li>').join('');
  for(const [index,image] of images.entries()){
   if(!image.bitmap)continue;
   const canvas=gallery.children[index].querySelector('canvas');
   const ratio=Math.min(canvas.width/image.bitmap.width,canvas.height/image.bitmap.height,1);
   const width=image.bitmap.width*ratio,height=image.bitmap.height*ratio;
   canvas.getContext('2d').drawImage(image.bitmap,(canvas.width-width)/2,(canvas.height-height)/2,width,height);
  }
  file.setCustomValidity(images.length?'':'En az bir ürün görseli ekleyin.');
  showPlatforms();
 };
 const discard=image=>image?.bitmap?.close();
 signal.addEventListener('abort',()=>images.forEach(discard),{once:true});
 file.onchange=async()=>{
  const candidates=[...file.files];
  if(images.length+candidates.length>12||candidates.some(entry=>entry.size>5242880||!['image/png','image/jpeg','image/webp'].includes(entry.type))){
   form.querySelector('[role=alert]').textContent='En fazla 12 adet, 5 MB altı PNG, JPEG veya WebP görsel ekleyin.';
   file.value='';
   return;
  }
  form.querySelector('[role=alert]').textContent='';
  file.value='';
  file.disabled=true;
  try{
   for(const entry of candidates){
    const bitmap=await createImageBitmap(entry);
    if(!alive()){bitmap.close();return;}
    if(bitmap.width>4096||bitmap.height>4096||bitmap.width*bitmap.height>16000000){
     bitmap.close();throw new Error('Görsel en fazla 4096 × 4096 piksel ve 16 megapiksel olmalı.');
    }
    images.push({name:entry.name,file:entry,bitmap,id:crypto.randomUUID()});
   }
  }catch(failure){if(alive())form.querySelector('[role=alert]').textContent=failure.message;}
  finally{file.disabled=false;if(alive())paint();}
 };
 imageButton.onclick=()=>{
  const url=imageLink.value.trim();
  if(!/^https:\/\/[^\s]+$/.test(url)||!imageLink.reportValidity()||images.length>=12){
   form.querySelector('[role=alert]').textContent='En fazla 12 görsel eklenebilir. HTTPS görsel adresini kontrol edin.';
   return;
  }
  if(images.some(image=>image.url===url))return;
  images.push({name:'Bağlantıdan görsel',url,id:crypto.randomUUID()});
  imageLink.value='';paint();
 };
 gallery.onclick=event=>{
  const button=event.target.closest('button');
  if(button?.hasAttribute('data-remove')){
   const index=Number(button.dataset.remove),[removed]=images.splice(index,1);
   discard(removed);paint();file.focus();
  }else if(button?.hasAttribute('data-move')){
   const from=Number(button.dataset.index),to=from+Number(button.dataset.move);
   [images[to],images[from]]=[images[from],images[to]];
   paint();gallery.children[to]?.querySelector('button:not(:disabled)')?.focus();
  }
 };
 paint();
 form.addEventListener('input',showPlatforms,{signal});
 form.addEventListener('change',showPlatforms,{signal});
 importButton.onclick=async()=>{
  if(loading||!alive())return;
  const input=form.elements.sourceUrl;
  if(!input.value.trim()||!input.reportValidity()){status.textContent='Ürünün HTTPS bağlantısını girin.';return;}
  result.replaceChildren();status.textContent='Ürün bilgileri okunuyor…';loading=true;importButton.disabled=true;
  try{
   const data=await api(endpoint('/product-source'),'POST',{action:'preview',url:input.value.trim()},{signal});
   if(!alive())return;
   status.textContent=data.values.title+' · '+data.images.length+' görsel bulundu.';
   const apply=document.createElement('button');
   apply.type='button';apply.className='btn';apply.textContent='Boş alanları doldur ve görselleri ekle';
   apply.onclick=()=>{
    for(const [key,value] of Object.entries(data.values)){
     const field=form.elements.namedItem(key);
     if(field&&!field.value&&value){field.value=value;field.dispatchEvent(new Event('input',{bubbles:true}));}
    }
    if(data.priceCents!==null&&form.elements.currency.value==='TRY'&&!form.elements.salePrice.value)form.elements.salePrice.value=displayMoneyAmount(data.priceCents);
    const current=new Set(images.map(image=>image.url));
    for(const url of data.images.filter(url=>!current.has(url)).slice(0,12-images.length))
     images.push({name:'Kaynak görsel',url,id:crypto.randomUUID()});
    paint();pricing.preview();
    status.textContent='Boş alanlar dolduruldu. Ürün kodunu, kategoriyi, stok adedini ve eksik alanları kontrol edin.';
    apply.remove();
   };
   if(data.sourceSku){
    const label=document.createElement('label'),use=document.createElement('input');
    use.type='checkbox';label.append(use,' Kaynak ürün kodunu kullan · '+data.sourceSku);
    apply.addEventListener('click',()=>{if(use.checked&&!form.elements.sku.value){form.elements.sku.value=data.sourceSku;showPlatforms();}},{once:true});
    apply.addEventListener('click',()=>label.remove(),{once:true});
    result.append(label);
   }
   result.append(apply);
  }catch(failure){if(alive())status.textContent=failure.message;}
  finally{loading=false;importButton.disabled=false;}
 };
 return {
  blocked:()=>loading||file.disabled,
  focusDescription,
  channels(items){
   channels=items.filter(channel=>channel.direct||publicationChannelIds.has(channel.id));
   platforms.innerHTML=detailedPlatformOptions(channels);
   prices.innerHTML=detailedChannelPrices(channels);
   platformStatus.textContent=channels.length?'':'Ürün açma bağlantısı olan pazaryeri bulunamadı.';
   showPlatforms();pricing.preview();
  },
  invalid(field){
   return field===file&&!images.length;
  },
  publication(){
   return {active:form.elements.status.value==='active',productType:form.elements.productType.value,
    quantity:Number(form.elements.amount.value),vatRate:Number(form.elements.vat.value),providers:selected(),...pricing.values()};
  },
  async saveContent(key,purchasePriceCents,requestId){
   const link=suffix=>endpoint(suffix)+(endpoint(suffix).includes('?')?'&':'?')+'productKey='+encodeURIComponent(key);
   if(purchasePriceCents!=null)
    await api(endpoint('/purchase-price'),'POST',{productKey:key,version:0,requestId,amountCents:purchasePriceCents},{signal});
   let {version}=await api(link('/product-content'),'GET',undefined,{signal});
   for(const image of images){
    if(image.saved)continue;
    if(image.file){
     const data=new FormData();
     data.set('version',String(version));data.set('image',image.file);data.set('uploadId',image.id);
     ({version}=await upload(link('/product-content'),data,{signal}));
    }else{
     ({version}=await api(link('/product-source'),'POST',{action:'image',version,url:image.url,uploadId:image.id},{signal}));
    }
    image.saved=true;
   }
  }
 };
}
