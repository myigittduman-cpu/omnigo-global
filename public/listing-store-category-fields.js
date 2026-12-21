import {api} from './api.js';
import {bindListingCategoryDialog} from './listing-category-dialog.js';
import {esc,icon} from './ui.js';
import {bindN11ShippingRequirements,markRequiredLabel} from './listing-draft-details.js';
import {cardAttribute} from './listing-card-defaults.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';
import {bindListingOption,listingOptionField} from './direct-listing-publication.js';

const brandProviders=new Set(['trendyol','pazarama','idefix']);
const brandKey=name=>String(name??'').trim().normalize('NFC').replace(/\s+/g,' ').toLocaleLowerCase('tr-TR');

export function exactMarketplaceBrand(result,name){
 if(!brandKey(name)||!result?.complete||result.source!=='marketplace'||!Array.isArray(result.brands))return null;
 const matches=result.brands.filter(row=>row?.id&&brandKey(row.name)===brandKey(name));
 return matches.length===1?matches[0]:null;
}

// Only a unique leaf (or an exact full path when provided) is safe to select.
export function exactMarketplaceCategory(rows,name){
 const parts=value=>brandKey(value).split(/\s*›\s*|\s+>\s+/);
 const desired=parts(name);
 if(!desired.at(-1)||!Array.isArray(rows))return null;
 const matches=rows.filter(row=>{
  if(!row?.id)return false;
  const path=parts(row.label??row.path);
  return desired.length===1?path.at(-1)===desired[0]:path.join(' › ')===desired.join(' › ');
 });
 return matches.length===1?matches[0]:null;
}

export function canSuggestListingValue(field){
 return !field.value.trim()&&field.ownerDocument.activeElement!==field&&!field.matches(':disabled');
}

function bindBrandSearch(form,{company,provider,item,signal,alive}){
 const button=form.querySelector('[data-brand-dialog]');
 if(!button)return;
 const field=form.elements.namedItem('brandId'),details=form.closest('details');
 const status=form.querySelector('[data-brand-match]');
 const brand=String(item.brand??'').trim();
 let edited=false,attempted=false;
 const search=(query,requestSignal)=>api('/inventory/listing-brands?'+new URLSearchParams({company,provider,query}),'GET',undefined,{signal:requestSignal});
 const show=message=>{status.textContent=message;status.hidden=!message;};
 const set=(row,automatic=false)=>{
  if(!alive()||signal?.aborted||field.matches(':disabled'))return;
  field.value=String(row.id);
  field.dispatchEvent(new Event('input',{bubbles:true}));
  field.dispatchEvent(new Event('change',{bubbles:true}));
  if(automatic)acceptDialogFieldDefaults(form,['brandId']);
  show((automatic?'Pazaryerinden eşleşti · ':'Seçilen marka · ')+row.name);
 };
 field.addEventListener('input',()=>{edited=true;show('');},{signal});
 if(item.listingDefaults){
  const keepManual=()=>{edited=true;};
  field.addEventListener('focus',keepManual,{signal});
  button.addEventListener('click',keepManual,{signal});
 }
 bindListingCategoryDialog(button,{
  name:details.querySelector('.product-channel-name').textContent,brand:true,remote:true,signal,
  initial:brand||String(item.title??'').trim().match(/^[\p{L}][\p{L}\d.-]{1,40}(?=\s|$)/u)?.[0]||'',
  async load(keyword,requestSignal){
   const result=await search(keyword,requestSignal);
   if(result.source==='unavailable')throw new Error('Marka listesi alınamadı. Yeniden deneyin veya satıcı panelindeki marka kodunu girin.');
   return result.brands.map(row=>({id:row.id,label:(result.source==='catalog'?'Mağaza kataloğu › ':'')+row.name,name:row.name}));
  },
  select:row=>set(row)
 });
 async function match(){
  if(!details.open||attempted||edited||field.value.trim()||field.matches(':disabled')||!brand)return;
  if(item.brandConflict){show('Stok kartı ve kaynak ilanın markaları farklı. Marka ara ile seçin.');return;}
  attempted=true;
  try{
   const result=await search(brand,signal);
   if(!alive()||signal?.aborted||edited||field.value.trim()||
    (item.listingDefaults&&(!canSuggestListingValue(field)||!details.open)))return;
   const match=exactMarketplaceBrand(result,brand);
   if(match)set(match,true);
   else show('Markayı doğrulamak için Marka ara seçeneğini kullanın.');
  }catch(error){
   if(alive()&&!edited&&!signal?.aborted&&!field.value.trim())show('Otomatik eşleştirme yapılamadı. Marka ara ile yeniden deneyin.');
  }
 }
 details.addEventListener('toggle',match,{signal});
 void match();
}

