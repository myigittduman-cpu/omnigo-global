import {api} from './api.js';
import {bindListingCategoryDialog} from './listing-category-dialog.js';
import {esc,icon} from './ui.js';
import {markRequiredLabel} from './listing-draft-details.js';
import {cardAttribute} from './listing-card-defaults.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';

export const directDraftImageLimit=12;

const automaticAmazon=new Set(['item_name','product_description','externally_assigned_product_identifier',
 'main_product_image_locator','fulfillment_availability','purchasable_offer']);
const automaticMirakl=new Set(['CATEGORY','SHOP_SKU','TITLE','DESCRIPTION','UNIQUE_IDENTIFIER','MAIN_IMAGE']);
const messages={queued:'Sırada',sending:'Pazaryerine gönderiliyor',waiting:'Pazaryeri sonucu bekleniyor',
 approved:'Pazaryerinde doğrulandı',rejected:'Pazaryeri reddetti',uncertain:'Sonuç doğrulanamadı',
 catalog_required:'Katalog işleme tamamlandı. Satış teklifi henüz doğrulanmadı.',
 stock_required:'Katalog eşleşti. Satış teklifi sırada.',stock_sending:'Satış teklifi gönderiliyor',
 stock_waiting:'Satış teklifi doğrulanıyor',action_required:'Pazaryeri incelemesi gerekiyor'};

export function hasValidGtin(barcode){
 if(typeof barcode!=='string'||!/^(?:[0-9]{8}|[0-9]{12,14})$/.test(barcode)||/^0+$/.test(barcode))return false;
 let sum=0;
 for(let index=barcode.length-1;index>=0;index--){
  sum+=Number(barcode[index])*((barcode.length-index)%2===0?3:1);
 }
 return sum%10===0;
}

function ciceksepetiBarcodeField(item,draft){
 const hasCardBarcode=hasValidGtin(item.barcode);
 const hint=hasCardBarcode?'Boşsa stok kartının barkodu kullanılır':'Pazaryerine gönderilecek barkodu girin';
 return '<label>Çiçeksepeti ürün barkodu<input name="directSellerBarcode" maxlength="40" autocomplete="off"'+
  (hasCardBarcode?'':' aria-required="true"')+' placeholder="'+hint+'" value="'+esc(draft?.publicationDraft?.sellerBarcode??'')+'"></label>';
}

