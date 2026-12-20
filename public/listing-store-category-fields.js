import {api} from './api.js';
import {bindListingCategoryDialog} from './listing-category-dialog.js';
import {esc,icon} from './ui.js';
import {bindN11ShippingRequirements,markRequiredLabel} from './listing-draft-details.js';
import {cardAttribute} from './listing-card-defaults.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';

export function categoryControls(provider,item,detailed=false,shortcut=null){
 if(!['pttavm','hepsiburada','n11','idefix','pazarama','koctas','trendyol'].includes(provider))return '';
 const url='https://koctas.mirakl.net/mmp/shop/sell/product?'+new URLSearchParams({query:item.barcode||'',empty:'false'});
 const link=provider==='koctas'&&/^\d{13}$/.test(item.barcode||'')?'<a class="btn secondary" target="_blank" rel="noopener noreferrer" href="'+esc(url)+'">EAN ile Koçtaş kataloğunu kontrol et</a>':'';
 const fields='<div class="manual-field-grid" data-category-fields></div>';
 const quick=shortcut?'<button type="button" class="btn secondary" data-category-shortcut="'+esc(shortcut[0])+'">'+esc(shortcut[1])+'</button>':'';
 return '<div class="product-field-wide listing-category-bar"><button type="button" class="btn" data-category-dialog>'+
  icon('search')+' Kategori ara</button><button type="button" class="btn" data-category-rules aria-label="Kategori özelliklerini yeniden yükle">☰ Özellikleri yenile</button>'+
  '<p data-path-display class="form-help" role="status"></p>'+quick+link+'</div>'+
  (detailed?'<details class="product-field-wide" data-listing-features open><summary>'+(provider==='koctas'?'Koçtaş katalog özellikleri':'Ürün özellikleri')+'</summary>'+fields+'</details>':
   '<div class="product-field-wide">'+fields+'</div>');
}