export function categoryControls(provider,item,detailed=false,shortcut=null){
 if(!['pttavm','hepsiburada','n11','idefix','pazarama','koctas','trendyol'].includes(provider))return '';
 const url='https://koctas.mirakl.net/mmp/shop/sell/product?'+new URLSearchParams({query:item.barcode||'',empty:'false'});
 const link=provider==='koctas'&&/^\d{13}$/.test(item.barcode||'')?'<a class="btn secondary" target="_blank" rel="noopener noreferrer" href="'+esc(url)+'">EAN ile Koçtaş kataloğunu kontrol et</a>':'';
 const fields='<div class="manual-field-grid" data-category-fields></div>';
 const quick=shortcut?'<button type="button" class="btn secondary" data-category-shortcut="'+esc(shortcut[0])+'">'+esc(shortcut[1])+'</button>':'';
 return '<div class="product-field-wide listing-category-bar"><button type="button" class="btn" data-category-dialog>'+
  icon('search')+' Kategori ara</button>'+
  (brandProviders.has(provider)?'<button type="button" class="btn" data-brand-dialog>'+icon('search')+' Marka ara</button>':'')+
  '<button type="button" class="btn" data-category-rules aria-label="Kategori özelliklerini yeniden yükle">☰ Özellikleri yenile</button>'+
  (brandProviders.has(provider)?'<span class="form-help" data-brand-match role="status" hidden></span>':'')+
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
 const visible=new Set([...fields.split(' '),'stockOnly','priceOnly']);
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
 bindBrandSearch(form,{company,provider,item,signal,alive});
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
 let initialCategory=activeCategory;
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
  const previous=raw.value;
  fields.dataset.ready='false';
  load.disabled=true;
  error.textContent='';
  try{
   const query=new URLSearchParams({company,productKey:item.key,provider,category:code,action:'category-fields'});
   const result=await api('/inventory/product-publication?'+query,'GET',undefined,{signal});
   if(!alive()||request!==revision)return;
   if(item.listingDefaults&&(raw.value!==previous||form.ownerDocument.activeElement===raw||fields.contains(form.ownerDocument.activeElement))){
    error.textContent='Girdiğiniz özellikler korundu. Düzenlemeyi bitirdiğinizde özellikleri yenileyin.';
    return;
   }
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
   const listeners=new AbortController();
   const stop=()=>listeners.abort();
   const current=()=>alive()&&request===revision&&!listeners.signal.aborted;
   const once={once:true,signal:listeners.signal};
   signal?.addEventListener('abort',stop,once);
   category.addEventListener('input',stop,once);
   load.addEventListener('click',stop,once);
   const fragment=document.createDocumentFragment();
   const observed=new Map();
   if(provider==='trendyol'&&code===item.listingDefaults?.categoryId&&!editedCategories.has(code)){
    for(const pair of item.listingDefaults.attributeIds??[])observed.set(pair.name,pair.value);
   }
   for(const field of [...result.fields].sort((a,b)=>Number(b.required)-Number(a.required))){
    const option=observed.get(field.id);
    const color=!editedCategories.has(code)&&field.required&&['trendyol','pazarama'].includes(provider)?
     item.listingDefaults?.color:'';
    const verified=option?verifiedAttributeOption(field.options??[],option):listingColor(field,color,field.options??[]);
    const saved=values.has(field.id)?values.get(field.id):editedCategories.has(code)||field.codeOnly?'':verified||cardAttribute(field,item,code,Number(company)===1?provider:'');
    const readPage=page=>{
     const query=new URLSearchParams({company,productKey:item.key,provider,category:code,attribute:field.id,page,action:'category-values'});
     return api('/inventory/product-publication?'+query,'GET',undefined,{signal:listeners.signal});
    };
    const remote=field.remoteOptions&&field.required&&!field.codeOnly&&!saved&&!values.has(field.id)&&
     (option||color&&isColorField(field));
    const control=attributeControl(field,saved,{current,signal:listeners.signal,readPage,
     initial:remote?rows=>{
      if(!current()||!form.closest('details')?.open||editedCategories.has(code)||unknownLines.length||staleValues.size||
       raw===form.ownerDocument.activeElement||fields.contains(form.ownerDocument.activeElement))return '';
      return option?verifiedAttributeOption(rows,option):listingColor(field,color,rows);
     }:undefined,
     onDefault(){
      updateValues(true);
      raw.dispatchEvent(new Event('change',{bubbles:true}));
      acceptDialogFieldDefaults(form,['attributes']);
     }
    });
    if(control.stale)staleValues.set(field.id,saved);
    fragment.append(control.group);
    controls.push(control);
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
    for(const {id,select,custom,customLabel,required} of controls){
     custom.hidden=select.value!=='__custom';
     if(customLabel)customLabel.hidden=custom.hidden;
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
    if(!current())return;
    const edited=controls.find(({select,custom})=>event.target===select||event.target===custom);
    if(!edited)return;
    editedCategories.add(code);
    staleValues.delete(edited.id);
    updateValues(true);showValidation();
   };
   updateValues(!unknownLines.length&&!staleValues.size);showValidation();
   if((item.sourceFeatures||item.listingDefaults)&&initialCategory===code&&!editedCategories.has(code))acceptDialogFieldDefaults(form,['attributes']);
  }catch(failure){if(alive()&&request===revision){load.hidden=false;error.textContent=failure.message;}}
  finally{if(alive()&&request===revision)load.disabled=false;}
 };
 const details=form.closest('details');
 const categoryName=item.listingDefaults?.categoryName;
 const suggestCategory=categoryName&&['hepsiburada','idefix','pttavm','pazarama','trendyol'].includes(provider);
 let manual=false,attempted=false;
 if(suggestCategory){
  const keepManual=()=>{manual=true;};
  for(const field of [category,raw])for(const event of ['focus','input'])field.addEventListener(event,keepManual,{signal});
  form.querySelector('[data-category-dialog]').addEventListener('click',keepManual,{signal});
 }
 async function matchCategory(){
  const available=()=>alive()&&!signal?.aborted&&!manual&&details.open&&!revision&&canSuggestListingValue(category)&&canSuggestListingValue(raw);
  if(!suggestCategory||attempted||!available())return;
  attempted=true;
  try{
   const rows=await directory('',signal);
   if(!available())return;
   const row=exactMarketplaceCategory(rows,categoryName);
   if(!row){pathStatus.textContent='Tek bir kategori eşleşmedi. Kategori ara ile seçin.';return;}
   initialCategory=String(row.id);
   paths.set(initialCategory,row.label??row.path);
   category.value=initialCategory;
   invalidate();
   acceptDialogFieldDefaults(form,['categoryId']);
   category.dispatchEvent(new Event('change',{bubbles:true}));
  }catch{
   if(available())pathStatus.textContent='Kategori listesi alınamadı. Kategori ara ile yeniden deneyin.';
  }
 }
 function openCategory(){
  if(category.value&&!revision&&!load.disabled)load.click();
  else if(!category.value)void matchCategory();
 }
 details.addEventListener('toggle',()=>{if(details.open)openCategory();});
 if(details.open)openCategory();
 async function directory(_keyword,requestSignal){
  const action={trendyol:'categories',pttavm:'category-tree'}[provider]??'category-directory';
  let page=0;
  const list=new Map();
  do{
   const query=new URLSearchParams({company,productKey:item.key,provider,action,page});
   const result=await api('/inventory/product-publication?'+query,'GET',undefined,{signal:requestSignal});
   if(result.complete===false&&result.nextPage==null)throw new Error('Kategori listesinin tamamı doğrulanamadı.');
   for(const row of result.items)list.set(String(row.id),row);
   const next=result.nextPage;
   if(next==null)break;
   if(!Number.isInteger(next)||next<=page||next>100)throw new Error('Kategori listesinin tamamı doğrulanamadı.');
   page=next;
  }while(!requestSignal?.aborted);
  return [...list.values()];
 }
 function selectCategory(row){
  paths.set(String(row.id),row.label??row.path);
  category.value=String(row.id);invalidate();load.click();
 }
 bindListingCategoryDialog(form.querySelector('[data-category-dialog]'),{
   name:details.querySelector('.product-channel-name').textContent,signal,
   load:directory,select:selectCategory
 });
}

