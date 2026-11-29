import {toast} from './ui.js';
import {copyTableText} from './table-copy-button.js';
import {openProductWorkspace} from './product-workspace.js';
export {changedListingValues} from './marketplace-listing-editor.js';

export function bindListingEdits(root,{company,current,itemFor,refresh}){
 let editor=null;
 function editProduct(target,initialTab='information'){
  if(!current()||editor?.open)return;
  const item=itemFor(target.closest('tr')?.dataset.listing);
  if(!item)return;
  editor=openProductWorkspace(item,{current,company,initialTab,onClose:needsRefresh=>{
   editor=null;if(current()&&needsRefresh)void refresh();
  }});
 }
 root.addEventListener('dblclick',event=>{
  const title=event.target.closest('[data-listing-product-title]');
  if(!title)return;
  event.preventDefault();editProduct(title);
 });
 root.addEventListener('keydown',event=>{
  if(!['Enter',' '].includes(event.key)||event.repeat||event.isComposing)return;
  const title=event.target.closest('[data-listing-product-title]');
  if(!title)return;
  event.preventDefault();editProduct(title);
 });
 root.addEventListener('click',async event=>{
  const button=event.target.closest('[data-listing-edit],[data-listing-copy]');
  if(!button||!current())return;
  if(button.hasAttribute('data-listing-copy')){
   try{await copyTableText(button.dataset.listingCopy);if(current())toast('Kopyalandı.');}
   catch(error){if(current())toast(error.message);}
   return;
  }
  editProduct(button,'prices');
 });
 return {busy:()=>Boolean(editor?.open)};
}
