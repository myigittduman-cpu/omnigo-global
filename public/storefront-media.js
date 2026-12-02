import {api} from './api.js';
import {esc} from './ui.js';

export async function uploadStorefrontFile(file,company,{video=false}={}){
 const limit=video?2097152:5242880;if(file.size>limit)throw Error(video?'Pilot banner videosu en fazla 2 MB olabilir.':'Görsel en fazla 5 MB olabilir.');
 if(!(video?['video/mp4']:['image/png','image/jpeg','image/webp']).includes(file.type))throw Error(video?'MP4 video seçin.':'JPEG, PNG veya WebP seçin.');
 const bytes=new Uint8Array(await file.arrayBuffer());let binary='';for(let i=0;i<bytes.length;i+=16384)binary+=String.fromCharCode(...bytes.subarray(i,i+16384));
 return api('/storefront/media?company='+company,'POST',{bytes:btoa(binary),kind:video?'video':'image'});
}

export function bindStorefrontMedia(dialog,{data,company,current,signal,onChange,onError}){
 let images=structuredClone(data.site.images||{banner:null,logo:null,gallery:[]}),pending=0;
 const productImages=new Map(data.site.products.map(p=>[p.key,p.imageKey??null]));
 const urls={...data.media};
 const thumbnail=(key,label,remove)=>key&&urls[key]?`<div class="site-media-thumbnail"><img src="${esc(urls[key])}" alt="${esc(label)}"><button type="button" class="btn" data-site-image-clear="${esc(remove)}">Kaldır</button></div>`:'';
 const paint=()=>{
  for(const slot of ['banner','logo'])dialog.querySelector('[data-site-image-view="'+slot+'"]').innerHTML=thumbnail(images[slot],slot==='banner'?'Banner görseli':'Site logosu',slot);
  dialog.querySelector('[data-site-image-gallery]').innerHTML=images.gallery.map((key,index)=>thumbnail(key,'Tanıtım görseli '+(index+1),'gallery:'+key)).join('');
  dialog.querySelectorAll('[data-site-product-image]').forEach(host=>{const key=host.dataset.siteProductImage;host.innerHTML=thumbnail(productImages.get(key),'Site ürün görseli','product:'+key);});
 };
 const readFile=async file=>{
  if(file.size>5242880)throw Error('Görsel en fazla 5 MB olabilir.');
  if(!['image/png','image/jpeg','image/webp'].includes(file.type))throw Error('JPEG, PNG veya WebP seçin.');
  const bytes=new Uint8Array(await file.arrayBuffer());let binary='';for(let i=0;i<bytes.length;i+=16384)binary+=String.fromCharCode(...bytes.subarray(i,i+16384));return btoa(binary);
 };
 dialog.addEventListener('change',async event=>{
  const input=event.target,slot=input.dataset.siteImageUpload;if(!slot||!current())return;
  const file=input.files?.[0];if(!file)return;
  if(pending){input.value='';onError('Önce devam eden görsel yüklemesinin bitmesini bekleyin.');return;}
  if(slot==='gallery'&&images.gallery.length>=6){input.value='';onError('Tanıtım alanına en fazla 6 görsel ekleyebilirsiniz.');return;}
  pending++;input.disabled=true;onError('Görsel yükleniyor…');
  try{
   const bytes=await readFile(file);if(!current())return;
   const result=await api('/storefront/media?company='+company,'POST',{bytes});if(!current())return;
   urls[result.key]=result.url;
   if(slot==='gallery'){if(!images.gallery.includes(result.key))images.gallery.push(result.key);}
   else if(slot==='product')productImages.set(input.dataset.siteImageProduct,result.key);
   else images[slot]=result.key;
   paint();onChange();onError('Görsel önizlemeye eklendi. Kalıcı olması için taslağı kaydedin.');
  }catch(error){if(current())onError(error.message);}
  finally{pending--;if(input.isConnected){input.disabled=false;input.value='';}}
 },{signal});
 dialog.addEventListener('click',event=>{
  const button=event.target.closest('[data-site-image-clear]');if(!button||!current())return;
  if(pending){onError('Görsel yüklemesinin bitmesini bekleyin.');return;}
  const value=button.dataset.siteImageClear;
  if(value.startsWith('product:'))productImages.set(value.slice(8),null);
  else if(value.startsWith('gallery:'))images.gallery=images.gallery.filter(key=>key!==value.slice(8));
  else images[value]=null;
  paint();onChange();
 },{signal});
 paint();return {read:()=>structuredClone(images),product:key=>productImages.get(key)??null,urls,paint,isBusy:()=>pending>0,
  restore:value=>{images=structuredClone(value.images||{banner:null,logo:null,gallery:[]});productImages.clear();value.products.forEach(p=>productImages.set(p.key,p.imageKey??null));paint();}};
}
