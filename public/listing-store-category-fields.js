import {api} from './api.js';
import {bindListingCategoryDialog} from './listing-category-dialog.js';
import {esc,icon} from './ui.js';
import {markRequiredLabel} from './listing-draft-details.js';
import {cardAttribute} from './listing-card-defaults.js';

export function categoryControls(provider,item,detailed=false){
 if(!['pttavm','hepsiburada','n11','idefix','pazarama','koctas','trendyol'].includes(provider))return '';
 const url='https://koctas.mirakl.net/mmp/shop/sell/product?'+new URLSearchParams({query:item.barcode||'',empty:'false'});
 const link=provider==='koctas'&&/^\d{13}$/.test(item.barcode||'')?'<a class="btn secondary" target="_blank" rel="noopener noreferrer" href="'+esc(url)+'">EAN ile Koçtaş kataloğunu kontrol et</a>':'';
 const pathHelp=provider==='pttavm'?'<p class="form-help" data-ptt-path role="status">Ana kategoriden başlayıp en alt kategoriye kadar ilerleyin.</p>':'';
 if(detailed)return '<div class="product-field-wide listing-category-bar"><button type="button" class="btn" data-category-dialog>'+
  icon('search')+' Kategori seç</button><button type="button" class="btn" data-category-rules aria-label="Kategori özelliklerini yeniden yükle">☰ Özellikleri yenile</button>'+
  '<p data-path-display class="form-help" role="status"></p>'+link+'</div><details class="product-field-wide" data-listing-features open>'+
  '<summary>Ürün özellikleri</summary><div class="manual-field-grid" data-category-fields></div></details>';
 return '<div class="product-field-wide listing-category-bar"><label data-path>'+esc(provider==='pttavm'?'PTT AVM kategori yolu':'Kategori yolu')+'<select data-category-shortcut><option value="">Kategori seçin</option></select></label>'+pathHelp+'<button type="button" class="btn secondary" data-directory hidden>Daha fazla kategori göster</button><button type="button" class="btn secondary" data-category-rules hidden>Özellikleri yeniden yükle</button>'+link+'</div><div class="product-field-wide manual-field-grid" data-category-fields></div>';
}

const entegraSellerFields={
 hepsiburada:'catalogSku sellerSku barcode dispatchDays dispatchAddress returnAddress maxUnits videoUrl separateVariants stockOnly priceOnly automaticListing',
 n11:'catalogId sellerSku maxUnits secondShippingTemplate dispatchDays barcodeAsOem domestic bundleEligible secondHand separateVariants stockOnly colorInTitle automaticListing',
 pazarama:'installments deliveryType city maxUnits supplyTemplate stockOnly priceOnly separateVariants automaticListing',
 idefix:'origin manufacturer representative ceMark instructionImage packageFront packageBack informationImage energyImage nutritionImage carrier shipmentType dispatchDays maxUnits dispatchAddress returnAddress separateVariants stockOnly priceOnly automaticListing',
 pttavm:'sellerSku imageUrls barcode warrantyMonths dispatchDays boxType separateVariants automaticListing'
};

function alignSellerFields(form,provider){
 const fields=entegraSellerFields[provider];
 if(!fields)return;
 const visible=new Set(fields.split(' '));
 for(const control of form.querySelectorAll('[data-seller-fields] [name^="seller."]')){
  const label=control.closest('label');
  if(label && !visible.has(control.name.slice(7)) && !label.textContent.includes('*'))label.hidden=true;
 }
}