export function directDraftFields(channel,item,detailed=false,draft=null){
 const cicek=channel.id==='ciceksepeti',mirakl=['mediamarkt','teknosa'].includes(channel.id);
 const picker=detailed&&channel.id!=='amazontr'?'<div class="product-field-wide listing-category-bar"><p class="form-help">Pazaryeri kategorisi *</p><button type="button" class="btn" data-direct-dialog>'+
  icon('search')+' Kategori ara</button><button type="button" class="btn" data-direct-refresh>☰ Özellikleri yenile</button>'+
  '<span data-path data-direct-path></span></div><input data-direct-search type="hidden"><select data-direct-category hidden></select>':null;
 return (picker??('<label class="product-field-half">Kategori ara<input type="search" data-direct-search></label>'+
  '<label class="product-field-half">Pazaryeri kategori yolu *<select data-direct-category aria-required="true"><option value="">Kategori seçin</option></select></label>'))+directDetails(item,cicek,mirakl,draft);
}
function directDetails(item,cicek,mirakl,draft){
 return '<p class="form-help product-field-wide" data-direct-category-status role="status"></p>'+
  '<label class="product-field-half">Ürün görselleri *<textarea name="directImages" rows="3" maxlength="'+(directDraftImageLimit*2049-1)+'" aria-required="true">'+esc(/^https:\/\//.test(item.imageUrl??'')?item.imageUrl:'')+'</textarea><small>Galeriden seçin veya her satıra bir HTTPS adresi girin.</small></label>'+
  (cicek?ciceksepetiBarcodeField(item,draft)+'<label>Teslimat tipi *<select name="deliveryType" aria-required="true"><option value="">Seçin</option><option value="1">Servis aracı</option><option value="2">Kargo</option><option value="3">Kargo ve servis aracı</option></select></label>'+
   '<label>Teslimat süresi *<select name="deliveryMessageType" aria-required="true"><option value="">Seçin</option><option value="1">Çiçek servisi</option><option value="4">Aynı gün kargo</option><option value="5">1–3 iş günü</option><option value="18">1–2 iş günü</option>'+
   '<option value="6">1–5 iş günü</option><option value="7">1–7 iş günü</option><option value="13">3–5 iş günü</option><option value="19">1–10 iş günü</option></select></label>':'')+
  (mirakl?'<label>Ürün durum kodu *<input name="directCondition" maxlength="30" aria-required="true"></label>'+
   '<label>Lojistik sınıfı kodu *<input name="directLogistic" maxlength="50" aria-required="true"></label>'+
   '<label>Kargoya hazırlık süresi (gün) *<input name="directLeadTime" type="number" min="0" max="30" step="1" aria-required="true"></label>':'')+
  '<fieldset data-direct-fields class="product-field-wide"><legend>Kategori özellikleri</legend><div class="manual-field-grid" data-direct-fields-grid></div></fieldset>';
}

export function directDraftImages(draft){
 return draft?.images??(draft?.image?[draft.image]:[]);
}

export function directDraftData(form){
 const source=new FormData(form),number=name=>source.get(name)?Number(source.get(name)):null;
 const images=String(source.get('directImages')??'').split(/\r?\n/).map(value=>value.trim()).filter(Boolean);
 return {images,deliveryType:number('deliveryType'),deliveryMessageType:number('deliveryMessageType'),
  ...(source.has('directSellerBarcode')?{sellerBarcode:String(source.get('directSellerBarcode')).trim()}:{}),
  condition:source.get('directCondition')??'',logisticClass:source.get('directLogistic')??'',leadTime:number('directLeadTime'),
  waitingForFields:form.querySelector('[data-direct-fields-grid]').dataset.ready!=='true',
  fields:Object.fromEntries([...source].filter(([name])=>name.startsWith('direct.')).map(([name,value])=>[name.slice(7),value]))};
}

function bindAmazonGallery(form,{company,item,signal}){
 const field=form.elements.namedItem('directImages');
 const label=field.closest('label');
 const gallery=document.createElement('div');
 gallery.className='new-product-gallery product-field-wide';
 gallery.setAttribute('aria-label','İlan görsel sırası');
 gallery.setAttribute('role','group');
 const links=document.createElement('button');
 links.type='button';links.className='btn';
 const tools=label.nextElementSibling;
 if(tools?.tagName!=='SECTION')return;
 tools.querySelector('.product-editor-actions').append(links);
 tools.after(gallery);
 const entries=()=>field.value.split(/\r?\n/).map(value=>value.trim()).filter(Boolean);
 function toggle(hide){
  field.hidden=hide;
  links.setAttribute('aria-expanded',String(!hide));
  links.textContent=hide?'Görsel bağlantılarını düzenle':'Bağlantı alanını kapat';
 }
 links.onclick=()=>{toggle(!field.hidden);if(!field.hidden)field.focus();};
 function render(){
  const images=entries();
  gallery.replaceChildren();
  gallery.hidden=!images.length;
  if(document.activeElement!==field)toggle(images.length>0&&images.every(s=>/^gallery:[0-9a-f]{48}$/.test(s)||s.startsWith('https://')));
  links.hidden=!images.length;
  for(const [i,value] of images.entries()){
   const tile=document.createElement('div'),title=document.createElement('strong');
   tile.className='detailed-gallery-item';
   title.textContent=i===0?'Kapak görseli':(i+1)+'. görsel';
   const id=/^gallery:([0-9a-f]{48})$/.exec(value)?.[1];
   if(id){
    const img=document.createElement('img');
    img.src='/api/inventory/gallery-image?'+new URLSearchParams({company,productKey:item.key,image:id});
    img.alt=title.textContent;
    img.onerror=()=>{img.alt='Önizleme alınamadı';};
    tile.append(img);
   }else{
    const url=document.createElement('small');
    try{const parsed=new URL(value);url.textContent=parsed.protocol==='https:'?parsed.hostname:'HTTPS adresini kontrol edin.';}
    catch{url.textContent='Görsel bağlantısını kontrol edin.';}
    tile.append(url);
   }
   const controls=document.createElement('div');
   controls.className='product-editor-actions';
   for(const caption of i?['Kapak yap','Kaldır']:['Kaldır']){
    const button=document.createElement('button');
    button.type='button';button.className='btn';button.textContent=caption;
    button.setAttribute('aria-label',(i+1)+'. görsel · '+caption);
    button.onclick=()=>{
     images.splice(i,1);
     if(caption==='Kapak yap')images.unshift(value);
     field.value=images.join('\n');
     field.dispatchEvent(new Event('input',{bubbles:true}));
    };
    controls.append(button);
   }
   tile.append(title,controls);
   gallery.append(tile);
  }
 }
 field.addEventListener('input',render,{signal});
 const details=form.closest('details');
 details.addEventListener('toggle',()=>{if(details.open)render();},{signal});
 if(details.open)render();
}

export function bindAmazonTypes({form,details,category,categoryId,search,run,alive,signal}){
 const hint=document.createElement('div');
 hint.className='product-field-wide product-editor-actions';
 const summary=document.createElement('span');
 summary.className='form-help';summary.setAttribute('role','status');
 const action=document.createElement('button');
 action.type='button';action.className='btn';action.hidden=true;
 hint.append(summary,action);category.closest('label').after(hint);
 search.placeholder='Ürün tipi veya kodu, ör. eviye';
 search.maxLength=140;
 const title=form.elements.namedItem('title');
 const normalize=text=>text.toLocaleLowerCase('tr').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i').replaceAll('_',' ');
 let directory=[],suggestions=[],pending=null,revision=0,timer;
 const active=id=>id===revision&&alive()&&!signal.aborted;
 function display(first,rest,message){
  const saved=categoryId.value;
  const rows=new Map([...first,...rest].map(row=>[row.id,row]));
  const options=[new Option('Amazon ürün tipi seçin','')];
  for(const row of rows.values())options.push(new Option(row.path,row.id));
  if(saved&&!rows.has(saved))options.push(new Option(directory.find(row=>row.id===saved)?.path||saved,saved));
  category.replaceChildren(...options);
  category.value=saved;
  summary.textContent=message;
  const best=first[0];
  action.hidden=!best||best.id===saved;
  action.textContent=best?best.path+' seç':'';
  action.onclick=()=>{
   if(!best)return;
   category.value=best.id;
   category.dispatchEvent(new Event('change',{bubbles:true}));
  };
 }
 async function load(){
  const serial=++revision;
  const keyword=search.value.trim(),itemName=title?.value.trim().slice(0,500);
  action.hidden=true;
  summary.textContent='Amazon ürün tipleri alınıyor…';
  const words=normalize(keyword).split(/\s+/);
  const matches=()=>directory.filter(row=>words.every(word=>normalize(row.path).includes(word)));
  if(keyword&&directory.length)display([],matches(),'Amazon’da aranıyor…');
  // Keep the full directory available even if the recommendation service is unavailable.
  if(!directory.length&&!pending){
   pending=run('categories').then(({items})=>{directory=items;}).finally(()=>{pending=null;});
  }
  const filter=keyword.length>=2?{keyword}:!keyword&&itemName?{itemName}:null;
  const [list,top]=await Promise.allSettled([pending,filter?run('categories',filter):null]);
  if(!active(serial))return;
  suggestions=top.value?.items??[];
  const rest=keyword?matches():directory;
  const message=suggestions.length?(keyword?'Amazon arama sonucu':'İlan başlığına göre Amazon önerisi'):
   rest.length?rest.length+' ürün tipi listelendi.':
   list.status==='rejected'||top.status==='rejected'?'Amazon ürün tipleri alınamadı.':'Ürün tipi bulunamadı. Arama metnini değiştirin.';
  display(suggestions,rest,message);
  if(!suggestions.length&&(list.status==='rejected'||top.status==='rejected')){
   action.hidden=false;action.textContent='Yeniden dene';action.onclick=()=>void load();
  }
 }
 function schedule(){
  ++revision;clearTimeout(timer);action.hidden=true;
  timer=setTimeout(()=>{if(alive()&&!signal.aborted)void load();},350);
 }
 search.oninput=schedule;
 search.onkeydown=event=>{if(event.key==='Enter'){event.preventDefault();clearTimeout(timer);void load();}};
 title?.addEventListener('change',()=>{if(!search.value.trim()&&!categoryId.value)schedule();},{signal});
 category.addEventListener('change',()=>{action.hidden=true;summary.textContent=category.value?'Seçilen ürün tipi · '+category.selectedOptions[0].textContent:'';},{signal});
 signal.addEventListener('abort',()=>clearTimeout(timer),{once:true});
 details.addEventListener('toggle',()=>{if(details.open&&!category.options[1])void load();},{signal});
 if(details.open)void load();
}

export function mountDirectListing(form,{company,item,channel,draft,alive,signal,version,ensureSaved,detailed=false}){
 const details=form.closest('details');
 const search=form.querySelector('[data-direct-search]'),category=form.querySelector('[data-direct-category]');
 const categoryId=form.elements.namedItem('categoryId'), info=form.querySelector('[data-direct-category-status]');
 const grid=form.querySelector('[data-direct-fields-grid]'),actions=details.querySelector('[data-direct-actions]');
 const preview=actions.querySelector('[data-direct-preview]'),submit=actions.querySelector('[data-direct-submit]');
 const result=actions.querySelector('[data-direct-result]');
 const job=actions.querySelector('[data-direct-job]');
 const base='/inventory/product-publication?'+new URLSearchParams({company,productKey:item.key,provider:channel.id});
 const defaults=draft?.publicationDraft??{};
 const isAmazon=channel.id==='amazontr';
 const isCiceksepeti=channel.id==='ciceksepeti';
 const descriptionLabel=form.elements.namedItem('description').closest('label');
 const cache=new Map();
 const categoryValues=new Map(draft?.categoryId?[[draft.categoryId,defaults.fields??{}]]:[]);
 let validationCategory='',missingFields=new Set();
 let renderedCategory='';
 let schemaRequiresDescription=false;
 let choices=[],directoryLoaded=false,categoryRequest=0,searchRequest=0,publishing=false;
 const run=(action,extra={},requestSignal=signal)=>api(base+'&'+new URLSearchParams({action,...extra}),'GET',undefined,{signal:requestSignal});
 if(draft?.publicationDraft)form.elements.directImages.value=directDraftImages(defaults).join('\n');
 for(const [name,key] of Object.entries({deliveryType:'deliveryType',deliveryMessageType:'deliveryMessageType',
  directCondition:'condition',directLogistic:'logisticClass',directLeadTime:'leadTime'})){
  const field=form.elements.namedItem(name);
  if(field&&defaults[key]!=null)field.value=defaults[key];
 }
 function markMissingFields(){
  if(!isCiceksepeti){
   const previewRequiresDescription=isAmazon&&validationCategory===renderedCategory&&missingFields.has('product_description');
   markRequiredLabel(descriptionLabel,schemaRequiresDescription||previewRequiresDescription);
  }
  for(const field of grid.querySelectorAll('[name^="direct."]')){
   const label=field.closest('label');
   if(!label||field.closest('[hidden]'))continue;
   const conditional=field.hasAttribute('data-provider-required');
   if(validationCategory===renderedCategory&&missingFields.has(field.name.slice(7))){
    field.setAttribute('aria-invalid','true');
    if(!label.querySelector('.listing-required-mark:not([hidden])')){
     markRequiredLabel(label,true);
     field.setAttribute('data-provider-required','');
    }
   }else{
    field.removeAttribute('aria-invalid');
    if(conditional){markRequiredLabel(label,false);field.removeAttribute('data-provider-required');}
   }
  }
 }
 function setPreviewIssues(issues,category=categoryId.value){
  if(String(category)!==categoryId.value)return;
  validationCategory=categoryId.value;
  missingFields=new Set((Array.isArray(issues)?issues:[]).flatMap(issue=>
   issue?.severity==='ERROR'&&String(issue.code)==='90220'&&Array.isArray(issue.fields)?issue.fields:[]));
  markMissingFields();
 }
 grid.addEventListener('input',event=>{
  const field=event.target;
  if(field.name?.startsWith('direct.')&&field.value.trim()&&field.hasAttribute('aria-invalid'))field.removeAttribute('aria-invalid');
 },{signal});
 function renderChoices(){
  const value=categoryId.value;
  const keyword=search.value.trim().toLocaleLowerCase('tr');
  const visible=isAmazon||!keyword?choices:choices.filter(row=>row.path.toLocaleLowerCase('tr').includes(keyword)||row.id.includes(keyword));
  category.replaceChildren(new Option('Kategori seçin',''),...visible.map(row=>new Option(row.path,row.id)));
  if(value&&![...category.options].some(option=>option.value===value))category.add(new Option(value,value));
  category.value=value;
 }
 async function loadDirectory(force=false){
  if(isAmazon)return;
  if(directoryLoaded&&!force)return;
  const keyword=search.value.trim();
  const serial=++searchRequest;
  info.textContent='Pazaryeri kategorileri yükleniyor…';
  try{
   const {items}=await run('categories',{keyword});
   if(!alive()||serial!==searchRequest)return;
   choices=items;directoryLoaded=true;renderChoices();
   info.textContent=choices.length?'':'Uygun kategori bulunamadı.';
  }catch(error){if(alive()&&serial===searchRequest)info.textContent=error.message;}
 }
 async function loadFields(){
  const selected=categoryId.value,serial=++categoryRequest;
  if(selected!==validationCategory){validationCategory='';missingFields.clear();}
  if(renderedCategory){
   categoryValues.set(renderedCategory,Object.fromEntries([...grid.querySelectorAll('[name^="direct."]')]
    .map(control=>[control.name.slice(7),control.value])));
  }
  renderedCategory='';
  schemaRequiresDescription=false;
  grid.dataset.ready='false';
  grid.replaceChildren();
  markMissingFields();
  if(!selected)return;
  info.textContent='Kategori özellikleri yükleniyor…';
  try{
   const {fields}=await run('category-fields',{category:selected});
   if(!alive()||serial!==categoryRequest)return;
   schemaRequiresDescription=fields.some(field=>field.required&&(isAmazon?field.id==='product_description':field.role==='DESCRIPTION'));
   const manual=fields.filter(field=>!automaticMirakl.has(field.role)&&
    !(isAmazon&&(automaticAmazon.has(field.id)||/_image_locator(?:_[0-9]+)?$/.test(field.id))))
    .sort((a,b)=>Number(b.required)-Number(a.required));
   const saved={...categoryValues.get(selected)};
   const listedFields=new Map();
   if(item.sourceFeatures){
    for(const field of manual){
     if(Object.hasOwn(saved,field.id)||field.type==='json'||field.codeOnly||field.valuesList)continue;
     const value=cardAttribute({...field,custom:!field.options?.length},item,selected);
     if(value)saved[field.id]=value;
    }
   }
   const localOptions=new Map();
   grid.innerHTML=manual.map(field=>{
    const name='direct.'+esc(field.id),caption=esc(field.label)+(field.required?' *':'');
    const required=field.required?' aria-required="true"':'';
    const value=esc(saved[field.id]??'');
    if(field.options?.length&&field.options.length<=60)return '<label>'+caption+'<select name="'+name+'"'+required+'><option value="">Seçin</option>'+
     field.options.map(option=>'<option value="'+esc(option.id)+'" '+(saved[field.id]===option.id?'selected':'')+'>'+esc(option.label)+'</option>').join('')+'</select></label>';
    const list=field.valuesList??(field.options?.length?'@'+field.id:'');
    if(list)listedFields.set('direct.'+field.id,field);
    if(list.startsWith('@'))localOptions.set(list,field.options);
    if(list)return '<div data-value-picker><label>'+caption+
     '<select name="'+name+'"'+required+' data-value-list="'+esc(list)+'" data-value-role="'+esc(field.role??'')+'"><option value="">Seçin</option>'+
     (value?'<option value="'+value+'" selected>'+value+'</option>':'')+'</select></label>'+
     '<input type="search" placeholder="Seçenek ara" data-value-search aria-label="'+esc(field.label)+' ara"></div>';
    if(field.type==='json')return '<label>'+caption+'<textarea name="'+name+'"'+required+' rows="2" maxlength="16000" placeholder="Amazon JSON dizisi">'+value+'</textarea>'+
     (field.description?'<small>'+esc(field.description)+'</small>':'')+'</label>';
    const fallback=isAmazon&&field.id==='brand'?esc(item.brand??''):'';
    return '<label>'+caption+'<input name="'+name+'"'+required+' maxlength="2000" value="'+(value||fallback)+'"></label>';
   }).join('');
   renderedCategory=selected;
   grid.dataset.ready='true';
   info.textContent=manual.length?'':'Bu kategori için elle doldurulacak özellik bulunamadı.';
   grid.querySelectorAll('label').forEach(label=>markRequiredLabel(label));
   markMissingFields();
   if(item.sourceFeatures)acceptDialogFieldDefaults(form,[],{reorder:true});
   for(const select of grid.querySelectorAll('[data-value-list]')){
    const finder=select.closest('[data-value-picker]').querySelector('[data-value-search]');
    const normalize=value=>value.trim().toLocaleLowerCase('tr');
    const field=listedFields.get(select.name);
    let mayPrefill=item.sourceFeatures&&!field.codeOnly&&!Object.hasOwn(saved,field.id)&&
     Boolean(cardAttribute({...field,custom:true,options:[]},item,selected));
    select.addEventListener('input',()=>{mayPrefill=false;},{once:true});
    async function options(){
     const code=select.dataset.valueList;
     try{
      if(!localOptions.has(code)&&!cache.has(code))cache.set(code,run('values',{code}).catch(error=>{cache.delete(code);throw error;}));
      const items=localOptions.get(code)??(await cache.get(code)).items;
      if(!alive()||serial!==categoryRequest)return;
      const keyword=normalize(finder.value), previous=select.value;
      const selected=previous?items.find(row=>row.id===previous):null;
      const found=[];
      for(const row of items){
       if(found.length===60)break;
       if(!keyword||normalize(row.label).includes(keyword)||row.id.toLowerCase().includes(keyword))found.push(row);
      }
      const match=!previous&&mayPrefill?cardAttribute({...field,options:items,custom:false},item,categoryId.value):'';
      mayPrefill=false;
      const brand=!match&&select.dataset.valueRole==='BRAND'&&item.brand&&!previous?
       items.filter(row=>normalize(row.label)===normalize(item.brand)): [];
      const marked=selected??(match?items.find(row=>row.id===match):brand.length===1?brand[0]:null);
      if(marked&&!found.some(row=>row.id===marked.id))found.unshift(marked);
      select.replaceChildren(new Option(found.length?'Seçin':'Seçenek bulunamadı',''),...found.map(row=>new Option(row.label,row.id)));
      if(marked){
       select.value=marked.id;
       if(!previous&&item.sourceFeatures)acceptDialogFieldDefaults(form,[select.name],{reorder:true});
      }
     }catch(error){if(alive()&&serial===categoryRequest)info.textContent=error.message;}
    }
    finder.oninput=()=>void options();
    select.onfocus=()=>{if(select.options.length<=2)void options();};
    if(select.dataset.valueRole==='BRAND'&&item.brand||mayPrefill)void options();
   }
  }catch(error){if(alive()&&serial===categoryRequest)info.textContent=error.message;}
 }
 if(isAmazon){
  bindAmazonTypes({form,details,category,categoryId,search,run,alive,signal});
  bindAmazonGallery(form,{company,item,signal});
 }
 else search.oninput=renderChoices;
 category.onchange=()=>{categoryId.value=category.value;void loadFields();};
 categoryId.readOnly=true;
 details.addEventListener('toggle',()=>{
  if(!details.open)return;
  if(!directoryLoaded&&!detailed)void loadDirectory();
  if(categoryId.value&&grid.dataset.ready!=='true'&&renderedCategory!==categoryId.value)void loadFields();
  void updateJob();
 });
 if(detailed&&!isAmazon){
  const path=form.querySelector('[data-direct-path]');
  path.textContent=categoryId.value;
  form.querySelector('[data-direct-refresh]').onclick=()=>void loadFields();
  bindListingCategoryDialog(form.querySelector('[data-direct-dialog]'),{name:channel.label,signal,remote:isAmazon,
   async load(keyword,requestSignal){return (await run('categories',{keyword},requestSignal)).items;},
   select(row){categoryId.value=String(row.id);path.textContent=row.path;void loadFields();}
  });
 }
 let checkTimer;
 async function updateJob(){
  if(!alive()||!details.open)return;
  try{
   const state=await api(base,'GET',undefined,{signal});
   if(!alive())return;
   const status=state.job?.state;
   job.textContent=status?(messages[status]??'Gönderim sonucu bekleniyor'):
    state.ready?'':'Canlı gönderim için pazaryeri yetkisi doğrulanmayı bekliyor.';
   submit.disabled=!state.ready||Boolean(status);
   if(['queued','sending','waiting','stock_required','stock_sending','stock_waiting'].includes(status))
    {clearTimeout(checkTimer);checkTimer=setTimeout(updateJob,10000);}
  }catch(error){if(alive())job.textContent=error.message;}
 }
 async function perform(action){
  if(!alive()||publishing)return;
  if(categoryId.value&&renderedCategory!==categoryId.value){
   result.textContent='Kategori alanları yüklenince doğrulamayı yeniden başlatın.';
   return;
  }
  publishing=true;preview.disabled=true;submit.disabled=true;result.replaceChildren();
  try{
   if(!await ensureSaved()||!alive())return;
   const changed=await api(base,'POST',{provider:channel.id,action,version:version(),confirmed:action==='submit'},{signal});
   if(!alive())return;
   if(action==='preview')setPreviewIssues(changed.issues);
   const p=document.createElement('p');
   p.textContent=action==='submit'?'İlan gönderimi sıraya alındı.':{
    prepared:'Taslak, pazaryerinin kategori alanlarına göre hazırlandı.',
    valid:'Amazon doğrulaması başarılı.',
    invalid:'Amazon şu alanların düzeltilmesini istiyor.'
   }[changed.status]??'Sonuç alınamadı.';
   result.append(p);
   if(changed.issues?.length){
    const list=document.createElement('ul');
    for(const issue of changed.issues){const li=document.createElement('li');li.textContent=issue.message||issue.code;list.append(li);}
    result.append(list);
   }
  }catch(error){if(alive())result.textContent=error.message;}
  finally{publishing=false;if(alive()){preview.disabled=false;void updateJob();}}
 }
 preview.onclick=()=>void perform('preview');
 submit.hidden=detailed;
 if(detailed)preview.hidden=true;
 submit.onclick=()=>{if(window.confirm(channel.label+' için bu stok kartından canlı ilan gönderilsin mi?'))void perform('submit');};
 return setPreviewIssues;
}
