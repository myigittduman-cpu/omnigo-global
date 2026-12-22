import {colorFields} from './workspace-palette.js';
import {applyWorkspaceDesign} from './workspace-design-state.js';
import {api} from './api.js';
import {html,t} from './i18n.js';
function paletteControls(){
 return Object.entries(colorFields).map(([key,[label,color]])=>html`<div class="workspace-color-field"><label><input type="checkbox" name="use_${key}"> ${t(label)}</label><input type="color" name="${key}" value="${color}" aria-label="${t(label)}"></div>`).join('');
}

function designForm(){
 const note='Düzen ve renkler tüm mağazalarda mevcut ve yeni kullanıcılar ile Omnigo yöneticilerine uygulanır. İşlem yetkileri değişmez.';
 return html`<form data-workspace-design-form="">
  <label class="settings-field">Düzen<select name="mode" disabled><option value="balanced">Dengeli düzen</option><option value="classic">Önceki düzen</option></select></label>
  <fieldset disabled data-palette-fields><legend>Ortak renk paleti</legend><p class="settings-note">${t(note)}</p>${paletteControls()}</fieldset>
  <div class="settings-actions"><button class="btn" type="submit" disabled>Kaydet</button></div>
  <p class="form-error" role="alert"></p><p role="status">Düzen yükleniyor…</p>
 </form>`;
}

export function workspaceDesignSettings(){
 return html`<section class="workspace-design-settings"><h3>Uygulama düzeni</h3>${designForm()}</section>`;
}

export async function bindWorkspaceDesignSettings(form,{drafts,current,request=api}){
 if(!form||!current())return;
 const valid=()=>form.isConnected&&current(),status=form.querySelector('[role=status]'),error=form.querySelector('[role=alert]');
 if(form.dataset.workspaceDesignForm)return;
 const endpoint='/account/workspace-design',label=t('Uygulama düzeni');
 function readDesign(result){
  const design=result.workspaceDesign;
  if(!design||!['balanced','classic'].includes(design.mode)||!Number.isSafeInteger(design.version)||design.version<0)throw new Error(t('Tasarım kaydı doğrulanamadı. Ayarları yeniden açın.'));
  return design;
 }
 try{
  const design=readDesign(await request(endpoint));
  if(!valid())return;
  let revision=design.version;
  form.elements.mode.value=design.mode;form.elements.mode.disabled=false;status.textContent='';
  for(const key of Object.keys(colorFields)){
   const input=form.elements[key],toggle=form.elements['use_'+key];
   const stored=design.palette?.[key];
   if(stored){input.value=stored;toggle.checked=true;}
   input.addEventListener('input',()=>{toggle.checked=true;});
  }
  form.querySelector('[data-palette-fields]').disabled=false;
  drafts.track(form,{label,save:async values=>{
   if(!valid())return false;
   error.textContent='';status.textContent='';
   const palette=Object.fromEntries(Object.keys(colorFields).filter(key=>values['use_'+key]).map(key=>[key,values[key]]));
   try{
    const saved=readDesign(await request(endpoint,'PUT',{mode:values.mode,version:revision,palette}));
    if(!valid())return true;
    revision=saved.version;
    applyWorkspaceDesign(saved);
    status.textContent=label+' · '+t('Tasarım kaydedildi.');
    return true;
   }catch(failure){if(valid())error.textContent=failure.message;return false;}
  }});
 }catch(failure){if(valid()){status.textContent='';error.textContent=failure.message;}}
}
