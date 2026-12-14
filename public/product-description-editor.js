import {esc} from './ui.js';

const formats={bold:['strong','Kalın'],italic:['em','İtalik'],underline:['u','Altı çizili']};
const tags=new Set(['P','BR','STRONG','B','EM','I','U','UL','OL','LI','A','H3','H4']);

export function productDescriptionEditor(labels){
 return '<section class="detailed-description-editor"><div role="tablist" aria-label="Ürün açıklamaları" class="product-workspace-tabs">'+
  labels.map((label,index)=>'<button type="button" class="btn" role="tab" id="description-tab-'+index+'" aria-controls="description-edit-'+index+
   '" aria-selected="'+(index===0)+'" tabindex="'+(index?'-1':'0')+'" data-description-tab="'+index+'">'+esc(label)+
   (index===0?' <span class="listing-required-mark">* Zorunlu</span>':'')+'</button>').join('')+'</div><div class="product-editor-actions detailed-description-toolbar">'+
  Object.entries(formats).map(([id,[,label]])=>'<button type="button" class="btn" data-description-format="'+id+'">'+label+'</button>').join('')+
  '<button type="button" class="btn" data-description-format="list">Liste</button>'+
  '<button type="button" class="btn" data-description-preview>Önizle</button><span data-description-count role="status"></span></div>'+
  labels.map((label,index)=>'<div id="description-edit-'+index+'" role="tabpanel" aria-labelledby="description-tab-'+index+'" '+(index?'hidden':'')+
   '><label class="screen-reader" for="detailed-description'+index+'">'+esc(label)+'</label><textarea id="detailed-description'+index+
   '" name="description'+index+'" maxlength="8000" rows="10" '+(index?'':'required')+'></textarea></div>').join('')+
  '<div class="detailed-description-preview" data-description-output hidden></div></section>';
}

/** Render inert authoring markup with only known formatting tags and HTTPS links. */
function previewMarkup(output,value){
 const document=output.ownerDocument,template=document.createElement('template');
 template.innerHTML=value;
 const fragment=document.createDocumentFragment();
 function append(parent,node){
  if(node.nodeType===Node.TEXT_NODE){parent.append(document.createTextNode(node.data));return;}
  if(node.nodeType!==Node.ELEMENT_NODE||!tags.has(node.tagName)){
   if(!['SCRIPT','STYLE','IFRAME'].includes(node.nodeName))for(const child of node.childNodes)append(parent,child);
   return;
  }
  const element=document.createElement(node.tagName.toLowerCase());
  if(node.tagName==='A'){
   const address=node.getAttribute('href')??'';
   if(/^https:\/\/[^\s<>"']+$/.test(address)){
    element.href=address;element.target='_blank';element.rel='noopener noreferrer';
   }
  }
  for(const child of node.childNodes)append(element,child);
  parent.append(element);
 }
 for(const node of template.content.childNodes)append(fragment,node);
 output.replaceChildren(fragment);
}

export function bindProductDescriptionEditor(form){
 const group=form.querySelector('.detailed-description-editor'),tabs=[...group.querySelectorAll('[role=tab]')];
 const fields=tabs.map((_,index)=>form.elements.namedItem('description'+index));
 const count=group.querySelector('[data-description-count]'),output=group.querySelector('[data-description-output]');
 let active=0;
 function paint(){
  count.textContent=fields[active].value.length+' / 8000 karakter';
  if(!output.hidden)previewMarkup(output,fields[active].value);
 }
 function select(index,focus=false){
  active=index;
  for(const [i,tab] of tabs.entries()){
   tab.tabIndex=i===index?0:-1;tab.setAttribute('aria-selected',String(i===index));
   fields[i].parentElement.hidden=i!==index;
  }
  if(focus)tabs[index].focus();
  paint();
 }
 for(const [index,tab] of tabs.entries()){
  tab.onclick=()=>select(index);
  tab.onkeydown=event=>{
   const next={ArrowLeft:(index+tabs.length-1)%tabs.length,ArrowRight:(index+1)%tabs.length,Home:0,End:tabs.length-1}[event.key];
   if(next===undefined)return;
   event.preventDefault();select(next,true);
  };
  fields[index].oninput=paint;
 }
 for(const button of group.querySelectorAll('[data-description-format]')){
  button.onclick=()=>{
   const field=fields[active],start=field.selectionStart,end=field.selectionEnd,word=field.value.slice(start,end);
   if(!word){field.focus();return;}
   const format=button.dataset.descriptionFormat;
   const tag=formats[format]?.[0];
   const value=tag?'<'+tag+'>'+word+'</'+tag+'>':'<ul>'+word.split(/\r?\n/).filter(Boolean).map(line=>'<li>'+line+'</li>').join('')+'</ul>';
   if(field.value.length-word.length+value.length>field.maxLength)return;
   field.setRangeText(value,start,end,'select');field.focus();
   field.dispatchEvent(new Event('input',{bubbles:true}));
  };
 }
 group.querySelector('[data-description-preview]').onclick=event=>{
  output.hidden=!output.hidden;
  event.currentTarget.textContent=output.hidden?'Önizle':'Önizlemeyi kapat';
  paint();
 };
 paint();
 return field=>{const index=fields.indexOf(field);if(index>=0)select(index);};
}
