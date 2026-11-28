import {preserveTablePosition} from './table-page-scroll.js';
import {configureSearchInput} from './search-input.js';
// Read-only search drafts are applied only by the form's Enter/Search submission.
export function bindLiveSearch(root,{formSelector,fieldName,current,isBusy=()=>false}){
 let pending=false,disposed=false;
 const field=()=>root.querySelector(formSelector)?.elements.namedItem(fieldName);
 const matches=input=>input?.name===fieldName&&input.form?.matches(formSelector);
 const configure=()=>{
  const input=field();if(!input)return;
  configureSearchInput(input);
  input.form.autocomplete='off';
 };
 const input=event=>{if(!disposed&&current()&&matches(event.target))pending=true;};
 const submit=event=>{if(event.target.matches(formSelector)&&!isBusy())pending=false;};
 root.addEventListener('input',input);
 root.addEventListener('submit',submit,true);
 configure();
 return {
  paint(render){
   const previous=field(),focused=previous&&root.ownerDocument.activeElement===previous;
   const preserve=previous&&(focused||pending),value=preserve?previous.value:null;
   const selection=focused?[previous.selectionStart,previous.selectionEnd,previous.selectionDirection]:null;
   const restore=preserveTablePosition(root);render();configure();restore();
   const next=field();if(!next)return;
   // Background refreshes preserve the draft without applying it to the displayed list.
   next.disabled=false;
   if(preserve)next.value=value;
   if(focused){next.focus({preventScroll:true});if(selection[0]!==null)next.setSelectionRange(...selection);}
  },
  dispose(){disposed=true;pending=false;root.removeEventListener('input',input);root.removeEventListener('submit',submit,true);}
 };
}
