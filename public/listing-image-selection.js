import {esc,icon} from './ui.js';

// The original textarea remains the draft field, including in FormData and unsaved-change detection.
export function listingImageField(name,images,{required=false,maxLength=24600}={}){
 return '<section class="listing-image-selection product-field-wide">'+
  '<label>Ürün görselleri *<textarea hidden name="'+esc(name)+'" aria-required="true" maxlength="'+maxLength+'"'+(required?' required':'')+'>'+esc(images.join('\n'))+'</textarea></label>'+
  '<div class="listing-image-tools"><button type="button" class="btn" data-gallery-pick>Galeriden seç</button></div></section>';
}

export function imageLines(field){
 return field.value.split(/\r?\n/).map(line=>line.trim()).filter(Boolean);
}
export function updateImages(field,images){
 field.value=images.join('\n');
 field.dispatchEvent(new Event('input',{bubbles:true}));
}
export function mergeGallerySelection(previous,selected){
 const keep=previous.filter(value=>!value.startsWith('gallery:')||selected.includes(value));
 return [...new Set([...keep,...selected])];
}

// Signed query parameters and private gallery ids are not useful display names.
export function imageDescription(value,{company,key,names,gallery=[]}={}){
 const id=/^gallery:([0-9a-f]{48})$/.exec(value)?.[1];
 if(id){
  const index=gallery.indexOf(id);
  return {
   name:names?.get(id)||(index<0?'Galeri görseli':'Galeri görseli '+(index+1)),
   preview:'/api/inventory/gallery-image?'+new URLSearchParams({company,productKey:key,image:id})
  };
 }
 try{
  const url=new URL(value);
  if(!['https:','http:'].includes(url.protocol)||url.username||url.password)throw new Error();
  const file=url.pathname.split('/').at(-1);
  let name=file||url.hostname;
  try{name=decodeURIComponent(name);}catch{/* Retain an encoded filename. */}
  // Mirror the portal's image CSP. Never make requests to arbitrary user-supplied hosts.
  return {name,preview:['https://img.pzrmcdn.com','https://koctas.mirakl.net'].includes(url.origin)?value:null};
 }catch{return {name:'Bağlantıyı kontrol edin',preview:null};}
}

function button(text,action,label=''){
 const control=document.createElement('button');
 control.type='button';control.className='btn';control.textContent=text;
 if(label)control.setAttribute('aria-label',label);
 control.onclick=action;
 return control;
}