const entegraSellerFields={
 hepsiburada:'catalogSku sellerSku barcode dispatchDays dispatchAddress returnAddress maxUnits videoUrl separateVariants stockOnly priceOnly automaticListing',
 n11:'catalogId sellerSku maxUnits shippingChoice secondShippingTemplate dispatchDays barcodeAsOem domestic bundleEligible secondHand separateVariants stockOnly colorInTitle automaticListing',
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
 if(provider==='n11')bindN11ShippingRequirements(form);
 const load=form.querySelector('[data-category-rules]');
 if(!load)return;
 const category=form.elements.namedItem('categoryId');
 const raw=form.elements.namedItem('attributes');
 const fields=form.querySelector('[data-category-fields]');
 const error=form.querySelector('[role=alert]')??form.closest('.product-channel-content').querySelector('[data-editor-error]');
 const paths=new Map();
 const pathStatus=form.querySelector('[data-path-display]');
 const shortcut=form.querySelector('[data-category-shortcut]');
 if(provider==='trendyol')form.querySelector('[data-category-load]')?.remove();
 if(provider==='pttavm'){
  const brand=form.elements.namedItem('brandId'),label=brand.closest('label');
  const entered=brand.value;
  label.replaceChildren(document.createTextNode('Marka'),brand);
  label.hidden=false;
  brand.value=entered||item.brand||'';
  markRequiredLabel(label,true);
  category.inputMode='numeric';
 }
 function showSelection(){
  const code=category.value.trim();
  pathStatus.textContent=paths.get(code)??code;
 }
 let revision=0;
 let activeCategory=category.value.trim();
 const initialCategory=activeCategory;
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
 }
 raw.addEventListener('input',()=>editedCategories.add(activeCategory));
 category.addEventListener('input',invalidate);
 showSelection();

 category.addEventListener('change',()=>{if(category.value)load.click();});
 if(shortcut)shortcut.onclick=()=>{
  const code=shortcut.dataset.categoryShortcut;
  paths.set(code,shortcut.textContent);
  category.value=code;invalidate();void load.click();
 };
 load.onclick=async()=>{
  const code=category.value.trim();
  if(!code){category.focus();return;}
  const request=++revision;
  fields.dataset.ready='false';
  load.disabled=true;
  error.textContent='';
  try{
   const query=new URLSearchParams({company,productKey:item.key,provider,category:code,action:'category-fields'});
   const result=await api('/inventory/product-publication?'+query,'GET',undefined,{signal});
   if(!alive()||request!==revision)return;
   if(result.catalogOnly){
    const notes=document.createDocumentFragment();
    const description=document.createElement('p');
    description.className='form-help product-field-wide';
    description.textContent='Koçtaş, teklifinizi mevcut katalog ürününe bağlar. Yeni katalog kaydı için aşağıdaki alanları Koçtaş satıcı panelinde doldurun.';
    notes.append(description);
    for(const field of result.fields){
     if(!field.required)continue;
     const note=document.createElement('span');
     note.textContent=field.label;
     markRequiredLabel(note,true);
     notes.append(note);
    }
    fields.replaceChildren(notes);
    fields.dataset.ready='true';
    return;
   }
   if(result.notice){
    fields.dataset.ready='true';
    fields.textContent=result.notice;
    if(!raw.value)raw.closest('label').hidden=true;
    return;
   }
   const values=new Map(),unknownLines=[],staleValues=new Map();
   for(const line of raw.value.split(/\r?\n/).filter(line=>line.trim())){
    const colon=line.indexOf(':');
    const id=line.slice(0,colon).trim();
    if(colon<1||values.has(id)||!result.fields.some(field=>field.id===id))unknownLines.push(line);
    else values.set(id,line.slice(colon+1).trim());
   }
   const controls=[];
   const fragment=document.createDocumentFragment();
   for(const field of [...result.fields].sort((a,b)=>Number(b.required)-Number(a.required))){
    const label=document.createElement('label');
    label.textContent=field.label+(field.codeOnly?' (pazaryeri değer kodu)':'');
    const select=document.createElement('select');
    select.multiple=Boolean(field.multiple&&!field.custom);
    if(!select.multiple)select.add(new Option('Seçin',''));
    for(const option of field.options)select.add(new Option(option.label,option.id));
    const saved=values.has(field.id)?values.get(field.id):editedCategories.has(code)||field.codeOnly?'':cardAttribute(field,item,code,Number(company)===1?provider:'');
    if(field.remoteOptions&&saved){
     const savedIds=select.multiple?saved.split(',').map(value=>value.trim()):[saved];
     for(const id of savedIds)select.add(new Option(id,id,true,true));
    }
    const savedIds=select.multiple?saved.split(',').map(value=>value.trim()).filter(Boolean):[saved];
    const known=field.remoteOptions||savedIds.every(id=>field.options.some(option=>option.id===id));
    if(saved&&!known&&!field.custom)staleValues.set(field.id,saved);
    const custom=document.createElement('input');
    custom.maxLength=250;
    custom.setAttribute('aria-label',field.label+' özel değer');
    if(field.custom){
     select.add(new Option('Özel değer gir','__custom'));
     if(!known)custom.value=saved;
    }
    if(select.multiple){
     for(const option of select.options)option.selected=known&&savedIds.includes(option.value);
    }else select.value=field.custom&&(saved&&!known||!field.options.length)?'__custom':known?saved:'';
    custom.hidden=select.value!=='__custom';
    if(field.custom&&!field.options.length){select.hidden=true;}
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
    if(field.required)markRequiredLabel(label,true);
    fragment.append(label);
    controls.push({id:field.id,select,custom,required:field.required});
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
   const showValidation=()=>{
    const stale=unknownLines.length>0||staleValues.size>0;
    raw.closest('label').hidden=!stale;
    fields.dataset.ready=String(!stale);
    error.textContent=stale?'Kayıtlı özelliklerden bazıları seçilen kategorinin güncel kurallarıyla eşleşmiyor. Geçerli bir değer seçin veya özellik kodlarını düzeltip listeyi yenileyin.':'';
   };
   const updateValues=write=>{
    const lines=[];
    for(const {id,select,custom,required} of controls){
     custom.hidden=select.value!=='__custom';
     if(required){
      if(custom.hidden)custom.removeAttribute('aria-required');
      else custom.setAttribute('aria-required','true');
      if(custom.hidden)select.setAttribute('aria-required','true');
      else select.removeAttribute('aria-required');
     }
     const value=custom.hidden?(select.multiple?[...select.selectedOptions].map(option=>option.value).join(', '):select.value):custom.value.trim();
     if(value)lines.push(id+': '+value);
     else if(staleValues.has(id))lines.push(id+': '+staleValues.get(id));
    }
    if(write)raw.value=[...lines,...unknownLines].join('\n');
   };
   fields.oninput=event=>{
    editedCategories.add(code);
    const edited=controls.find(({select,custom})=>event.target===select||event.target===custom);
    if(edited)staleValues.delete(edited.id);
    updateValues(true);showValidation();
   };
   updateValues(!unknownLines.length&&!staleValues.size);showValidation();
   if(item.sourceFeatures&&initialCategory===code&&!editedCategories.has(code))acceptDialogFieldDefaults(form,['attributes']);
  }catch(failure){if(alive()&&request===revision){load.hidden=false;error.textContent=failure.message;}}
  finally{if(alive()&&request===revision)load.disabled=false;}
 };
 const details=form.closest('details');
 function openCategory(){
  if(category.value&&!revision&&!load.disabled)load.click();
 }
 details.addEventListener('toggle',()=>{if(details.open)openCategory();});
 if(details.open)openCategory();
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
