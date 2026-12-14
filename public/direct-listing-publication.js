import {api} from './api.js';
import {bindListingCategoryDialog} from './listing-category-dialog.js';
import {esc,icon} from './ui.js';
import {markRequiredLabel} from './listing-draft-details.js';

const automaticAmazon=new Set(['item_name','product_description','externally_assigned_product_identifier',
 'main_product_image_locator','fulfillment_availability','purchasable_offer']);
const automaticMirakl=new Set(['CATEGORY','SHOP_SKU','TITLE','DESCRIPTION','UNIQUE_IDENTIFIER','MAIN_IMAGE']);
const messages={queued:'Sırada',sending:'Pazaryerine gönderiliyor',waiting:'Pazaryeri sonucu bekleniyor',
 approved:'Pazaryerinde doğrulandı',rejected:'Pazaryeri reddetti',uncertain:'Sonuç doğrulanamadı',
 catalog_required:'Katalog işleme tamamlandı. Satış teklifi henüz doğrulanmadı.',
 stock_required:'Katalog eşleşti. Satış teklifi sırada.',stock_sending:'Satış teklifi gönderiliyor',
 stock_waiting:'Satış teklifi doğrulanıyor',action_required:'Pazaryeri incelemesi gerekiyor'};

export function directDraftFields(channel,item,detailed=false){
 const cicek=channel.id==='ciceksepeti',mirakl=['mediamarkt','teknosa'].includes(channel.id);
 const picker=detailed?'<div class="product-field-wide listing-category-bar"><button type="button" class="btn" data-direct-dialog>'+
  icon('search')+' Kategori seç</button><button type="button" class="btn" data-direct-refresh>☰ Özellikleri yenile</button>'+
  '<span data-direct-path></span></div><input data-direct-search type="hidden"><select data-direct-category hidden></select>':null;
 return (picker??('<label class="product-field-half">Kategori ara<input type="search" data-direct-search></label>'+
  '<label class="product-field-half">Pazaryeri kategori yolu *<select data-direct-category><option value="">Kategori seçin</option></select></label>'))+directDetails(item,cicek,mirakl);
}
function directDetails(item,cicek,mirakl){
 return '<p class="form-help product-field-wide" data-direct-category-status role="status"></p>'+
  '<label class="product-field-half">Ürün görseli *<input type="text" name="directImage" inputmode="url" maxlength="2048" value="'+esc(/^https:\/\//.test(item.imageUrl??'')?item.imageUrl:'')+'"></label>'+
  (cicek?'<label>Teslimat tipi *<select name="deliveryType"><option value="">Seçin</option><option value="1">Servis aracı</option><option value="2">Kargo</option><option value="3">Kargo ve servis aracı</option></select></label>'+
   '<label>Teslimat süresi *<select name="deliveryMessageType"><option value="">Seçin</option><option value="1">Çiçek servisi</option><option value="4">Aynı gün kargo</option><option value="5">1–3 iş günü</option><option value="18">1–2 iş günü</option></select></label>':'')+
  (mirakl?'<label>Ürün durum kodu *<input name="directCondition" maxlength="30"></label>'+
   '<label>Lojistik sınıfı kodu *<input name="directLogistic" maxlength="50"></label>'+
   '<label>Kargoya hazırlık süresi (gün) *<input name="directLeadTime" type="number" min="0" max="30" step="1"></label>':'')+
  '<fieldset data-direct-fields class="product-field-wide"><legend>Kategori özellikleri</legend><div class="manual-field-grid" data-direct-fields-grid></div></fieldset>';
}

export function directDraftData(form){
 const source=new FormData(form),number=name=>source.get(name)?Number(source.get(name)):null;
 return {image:source.get('directImage')??'',deliveryType:number('deliveryType'),deliveryMessageType:number('deliveryMessageType'),
  condition:source.get('directCondition')??'',logisticClass:source.get('directLogistic')??'',leadTime:number('directLeadTime'),
  waitingForFields:form.querySelector('[data-direct-fields-grid]').dataset.ready!=='true',
  fields:Object.fromEntries([...source].filter(([name])=>name.startsWith('direct.')).map(([name,value])=>[name.slice(7),value]))};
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
 const cache=new Map();
 const categoryValues=new Map(draft?.categoryId?[[draft.categoryId,defaults.fields??{}]]:[]);
 let renderedCategory='';
 let choices=[],directoryLoaded=false,categoryRequest=0,searchRequest=0,publishing=false;
 const run=(action,extra={},requestSignal=signal)=>api(base+'&'+new URLSearchParams({action,...extra}),'GET',undefined,{signal:requestSignal});
 for(const [name,key] of Object.entries({directImage:'image',deliveryType:'deliveryType',deliveryMessageType:'deliveryMessageType',
  directCondition:'condition',directLogistic:'logisticClass',directLeadTime:'leadTime'})){
  const field=form.elements.namedItem(name);
  if(field&&defaults[key]!=null)field.value=defaults[key];
 }
 function renderChoices(){
  const value=categoryId.value;
  const keyword=search.value.trim().toLocaleLowerCase('tr');
  const visible=isAmazon||!keyword?choices:choices.filter(row=>row.path.toLocaleLowerCase('tr').includes(keyword)||row.id.includes(keyword));
  category.replaceChildren(new Option('Kategori seçin',''),...visible.map(row=>new Option(row.path,row.id)));
  if(value&&![...category.options].some(option=>option.value===value))category.add(new Option(value,value));
  category.value=value;
 }
 async function loadDirectory(force=false){
  if(directoryLoaded&&!force)return;
  const keyword=search.value.trim();
  if(isAmazon&&keyword.length<2){info.textContent='Amazon ürün tipini aramak için en az iki karakter girin.';return;}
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
  if(renderedCategory){
   categoryValues.set(renderedCategory,Object.fromEntries([...grid.querySelectorAll('[name^="direct."]')]
    .map(control=>[control.name.slice(7),control.value])));
  }
  renderedCategory='';
  grid.dataset.ready='false';
  grid.replaceChildren();
  if(!selected)return;
  info.textContent='Kategori özellikleri yükleniyor…';
  try{
   const {fields}=await run('category-fields',{category:selected});
   if(!alive()||serial!==categoryRequest)return;
   const manual=fields.filter(field=>!automaticMirakl.has(field.role)&&!(isAmazon&&automaticAmazon.has(field.id)))
    .sort((a,b)=>Number(b.required)-Number(a.required));
   const saved=categoryValues.get(selected)??{};
   const localOptions=new Map();
   grid.innerHTML=manual.map(field=>{
    const name='direct.'+esc(field.id),caption=esc(field.label)+(field.required?' *':'');
    const value=esc(saved[field.id]??'');
    if(field.options?.length&&field.options.length<=60)return '<label>'+caption+'<select name="'+name+'"><option value="">Seçin</option>'+
     field.options.map(option=>'<option value="'+esc(option.id)+'" '+(saved[field.id]===option.id?'selected':'')+'>'+esc(option.label)+'</option>').join('')+'</select></label>';
    const list=field.valuesList??(field.options?.length?'@'+field.id:'');
    if(list.startsWith('@'))localOptions.set(list,field.options);
    if(list)return '<div data-value-picker><label>'+caption+
     '<select name="'+name+'" data-value-list="'+esc(list)+'" data-value-role="'+esc(field.role??'')+'"><option value="">Seçin</option>'+
     (value?'<option value="'+value+'" selected>'+value+'</option>':'')+'</select></label>'+
     '<input type="search" placeholder="Seçenek ara" data-value-search aria-label="'+esc(field.label)+' ara"></div>';
    if(field.type==='json')return '<label>'+caption+'<textarea name="'+name+'" rows="2" maxlength="16000" placeholder="Amazon JSON dizisi">'+value+'</textarea>'+
     (field.description?'<small>'+esc(field.description)+'</small>':'')+'</label>';
    const fallback=isAmazon&&field.id==='brand'?esc(item.brand??''):'';
    return '<label>'+caption+'<input name="'+name+'" maxlength="2000" value="'+(value||fallback)+'"></label>';
   }).join('');
   renderedCategory=selected;
   grid.dataset.ready='true';
   info.textContent=manual.length?'':'Bu kategori için elle doldurulacak özellik bulunamadı.';
   grid.querySelectorAll('label').forEach(markRequiredLabel);
   for(const select of grid.querySelectorAll('[data-value-list]')){
    const finder=select.closest('[data-value-picker]').querySelector('[data-value-search]');
    const normalize=value=>value.trim().toLocaleLowerCase('tr');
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
      const brand=select.dataset.valueRole==='BRAND'&&item.brand&&!previous?
       items.filter(row=>normalize(row.label)===normalize(item.brand)): [];
      const marked=selected??(brand.length===1?brand[0]:null);
      if(marked&&!found.some(row=>row.id===marked.id))found.unshift(marked);
      select.replaceChildren(new Option(found.length?'Seçin':'Seçenek bulunamadı',''),...found.map(row=>new Option(row.label,row.id)));
      if(marked)select.value=marked.id;
     }catch(error){if(alive()&&serial===categoryRequest)info.textContent=error.message;}
    }
    finder.oninput=()=>void options();
    select.onfocus=()=>{if(select.options.length<=2)void options();};
    if(select.dataset.valueRole==='BRAND'&&item.brand)void options();
   }
  }catch(error){if(alive()&&serial===categoryRequest)info.textContent=error.message;}
 }
 let timer;
 search.oninput=()=>{
  if(!isAmazon){renderChoices();return;}
  clearTimeout(timer);timer=setTimeout(()=>{if(alive())void loadDirectory(true);},350);
 };
 category.onchange=()=>{categoryId.value=category.value;void loadFields();};
 categoryId.readOnly=true;
 details.addEventListener('toggle',()=>{
  if(!details.open)return;
  if(!directoryLoaded&&!detailed)void loadDirectory();
  if(categoryId.value&&grid.dataset.ready!=='true'&&renderedCategory!==categoryId.value)void loadFields();
  void updateJob();
 });
 if(detailed){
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
}
