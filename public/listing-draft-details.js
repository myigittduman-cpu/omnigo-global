import {esc} from './ui.js';

export function markRequiredLabel(label){
 const text=label.firstChild;
 if(text?.nodeType!==Node.TEXT_NODE)return;
 const match=/\s\*(?=\s|$)/.exec(text.data);
 if(!match)return;
 const caption=document.createElement('span');
 const star=document.createElement('span');
 star.className='listing-required-mark';
 star.textContent='*';
 caption.append(text.data.slice(0,match.index)+' ',star,text.data.slice(match.index+match[0].length));
 text.replaceWith(caption);
}

export function sellerFields(schema,draft,item){
 const entries=Object.entries(schema||{});
 if(!entries.length)return '';
 const defaults={modelCode:item.model,volume:item.manualDetails?.desi,sellerSku:item.sku,barcode:item.barcode,origin:item.manualDetails?.origin};
 const flags=[];
 const controls=entries.map(([key,field])=>{
  const value=draft?.sellerFields?draft.sellerFields[key]:field.channelOnly?'':defaults[key];
  const name='seller.'+key;
  if(field.type==='flag'){
   flags.push('<label class="listing-flag"><input type="checkbox" name="'+name+'" '+(value===true?'checked':'')+'><span>'+esc(field.label)+'</span></label>');
   return '';
  }
  const label=esc(field.label)+(field.required?' *':'')+(field.type==='url'?' (URL)':'');
  if(field.type==='select'){
   const options=field.options.map(option=>'<option '+(option===value?'selected':'')+'>'+esc(option)+'</option>').join('');
   return '<label>'+label+'<select name="'+name+'"><option value="">Seçin</option>'+options+'</select></label>';
  }
  if(field.type==='longText'||field.type==='urls')return '<label>'+label+'<textarea name="'+name+'" rows="3" maxlength="'+(field.type==='urls'?16500:2000)+'">'+esc(value??'')+'</textarea></label>';
  const input={
   number:'type="number" min="0" max="999999999" step="1"',
   url:'type="url" maxlength="2048"',email:'type="email" maxlength="250"',date:'type="date"',
   percent:'type="text" inputmode="decimal" maxlength="6"',
   money:'type="text" inputmode="decimal" maxlength="12" placeholder="0,00"',
   provinceCodes:'type="text" maxlength="400" placeholder="06, 26, 38"'
  }[field.type]||'type="text" maxlength="250"';
  return '<label>'+label+'<input name="'+name+'" '+input+' value="'+esc(value??'')+'"></label>';
 });
 return '<fieldset data-seller-fields class="product-field-wide"><legend>Pazaryerine özel taslak bilgileri</legend><div class="manual-field-grid">'+controls.join('')+'</div>'+(flags.length?'<div class="listing-flags">'+flags.join('')+'</div>':'')+'</fieldset>';
}

export function sellerValues(form){
 const section=form.querySelector('[data-seller-fields]');
 if(!section)return {};
 const values={};
 for(const control of section.querySelectorAll('[name^="seller."]')){
  values[control.name.slice(7)]=control.type==='checkbox'?control.checked:control.value;
 }
 return {sellerFields:values};
}
