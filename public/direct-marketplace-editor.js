import {api} from './api.js';
import {html,t} from './i18n.js';
import {esc} from './ui.js';

const instructions={
 shopify:'Shopify siparişlerini, iadelerini ve satış hareketlerini okumak için mağazanızda kurulu uygulamanın bilgilerini girin.',
 teknosa:'Teknosa satıcı panelindeki mağaza numarasını ve Profil bölümündeki API anahtarını girin.',
 amazontr:'Amazon Selling Partner API uygulamasının LWA bilgilerini ve Türkiye satıcı hesabıyla yetkilendirilmiş yenileme belirtecini girin.',
 ciceksepeti:'Satıcı panelindeki Entegrasyon Bilgilerim bölümünü kullanın. Test ve canlı ortamın API anahtarları ayrıdır.',
 mediamarkt:'MediaMarkt tarafından verilen Mirakl panel adresini, mağaza numarasını ve satıcı API anahtarını girin.',
};

function field([name,label,type,max]){
 if(type==='select')return html`<label>${t(label)}<select name="${esc(name)}" required>
  <option value="">Ortam seçin</option><option value="sandbox">Test</option><option value="production">Canlı</option>
 </select></label>`;
 const inputType=type==='url'||type==='optional'?'text':type;
 return html`<label>${t(label)}<input type="${esc(inputType)}" name="${esc(name)}" maxlength="${Number(max)}" autocomplete="new-password" spellcheck="false" ${type==='optional'?'':'required'}>
  ${name==='apiHost'?html`<small>MediaMarkt satıcı panelinin ana adresini, /login olmadan girin.</small>`:name==='sellerId'&&type==='optional'?html`<small>Amazon stok aktarımı için gereklidir.</small>`:''}</label>`;
}

export function mountDirectMarketplaceEditor({mount,item,company,current,onSaved,onCompleted}){
 const endpoint=`/management/marketplaces/${encodeURIComponent(item.provider)}?company=${Number(company.id)}`;
 const panel=document.createElement('section');
 panel.className='marketplace-connection-fields';
 panel.innerHTML=html`<p>${t(instructions[item.provider])}</p>
  <p data-connection-result role="status"></p><p data-connection-error class="form-error" role="alert"></p>
  <form class="form-grid" aria-label="API bilgileri">${item.fields.map(field).join('')}
   <p class="form-help full-width">Bilgiler sunucuda şifreli saklanır. Yeni bilgiler kaydedildiğinde önceki bilgiler değiştirilir.</p>
   <p class="form-error full-width" role="alert"></p><button class="btn primary" type="submit">API bilgilerini kaydet</button>
  </form><button class="btn" type="button" data-check>Bağlantıyı kontrol et</button>`;
 mount.append(panel);

 const form=panel.querySelector('form');
 const check=panel.querySelector('[data-check]');
 const submit=form.querySelector('[type=submit]');
 const result=panel.querySelector('[data-connection-result]');
 const checkError=panel.querySelector('[data-connection-error]');
 const saveError=form.querySelector('[role=alert]');
 const help=form.querySelector('.form-help');
 const live=()=>current()&&panel.isConnected;
 let status=null,busy=false;
 const updateButtons=()=>{
  for(const element of form.elements)element.disabled=busy||!status;
  submit.disabled=busy||!status;
  check.disabled=busy||!status?.configured;
 };
 const showStatus=()=>{result.textContent=t(status.configured?'API bilgileri kayıtlı.':'API bilgileri bekleniyor.');};
 updateButtons();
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
   onSaved(saved);
   result.textContent=saved.message;
   onCompleted();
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
 const applyStatus=value=>{
  status=value;
  if(item.provider==='amazontr'&&Array.isArray(value.storedFieldNames)){
   const stored=new Set(value.storedFieldNames);
   for(const [name,,type] of item.fields){
    const input=form.elements.namedItem(name);
    input.required=type!=='optional'&&!stored.has(name);
    input.placeholder=stored.has(name)?t('Kayıtlı'):'';
   }
   if(stored.size)help.textContent=t('Yalnızca güncellemek istediğiniz alanları doldurun. Boş bıraktığınız kayıtlı bilgiler korunur.');
  }
  showStatus();updateButtons();
 };
 void api(endpoint).then(value=>{
  if(!live())return;
  if(value.version===item.version)applyStatus(value);
  else if(value.version>item.version)checkError.textContent=t('Bağlantı başka bir oturumda değişti. Listeye dönüp güncel kartı yeniden açın.');
 }).catch(error=>{if(live())checkError.textContent=error.message;});
 return {applyStatus,busy:()=>busy};
}
