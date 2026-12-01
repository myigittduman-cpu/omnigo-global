export function configureSearchInput(input){
 if(!input)return;
 input.autocomplete='off';input.setAttribute('results','0');
 input.removeAttribute('autosave');input.removeAttribute('list');
}

// Filtreler değişebilir; taslak arama yalnız Enter/Ara gönderiminde uygulanır.
export function readSearchFilters(form,applied,{fieldName='query',commitSearch=false}={}){
 const values=Object.fromEntries(new FormData(form));
 if(!commitSearch)values[fieldName]=applied[fieldName]??'';
 return values;
}

// Local search controls can live inside an edit form without submitting that form.
export function bindSearchAction(root,{inputSelector,buttonSelector,onSearch,current=()=>true}){
 for(const input of root.querySelectorAll(inputSelector))configureSearchInput(input);
 const apply=input=>{if(input&&current())onSearch(input.value.trim(),input);};
 const keydown=event=>{
  if(event.key!=='Enter'||event.isComposing||!event.target.matches(inputSelector))return;
  event.preventDefault();apply(event.target);
 };
 const click=event=>{
  const button=event.target.closest(buttonSelector);
  if(!button||button.disabled)return;
  event.preventDefault();apply(root.querySelector(inputSelector));
 };
 root.addEventListener('keydown',keydown);root.addEventListener('click',click);
 return ()=>{root.removeEventListener('keydown',keydown);root.removeEventListener('click',click);};
}