export async function readAttributeOptions(readPage,current,progress){
 const options=new Map();
 let page=0;
 while(current()){
  const {items,nextPage}=await readPage(page);
  if(!current())break;
  for(const item of items)options.set(String(item.id),item);
  if(nextPage==null)return [...options.values()];
  if(!Number.isInteger(nextPage)||nextPage<=page||nextPage>1000)throw new Error('Özellik seçenekleri doğrulanamadı.');
  progress([...options.values()]);
  page=nextPage;
 }
 return [];
}

export function attributeSelection(field,saved){
 const multiple=Boolean(field.multiple&&!field.custom);
 const ids=multiple?Array.from(new Set(saved.split(',').map(id=>id.trim()).filter(Boolean))):[saved];
 const known=field.remoteOptions||ids.every(id=>field.options.some(option=>String(option.id)===id));
 const custom=field.custom&&(!field.options.length||saved&&!known);
 return {multiple,ids:known?ids:[],value:custom?'__custom':known?saved:'',
  customValue:custom?saved:'',stale:Boolean(saved&&!known&&!field.custom)};
}

const isColorField=field=>['renk','web color'].includes(brandKey(field.label));

export function listingColor(field,color,rows){
 if(!color||!isColorField(field))return '';
 if(field.custom&&!field.remoteOptions&&!rows.length)return color;
 const matches=rows.filter(row=>brandKey(row.label)===brandKey(color));
 return matches.length===1?String(matches[0].id):'';
}

