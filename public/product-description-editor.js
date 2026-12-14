import {esc} from './ui.js';

const formats={bold:['strong','Kalın'],italic:['em','İtalik'],underline:['u','Altı çizili'],strike:['s','Üstü çizili']};
const fonts=['Arial','Georgia','Tahoma','Verdana','Segoe UI'];
const sizes=['12px','14px','16px','18px','20px','24px'];
const alignments={left:'Sola hizala',center:'Ortala',right:'Sağa hizala',justify:'İki yana yasla'};
const palette=[['#1a1a1a','Siyah'],['#ffffff','Beyaz'],['#123968','Lacivert'],['#a33030','Kırmızı'],['#166443','Yeşil'],['#fff3ad','Açık sarı']];
const pick=(id,label,values)=>'<label>'+label+'<select data-description-setting="'+id+'"><option value="">Seçin</option>'+
 values.map(([code,name])=>'<option value="'+esc(code)+'">'+esc(name)+'</option>').join('')+'</select></label>';
const tags=new Set(['DIV','P','BR','STRONG','B','EM','I','U','S','UL','OL','LI','A','IMG','SPAN','H2','H3','H4','BLOCKQUOTE']);

export function productDescriptionEditor(labels,{values=[],required=true}={}){
 return '<section class="detailed-description-editor"><div role="tablist" aria-label="Ürün açıklamaları" class="product-workspace-tabs">'+
  labels.map((label,index)=>'<button type="button" class="btn" role="tab" id="description-tab-'+index+'" aria-controls="description-edit-'+index+
   '" aria-selected="'+(index===0)+'" tabindex="'+(index?'-1':'0')+'" data-description-tab="'+index+'">'+esc(label)+
   (index===0&&required?' <span class="listing-required-mark">* Zorunlu</span>':'')+'</button>').join('')+'</div><div class="product-editor-actions detailed-description-toolbar">'+
  Object.entries(formats).map(([id,[,label]])=>'<button type="button" class="btn" data-description-format="'+id+'">'+label+'</button>').join('')+
  '<button type="button" class="btn" data-description-format="list">Madde işaretleri</button>'+
  '<button type="button" class="btn" data-description-format="orderedList">Numaralı liste</button>'+
  '<button type="button" class="btn" data-description-format="indent">Girintiyi artır</button>'+
  '<button type="button" class="btn" data-description-format="outdent">Girintiyi azalt</button>'+
  '<button type="button" class="btn" data-description-link="link">Bağlantı ekle</button>'+
  '<button type="button" class="btn" data-description-link="image">Görsel ekle</button>'+
  '<button type="button" class="btn" data-description-preview>Önizle</button><span data-description-count role="status"></span></div>'+
  '<div class="detailed-description-settings">'+
  pick('text-align','Hizalama',Object.entries(alignments))+pick('font-family','Yazı tipi',fonts.map(value=>[value,value]))+
  pick('font-size','Yazı boyutu',sizes.map(value=>[value,value]))+pick('color','Yazı rengi',palette)+pick('background-color','Vurgu rengi',palette)+
  '</div><div class="detailed-description-settings" data-description-link-entry hidden>'+
  '<label>HTTPS adresi<input type="url" data-description-url maxlength="2048"></label>'+
  '<label data-description-alt-label>Görsel açıklaması<input data-description-alt maxlength="200"></label>'+
  '<button class="btn" type="button" data-description-link-insert>Uygula</button>'+
  '<button class="btn" type="button" data-description-link-close>Vazgeç</button><p class="form-error" data-description-link-error></p></div>'+
  labels.map((label,index)=>'<div id="description-edit-'+index+'" role="tabpanel" aria-labelledby="description-tab-'+index+'" '+(index?'hidden':'')+
   '><label class="screen-reader" for="detailed-description'+index+'">'+esc(label)+'</label><textarea id="detailed-description'+index+
   '" name="description'+index+'" maxlength="8000" rows="10" spellcheck="true" '+(!index&&required?'required':'')+'>'+esc(values[index]??'')+'</textarea></div>').join('')+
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
  if(node.tagName==='IMG'){
   const image=document.createElement('span');
   image.className='description-image-reference';
   image.textContent=node.getAttribute('alt')||'Ürün görseli';
   parent.append(image);return;
  }
  const element=document.createElement(node.tagName.toLowerCase());
  for(const part of (node.getAttribute('style')??'').split(';')){
   const [property,raw]=part.split(':');
   const value=raw?.trim()??'';
   const supported={'text-align':Object.keys(alignments),'font-family':fonts,'font-size':sizes,'margin-left':['0px','16px','32px','48px'],
    color:palette.map(([color])=>color),'background-color':palette.map(([color])=>color)};
   if(Object.hasOwn(supported,property?.trim())&&supported[property.trim()].includes(value))element.style.setProperty(property.trim(),value);
  }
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
  closeEntry();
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
 const entry=group.querySelector('[data-description-link-entry]'),address=entry.querySelector('[data-description-url]');
 const alt=entry.querySelector('[data-description-alt]'),entryError=entry.querySelector('[data-description-link-error]');
 let linkSelection=null;
 function closeEntry(){entry.hidden=true;linkSelection=null;address.value='';alt.value='';entryError.textContent='';}
 function range(){
  const field=fields[active],start=field.selectionStart,end=field.selectionEnd;
  return {field,start,end,text:field.value.slice(start,end)};
 }
 function insert(selected,value){
  const {field,start,end}=selected;
  if(field.value.length-(end-start)+value.length>field.maxLength)return false;
  field.setRangeText(value,start,end,'select');field.focus();
  field.dispatchEvent(new Event('input',{bubbles:true}));
  return true;
 }
 for(const button of group.querySelectorAll('[data-description-format]')){
  button.onclick=()=>{
   const selected=range();
   if(!selected.text){selected.field.focus();return;}
   const format=button.dataset.descriptionFormat;
   const tag=formats[format]?.[0];
   if(tag){insert(selected,'<'+tag+'>'+selected.text+'</'+tag+'>');return;}
   if(format==='indent'||format==='outdent'){
    const existing=/^<div style="margin-left:(0|16|32|48)px">([\s\S]*)<\/div>$/.exec(selected.text);
    const offset=Math.min(48,Math.max(0,Number(existing?.[1]??0)+(format==='indent'?16:-16)));
    insert(selected,'<div style="margin-left:'+offset+'px">'+(existing?.[2]??selected.text)+'</div>');
    return;
   }
   const list=format==='orderedList'?'ol':'ul';
   const lines=selected.text.split(/\r?\n/).filter(Boolean).map(line=>'<li>'+line+'</li>').join('');
   insert(selected,'<'+list+'>'+lines+'</'+list+'>');
  };
 }
 for(const input of group.querySelectorAll('[data-description-setting]')){
  input.onchange=()=>{
   const selected=range(),property=input.dataset.descriptionSetting,value=input.value;
   if(value&&selected.text){
    const tag=property==='text-align'?'div':'span';
    insert(selected,'<'+tag+' style="'+property+':'+value+'">'+selected.text+'</'+tag+'>');
   }
   input.selectedIndex=0;
  };
 }
 for(const button of group.querySelectorAll('[data-description-link]')){
  button.onclick=()=>{
   const kind=button.dataset.descriptionLink;
   closeEntry();linkSelection={kind,...range()};entry.hidden=false;
   entry.querySelector('[data-description-alt-label]').hidden=kind!=='image';
   address.focus();
  };
 }
 entry.querySelector('[data-description-link-close]').onclick=closeEntry;
 entry.querySelector('[data-description-link-insert]').onclick=()=>{
  if(!linkSelection)return;
  const value=address.value.trim();
  if(!/^https:\/\/[^\s<>"']+$/.test(value)||!address.reportValidity()){
   entryError.textContent='Geçerli bir HTTPS adresi girin.';return;
  }
  const url=esc(value);
  const added=linkSelection.kind==='image'?'<img src="'+url+'" alt="'+esc(alt.value)+'">':
   '<a href="'+url+'">'+(linkSelection.text||url)+'</a>';
  if(insert(linkSelection,added))closeEntry();
  else entryError.textContent='Açıklama en fazla 8.000 karakter olmalı.';
 };
 group.querySelector('[data-description-preview]').onclick=event=>{
  output.hidden=!output.hidden;
  event.currentTarget.textContent=output.hidden?'Önizle':'Önizlemeyi kapat';
  paint();
 };
 paint();
 return field=>{const index=fields.indexOf(field);if(index>=0)select(index);};
}
