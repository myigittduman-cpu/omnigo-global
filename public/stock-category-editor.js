import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {esc,openDialog} from './ui.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';

function option(item,selected){
 return `<option value="${esc(item.id)}"${item.id===selected?' selected':''}>${esc(item.path)}${item.active?'':' (Pasif)'}</option>`;
}

export function categoryMappingFields(category,channels){
 const supported=channels.filter(channel=>channel.categoryMapping===true);
 if(!supported.length)return '';
 return `<fieldset class="form-grid full-width"><legend>Pazaryeri kategori eşleştirmeleri</legend>
  <p class="form-help full-width">Yeni ilanlarda kullanmak istediğiniz kategori kodlarını girin. Mevcut ilanlar ve kayıtlı taslaklar korunur.</p>
  ${supported.map(({id,label})=>`<label>${esc(label)} · Kategori kodu<input type="text" name="category-${esc(id)}" maxlength="120" value="${esc(category.terms?.channels?.[id]?.categoryId??'')}"></label>`).join('')}
 </fieldset>`;
}

export function changedCategoryMappings(category,channels,values){
 const changes=[];
 for(const {id,categoryMapping} of channels){
  if(categoryMapping!==true)continue;
  const value=values.get('category-'+id);
  if(typeof value==='string'&&value.trim()!==(category.terms?.channels?.[id]?.categoryId??''))
   changes.push([id,{categoryId:value.trim()}]);
 }
 return changes.length?{channels:Object.fromEntries(changes)}:null;
}

export function openStockCategory(category,items,{endpoint,current,onSaved,desktop=false,channels=[]}){
 const blocked=new Set(category.id?[category.id]:[]);
 for(const item of items)if(blocked.has(item.parentId))blocked.add(item.id);
 const dialog=openDialog(category.id?'Kategoriyi düzenle':'Kategori oluştur',`<form class="form-grid" data-stock-category-form>
  <label>Kategori adı<input name="name" maxlength="120" value="${esc(category.name||'')}" required></label>
  ${desktop?'<label><input type="checkbox" name="rootCategory"> Ana kategori yap</label>':''}
  <label>Üst kategori<select name="parentId"><option value="">Ana kategori</option>${items.filter(item=>!blocked.has(item.id)).map(item=>option(item,category.parentId)).join('')}</select></label>
  <label>Sıralama<input name="position" type="number" min="0" max="999999" step="1" value="${category.position??0}" required></label>
  ${desktop?'<p>Kategori yolu · <output data-preview-path></output></p>':''}
  <label>Durum<select name="active"><option value="true">Aktif</option><option value="false"${category.active===false?' selected':''}>Pasif</option></select></label>
  ${desktop?`<label>Kargo maliyeti (₺)<input inputmode="decimal" name="shippingCents" value="${displayMoneyAmount(category.terms?.shippingCents)}"></label>
   ${channels.map(({id,label})=>`<fieldset class="form-grid full-width"><legend>${esc(label)}</legend>
    <label>Pazaryeri kategori kodu<input name="category-${esc(id)}" maxlength="120" value="${esc(category.terms?.channels?.[id]?.categoryId||'')}"></label>
    <label>Komisyon (%)<input inputmode="decimal" name="commission-${esc(id)}" value="${displayMoneyAmount(category.terms?.channels?.[id]?.commissionBasisPoints,{rate:true})}"></label></fieldset>`).join('')}`:categoryMappingFields(category,channels)}
  <p class="form-error full-width" role="alert"></p><button type="submit" class="btn primary">Kaydet</button>
 </form>`,{className:'inventory-dialog'});
 const form=dialog.querySelector('[data-stock-category-form]');
 if(desktop){
  const parent=form.elements.parentId,root=form.elements.rootCategory;
  root.checked=!category.parentId;
  const refresh=()=>{
   parent.disabled=root.checked;
   parent.required=!root.checked;
   const prefix=root.checked?'':items.find(item=>item.id===parent.value)?.path;
   form.querySelector('[data-preview-path]').textContent=[prefix,form.elements.namedItem('name').value.trim()].filter(Boolean).join(' / ')||'—';
  };
  form.addEventListener('input',refresh);
  refresh();
 }
 bindSave(form,()=>current()&&dialog.open,async values=>{
  const terms=desktop?{shippingCents:parseMoneyAmount(values.get('shippingCents'),{optional:true}),
   channels:Object.fromEntries(channels.map(({id})=>[id,{categoryId:values.get('category-'+id),commissionBasisPoints:parseMoneyAmount(values.get('commission-'+id),{optional:true,rate:true})}]))}:changedCategoryMappings(category,channels,values);
  await api(endpoint('/categories'),'PUT',{id:category.id||'',version:category.version||0,name:values.get('name'),parentId:values.get('parentId')||'',position:Number(values.get('position')),active:values.get('active')==='true',...(terms?{terms}:{})});
  if(!current()||!form.isConnected)return;
  dialog.close();onSaved();
 });
}

export async function mountStockCategoryAssignment(panel,{company,productKey,current,signal,onSaved}){
 const url='/inventory/category-assignment?'+new URLSearchParams({company,productKey});
 panel.innerHTML=loadingState('Kategoriler yükleniyor…',{compact:true});
 try{
  const {items,assignment}=await api(url,'GET',undefined,{signal});
  if(!current())return;
  let version=assignment.version;
  panel.innerHTML=`<form class="form-grid product-editor-section" data-stock-category-form>
   <label>Kategori<select name="categoryId"><option value="">Kategori atanmamış</option>${items.filter(item=>item.active||item.id===assignment.categoryId).map(item=>option(item,assignment.categoryId)).join('')}</select></label>
   <p class="form-error full-width" role="alert"></p><p role="status" data-category-saved></p>
   <button type="submit" class="btn primary">Kaydet</button>
  </form>`;
  const form=panel.querySelector('[data-stock-category-form]');
  bindSave(form,current,async values=>{
   const saved=await api(url,'PUT',{productKey,categoryId:values.get('categoryId'),version});
   if(!current())return;
   version=saved.version;
   form.querySelector('[data-category-saved]').textContent='Kategori kaydedildi.';
   onSaved();
  });
 }catch(error){
  if(current()&&error.name!=='AbortError')panel.innerHTML=contentError(error.message);
 }
}

function bindSave(form,current,save){
 const button=form.querySelector('button[type=submit]'),error=form.querySelector('.form-error');
 form.onsubmit=async event=>{
  event.preventDefault();
  if(!current()||button.disabled||!form.reportValidity())return false;
  const values=new FormData(form);
  const fields=[...form.elements].filter(field=>!field.disabled);
  fields.forEach(field=>{field.disabled=true;});
  error.textContent='';
  try{await save(values);return true;}
  catch(failure){if(current())error.textContent=failure.message;return false;}
  finally{fields.forEach(field=>{field.disabled=false;});}
 };
}
