import {colorFields} from './workspace-palette.js';
import {applyWorkspaceDesign} from './workspace-design-state.js';
import {api} from './api.js';
import {html,t} from './i18n.js';
import {esc} from './ui.js';

const audiences={client:'Mağaza kullanıcıları',admin:'Omnigo yöneticileri'};
const validCompany=id=>Number.isSafeInteger(Number(id))&&Number(id)>0;

function paletteControls(){
 return Object.entries(colorFields).map(([key,[label,color]])=>html`<div class="workspace-color-field"><label><input type="checkbox" name="use_${key}"> ${t(label)}</label><input type="color" name="${key}" value="${color}" aria-label="${t(label)}"></div>`).join('');
}

function designForm(audience=''){
 const note=audience?'İşaretlediğiniz renkler yalnızca bu mağazadaki seçili gruba uygulanır.':'Bu ayarlar mağaza ve kullanıcı grubuna özel tasarım kaydedilmemişse uygulanır.';
 return html`<form data-workspace-design-form="${audience}">
  <label class="settings-field">Düzen<select name="mode" disabled><option value="balanced">Dengeli düzen</option><option value="classic">Önceki düzen</option></select></label>
  <fieldset disabled data-palette-fields><legend>Ortak renk paleti</legend><p class="settings-note">${t(note)}</p>${paletteControls()}</fieldset>
  <div class="settings-actions"><button class="btn" type="submit" disabled>Kaydet</button></div>
  <p class="form-error" role="alert"></p><p role="status">Düzen yükleniyor…</p>
 </form>`;
}

export function workspaceDesignSettings(company){
 const profiles=validCompany(company?.id)?html`<h3>${esc(company.name)}</h3>
  <p class="settings-note">Bu mağazanın mevcut ve yeni kullanıcıları için her grubun tasarımını ayrı kaydedebilirsiniz. Ekran ve işlem izinleri değişmez.</p>
  ${Object.entries(audiences).map(([key,label])=>html`<details><summary>${t(label)}</summary>${designForm(key)}</details>`).join('')}`:'';
 return html`<section class="workspace-design-settings"><h3>Uygulama düzeni</h3>${designForm()}${profiles}</section>`;
}

export async function bindWorkspaceDesignSettings(form,{drafts,current,activeCompany,request=api}){
 if(!form||!current())return;
 const valid=()=>form.isConnected&&current(),status=form.querySelector('[role=status]'),error=form.querySelector('[role=alert]');
 const audience=form.dataset.workspaceDesignForm,company=Number(activeCompany?.id);
 if(audience&&(!Object.hasOwn(audiences,audience)||!validCompany(company)))return;
 const endpoint='/account/workspace-design'+(audience?'?company='+company+'&audience='+audience:'');
 const label=audience?activeCompany.name+' · '+t(audiences[audience]):t('Uygulama düzeni');
 function readDesign(result){
  const design=audience?result.workspaceProfile:result.workspaceDesign;
  if(!design||(audience&&(Number(design.company)!==company||design.audience!==audience))||
    !['balanced','classic'].includes(design.mode)||!Number.isSafeInteger(design.version)||design.version<0)throw new Error(t('Tasarım kaydı doğrulanamadı. Ayarları yeniden açın.'));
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
    if(!audience)applyWorkspaceDesign(saved);
    status.textContent=label+' · '+t('Tasarım kaydedildi.');
    return true;
   }catch(failure){if(valid())error.textContent=failure.message;return false;}
  }});
 }catch(failure){if(valid()){status.textContent='';error.textContent=failure.message;}}
}
