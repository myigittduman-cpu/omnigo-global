import {t} from './i18n.js';
import {normalizeCategorySearch as fold} from './listing-category-dialog.js';

export function matchingStockCategories(items,query){
 const terms=fold(query).trim().split(/\s+/).filter(Boolean);
 const results=[[],[],[],[]];
 for(const item of items){
  if(!item.active)continue;
  const name=fold(item.name),path=fold(item.path);
  if(!terms.every(term=>path.includes(term)))continue;
  const prefix=terms.join(' ');
  const rank=!prefix||name===prefix?0:name.startsWith(prefix)?1:terms.every(term=>name.includes(term))?2:3;
  results[rank].push(item);
 }
 return results.flat();
}

export function stockCategorySearch({required=false}={}){
 return `<div class="stock-category-search" data-stock-category-search>
  <input id="detailed-categoryId" type="search" role="combobox" aria-autocomplete="list" aria-controls="stock-category-suggestions"
   aria-expanded="false" aria-describedby="stock-category-search-status" aria-required="${required}" autocomplete="off"
   placeholder="Kategori ara" maxlength="200" disabled>
  <select name="categoryId" aria-label="Mağaza kategorisi" hidden><option value=""></option></select>
  <div class="stock-category-suggestions" hidden>
   <ul role="listbox" id="stock-category-suggestions" aria-label="Mağaza kategorileri"></ul>
  </div>
  <small id="stock-category-search-status" class="form-help" role="status">${t('Kategoriler yükleniyor…')}</small>
 </div>`;
}

export function bindStockCategorySearch(container){
 const input=container.querySelector('input'),value=container.querySelector('select');
 const popup=container.querySelector('.stock-category-suggestions'),list=container.querySelector('[role=listbox]');
 const status=container.querySelector('[role=status]'),required=input.getAttribute('aria-required')==='true';
 let items=[],results=[],active=-1;
 const issue=()=>{
  if(value.value)return '';
  if(input.disabled)return required?t('Mağaza kategorileri henüz kullanılamıyor.'):'';
  return required||input.value.trim()?t('Listeden bir mağaza kategorisi seçin.'):'';
 };
 function close(){
  popup.hidden=true;input.setAttribute('aria-expanded','false');input.removeAttribute('aria-activedescendant');
 }
 function append(){
  const start=list.childElementCount;
  const options=results.slice(start,start+10).map((item,offset)=>{
   const index=start+offset;
   const option=document.createElement('li');
   option.id='stock-category-option-'+index;
   option.setAttribute('role','option');option.setAttribute('aria-selected',String(item.id===value.value));
   option.dataset.index=index;option.textContent=item.path;
   return option;
  });
  list.append(...options);
 }
 popup.addEventListener('scroll',()=>{
  if(list.childElementCount<results.length&&popup.scrollTop+popup.clientHeight>=popup.scrollHeight-24)append();
 },{passive:true});
 function show(){
  active=-1;input.removeAttribute('aria-activedescendant');
  results=matchingStockCategories(items,value.value?'':input.value);
  list.replaceChildren();popup.scrollTop=0;append();
  popup.hidden=!results.length;input.setAttribute('aria-expanded',String(!popup.hidden));
  status.textContent=results.length?'':t(items.length?'Eşleşen kategori bulunamadı.':'Bu mağazada aktif kategori yok.');
 }
 function choose(index){
  const item=results[index];if(!item)return;
  value.value=item.id;input.value=item.path;input.setCustomValidity('');
  value.dispatchEvent(new Event('change',{bubbles:true}));status.textContent='';close();
 }
 input.addEventListener('focus',()=>{if(value.value)input.select();show();});
 input.addEventListener('click',()=>{if(popup.hidden)show();});
 input.addEventListener('blur',close);
 input.addEventListener('input',()=>{value.value='';input.setCustomValidity(issue());show();});
 input.addEventListener('keydown',event=>{
  if(event.isComposing)return;
  if(event.key==='Escape'&&!popup.hidden){event.preventDefault();close();return;}
  if(event.key==='Enter'){event.preventDefault();if(!popup.hidden)choose(active<0?0:active);return;}
  if(event.key!=='ArrowDown'&&event.key!=='ArrowUp')return;
  event.preventDefault();
  if(popup.hidden)show();
  if(!results.length)return;
  if(active>=0)list.children[active].setAttribute('aria-selected',String(results[active].id===value.value));
  active=active<0?(event.key==='ArrowDown'?0:list.childElementCount-1):
   Math.max(0,Math.min(results.length-1,active+(event.key==='ArrowDown'?1:-1)));
  while(active>=list.childElementCount&&list.childElementCount<results.length)append();
  const option=list.children[active];
  option.setAttribute('aria-selected','true');input.setAttribute('aria-activedescendant',option.id);
  const box=option.getBoundingClientRect(),bounds=popup.getBoundingClientRect();
  if(box.bottom>bounds.bottom)popup.scrollTop+=box.bottom-bounds.bottom;
  else if(box.top<bounds.top)popup.scrollTop-=bounds.top-box.top;
 });
 list.addEventListener('mousedown',event=>event.preventDefault());
 list.addEventListener('click',event=>{
  const option=event.target.closest('[data-index]');if(option)choose(Number(option.dataset.index));
 });
 return {
  load(categories){
   items=categories.filter(item=>item.active);
   value.append(...items.map(item=>new Option(item.path,item.id)));
   input.disabled=false;input.setCustomValidity(issue());
   status.textContent=items.length?'':t('Bu mağazada aktif kategori yok.');
  },
  fail(){status.textContent=t('Kategoriler yüklenemedi.');},
  validate(){
   const message=issue();input.setCustomValidity(message);
   return message;
  },
  focus(){input.focus();}
 };
}