export function verifiedAttributeOption(rows,id){
 if(typeof id!=='string'||!/^\d+$/.test(id))return '';
 const matches=rows.filter(row=>String(row.id)===id);
 return matches.length===1?id:'';
}

function attributeControl(field,saved,{current,signal,readPage,initial:suggest,onDefault}){
 const initial=attributeSelection(field,saved);
 const caption=field.label+(field.codeOnly?' (pazaryeri değer kodu)':'');
 const custom=document.createElement('input');
 custom.maxLength=250;
 custom.setAttribute('aria-label',field.label+' özel değer');
 custom.value=initial.customValue;
 let customLabel=null,group,select;
 if(field.custom&&!field.options.length&&!field.remoteOptions){
  group=document.createElement('label');
  group.textContent=caption;
  select=document.createElement('select');
  select.hidden=true;
  select.add(new Option('Özel değer gir','__custom',true,true));
  group.append(custom,select);
  if(field.required)markRequiredLabel(group,true);
 }else{
  const template=document.createElement('template');
  template.innerHTML=listingOptionField({name:'',caption:esc(caption),value:initial.multiple?'':esc(initial.value)});
  group=template.content.firstElementChild;
  if(field.required)markRequiredLabel(group.querySelector('label'),true);
  const choice=group.querySelector('select');
  let options=field.options,picker;
  if(field.custom){
   options=[...options,{id:'__custom',label:'Özel değer gir'}];
   customLabel=document.createElement('label');
   customLabel.textContent=field.label+' özel değer';
   customLabel.append(custom);
   if(field.required)markRequiredLabel(customLabel,true);
   group.append(customLabel);
  }
  let render=()=>{};
  select=choice;
  if(initial.multiple){
   // The search selects one code at a time. Keep the full selection for validation and serialization.
   select=document.createElement('select');
   select.multiple=true;
   select.hidden=true;
   choice.before(select);
   for(const id of initial.ids)select.add(new Option(id,id,true,true));
   const selected=document.createElement('div');
   group.append(selected);
   const change=()=>{
    render();
    select.dispatchEvent(new Event('input',{bubbles:true}));
   };
   render=()=>{
    const labels=new Map(options.map(row=>[String(row.id),row.label]));
    selected.replaceChildren(...[...select.selectedOptions].map(option=>{
     const button=document.createElement('button');
     const name=labels.get(option.value)||option.value;
     button.type='button';button.className='btn secondary';button.textContent=name+' ×';
     button.setAttribute('aria-label',name+' seçimini kaldır');
     button.onclick=()=>{if(current()){option.remove();change();}};
     return button;
    }));
   };
   choice.addEventListener('input',()=>{
    const id=choice.value;
    if(!id||!current())return;
    if(![...select.options].some(option=>option.value===id))select.add(new Option(id,id,true,true));
    choice.value='';
    picker.refresh(options);
    change();
   },{signal});
   render();
  }
  let complete=false;
  const read=async()=>{
   options=await readAttributeOptions(readPage,current,rows=>{
    options=rows;render();picker.refresh(rows);
   });
   complete=true;
   if(current())render();
   return options;
  };
  picker=bindListingOption(choice,{current,signal,...(field.remoteOptions?{read,
   initial:suggest?rows=>!complete||(initial.multiple&&select.selectedOptions.length)?'':suggest(rows):undefined,
   onDefault(){
    if(initial.multiple){
     select.add(new Option(choice.value,choice.value,true,true));
     choice.value='';
     render();
    }
    onDefault();
   }
  }:{items:options})});
 }
 return {id:field.id,group,select,custom,customLabel,required:field.required,stale:initial.stale};
}
