import {api} from './api.js';
import {canLeaveDialogDrafts} from './dialog-drafts.js';
import {html,t} from './i18n.js';
import {esc} from './ui.js';

const instructions={
 amazontr:'Amazon Selling Partner API uygulamasının LWA bilgilerini ve Türkiye satıcı hesabıyla yetkilendirilmiş yenileme belirtecini girin.',
 ciceksepeti:'Satıcı panelindeki Entegrasyon Bilgilerim bölümünü kullanın. Test ve canlı ortamın API anahtarları ayrıdır.',
 mediamarkt:'MediaMarkt tarafından verilen Mirakl panel adresini, mağaza numarasını ve satıcı API anahtarını girin.',
};

function field([name,label,type,max]){
 if(type==='select')return html`<label>${t(label)}<select name="${esc(name)}" required>
  <option value="">Ortam seçin</option><option value="sandbox">Test</option><option value="production">Canlı</option>
 </select></label>`;
 const inputType=type==='url'?'text':type;
 return html`<label>${t(label)}<input type="${esc(inputType)}" name="${esc(name)}" maxlength="${Number(max)}" autocomplete="new-password" spellcheck="false" required></label>`;
}

export async function openDirectMarketplaceEditor({dialog,body,item,company,current,button,onSaved}){
 const endpoint=`/management/marketplaces/${encodeURIComponent(item.provider)}?company=${Number(company.id)}`;
 const siblings=[...body.children].map(node=>[node,node.hidden]);
 const panel=document.createElement('section');
 panel.className='market-editor direct-marketplace-editor';
 panel.innerHTML=html`<div class="market-editor-main"><small>${esc(company.name)}</small>
  <h2>${esc(item.name)} · API bağlantısı</h2><p>${t(instructions[item.provider])}</p>
  <p data-connection-result role="status"></p><p data-connection-error class="form-error" role="alert"></p>
  <form class="form-grid" aria-label="API bilgileri">${item.fields.map(field).join('')}
   <p class="form-help full-width">Bilgiler sunucuda şifreli saklanır. Yeni bilgiler kaydedildiğinde önceki bilgiler değiştirilir.</p>
   <p class="form-error full-width" role="alert"></p><button class="btn primary" type="submit">API bilgilerini kaydet</button>
  </form></div><footer><button class="btn" type="button" data-back>Listeye dön</button>
  <button class="btn" type="button" data-check>Bağlantıyı kontrol et</button></footer>`;
 siblings.forEach(([node])=>{node.hidden=true;});
 body.append(panel);
 dialog.classList.add('market-editor-open');

 const form=panel.querySelector('form');
 const back=panel.querySelector('[data-back]');
 const check=panel.querySelector('[data-check]');
 const submit=form.querySelector('[type=submit]');
 const result=panel.querySelector('[data-connection-result]');
 const checkError=panel.querySelector('[data-connection-error]');
 const saveError=form.querySelector('[role=alert]');
 const live=()=>current()&&panel.isConnected;
 let status=null,busy=false;
 const updateButtons=()=>{
  for(const element of form.elements)element.disabled=busy||!status;
  submit.disabled=busy||!status;
  check.disabled=busy||!status?.configured;
 };
 const showStatus=()=>{result.textContent=t(status.configured?'API bilgileri kayıtlı.':'API bilgileri bekleniyor.');};
 updateButtons();
 back.onclick=async()=>{
  if(busy||!await canLeaveDialogDrafts()||!live())return;
  form.reset();
  panel.remove();
  dialog.classList.remove('market-editor-open');
  siblings.forEach(([node,hidden])=>{node.hidden=hidden;});
  button.focus();
 };
 form.onsubmit=async event=>{
  event.preventDefault();
  if(busy||!status||!live())return false;
  const fields=Object.fromEntries(new FormData(form));
  saveError.textContent='';
  checkError.textContent='';
  busy=true;updateButtons();
  try{
   const saved=await api(endpoint,'POST',{...fields,action:'save',version:status.version});
   if(!live())return false;
   status=saved;
   form.reset();
   result.textContent=saved.message;
   onSaved(saved);
   return true;
  }catch(error){
   if(live())saveError.textContent=error.cancelled?t('Kayıt iptal edildi.'):error.message;
   return false;
  }finally{busy=false;updateButtons();}
 };
 check.onclick=async()=>{
  if(busy||!status?.configured||!live())return;
  busy=true;updateButtons();checkError.textContent='';result.textContent=t('Kayıtlı bilgilerle bağlantı kontrol ediliyor…');
  try{
   const response=await api(endpoint,'POST',{action:'check'});
   if(live())result.textContent=response.message;
  }catch(error){
   if(live()){showStatus();checkError.textContent=error.message;}
  }finally{busy=false;updateButtons();}
 };
 dialog.addEventListener('close',()=>form.reset(),{once:true});
 try{
  const value=await api(endpoint);
  if(live()){status=value;showStatus();updateButtons();}
 }catch(error){if(live())checkError.textContent=error.message;}
}
