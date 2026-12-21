import {api} from './api.js';
import {listingImageField} from './listing-image-selection.js';
import {normalizeCategorySearch} from './listing-category-dialog.js';
import {esc} from './ui.js';
import {markRequiredLabel} from './listing-draft-details.js';
import {amazonFieldHelp,amazonListingDefaults,cardAttribute} from './listing-card-defaults.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';
import {parseMoneyAmount,displayMoneyAmount} from './money-value.js';
import {confirmAction} from './action-confirmation.js';

export const directDraftImageLimit=12;

const automaticAmazon=new Set(['item_name','product_description','externally_assigned_product_identifier',
 'main_product_image_locator','fulfillment_availability','purchasable_offer']);
const automaticMirakl=new Set(['CATEGORY','SHOP_SKU','TITLE','DESCRIPTION','UNIQUE_IDENTIFIER','MAIN_IMAGE']);
const amazonVerifiedFields=new Set(['brand','country_of_origin','bullet_point','recommended_browse_nodes','supplier_declared_dg_hz_regulation']);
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
 const saved=String(draft?.publicationDraft?.sellerBarcode??'').trim();
 const source=!item.barcode&&hasValidGtin(item.verifiedGtin)?item.verifiedGtin:'';
 const value=saved||(hasCardBarcode?item.barcode:source);
 const hint=saved?'Kayıtlı Çiçeksepeti barkodu':hasCardBarcode?'Stok kartındaki barkod kullanılır.':
  source?'Doğrulanan barkod · '+item.channelGtinSource:'Ürün etiketindeki veya Çiçeksepeti panelindeki barkodu girin.';
 return '<label>Çiçeksepeti ürün barkodu<input name="directSellerBarcode" maxlength="40" autocomplete="off"'+
  (hasCardBarcode?'':' aria-required="true"')+' placeholder="Ürün barkodunu girin" value="'+esc(value)+'"><small class="form-help">'+esc(hint)+'</small></label>';
}

