import {bindProductDescriptionEditor} from './product-description-editor.js';
import {api,upload} from './api.js';
import {esc} from './ui.js';
import {parseMoneyAmount,displayMoneyAmount} from './money-value.js';
import {detailedChannelPrices,detailedPlatformOptions} from './detailed-product-view.js';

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
 let images=[],channels=[],loading=false;
 const selected=()=>[...new FormData(form).getAll('listingProvider')];
 function showPlatforms(){
  const enabled=new Set(selected());
  platformPreview.innerHTML=channels.filter(channel=>enabled.has(channel.id)).map(channel=>'<p>'+esc(channel.label)+'</p>').join('');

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
 platforms.onchange=showPlatforms;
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
    if(data.priceCents!==null&&!form.elements.salePrice.value)form.elements.salePrice.value=displayMoneyAmount(data.priceCents);
    const current=new Set(images.map(image=>image.url));
    for(const url of data.images.filter(url=>!current.has(url)).slice(0,12-images.length))
     images.push({name:'Kaynak görsel',url,id:crypto.randomUUID()});
    paint();
    status.textContent='Boş alanlar dolduruldu. Ürün kodunu, kategoriyi, stok adedini ve eksik alanları kontrol edin.';
    apply.remove();
   };
   if(data.sourceSku){
    const label=document.createElement('label'),use=document.createElement('input');
    use.type='checkbox';label.append(use,' Kaynak ürün kodunu kullan · '+data.sourceSku);
    apply.addEventListener('click',()=>{if(use.checked&&!form.elements.sku.value)form.elements.sku.value=data.sourceSku;},{once:true});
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
   channels=items;
   platforms.innerHTML=detailedPlatformOptions(channels);
   prices.innerHTML=detailedChannelPrices(channels);
   platformStatus.textContent=channels.length?'':'Ürün açma bağlantısı olan pazaryeri bulunamadı.';
   showPlatforms();
  },
  invalid(field){
   return field===file&&!images.length;
  },
  publication(){
   const money=name=>parseMoneyAmount(form.elements.namedItem(name).value,{optional:true});
   const common=money('salePrice');
   const providers=selected();
   return {active:form.elements.status.value==='active',productType:form.elements.productType.value,
    quantity:Number(form.elements.amount.value),vatRate:Number(form.elements.vat.value),purchaseCents:money('purchasePrice'),
    criticalPriceCents:money('criticalPrice'),providers,
    prices:Object.fromEntries(channels.map(({id})=>[id,money('price-'+id)??common]))};
  },
  async saveContent(key,profile,requestId){
   const link=suffix=>endpoint(suffix)+(endpoint(suffix).includes('?')?'&':'?')+'productKey='+encodeURIComponent(key);
   if(profile.purchaseCents!==null)
    await api(endpoint('/purchase-price'),'POST',{productKey:key,version:0,requestId,amountCents:profile.purchaseCents},{signal});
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