export function bindCategoryFields(form,{company,item,provider,alive,signal,detailed=false}){
 if(!detailed&&String(company)==='1')alignSellerFields(form,provider);
 const load=form.querySelector('[data-category-rules]');
 if(!load)return;
 const category=form.elements.namedItem('categoryId');
 const raw=form.elements.namedItem('attributes');
 const picker=form.querySelector('[data-category-shortcut]');
 const fields=form.querySelector('[data-category-fields]');
 const error=form.querySelector('[role=alert]')??form.closest('.product-channel-content').querySelector('[data-editor-error]');
 const paths=new Map();
 const pathStatus=form.querySelector('[data-ptt-path]');
 if(provider==='trendyol')form.querySelector('[data-category-load]')?.remove();
 if(provider==='pttavm'){
  const brand=form.elements.namedItem('brandId'),label=brand.closest('label');
  const entered=brand.value;
  label.replaceChildren(document.createTextNode('Marka *'),brand);
  label.hidden=false;
  brand.setAttribute('aria-required','true');
  brand.value=entered||item.brand||'';
  markRequiredLabel(label);
  if(picker)category.closest('label').before(picker.closest('.listing-category-bar'));
  if(!brand.value)brand.value=item.brand??'';
  category.inputMode='numeric';
 }
 function showSelection(){
  const code=category.value.trim();
  if(detailed){
   const path=form.querySelector('[data-path-display]');
   path.textContent=paths.get(code)??code;
   return;
  }
  if(code&&![...picker.options].some(option=>option.value===code))picker.add(new Option(paths.get(code)||code,code));
  picker.value=code;
 }
 let revision=0;
 let activeCategory=category.value.trim();
 const categoryValues=new Map();
 const editedCategories=new Set();
 function invalidate(){
  ++revision;
  const next=category.value.trim();
  if(next!==activeCategory){
   categoryValues.set(activeCategory,raw.value);
   activeCategory=next;
   raw.value=categoryValues.get(next)||'';
  }
  fields.oninput=null;
  fields.replaceChildren();
  fields.dataset.ready='false';
  raw.closest('label').hidden=false;
  showSelection();
  load.disabled=false;
  load.hidden=!detailed;
 }
 raw.addEventListener('input',()=>editedCategories.add(activeCategory));
 category.addEventListener('input',invalidate);
 showSelection();

 const directory=form.querySelector('[data-directory]');
 let directoryRevision=0;
 async function categories(parent='',page=0){
  const version=++directoryRevision;
  directory.disabled=true;
  error.textContent='';
  try{
   const query=new URLSearchParams({company,productKey:item.key,provider,category:parent,page,action:provider==='trendyol'?'categories':'category-directory'});
   const result=await api('/inventory/product-publication?'+query,'GET',undefined,{signal});
   if(!alive()||directoryRevision!==version)return;
   if(provider==='pttavm'&&parent&&!result.items.length){
    category.value=parent;
    pathStatus.textContent=paths.get(parent)||parent;
    invalidate();load.click();return;
   }
   if(pathStatus&&parent&&category.value){
    category.value='';
    invalidate();
   }
   if(!page)picker.replaceChildren(new Option(parent?'Alt kategori seçin':'Kategori seçin',''));
   if(pathStatus)pathStatus.textContent=parent?paths.get(parent):'Ana kategoriden başlayıp en alt kategoriye kadar ilerleyin.';
   const options=new Map([...picker.options].map(option=>[option.value,option]));
   for(const row of result.items){
    const id=String(row.id),label=row.label??row.path;
    const path=parent&&paths.has(parent)?paths.get(parent)+' › '+label:label;
    paths.set(id,path);
    const prior=options.get(id);
    if(prior)prior.text=path;
    else picker.add(new Option(path,id));
   }
   if(!parent)showSelection();
   directory.hidden=result.nextPage==null&&!parent;
   directory.textContent=result.nextPage!=null?'Daha fazla kategori göster':'Ana kategorilere dön';
   directory.onclick=()=>categories(result.nextPage!=null?parent:'',result.nextPage??0);
  }catch(failure){if(alive()&&directoryRevision===version){
   error.textContent=failure.message;directory.hidden=false;directory.textContent='Kategori listesini yeniden yükle';directory.onclick=()=>categories(parent,page);
  }}
  finally{if(alive()&&directoryRevision===version)directory.disabled=false;}
 }
 if(directory)directory.onclick=()=>categories();

 category.addEventListener('change',()=>{if(category.value)load.click();});
 if(picker)picker.onchange=()=>{
  if(!picker.value){category.focus();return;}
  if(provider==='pttavm'){categories(picker.value);return;}
  category.value=picker.value;
  invalidate();
  if(category.value)load.click();
 };
 load.onclick=async()=>{
  const code=category.value.trim();
  if(!code){category.focus();return;}
  load.hidden=!detailed;
  const request=++revision;
  fields.dataset.ready='false';
  load.disabled=true;
  error.textContent='';
  try{
   const query=new URLSearchParams({company,productKey:item.key,provider,category:code,action:'category-fields'});
   const result=await api('/inventory/product-publication?'+query,'GET',undefined,{signal});
   if(!alive()||request!==revision)return;
   if(result.notice){
    fields.dataset.ready='true';
    fields.textContent=result.notice;
    if(!raw.value)raw.closest('label').hidden=true;
    return;
   }
   const values=new Map();
   for(const line of raw.value.split(/\r?\n/).filter(line=>line.trim())){
    const colon=line.indexOf(':');
    const id=line.slice(0,colon).trim();
    if(colon<1||values.has(id)||!result.fields.some(field=>field.id===id))
     throw new Error('Kayıtlı özellikleri seçilen kategorinin kodlarıyla karşılaştırın.');
    values.set(id,line.slice(colon+1).trim());
   }
   const controls=[];
   const fragment=document.createDocumentFragment();
   for(const field of result.fields){
    const label=document.createElement('label');
    label.textContent=field.label+(field.required?' *':'')+(field.codeOnly?' (pazaryeri değer kodu)':'');
    const select=document.createElement('select');
    select.multiple=Boolean(field.multiple&&!field.custom);
    if(!select.multiple)select.add(new Option('Seçin',''));
    for(const option of field.options)select.add(new Option(option.label,option.id));
    const saved=values.has(field.id)?values.get(field.id):editedCategories.has(code)||field.codeOnly?'':cardAttribute(field,item,code,Number(company)===1?provider:'');
    if(field.remoteOptions&&saved){
     const savedIds=select.multiple?saved.split(',').map(value=>value.trim()):[saved];
     for(const id of savedIds)select.add(new Option(id,id,true,true));
    }
    const known=field.remoteOptions||field.options.some(option=>option.id===saved);
    if(saved&&!known&&!field.custom)throw new Error(field.label+' için kayıtlı değer güncel seçeneklerle eşleşmiyor.');
    const custom=document.createElement('input');
    custom.maxLength=250;
    custom.setAttribute('aria-label',field.label+' özel değer');
    if(field.custom){
     select.add(new Option('Özel değer gir','__custom'));
     if(!known)custom.value=saved;
    }
    if(!field.multiple)select.value=(saved&&!known)||(field.custom&&!field.options.length)?'__custom':saved;
    custom.hidden=select.value!=='__custom';
    if(field.custom&&!field.options.length){select.hidden=true;}
    if(field.required){
     select.setAttribute('aria-required','true');
     custom.setAttribute('aria-required','true');
    }
    if(field.required)markRequiredLabel(label);
    label.append(select);
    if(field.remoteOptions){
     const more=document.createElement('button');
     more.type='button';more.className='btn secondary';more.textContent='Seçenekleri yükle';
     more.setAttribute('aria-label',field.label+' seçeneklerini yükle');
     let page=0;
     more.onclick=async()=>{
      more.disabled=true;
      error.textContent='';
      try{
       const query=new URLSearchParams({company,productKey:item.key,provider,category:code,attribute:field.id,page,action:'category-values'});
       const {items,nextPage}=await api('/inventory/product-publication?'+query,'GET',undefined,{signal});
       if(!alive()||request!==revision)return;
       const options=new Map([...select.options].map(option=>[option.value,option]));
       for(const item of items){
        const option=options.get(item.id);
        if(option)option.text=item.label;
        else select.add(new Option(item.label,item.id));
       }
       more.hidden=nextPage===null;
       if(nextPage!==null){page=nextPage;more.textContent='Daha fazla seçenek göster';}
      }catch(failure){if(alive()&&request===revision)error.textContent=failure.message;}
      finally{more.disabled=false;}
     };
     label.append(more);
    }
    if(field.custom)label.append(custom);
    fragment.append(label);
    controls.push({id:field.id,select,custom});
   }
   if(Number(company)===1&&provider==='n11'&&code==='1000208'){
    const help=document.createElement('p');
    help.className='form-help';
    help.textContent='Varyantsız ürünlerde renk zorunludur. Marka alanında ana karttaki markanın eşleşmesini kontrol edin.';
    fragment.prepend(help);
   }
   if(provider==='hepsiburada'&&code==='155121'){
    const help=document.createElement('p');
    help.className='form-help';
    help.textContent='Bu kategoride varyantsız ürünler için renk ve seçenek alanlarını doldurun.';
    fragment.prepend(help);
   }
   fields.replaceChildren(fragment);
   raw.closest('label').hidden=true;
   fields.dataset.ready='true';
   const updateValues=()=>{
    const lines=[];
    for(const {id,select,custom} of controls){
     custom.hidden=select.value!=='__custom';
     const value=custom.hidden?(select.multiple?[...select.selectedOptions].map(option=>option.value).join(', '):select.value):custom.value.trim();
     if(value)lines.push(id+': '+value);
    }
    raw.value=lines.join('\n');
   };
   fields.oninput=()=>{editedCategories.add(code);updateValues();};
   updateValues();
  }catch(failure){if(alive()&&request===revision){load.hidden=false;error.textContent=failure.message;}}
  finally{if(alive()&&request===revision)load.disabled=false;}
 };
 const details=form.closest('details');
 function openCategory(){
  if(!detailed&&!directoryRevision)categories();
  if(category.value&&!revision&&!load.disabled)load.click();
 }
 details.addEventListener('toggle',()=>{if(details.open)openCategory();});
 if(details.open)openCategory();
 if(detailed){
  bindListingCategoryDialog(form.querySelector('[data-category-dialog]'),{
   name:details.querySelector('.product-channel-name').textContent,signal,
   async load(_keyword,requestSignal){
    const action={trendyol:'categories',pttavm:'category-tree'}[provider]??'category-directory';
    let page=0;
    const list=new Map();
    do{
     const query=new URLSearchParams({company,productKey:item.key,provider,action,page});
     const result=await api('/inventory/product-publication?'+query,'GET',undefined,{signal:requestSignal});
     for(const row of result.items)list.set(String(row.id),row);
     const next=result.nextPage;
     if(next==null)break;
     if(!Number.isInteger(next)||next<=page||next>100)throw new Error('Kategori listesinin tamamı doğrulanamadı.');
     page=next;
    }while(!requestSignal.aborted);
    return [...list.values()];
   },
   select(row){paths.set(String(row.id),row.label??row.path);category.value=String(row.id);invalidate();void load.click();}
  });
 }
}