export function directDraftFields(channel,item,detailed=false,draft=null){
 const cicek=channel.id==='ciceksepeti',mirakl=['mediamarkt','teknosa'].includes(channel.id);
 const amazon=channel.id==='amazontr',id=amazon?'amazon-product-types':'direct-categories-'+esc(channel.id);
 return '<div class="stock-category-search '+(amazon?'amazon-type-search':'listing-value-search')+' product-field-wide">'+
  '<label>Pazaryeri kategori yolu *<input type="search" data-direct-search role="combobox" aria-required="true" '+
  'aria-autocomplete="list" aria-controls="'+id+'" aria-expanded="false" autocomplete="off" '+
  'placeholder="Kategori adı veya kodu ile arayın" maxlength="140"></label>'+
  '<div class="stock-category-suggestions" hidden><ul id="'+id+'" role="listbox" aria-label="Pazaryeri kategorileri"></ul><small data-option-count></small></div>'+
  '<small role="status" class="form-help"></small></div>'+
  (amazon&&item.listingDefaults?'<p class="publication-missing product-field-wide" data-seller-conflict role="alert" hidden></p>':'')+
  directDetails(item,cicek,mirakl,draft);
}
const deliveryOptions={
 deliveryType:{caption:'Teslimat tipi',choices:{1:'Servis aracı',2:'Kargo',3:'Kargo ve servis aracı'}},
 deliveryMessageType:{caption:'Teslimat süresi',choices:{1:'Çiçek servisi',4:'Aynı gün kargo',5:'1–3 iş günü',6:'1–5 iş günü',7:'1–7 iş günü',13:'3–5 iş günü',18:'1–2 iş günü',19:'1–10 iş günü'}}
};
function sellerCodeField(name,caption,maxLength){
 const list='listing-seller-values-'+(++optionSequence);
 return '<label>'+caption+' *<input name="'+name+'" maxlength="'+maxLength+'" list="'+list+'" aria-required="true">'+
  '<datalist id="'+list+'"></datalist></label>';
}
function directDetails(item,cicek,mirakl,draft){
 return '<p class="form-help product-field-wide" data-direct-category-status role="status"></p>'+
  listingImageField('directImages',/^https:\/\//.test(item.imageUrl??'')?[item.imageUrl]:[],{maxLength:directDraftImageLimit*2049-1})+
  (cicek?ciceksepetiBarcodeField(item,draft)+Object.entries(deliveryOptions).map(([name,{caption,choices}])=>{
   const saved=draft?.publicationDraft?.[name];
   return listingOptionField({name,caption:caption+' *',required:' aria-required="true"',value:Object.hasOwn(choices,saved)?String(saved):''});
  }).join(''):'')+
  (mirakl?sellerCodeField('directCondition','Ürün durum kodu',30)+
   sellerCodeField('directLogistic','Lojistik sınıfı kodu',50)+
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


const suggestionLimit=10;

// Keep search text separate from the only value that may be sent, the selected marketplace code.
function bindListingSearch(search,{field,current,signal,onSelect,onSearch,onOpen}){
 const group=search.closest('.stock-category-search');
 const popup=group.querySelector('.stock-category-suggestions'),list=group.querySelector('[role=listbox]');
 const summary=group.querySelector('[role=status]'),count=group.querySelector('[data-option-count]');
 const normalize=value=>normalizeCategorySearch(value).replaceAll('_',' ');
 const active=()=>current()&&!signal.aborted;
 let directory=[],results=[],focused=false,expanded=false,index=-1;
 let positioning;
 let selected=field.value;
 search.value=selected;
 function sizePopup(){
  const view=search.ownerDocument?.defaultView;
  if(!view||popup.hidden)return;
  const viewport=view.visualViewport;
  const bottom=viewport?viewport.offsetTop+viewport.height:view.innerHeight;
  const panel=search.closest('.marketplace-listing-dialog>.product-channel-content,.product-workspace-panels');
  const edge=Math.min(bottom,panel?.getBoundingClientRect().bottom??bottom);
  const space=Math.floor(edge-popup.getBoundingClientRect().top-6);
  popup.style.setProperty('--listing-suggestion-space',Math.max(84,space)+'px');
  if(positioning)return;
  positioning=new AbortController();
  const listener={passive:true,signal:positioning.signal};
  panel?.addEventListener('scroll',sizePopup,listener);
  view.addEventListener('resize',sizePopup,listener);
  viewport?.addEventListener('resize',sizePopup,listener);
  viewport?.addEventListener('scroll',sizePopup,listener);
 }
 function close(){
  positioning?.abort();positioning=null;
  expanded=false;popup.hidden=true;index=-1;
  search.setAttribute('aria-expanded','false');search.removeAttribute('aria-activedescendant');
 }
 function updateCount(){
  const more=list.children.length<results.length;
  list.dataset.more=String(more);
  count.textContent=results.length+' sonuç'+(more?' · Devamı için kaydırın.':'');
 }
 function appendPage(){
  const offset=list.children.length;
  const options=results.slice(offset,offset+suggestionLimit).map((row,n)=>{
   const option=document.createElement('li');
   option.id=list.id+'-'+(offset+n);option.dataset.index=String(offset+n);
   option.setAttribute('role','option');option.setAttribute('aria-selected',String(row.id===selected));
   option.setAttribute('aria-setsize',String(results.length));option.setAttribute('aria-posinset',String(offset+n+1));
   option.textContent=row.path;
   return option;
  });
  list.append(...options);
  updateCount();
 }
 function show(){
  if(!active()||!focused||!expanded)return;
  index=-1;search.removeAttribute('aria-activedescendant');
  list.replaceChildren();appendPage();popup.scrollTop=0;
  popup.hidden=!results.length;search.setAttribute('aria-expanded',String(!popup.hidden));
  sizePopup();
 }
 function choose(position){
  const row=results[position];
  if(!row||!active()||!expanded||search.matches(':disabled'))return;
  selected=row.id;search.value=row.path;
  search.setCustomValidity('');summary.textContent='';close();
  onSelect(row);
  field.dispatchEvent(new Event('change',{bubbles:true}));
 }
 function local(){
  if(selected||!search.value.trim())return directory;
  const phrase=normalize(search.value),words=phrase.split(/\s+/);
  const exact=[],prefix=[],other=[];
  for(const row of directory){
   const name=normalize(row.path),code=normalize(row.id),text=name+' '+code;
   if(!words.every(word=>text.includes(word)))continue;
   if(name===phrase||code===phrase)exact.push(row);
   else if(name.startsWith(phrase)||code.startsWith(phrase))prefix.push(row);
   else other.push(row);
  }
  return [...exact,...prefix,...other];
 }
 function display(rows,message=''){
  results=rows;
  summary.textContent=message;show();
 }
 function refresh(items,suggestions=[],message=''){
  if(!active())return;
  directory=items;
  if(field.value!==selected){selected=field.value;search.value=selected;search.setCustomValidity('');}
  const matches=local();
  const ordered=search.value&&!selected?[...matches,...suggestions]:[...suggestions,...matches];
  const rows=suggestions.length?[...new Map(ordered.map(row=>[row.id,row])).values()]:matches;
  const saved=selected&&rows.find(row=>row.id===selected);
  if(saved)search.value=saved.path;
  // New pages may arrive while the user is navigating. Keep rendered rows in place.
  if(expanded&&(index>=0||popup.scrollTop>0)){
   const rendered=results.slice(0,list.children.length);
   const remaining=new Map(rows.map(row=>[row.id,row]));
   if(rendered.every(row=>remaining.delete(row.id))){
    results=[...rendered,...remaining.values()];updateCount();summary.textContent='';return;
   }
  }
  display(rows,rows.length?'':message);
 }
 function open(){
  focused=true;expanded=true;
  if(selected)display(directory);else show();
  onOpen?.();
 }
 search.addEventListener('focus',()=>{if(selected)search.select();open();},{signal});
 search.addEventListener('click',()=>{if(popup.hidden)open();},{signal});
 search.addEventListener('blur',()=>{focused=false;close();},{signal});
 search.addEventListener('input',()=>{
  if(!active())return;
  const previous=selected;
  selected='';
  if(previous)onSelect(null);
  search.setCustomValidity(search.value.trim()?'Listeden bir seçenek seçin.':'');
  expanded=true;
  const rows=local();
  display(rows,!rows.length&&directory.length?'Eşleşen seçenek bulunamadı.':'');
  onSearch?.(false);
 },{signal});
 search.addEventListener('keydown',event=>{
  if(event.key==='Enter'&&!event.isComposing){event.preventDefault();event.stopPropagation();}
  if(event.isComposing||!active())return;
  if(event.key==='Escape'&&!popup.hidden){event.preventDefault();event.stopPropagation();close();return;}
  if(event.key==='Enter'){
   if(selected&&index<0)close();
   else if(!popup.hidden)choose(index<0?0:index);
   else{open();onSearch?.(true);}
   return;
  }
  if(!['ArrowDown','ArrowUp'].includes(event.key))return;
  event.preventDefault();
  if(popup.hidden)open();
  if(!results.length)return;
  if(index>=0)list.children[index].setAttribute('aria-selected',String(results[index].id===selected));
  const step=event.key==='ArrowDown'?1:-1;
  index=Math.min(results.length-1,Math.max(0,index+step));
  if(index>=list.children.length)appendPage();
  const option=list.children[index];
  option.setAttribute('aria-selected','true');search.setAttribute('aria-activedescendant',option.id);
  // Do not scroll the editor or its parent dialog when the highlighted option changes.
  const box=option.getBoundingClientRect?.(),area=popup.getBoundingClientRect?.();
  if(box&&area){
   const bottom=area.bottom-(count.offsetHeight||0);
   if(box.bottom>bottom)popup.scrollTop+=box.bottom-bottom;
   else if(box.top<area.top)popup.scrollTop-=area.top-box.top;
  }
 },{signal});
 popup.addEventListener('scroll',()=>{
  if(active()&&expanded&&popup.scrollTop>0&&list.children.length<results.length&&
   popup.scrollTop+popup.clientHeight>=popup.scrollHeight-24)appendPage();
 },{signal,passive:true});
 list.addEventListener('mousedown',event=>event.preventDefault(),{signal});
 list.addEventListener('click',event=>{
  const option=event.target.closest('[data-index]');
  if(option&&list.contains(option))choose(Number(option.dataset.index));
 },{signal});
 signal.addEventListener('abort',close,{once:true});
 return {refresh,close,summary};
}

function exactSellerCategory(rows,name){
 const normalize=value=>String(value??'').normalize('NFC').trim().toLocaleLowerCase('tr-TR').replace(/\s+/g,' ');
 const parts=value=>normalize(value).split(/\s*›\s*|\s+[>/]\s+/);
 const desired=parts(name);
 if(!desired.at(-1))return null;
 const matches=rows.filter(row=>{
  const path=parts(row.path);
  return desired.length===1?(path.at(-1)===desired[0]||normalize(row.label)===desired[0]):
   path.join(' › ')===desired.join(' › ');
 });
 return matches.length===1?matches[0]:null;
}

// Resolve only this expanded channel's seller settings. Late results may offer choices,
// but must never replace saved values, manual edits or a deliberately cleared field.
function bindSellerDefaults({form,categoryId,search,run,signal,active,listingDefaults,directory,select}){
 if(!listingDefaults)return null;
 const fields=[
  ['directCondition','condition','conditions'],['directLogistic','logisticClass','logistics'],['directLeadTime','leadTime']
 ].map(([name,key,choices])=>({field:form.elements.namedItem(name),key,choices})).filter(({field})=>field);
 const edited=new Set();
 for(const field of [search,categoryId,...fields.map(row=>row.field)]){
  for(const type of ['input','change'])field.addEventListener(type,()=>edited.add(field),{signal});
 }
 const missing=field=>!edited.has(field)&&!field.value.trim()&&!field.matches(':disabled');
 const available=field=>missing(field)&&field.ownerDocument?.activeElement!==field;
 let attempted=false,settings=null,applied=false,failed=false;
 return async function apply(reopened=false){
  if(!active())return;
  if(reopened&&failed){attempted=false;failed=false;}
  if(!attempted){
   attempted=true;
   if(!missing(categoryId)&&!fields.some(({field})=>missing(field)))return;
   try{settings=await run('seller-defaults')??{};}
   catch{failed=true;return;}
  }
  if(!active()||!settings)return;
  if(settings.conflictBarcode){
   const warning=form.querySelector('[data-seller-conflict]');
   if(warning){
    warning.hidden=false;
    warning.textContent='Amazon bu stok kodu için '+settings.conflictBarcode+' barkodunu döndürdü. Kartın barkodu farklı. Ürün eşleşmesini kontrol edin.';
   }
   return;
  }
  if(!applied){
   applied=true;
   for(const {field,key,choices} of fields){
    if(choices&&field.list&&Array.isArray(settings[choices])){
     const options=new Map();
     for(const row of settings[choices]){
      const code=typeof row?.code==='string'?row.code.trim():'';
      if(!code||code.length>field.maxLength||options.has(code))continue;
      const option=document.createElement('option');
      option.value=code;option.label=String(row.label||code);
      options.set(code,option);
     }
     field.list.replaceChildren(...options.values());
    }
    const value=settings[key];
    if(!available(field)||(key==='leadTime'?(!Number.isInteger(value)||value<0||value>30):
     (typeof value!=='string'||!value.trim()||value.trim().length>field.maxLength)))continue;
    field.value=String(value).trim();
    field.dispatchEvent(new Event('change',{bubbles:true}));
    acceptDialogFieldDefaults(form,[field.name],{reorder:true});
   }
  }
  if(!available(categoryId)||!available(search))return;
  const id=typeof settings.categoryId==='string'?settings.categoryId.trim():'';
  const name=settings.categoryName||listingDefaults.categoryName;
  const match=id?{id,path:settings.categoryName||id}:exactSellerCategory(directory(),name);
  if(!match?.id||typeof match.id!=='string'||match.id.length>120){
   if(Array.isArray(settings.conditions)&&directory().length){
    const hint=form.querySelector('[data-direct-category-status]');
    if(hint&&!hint.textContent)hint.textContent='Bu ürün için tek bir kategori doğrulanamadı. Kategori adı veya koduyla arayın.';
   }
   return;
  }
  select(match);
  categoryId.dispatchEvent(new Event('change',{bubbles:true}));
  acceptDialogFieldDefaults(form,['categoryId'],{reorder:true});
 };
}

export function bindDirectCategories({form,details,categoryId,search,run,alive,signal,onSelect,isAmazon,listingDefaults}){
 const title=form.elements.namedItem('title');
 const active=()=>alive()&&!signal.aborted&&details.open;
 let directory=[],pending=null,revision=0,timer;
 const searchBox=bindListingSearch(search,{field:categoryId,current:active,signal,
  onSelect(row){
   // Replacing a saved path while its first directory request is pending still needs that directory.
   if(isAmazon||row)++revision;
   clearTimeout(timer);categoryId.value=row?.id??'';onSelect();
  },
  onSearch:schedule
 });
 const applyDefaults=bindSellerDefaults({form,categoryId,search,run,signal,active,listingDefaults,directory:()=>directory,select(row){
  categoryId.value=row.id;
  searchBox.refresh(directory,[row]);
  onSelect();
 }});
 async function load(){
  if(!active())return;
  const serial=++revision;
  const keyword=categoryId.value?'':search.value.trim(),itemName=title?.value.trim().slice(0,500);
  searchBox.summary.textContent=isAmazon?'Amazon ürün tipleri alınıyor…':'Kategoriler yükleniyor…';
  if(!directory.length&&!pending){
   pending=run('categories').then(({items})=>{directory=items;}).finally(()=>{pending=null;});
  }
  const filter=!isAmazon?null:keyword.length>=2?{keyword}:!keyword&&itemName&&!categoryId.value?{itemName}:null;
  const [all,top]=await Promise.allSettled([pending,filter?run('categories',filter):null]);
  if(!active()||serial!==revision)return;
  const message=all.status==='rejected'||top.status==='rejected'?
   'Kategoriler alınamadı. Tekrar aramak için Enter’a basın.':'Eşleşen kategori bulunamadı.';
  searchBox.refresh(directory,top.value?.items??[],message);
  void applyDefaults?.();
 }
 function schedule(immediate=false){
  if(!isAmazon&&(directory.length||pending))return;
  ++revision;clearTimeout(timer);
  if(immediate)void load();
  else timer=setTimeout(()=>void load(),350);
 }
 if(isAmazon)title?.addEventListener('change',()=>{if(!search.value.trim()&&!categoryId.value)schedule();},{signal});
 signal.addEventListener('abort',()=>clearTimeout(timer),{once:true});
 function initialize(){
  if(!details.open){++revision;clearTimeout(timer);searchBox.close();return;}
  void applyDefaults?.(true);
  if(!directory.length||isAmazon&&!categoryId.value)void load();
  else searchBox.refresh(directory);
 }
 details.addEventListener('toggle',initialize,{signal});
 if(details.open)initialize();
}

let optionSequence=0;

// Caption, name and current value are escaped by the same renderer as the other field types.
export function listingOptionField({name,caption,required='',value='',code='',role=''}){
 const id='listing-values-'+(++optionSequence);
 return '<div data-value-picker class="stock-category-search listing-value-search"><label>'+caption+
  '<input type="search" data-value-search role="combobox" aria-autocomplete="list" aria-controls="'+id+
  '" aria-expanded="false" autocomplete="off" placeholder="Seçin veya arayın"'+required+'></label>'+
  '<select hidden name="'+name+'" data-value-list="'+esc(code)+'" data-value-role="'+esc(role)+'"><option value=""></option>'+
  (value?'<option value="'+value+'" selected>'+value+'</option>':'')+'</select>'+
  '<div class="stock-category-suggestions" hidden><ul id="'+id+'" role="listbox" aria-label="Seçenekler"></ul><small data-option-count></small></div>'+
  '<small class="form-help" role="status"></small></div>';
}

export function bindListingOption(select,{items,current,signal,read,initial,onDefault}){
 const search=select.closest('[data-value-picker]').querySelector('[data-value-search]');
 let loaded=false,loading=false,edited=false;
 const active=()=>current()&&!signal.aborted;
 const set=row=>{
  if(row&&![...select.options].some(option=>option.value===row.id))select.add(new Option(row.path,row.id));
  select.value=row?.id??'';
 };
 const picker=bindListingSearch(search,{field:select,current:active,signal,onSelect(row){
  edited=true;set(row);select.dispatchEvent(new Event('input',{bubbles:true}));
 },onSearch:()=>{edited=true;},onOpen:load});
 function fill(values){
  if(!active())return;
  const rows=values.map(row=>({id:String(row.id),path:String(row.label||row.path||row.id)}));
  const suggested=!select.value&&!edited&&initial?.(values);
  const matched=suggested&&rows.find(row=>row.id===suggested);
  if(matched){set(matched);onDefault?.();}
  loaded=true;
  picker.refresh(rows,[],'Eşleşen seçenek bulunamadı.');
 }
 async function load(){
  if(!active()||loading||loaded||!read)return;
  loading=true;picker.summary.textContent='Seçenekler yükleniyor…';
  try{fill(await read());}
  catch{loaded=false;if(active())picker.summary.textContent='Seçenekler alınamadı. Yeniden denemek için alana dokunun.';}
  finally{loading=false;}
 }
 if(items)fill(items);
 else if(select.value||initial)void load();
 return {...picker,refresh:fill};
}

const amazonFingerprint=value=>typeof value==='string'&&/^[a-f0-9]{64}$/.test(value);

// Offer-only publication uses the card and the displayed terms, never the catalog editor's draft.
export function bindAmazonPublication({form,details,actions,item,preview,submit,result,detailed,alive,signal,version,
 request,confirm=confirmAction,refresh}){
 const panel=document.createElement('fieldset');
 panel.hidden=true;
 panel.innerHTML='<legend>Amazon kataloğundaki ürünü satışa aç</legend>'+
  '<div class="manual-field-grid"><p class="form-help">Kartın barkoduyla eşleşen ürünü arayın. Yukarıdaki stok ve satış fiyatı kullanılır. Amazon’daki görseller ve özellikler korunur.</p>'+
  '<label>Marka <input data-amazon-offer-brand aria-required="true" maxlength="180" autocomplete="off"></label>'+
  '<button type="button" class="btn secondary" data-amazon-offer-preview>Amazon’da eşleşme ara</button>'+
  '<p class="form-help" role="status" data-amazon-offer-result></p></div>';
 actions.prepend(panel);
 const brand=panel.querySelector('[data-amazon-offer-brand]'),lookup=panel.querySelector('[data-amazon-offer-preview]');
 const note=panel.querySelector('[data-amazon-offer-result]');
 brand.value=item.brandConflict?'':String(item.brand??'').trim();
 brand.readOnly=Boolean(brand.value);
 let state=null,proof=null,revision=0,busy=false;
 const active=()=>alive()&&!signal.aborted&&details.open;
 const snapshot=()=>JSON.stringify([version(),revision,...Array.from(form.elements,field=>[field.name,field.value,field.checked])]);
 const validProof=()=>proof&&proof.snapshot===snapshot();
 function render(){
  const full=state?.amazonListingPreviewAvailable===true;
  const blocked=busy||!state||Boolean(state.job);
  panel.hidden=state?.amazonOfferAvailable!==true||Boolean(state.job);
  lookup.disabled=blocked||panel.hidden;
  preview.hidden=submit.hidden=detailed&&!full;
  preview.disabled=blocked;
  submit.disabled=blocked||!(state?.ready===true||full&&validProof());
  if(full){
   preview.textContent='Yeni ürünü doğrula';
   submit.textContent='Yeni ürünü gönder';
   submit.title=submit.disabled&&!blocked?'Önce güncel taslağı Amazon’da doğrulayın.':'';
  }
 }
 function invalidate(){
  revision++;
  if(proof)result.textContent='Taslak değişti. Yeni ürünü tekrar doğrulayın.';
  proof=null;
  note.textContent='';
  render();
 }
 for(const type of ['input','change'])form.addEventListener(type,invalidate,{signal});
 details.addEventListener('toggle',()=>{if(!details.open){state=null;invalidate();}},{signal});
 function terms(){
  const quantity=Number(form.elements.namedItem('quantity').value);
  const priceCents=parseMoneyAmount(form.elements.namedItem('price').value);
  if(!brand.value.trim())throw new Error('Ürünün markasını girin.');
  if(item.barcode?.length!==13||!hasValidGtin(item.barcode))throw new Error('Kartta geçerli bir EAN-13 barkodu gerekiyor.');
  if(!Number.isInteger(quantity)||quantity<1||quantity>100000000||priceCents<1)
   throw new Error('Stok adedi ve satış fiyatı sıfırdan büyük olmalı.');
  return {version:version(),quantity,priceCents,brand:brand.value.trim()};
 }
 lookup.onclick=async()=>{
  if(!active()||busy||lookup.disabled||panel.hidden)return;
  busy=true;render();
  try{
   const input=terms(),stamp=snapshot();
   const current=()=>active()&&!panel.hidden&&stamp===snapshot()&&input.brand===brand.value.trim();
   note.textContent='Amazon Türkiye kataloğu ve satış koşulları kontrol ediliyor…';
   const match=await request({action:'amazon-offer-preview',...input});
   if(!current())return;
   if(match?.status!=='valid'||!amazonFingerprint(match.fingerprint)||typeof match.asin!=='string'||!/^[A-Z0-9]{10}$/.test(match.asin)||
    match.sku!==item.sku||match.barcode!==item.barcode||match.quantity!==input.quantity||match.priceCents!==input.priceCents||
    typeof match.brand!=='string'||match.brand.trim().toLowerCase()!==input.brand.toLowerCase()||
    typeof match.title!=='string'||!match.title.trim())throw new Error('Amazon eşleşmesi stok kartı ve satış bilgileriyle doğrulanamadı.');
   const summary=match.title+' · '+match.brand+' · ASIN '+match.asin+' · SKU '+match.sku+' · EAN '+match.barcode+
    ' · '+match.quantity+' adet · '+displayMoneyAmount(match.priceCents)+' ₺';
   note.textContent=summary;
   const confirmed=await confirm(summary+'. Aynı ürün olduğunu doğruluyor ve bu koşullarla Amazon Türkiye’de satışa açmak istiyor musunuz?',
    {heading:'Amazon ürününü karşılaştırın',scope:item.title,approveLabel:'Onayla ve satışa gönder'});
   if(!confirmed||!current())return;
   note.textContent='Amazon satış isteği gönderiliyor…';
   const job=await request({action:'amazon-offer-submit',...input,confirmed:true,fingerprint:match.fingerprint,asin:match.asin});
   if(active()){state={...state,job};note.textContent=messages[job?.state]??'Gönderim sonucu kontrol ediliyor.';void refresh();}
  }catch(error){if(active())note.textContent=error.message;}
  finally{busy=false;if(alive())render();}
 };
 return {
  update(next){state=next;if(!state?.amazonListingPreviewAvailable||state.job)proof=null;render();},
  start(action){
   if(!active()||busy||(action==='submit'?submit:preview).disabled)return null;
   const verified=action==='submit'&&validProof();
   if(action==='submit'&&!verified&&!state?.ready){invalidate();result.textContent='Önce güncel taslağı tekrar doğrulayın.';return null;}
   const grant=verified?{fingerprint:proof.fingerprint,submissionId:proof.submissionId}:{};
   proof=null;busy=true;render();
   return grant;
  },
  snapshot,
  review(data,stamp){
   if(!active()||stamp!==snapshot())throw new Error('Taslak değişti. Yeni ürünü tekrar doğrulayın.');
   if(data.status!=='valid'||!state?.amazonListingPreviewAvailable)return;
   if(!amazonFingerprint(data.fingerprint)||typeof data.submissionId!=='string'||!/^[a-zA-Z0-9_-]{1,100}$/.test(data.submissionId))
    throw new Error('Amazon ürün doğrulama kaydı alınamadı.');
   proof={fingerprint:data.fingerprint,submissionId:data.submissionId,snapshot:stamp};
  },
  finish(){busy=false;render();}
 };
}

export function mountDirectListing(form,{company,item,channel,draft,alive,signal,version,ensureSaved,detailed=false}){
 const details=form.closest('details');
 const search=form.querySelector('[data-direct-search]');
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
 let optionListeners;
 signal.addEventListener('abort',()=>optionListeners?.abort(),{once:true});
 const categoryValues=new Map(draft?.categoryId?[[draft.categoryId,defaults.fields??{}]]:[]);
 let validationCategory='',missingFields=new Set();
 let renderedCategory='',loadingCategory='';
 let schemaRequiresDescription=false;
 let categoryRequest=0,publishing=false;
 const run=(action,extra={},requestSignal=signal)=>api(base+'&'+new URLSearchParams({action,...extra}),'GET',undefined,{signal:requestSignal});
 if(draft?.publicationDraft)form.elements.directImages.value=directDraftImages(defaults).join('\n');
 if(isCiceksepeti)for(const [name,{choices}] of Object.entries(deliveryOptions)){
  const field=form.elements.namedItem(name);
  if(field)bindListingOption(field,{items:Object.entries(choices).map(([id,label])=>({id,label})),current:alive,signal});
 }
 for(const [name,key] of Object.entries({directCondition:'condition',directLogistic:'logisticClass',directLeadTime:'leadTime'})){
  const field=form.elements.namedItem(name);
  if(field&&defaults[key]!=null)field.value=defaults[key];
 }
 function markMissingFields(){
  if(!isCiceksepeti){
   const previewRequiresDescription=isAmazon&&validationCategory===renderedCategory&&missingFields.has('product_description');
   markRequiredLabel(descriptionLabel,schemaRequiresDescription||previewRequiresDescription);
  }
  for(const field of grid.querySelectorAll('[name^="direct."]')){
   const control=field.closest('[data-value-picker]')?.querySelector('[data-value-search]')??field;
   const label=control.closest('label');
   if(!label||control.closest('[hidden]'))continue;
   const conditional=field.hasAttribute('data-provider-required');
   if(validationCategory===renderedCategory&&missingFields.has(field.name.slice(7))){
    control.setAttribute('aria-invalid','true');
    if(!label.querySelector('.listing-required-mark:not([hidden])')){
     markRequiredLabel(label,true);
     field.setAttribute('data-provider-required','');
    }
   }else{
    control.removeAttribute('aria-invalid');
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
  if(field.name?.startsWith('direct.')&&field.value.trim()){
   const control=field.closest('[data-value-picker]')?.querySelector('[data-value-search]')??field;
   control.removeAttribute('aria-invalid');
  }
 },{signal});
 async function loadFields(){
  if(categoryId.value&&categoryId.value===loadingCategory)return;
  const selected=categoryId.value,serial=++categoryRequest;
  loadingCategory=selected;
  optionListeners?.abort();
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
  if(!selected){info.textContent='';return;}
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
   if(isAmazon)amazonListingDefaults(manual,item,saved);
   if(item.sourceFeatures){
    for(const field of manual){
     if(isAmazon&&amazonVerifiedFields.has(field.id))continue;
     if(Object.hasOwn(saved,field.id)||field.type==='json'||field.codeOnly||field.valuesList)continue;
     const value=cardAttribute({...field,custom:!field.options?.length},item,selected);
     if(value)saved[field.id]=value;
    }
   }
   optionListeners=new AbortController();
   grid.innerHTML=manual.map(field=>{
    const name='direct.'+esc(field.id),caption=esc(field.label)+(field.required?' *':'');
    const required=field.required?' aria-required="true"':'';
    const value=esc(saved[field.id]??'');
    if(field.options?.length||field.valuesList){
     listedFields.set('direct.'+field.id,field);
     return listingOptionField({name,caption,required,value,code:field.valuesList||'@'+field.id,role:field.role});
    }
    if(field.type==='json')return '<label>'+caption+'<textarea name="'+name+'"'+required+' rows="2" maxlength="16000" placeholder="Amazon JSON dizisi">'+value+'</textarea>'+
     (field.description?'<small>'+esc(field.description)+'</small>':'')+'</label>';
    const fallback=isAmazon&&field.id==='brand'&&!item.brandConflict&&!Object.hasOwn(saved,field.id)?esc(item.brand??''):'';
    return '<label>'+caption+'<input name="'+name+'"'+required+' maxlength="2000" value="'+(value||fallback)+'"></label>';
   }).join('');
   if(isAmazon)amazonFieldHelp(grid);
   renderedCategory=selected;
   grid.dataset.ready='true';
   info.textContent=manual.length?'':'Bu kategori için elle doldurulacak özellik bulunamadı.';
   grid.querySelectorAll('label').forEach(label=>markRequiredLabel(label));
   markMissingFields();
   if(item.sourceFeatures||item.listingDefaults)acceptDialogFieldDefaults(form,[],{reorder:true});
   for(const select of grid.querySelectorAll('[data-value-list]')){
    const field=listedFields.get(select.name),code=select.dataset.valueList;
    const allowDefault=!Object.hasOwn(saved,field.id)&&!(isAmazon&&amazonVerifiedFields.has(field.id))&&
     !(field.role==='BRAND'&&item.brandConflict);
    const mayPrefill=allowDefault&&item.sourceFeatures&&!field.codeOnly&&
     Boolean(cardAttribute({...field,custom:true,options:[]},item,selected));
    const brand=allowDefault&&field.role==='BRAND'&&item.brand;
    bindListingOption(select,{current:()=>alive()&&serial===categoryRequest,signal:optionListeners.signal,
     items:field.options?.length?field.options:null,
     async read(){
      if(!cache.has(code))cache.set(code,run('values',{code}).catch(error=>{cache.delete(code);throw error;}));
      return (await cache.get(code)).items;
     },
     initial:mayPrefill||brand?items=>{
      const match=mayPrefill&&cardAttribute({...field,options:items,custom:false},item,selected);
      if(match)return match;
      const brands=brand?items.filter(row=>normalizeCategorySearch(row.label)===normalizeCategorySearch(item.brand)):[];
      return brands.length===1?brands[0].id:'';
     }:null,
     onDefault(){acceptDialogFieldDefaults(form,[select.name],{reorder:true});}
    });
   }
  }catch(error){
   if(!alive()||serial!==categoryRequest)return;
   const retry=document.createElement('button');
   retry.type='button';retry.className='btn';retry.textContent='Özellikleri yeniden yükle';
   retry.onclick=()=>void loadFields();
   info.replaceChildren(error.message+' ',retry);
  }finally{if(serial===categoryRequest)loadingCategory='';}
 }
 bindDirectCategories({form,details,categoryId,search,run,alive,signal,isAmazon,onSelect:()=>void loadFields(),
  listingDefaults:['amazontr','mediamarkt','teknosa'].includes(channel.id)?item.listingDefaults:null});
 function clearSavedStatus(){
  const status=details.querySelector('[data-editor-status]');
  if(status?.textContent==='İlan taslağı kaydedildi.')status.textContent='';
 }
 search.addEventListener('focus',clearSavedStatus,{signal});
 search.addEventListener('input',clearSavedStatus,{signal});
 details.addEventListener('toggle',()=>{
  if(!details.open)return;
  if(categoryId.value&&grid.dataset.ready!=='true'&&renderedCategory!==categoryId.value)void loadFields();
  void updateJob();
 },{signal});
 const amazon=isAmazon?bindAmazonPublication({form,details,actions,item,preview,submit,result,detailed,alive,signal,version,
  request:body=>api(base,'POST',{provider:channel.id,...body},{signal}),refresh:updateJob}):null;
 let checkTimer,jobRead=0;
 async function updateJob(){
  if(!alive()||!details.open)return;
  const read=++jobRead;
  try{
   const state=await api(base,'GET',undefined,{signal});
   if(!alive()||!details.open||read!==jobRead)return;
   const status=state.job?.state;
   job.textContent=status?(messages[status]??'Gönderim sonucu bekleniyor'):'';
   submit.title=!state.ready&&!status?'Bu mağazada ilan gönderimi henüz etkinleştirilmedi.':'';
   submit.disabled=!state.ready||Boolean(status);
   amazon?.update(state);
   if(['queued','sending','waiting','stock_required','stock_sending','stock_waiting'].includes(status))
    {clearTimeout(checkTimer);checkTimer=setTimeout(updateJob,10000);}
  }catch(error){if(alive()&&read===jobRead){job.textContent=error.message;amazon?.update(null);}}
 }
 async function perform(action){
  if(!alive()||publishing)return;
  if(categoryId.value&&renderedCategory!==categoryId.value){
   result.textContent='Kategori alanları yüklenince doğrulamayı yeniden başlatın.';
   return;
  }
  const grant=amazon?amazon.start(action):{};
  if(!grant)return;
  publishing=true;preview.disabled=true;submit.disabled=true;result.replaceChildren();
  try{
   if((!grant.fingerprint&&!await ensureSaved())||!alive())return;
   const stamp=amazon?.snapshot();
   const changed=await api(base,'POST',{provider:channel.id,action,version:version(),confirmed:action==='submit',...grant},{signal});
   if(!alive())return;
   if(action==='preview')amazon?.review(changed,stamp);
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
  finally{publishing=false;if(alive()){preview.disabled=false;amazon?.finish();void updateJob();}}
 }
 preview.onclick=()=>void perform('preview');
 submit.hidden=detailed;
 if(detailed)preview.hidden=true;
 submit.onclick=()=>{if(window.confirm(channel.label+' için bu stok kartından canlı ilan gönderilsin mi?'))void perform('submit');};
 return setPreviewIssues;
}
