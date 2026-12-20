import {showDesktopDialog} from './desktop-dialog.js';
import {esc} from './ui.js';
import {t} from './i18n.js';
import {isDialogCancel} from './dialog-cancel.js';
import {watchDialogDrafts} from './dialog-drafts.js';

export function listingMissingFields(fields){
 if(!Array.isArray(fields))return [];
 return [...new Set(fields.filter(value=>typeof value==='string').map(value=>value.trim()).filter(Boolean))];
}

export function listingMissingText(fields){
 const names=listingMissingFields(fields);
 return names.length?'Eksik zorunlu alanlar · '+names.join(', '):'';
}

export function listingReviewMessage(row){
 const fields=listingMissingFields(row.missingFields);
 const message=String(row.message??'').trim();
 return fields.length?message.replace('Eksik zorunlu alanlar: '+fields.join(', ')+'.','').trim():message;
}

export function listingReviewState(row){
 return row.state==='ready'&&listingMissingFields(row.missingFields).length?'blocked':row.state;
}

export function markRequiredLabel(label,required){
 const control=label.matches('label')?label.querySelector('input,select,textarea'):null;
 let mark=label.querySelector('.listing-required-mark');
 if(!mark){
  const text=label.firstChild;
  if(text?.nodeType!==Node.TEXT_NODE)return;
  const match=/\s\*(?=\s|$)/.exec(text.data);
  if(!match&&!(required??(control?.required||control?.getAttribute('aria-required')==='true')))return;
  const caption=document.createElement('span');
  mark=document.createElement('span');
  mark.className='listing-required-mark';
  mark.textContent='* Zorunlu';
  caption.append((match?text.data.slice(0,match.index):text.data.trimEnd())+' ',mark,
   match?text.data.slice(match.index+match[0].length):'');
  text.replaceWith(caption);
 }
 if(required!==undefined)mark.hidden=!required;
 if(control&&!control.required){
  if(mark.hidden)control.removeAttribute('aria-required');
  else control.setAttribute('aria-required','true');
 }
}

export function bindN11ShippingRequirements(form){
 const choice=form.elements.namedItem('seller.shippingChoice');
 if(!choice)return;
 const update=()=>{
  const secondary=choice.value==='İkinci şablon';
  const primaryLabel=form.elements.namedItem('shippingTemplate').closest('label');
  const secondaryLabel=form.elements.namedItem('seller.secondShippingTemplate').closest('label');
  markRequiredLabel(primaryLabel,!secondary);
  markRequiredLabel(secondaryLabel,secondary);
 };
 choice.addEventListener('change',update);
 update();
}

export function sellerFields(schema,draft,item,{hideVariants=false,catalogSku=null,hepsiburada=false}={}){
 const entries=Object.entries(schema||{}).filter(([key])=>!hideVariants||!['separateVariants','colorInTitle','imageUrls'].includes(key));
 if(!entries.length)return '';
 const defaults={modelCode:item.model,volume:item.manualDetails?.desi,sellerSku:item.sku,barcode:item.barcode,origin:item.manualDetails?.origin};
 const flags=[];
 const controls=entries.map(([key,field])=>{
  const identity=hideVariants&&!field.channelOnly&&['sellerSku','barcode'].includes(key);
  const value=identity?defaults[key]:(draft?.sellerFields?.[key]??(field.channelOnly?'':defaults[key]));
  const name='seller.'+key;
  if(key==='catalogSku'&&hepsiburada)
   return '<label>HB SKU<input readonly data-hb-sku value="'+esc(catalogSku??'')+'" placeholder="Pazaryeri onayından sonra dolar"></label>';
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
  return '<label>'+label+'<input name="'+name+'" '+input+(identity?' readonly':'')+' value="'+esc(value??'')+'"></label>';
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

export function bindListingScreen(details,{signal,canClose}){
 const summary=details.querySelector('summary'),content=details.querySelector('.product-channel-content');
 const popup=document.createElement('dialog');
 popup.className='marketplace-listing-dialog';
 const title=summary.querySelector('.product-channel-name').textContent+' · '+t('İlan düzenleme');
 popup.setAttribute('aria-label',title);
 summary.setAttribute('aria-haspopup','dialog');
 summary.querySelector('.product-channel-chevron')?.remove();
 const header=document.createElement('header');
 header.className='listing-screen-header';
 const heading=document.createElement('h3');
 heading.textContent=title;
 const back=document.createElement('button');
 back.type='button';back.className='btn';back.textContent=t('Geri dön');
 header.append(heading,back);
 content.before(popup);popup.append(header,content);
 let drafts;
 popup.canLeaveWorkspace=async options=>canClose()&&await drafts?.canLeave({...options,withinDialog:true})!==false;
 const dismiss=async()=>{
  if(!popup.open||!await popup.canLeaveWorkspace()||!canClose()||!popup.open)return;
  popup.close();
 };
 back.onclick=dismiss;
 popup.oncancel=event=>{if(isDialogCancel(event,popup)){event.preventDefault();dismiss();}};
 popup.addEventListener('close',()=>{
  if(popup.open)return;
  drafts?.dispose();drafts=null;
  details.open=false;
  if(!signal.aborted&&summary.isConnected)summary.focus({preventScroll:true});
 });
 signal.addEventListener('abort',()=>{if(popup.open)popup.close();},{once:true});
 const open=()=>{
  if(popup.open||signal.aborted)return;
  details.open=true;
  showDesktopDialog(popup);
  drafts=watchDialogDrafts(popup,title);
  content.scrollTop=0;back.focus({preventScroll:true});
 };
 let touch=false;
 summary.onpointerdown=event=>{touch=event.pointerType!=='mouse';};
 summary.onclick=event=>{
  event.preventDefault();
  if(touch||event.detail===0)open();
 };
 summary.ondblclick=event=>{event.preventDefault();open();};
 return open;
}
