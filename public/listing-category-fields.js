import {markRequiredLabel} from './listing-draft-details.js';
import {api} from './api.js';
import {esc} from './ui.js';

const washerCategories={
 pttavm:['38','Elektronik › Beyaz Eşya › Çamaşır Makineleri'],
 hepsiburada:['155121','Beyaz Eşya / Mutfak › Beyaz Eşya & Ankastre › Çamaşır Makineleri'],
 n11:['1000208','Beyaz Eşya › Çamaşır Makinesi'],
 idefix:['230156015','Teknoloji › Beyaz Eşya & Ankastre › Çamaşır Makineleri'],
 pazarama:['a9c34ac7-9742-4d51-8e07-be7485f5b3d0','Elektronik › Beyaz Eşyalar › Çamaşır Makinesi']
};

export function categoryControls(provider,item){
 const washer=washerCategories[provider];
 if(provider==='koctas'&&/^\d{13}$/.test(item.barcode||'')){
  const url='https://koctas.mirakl.net/mmp/shop/sell/product?'+new URLSearchParams({query:item.barcode,empty:'false'});
  return '<a class="btn secondary" target="_blank" rel="noopener noreferrer" href="'+esc(url)+'">EAN ile Koçtaş kataloğunu kontrol et</a>';
 }
 if(!washer)return '';
 const matchesWasher=[item.sku,item.title].some(value=>/\bCGA242X3TR\b/i.test(value||''));
 if(provider==='pttavm'){
  if(!matchesWasher)return '';
  return '<label>PTT AVM kategori yolu<select data-ptt-category><option value="">Kategori kodunu elle gir</option><option value="'+washer[0]+'">'+esc(washer[1])+'</option></select></label>';
 }
 return `<label>Pazaryeri kategori yolu<select data-category-shortcut><option value="">Kategori kodunu elle gir</option>${matchesWasher?'<option value="'+esc(washer[0])+'">'+esc(washer[1])+'</option>':''}</select></label>
 <button type="button" class="btn secondary" data-category-rules>Seçilen kategorinin özelliklerini getir</button>
 <div class="product-field-wide manual-field-grid" data-category-fields></div>`;
}

export function bindCategoryFields(form,{company,item,provider,alive,signal}){
 const ptt=form.querySelector('[data-ptt-category]');
 if(ptt){
  const code=form.elements.namedItem('categoryId');
  ptt.value=code.value;
  ptt.onchange=()=>{if(ptt.value)code.value=ptt.value;else code.focus();};
  code.addEventListener('input',()=>{ptt.value=code.value;});
  return;
 }
 const load=form.querySelector('[data-category-rules]');
 if(!load)return;
 const category=form.elements.namedItem('categoryId');
 const raw=form.elements.namedItem('attributes');
 const picker=form.querySelector('[data-category-shortcut]');
 const fields=form.querySelector('[data-category-fields]');
 const error=form.querySelector('[role=alert]');
 let revision=0;
 function invalidate(){
  ++revision;
  fields.replaceChildren();
  raw.closest('label').hidden=false;
  picker.value=category.value;
  load.disabled=false;
 }
 category.addEventListener('input',invalidate);
 picker.value=category.value;
 form.closest('details').addEventListener('toggle',event=>{
  if(event.target.open&&category.value&&!revision&&!load.disabled)load.click();
 });
 picker.onchange=()=>{
  if(!picker.value){category.focus();return;}
  category.value=picker.value;
  invalidate();
  if(category.value)load.click();
 };
 load.onclick=async()=>{
  const code=category.value.trim();
  if(!code){category.focus();return;}
  const request=++revision;
  load.disabled=true;
  error.textContent='';
  try{
   const query=new URLSearchParams({company,productKey:item.key,provider,category:code,action:'category-fields'});
   const result=await api('/inventory/product-publication?'+query,'GET',undefined,{signal});
   if(!alive()||request!==revision)return;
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
    label.textContent=field.label+(field.required?' *':'');
    const select=document.createElement('select');
    select.add(new Option('Seçin',''));
    for(const option of field.options)select.add(new Option(option.label,option.id));
    const saved=values.get(field.id)||'';
    const known=field.options.some(option=>option.id===saved);
    if(saved&&!known&&!field.custom)throw new Error(field.label+' için kayıtlı değer güncel seçeneklerle eşleşmiyor.');
    const custom=document.createElement('input');
    custom.maxLength=250;
    custom.setAttribute('aria-label',field.label+' özel değer');
    if(field.custom){
     select.add(new Option('Özel değer gir','__custom'));
     if(!known)custom.value=saved;
    }
    select.value=(saved&&!known)||(field.custom&&!field.options.length)?'__custom':saved;
    custom.hidden=select.value!=='__custom';
    if(field.required)markRequiredLabel(label);
    label.append(select);
    if(field.custom)label.append(custom);
    fragment.append(label);
    controls.push({id:field.id,select,custom});
   }
   fields.replaceChildren(fragment);
   raw.closest('label').hidden=true;
   fields.oninput=()=>{
    const lines=[];
    for(const {id,select,custom} of controls){
     custom.hidden=select.value!=='__custom';
     const value=custom.hidden?select.value:custom.value.trim();
     if(value)lines.push(id+': '+value);
    }
    raw.value=lines.join('\n');
   };
  }catch(failure){if(alive()&&request===revision)error.textContent=failure.message;}
  finally{if(alive()&&request===revision)load.disabled=false;}
 };
}