export function mountImageSelection(field,{company,key,cap,names,gallery,current,signal,linksOnly=false}){
 const group=field.closest('.listing-image-selection');
 const tools=group.querySelector('.listing-image-tools');
 const label=field.closest('label');
 const status=document.createElement('p'),count=document.createElement('small'),list=document.createElement('ol');
 status.className='form-help';status.setAttribute('role','status');
 list.className='listing-image-tiles';
 count.className='form-help';
 label.after(count);
 const link=document.createElement('div'),input=document.createElement('input');
 link.className='listing-image-link';link.hidden=true;
 input.type='text';input.inputMode='url';input.autocomplete='off';input.maxLength=2048;
 input.placeholder='https://';input.setAttribute('aria-label','Görsel bağlantısı');
 const editable=()=>current()&&!signal.aborted&&!field.matches(':disabled')&&!group.closest('[inert]');
 const toggle=button('Bağlantı ekle',()=>{
  if(!editable())return;
  link.hidden=!link.hidden;
  toggle.setAttribute('aria-expanded',String(!link.hidden));
  if(!link.hidden)input.focus();
 });
 toggle.setAttribute('aria-expanded','false');
 const add=()=>{
  if(!editable())return;
  const raw=input.value.trim(),values=imageLines(field);
  let valid=false;
  try{
   const url=new URL(raw);
   valid=(linksOnly?/^https?:\/\/[^\s]+$/:/^https:\/\/[^\s]+$/).test(raw)&&!url.username&&!url.password;
  }catch{/* The feedback is shared with unsupported link types. */}
  if(!valid){status.textContent='Geçerli bir '+(linksOnly?'HTTP veya HTTPS':'HTTPS')+' görsel bağlantısı girin.';input.focus();return;}
  if(values.includes(raw)){status.textContent='Bu görsel zaten seçili.';return;}
  if((cap&&values.length>=cap)||[...values,raw].join('\n').length>field.maxLength){
   status.textContent='Görsel sınırına ulaşıldı. Önce bir görsel kaldırın.';return;
  }
  updateImages(field,[...values,raw]);
  input.value='';link.hidden=true;toggle.setAttribute('aria-expanded','false');
  toggle.focus({preventScroll:true});
 };
 input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();add();}},{signal});
 tools.append(toggle);
 link.append(input,button('Ekle',add));
 group.append(link,status,list);
 function render(){
  const values=imageLines(field);
  count.textContent=linksOnly?'':values.length+' / '+cap+' görsel · İlk görsel kapaktır. JPEG, PNG veya WebP, dosya başına en fazla 5 MB.';
  count.hidden=linksOnly;
  list.replaceChildren();
  status.textContent='';
  list.hidden=!values.length;
  if(!field.closest('.product-channel-draft')?.open)return;
  values.forEach((value,index)=>{
   const tile=document.createElement('li'),name=document.createElement('bdi'),caption=document.createElement('small');
   const photo=imageDescription(value,{company,key,names,gallery});
   caption.textContent=!index&&!linksOnly?'Kapak':(index+1)+'. görsel';
   name.textContent=photo.name;name.dir='auto';name.title=photo.name;
   const preview=document.createElement('div');
   preview.className='listing-image-preview';
   const fallback=()=>{preview.innerHTML=icon('inventory');};
   if(photo.preview){
    const image=document.createElement('img');
    image.alt='';image.loading='lazy';image.referrerPolicy='no-referrer';image.onerror=fallback;
    image.src=photo.preview;preview.append(image);
   }else fallback();
   const controls=document.createElement('div');
   controls.className='listing-image-tools';
   function move(to){
    if(!editable()||values.join('\n')!==imageLines(field).join('\n'))return;
    const [entry]=values.splice(index,1);
    if(to!==null)values.splice(to,0,entry);
    updateImages(field,values);
    const next=list.children[to??Math.min(index,values.length-1)]?.querySelector('button')??tools.querySelector('button');
    next?.focus({preventScroll:true});
   }
   const action=(text,to,description=text)=>button(text,()=>move(to),(index+1)+'. görsel · '+description);
   if(index&&!linksOnly)controls.append(action('Kapak yap',0));
   if(index)controls.append(action('↑',index-1,'Öne taşı'));
   if(index+1<values.length)controls.append(action('↓',index+1,'Arkaya taşı'));
   controls.append(action('Kaldır',null));
   tile.append(preview,caption,name,controls);list.append(tile);
  });
 }
 field.addEventListener('input',render,{signal});
 field.addEventListener('invalid',event=>{
  event.preventDefault();
  status.textContent=field.value?'Görsel bağlantısını kontrol edin.':'En az bir ürün görseli seçin.';
  tools.querySelector('button')?.focus();
 },{signal});
 const details=field.closest('.product-channel-draft');
 details?.addEventListener('toggle',()=>{if(details.open)render();},{signal});
 render();
}

// Auxiliary seller fields only accept public URLs. Never send a gallery id into one of them.
export function bindSellerImageLinks(form,options){
 for(const field of form.querySelectorAll('[data-seller-fields] input[type=url],[data-seller-fields] textarea')){
  if(!/^seller\.(?:safetyImages|imageUrls|packageFront|packageBack|instructionImage|informationImage|energyImage|nutritionImage)$/.test(field.name))continue;
  const label=field.closest('label');
  if(label.hidden)continue;
  const group=document.createElement('section'),tools=document.createElement('div');
  group.className='listing-image-selection listing-seller-image';tools.className='listing-image-tools';
  const caption=label.querySelector('span')?.firstChild??label.firstChild;
  if(caption?.nodeType===Node.TEXT_NODE)caption.data=caption.data.replace(' (URL)','').replace(' (her satıra bir adres)','');
  label.before(group);group.append(label,tools);field.hidden=true;
  mountImageSelection(field,{...options,cap:field.type==='url'?1:null,linksOnly:true});
 }
}
