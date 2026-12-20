import {t} from './i18n.js';
import {esc,openDialog,toast} from './ui.js';

// Both launchers reuse the active dialog and restore the selected category on Back.
export function openStockCategoryPicker({title,items,selectedId,current,onSelect,onResume}){
 if(!current())return false;
 if(!items.length){toast(t('Önce bir mağaza kategorisi oluşturun.'));return false;}
 const choices=items.map(item=>`<option value="${esc(item.id)}">${esc(item.path)}</option>`).join('');
 const dialog=openDialog(t(title),`<form class="form-grid" data-shortcut-category>
  <label>Kategori<select name="category" required><option value="">Kategori seçin</option>${choices}</select></label>
  <div class="dialog-actions"><button type="submit" class="btn primary">${esc(t(title))}</button></div></form>`,{className:'inventory-dialog stock-category-shortcut-dialog'});
 const form=dialog.querySelector('[data-shortcut-category]');
 if(selectedId!=null&&items.some(item=>String(item.id)===String(selectedId)))form.elements.category.value=String(selectedId);
 form.onsubmit=async event=>{
  event.preventDefault();
  const category=items.find(item=>String(item.id)===form.elements.category.value);
  if(!category||!dialog.open||!current())return;
  try{await onSelect(category,dialog);}
  catch(error){if(current())toast(error.message);return;}
  if(!current()||!dialog.open||dialog.contains(form))return;
  const child=dialog.querySelector('.dialog-body');
  dialog.addEventListener('omnigo-dialog-dismiss',event=>{
   if(!dialog.contains(child)||!current())return;
   event.preventDefault();onResume(category);
  },{once:true});
 };
 return true;
}
