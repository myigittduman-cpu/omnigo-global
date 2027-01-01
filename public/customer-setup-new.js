import {openManagementScreen} from './management-screen.js';
import {contentError,loadingState} from './content-state.js';
import {copyTableText} from './table-copy-button.js';
import {api,upload} from './api.js';
import {purchaseFields,purchasePanel,bindPurchase} from './customer-domain-purchase.js';
import {html,t,text} from './i18n.js';
import {now} from './ui.js';
import {bindShippingScope} from './shipping-scope.js';
import {setupOperationFields,setupOperationSelection} from './customer-setup-operations.js';
import {onboardingOptions,selectedOnboardingOptions} from './customer-onboarding-options.js';
import {setupProfileFields,setupSteps,setupView} from './customer-setup-view.js';
import {customerSetup} from './customer-setup.js';
import {customerPermissions} from './customer-permissions.js';
import {acceptDialogFieldDefaults,canLeaveDialogDrafts} from './dialog-drafts.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

const shipmentLiveOptions=new Set(['shipments','deliveries','cityProducts','shipmentInvoices']);
const shipmentManualOptions=new Set(['shipmentEntry','operationCorrections','invoiceUpload','deliveryDocumentUpload']);
const profileKeys=['contactName','phone','email','address','notes'];

const customerScreens={
 overview:'Genel bakış',fileCenter:'Dosya Merkezi',orders:'Siparişler',returns:'İptal Talepleri',
 inventory:'Stok Yönetimi',shipments:'Sevkiyatlar',deliveries:'Teslimatlar',cityProducts:'Şehir Dışı Ürünler',
 shipmentInvoices:'Faturalar',financeProfitability:'Kârlılık Analizi',analytics:'Analiz ve Raporlar',
 payments:'Hakedişlerim',support:'Destek talepleri'
};

function fulfillmentFields(){
 return html`<fieldset class="store-setup-block full-width"><legend>Sevkiyat modeli</legend>
 <div class="store-setup-grid fulfillment-model">
  <label><input type="radio" name="fulfillment" value="own" required><span><strong>Kendi araçlarıyla sevkiyat</strong><small>Sevkiyatlar, Teslimatlar ve isteğe bağlı Şehir Dışı Ürünler. Kargo etiketi kullanılmaz.</small></span></label>
  <label><input type="radio" name="fulfillment" value="carrier" required><span><strong>Kargo firmasıyla gönderim</strong><small>Kargo Fişleri ve desteklenen siparişlerde barkodlu etiket. Araçla teslimat ekranları kapalıdır.</small></span></label>
 </div></fieldset>`;
}

function customerScreenFields(configuration){
 return html`<fieldset class="store-setup-block full-width"><legend>Mağaza kullanıcılarının başlangıç ekranları</legend>
  <p class="form-help">İşaretli bölümler yeni hesaplara açılır. Görüntüleme ve işlem izinlerini kullanıcı adımında ayrıca düzenleyebilirsiniz. API bağlantıları ve kullanıcı yönetimi Omnigo yöneticilerine aittir.</p>
  <div class="store-setup-grid fulfillment-pages">${Object.entries(customerScreens).map(([key,label])=>html`<label>
   <input type="checkbox" name="customerScreen" value="${key}" ${configuration.defaults[key]?.view?'checked':''}><span>${t(label)}</span>
  </label>`).join('')}</div></fieldset>`;
}

export function customerScreenPolicy(configuration,fields){
 const pages={...configuration.pages},defaults={...configuration.defaults};
 const visible=new Set(fields.getAll('customerScreen'));
 for(const key of Object.keys(customerScreens)){
  if(!defaults[key])continue;
  const show=visible.has(key);
  pages[key]=show?'all_roles':'admin';
  defaults[key]={...defaults[key],view:show};
 }
 for(const child of ['overviewSales','overviewTop','overviewWork'])if(!visible.has('overview'))pages[child]='admin';
 return {...configuration,pages,defaults};
}

export function bindFulfillment(form){
 const field=name=>form.elements.namedItem(name);
 const live=key=>form.querySelector('[name=liveSetupScreen][value="'+key+'"]');
 const manual=key=>form.querySelector('[name=manualSetupScreen][value="'+key+'"]');
 const required=['orders','shipments','deliveries'];
 function refresh(){
  const model=field('fulfillment').value,carrier=model==='carrier';
  for(const input of [live('deliveries'),live('cityProducts'),manual('shipmentEntry')]){
   input.disabled=carrier;
   input.closest('.store-setup-choice').hidden=carrier;
  }
  for(const key of required){
   const input=live(key);
   input.checked=!input.disabled;
   input.closest('.store-setup-choice').hidden=true;
  }
  form.querySelector('[data-required-screens]').textContent=t(carrier?'Her zaman açık • Siparişler ve Kargo Fişleri':model?'Her zaman açık • Siparişler, Sevkiyatlar ve Teslimatlar':'Önce sevkiyat modelini seçin.');
  for(const input of form.querySelectorAll('[name=customerScreen]')){
   const key=input.value;
   const source=key==='support'?manual('support'):live(key);
   const off=source&&(source.disabled||!source.checked);
   input.disabled=Boolean(off);
   input.closest('label').hidden=Boolean(off);
   if(key==='shipments')input.nextElementSibling.textContent=t(carrier?'Kargo Fişleri':'Sevkiyatlar');
  }
 }
 form.addEventListener('change',event=>{
  if(event.target.name==='fulfillment'){
   const own=event.target.value==='own';
   const shipping=field('shipping');
   for(const option of shipping.options)option.disabled=Boolean(option.value)&&((option.value==='manual')!==own);
   shipping.value=own?'manual':'marketplace';
   if(!field('shippingMode').value){field('shippingMode').value='nationwide';field('shippingMode').dispatchEvent(new Event('change'));}
  }
  refresh();
 });
 refresh();
}

export function creationForm(template){
 const today=now(),first=today.slice(0,7)+'-01';
 return html`<form class="form-grid store-setup-form" data-create-customer>
  ${fulfillmentFields()}
  ${setupProfileFields('')}
  ${template.web?.owner?html`<fieldset class="store-setup-block full-width" data-domain-start>
   <legend>Web mağazası</legend>
   ${template.web.ready?html`${template.web.registration?purchaseFields():''}
    <label>Alan adı<input name="webHost" maxlength="244" placeholder="www.magazaniz.com" autocomplete="off" spellcheck="false"></label>
    <p class="form-help" data-existing-domain>Alan adı isteğe bağlıdır. Omnigo web hesabını ve taslağı oluşturur, boş www adresini otomatik bağlar. Mevcut site varsa durur. Bağlı Spaceship hesabında ad sunucuları ve DNSSEC aynı kalır.</p>
    ${template.web.registration?purchasePanel():''}`:
    html`<p class="form-help">Otomatik kurulum için Web erişimi bölümünden Spaceship DNS veya Cloudflare DNS bağlantısını kurun.</p>`}
   <div data-web-result hidden aria-live="polite"></div>
  </fieldset>`:''}
  <label>Mağaza logosu · isteğe bağlı<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
  <fieldset class="store-setup-block full-width"><legend>Çalışma sistemi</legend>
   <div class="store-setup-grid setup-services">${setupOperationFields()}</div>
   <label data-shipment-start>İlk sevkiyat aktarımı<input name="shipmentStartDate" type="date" value="${first}" min="${first}" max="${today}" required></label>
   <p class="form-help" data-shipment-start>Bağlantı kurulduğunda bu tarihten sonraki uygun siparişler Sevkiyatlar listesine eklenir.</p>
  </fieldset>
  <p class="form-help full-width" data-required-screens aria-live="polite"></p>
  ${onboardingOptions({...template.configuration,cityProductsAvailable:true})}
  ${customerScreenFields(template.configuration)}
 </form>`;
}

async function startWebsite(company,hostname,connection,section,current,registration=null){
 const url='/admin/users?webAccess=1&operation=domain&company='+company;
 const post=(action,values)=>api(url,'POST',{action,company,...values},{confirmed:true});
 section.hidden=false;
 section.innerHTML=html`<p data-web-status class="form-help">Web mağazası hazırlanıyor…</p>
  <p class="form-help">Kurulum arka planda devam eder. Durumu Kullanıcı Yetkileri → Kullanıcı hesapları → Web erişimi → Alan adı kurulumu bölümünden izleyebilirsiniz.</p>`;
 const info=section.querySelector('[data-web-status]');
 try{
  const result=registration||await post('webStart',{hostname,connection});
  if(!current())return;
  if(result.login){
   const credentials=document.createElement('div');
   credentials.innerHTML=html`<p class="form-help">Ana web kullanıcı adı <strong data-login-name></strong></p>
    <button type="button" class="btn" data-copy-web>İlk şifreyi kopyala</button>
    <p class="form-help" data-login-note>Şifre yalnız bu adımda alınabilir. Daha sonra Web kullanıcıları bölümünden yenileyebilirsiniz.</p>`;
   credentials.querySelector('[data-login-name]').textContent=result.login.username;
   credentials.querySelector('button').onclick=async()=>{
    if(!current())return;
    try{await copyTableText(result.login.password);credentials.querySelector('[data-login-note]').textContent=t('Şifre kopyalandı. Güvenli bir yerde saklayın.');}
    catch{credentials.querySelector('[data-login-note]').textContent=t('Kopyalanamadı. Tekrar deneyin veya Web kullanıcıları bölümünden şifreyi yenileyin.');}
   };
   section.prepend(credentials);
  }
  if(registration){
   info.textContent=result.message;
   if(result.receipt){
    const receipt=document.createElement('p');receipt.className='form-help';receipt.textContent=result.receipt;section.append(receipt);
   }
   return;
  }
  info.textContent=t('Mağaza kaydı tamamlandı. Alan adı kontrol ediliyor.');
  const data=await api(url);
  if(!current()||data.company!==company||!data.domain?.revision)return;
  const state=await post('pagesStep',{revision:data.domain.revision});
  if(!current()||state.company!==company)return;
  const job=state.pages.job,servers=job?.checks?.nameservers;
  info.textContent=job?.error||job?.text||t('Alan adı kurulumu kaydedildi.');
  if(servers?.length){
   const note=document.createElement('p');note.className='form-help';
   note.textContent=t('Önce e-posta, DNSSEC ve diğer DNS kayıtlarını kontrol edin. Ardından alan adı sağlayıcınızda şu ad sunucularını kullanın')+' — '+servers.join(' · ');
   section.append(note);
  }
 }catch(e){
  if(current())info.textContent=t('Mağaza oluşturuldu. Web kurulumunu Web erişimi bölümünden kontrol edin.')+' '+e.message;
 }
}

export async function newCustomerSetup(state,{onSave,onCreated,onAccountUpdated,screen=null}={}){
 if(state.user?.role!=='admin')return;
 const token=workspaceToken(state),same=()=>state.user?.role==='admin'&&sameWorkspace(state,token);
 const pending=loadingState('Kurulum hazırlanıyor…');
 const waitingDialog=openManagementScreen(screen,t('Mağaza Kurulumu'),pending,{className:'customer-setup-dialog',loading:true});
 const waitingBody=waitingDialog.querySelector('.dialog-body');
 const waiting=()=>same()&&waitingDialog.open&&waitingDialog.contains(waitingBody);
 let template;
 try{
  template=await api('/management/permission-template');
  if(waiting())template={...template,web:await api('/admin/users?webSetup=1').catch(()=>null)};
 }
 catch(error){if(waiting())waitingBody.innerHTML=contentError(error.message);return;}
 if(!waiting())return;
 const dialog=openManagementScreen(screen,t('Mağaza Kurulumu'),
  setupView({}, {profile:{},users:[]},[],{creationForm:creationForm(template),newCustomer:true}),
  {className:'customer-setup-dialog'});
 const form=dialog.querySelector('[data-create-customer]'),shipping=bindShippingScope(form);
 bindFulfillment(form);
 const start=form.elements.shipmentStartDate;
 const choices=[...form.querySelectorAll('[name=liveSetupScreen],[name=manualSetupScreen]')].filter(input=>
  (input.name==='liveSetupScreen'?shipmentLiveOptions:shipmentManualOptions).has(input.value));
 const updateShipmentDate=()=>{
  start.disabled=!choices.some(input=>input.checked);
  form.querySelectorAll('[data-shipment-start]').forEach(node=>node.hidden=start.disabled);
 };
 choices.forEach(input=>input.addEventListener('change',updateShipmentDate));
 updateShipmentDate();

 const back=dialog.querySelector('[data-setup-back]'),next=dialog.querySelector('[data-setup-next]');
 const counter=dialog.querySelector('[data-setup-counter]'),error=dialog.querySelector('[data-setup-error]');
 const current=()=>same()&&dialog.open&&dialog.contains(form);
 let step=0,busy=false,created=null;
 const paint=()=>{
  dialog.querySelectorAll('[data-step]').forEach(section=>section.hidden=Number(section.dataset.step)!==step);
  dialog.querySelectorAll('[data-step-label]').forEach(label=>{
   const index=Number(label.dataset.stepLabel);
   label.setAttribute('aria-current',index===step?'step':'false');
   label.classList.toggle('is-complete',index<step);
  });
  counter.textContent=text`Adım ${step+1} / ${setupSteps.length}`;
  back.disabled=step===0||busy||Boolean(created);
  next.disabled=busy;
  next.textContent=t(step===0?'Kuruluma başla':purchase?.chosen()?'Tescili incele':created?'Kuruluma devam et':'Mağazayı oluştur ve ilerle');
 };
 const purchase=bindPurchase(form,current,paint);
 const show=target=>{
  step=target;paint();
  const heading=dialog.querySelector(`[data-step="${target}"] h3`);
  heading?.setAttribute('tabindex','-1');heading?.focus({preventScroll:true});
 };
 back.onclick=async()=>{if(!busy&&!created&&await canLeaveDialogDrafts({withinDialog:true})&&current()&&!created)show(0);};
 next.onclick=()=>{if(step===0)show(1);else if(purchase?.chosen())purchase.focus();else form.requestSubmit();};
 const blockClose=event=>{
  if(!current())return;
  if(busy){event.preventDefault();return;}
  if(!event.defaultPrevented&&step>0&&!created){event.preventDefault();show(step-1);}
 };
 dialog.addEventListener('omnigo-dialog-dismiss',blockClose);
 dialog.addEventListener('close',()=>dialog.removeEventListener('omnigo-dialog-dismiss',blockClose),{once:true});
 form.onsubmit=async event=>{
  event.preventDefault();
  if(busy||step!==1||!current())return false;
  const buying=purchase?.chosen();
  if(buying&&!purchase.confirmed()){purchase.focus();return false;}
  busy=true;paint();error.textContent='';
  next.textContent=t('Kurulum hazırlanıyor…');
  try{
   const logo=form.elements.logo.files[0];
   if(logo?.size>1048576)throw new Error(t('Logo en fazla 1 MB olmalı.'));
   if(created&&buying){
    const result=await purchase.buy(null);
    if(current()){
     const info=form.querySelector('[data-web-status]');
     info.textContent=[result.message,result.receipt].filter(Boolean).join(' ');
     info.scrollIntoView({block:'center'});
    }
    return false;
   }
   if(!created){
    const fields=new FormData(form),name=String(fields.get('name')??'').trim();
    const setupOptions=selectedOnboardingOptions(fields);
    const host=String(fields.get('webHost')||'').trim().toLowerCase();
    if(host&&(!/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/.test(host)||/(^|\.)(?:omnigoglobal\.com|fiestaankastre\.com|pages\.dev|workers\.dev)$/.test(host)))
     throw new Error(t('www.magazaniz.com gibi bir alan adı girin.'));
    const store={
     name,profile:Object.fromEntries(profileKeys.map(key=>[key,fields.get(key)])),
     shippingScope:shipping.value(),initialPolicy:customerScreenPolicy(template.configuration,fields),marketplaces:[],setupOptions,
     ...setupOperationSelection(fields),
     shipmentStartDate:start.disabled?null:start.value,
     modules:{shipments:setupOptions.live.includes('shipments'),deliveries:setupOptions.live.includes('deliveries')},
    };
    const result=buying?await purchase.buy(store):await api('/companies','POST',store);
    const {id}=result;
    if(!Number.isSafeInteger(id)||id<1)throw new Error(t('Yeni mağaza kaydı doğrulanamadı.'));
    created={id,name};
    if(!same())return false;
    state.companies=[...(state.companies??[]).filter(company=>Number(company.id)!==id),created];
    onCreated?.(state.companies);
    if(!current())return false;
    for(const field of form.elements){
     if(field===form.elements.logo||field.matches('[data-domain-start]')||field.closest('[data-registration]'))continue;
     field.disabled=true;
    }
    acceptDialogFieldDefaults(form,[...form.elements].filter(field=>field!==form.elements.logo).map(field=>field.name).filter(Boolean));
    if(host){
     const section=form.querySelector('[data-web-result]');
     await startWebsite(id,host,template.web.connection,section,current,buying?result:null);
     if(current())section.scrollIntoView({block:'center'});
     return false;
    }
   }
   if(logo){
    const body=new FormData();body.append('logo',logo);
    await upload('/management/setup/logo?company='+created.id,body);
    if(!current())return false;
    created.hasLogo=true;
    onCreated?.(state.companies);
    form.elements.logo.value='';
    acceptDialogFieldDefaults(form,['logo']);
   }
   const companyId=created.id;
   if(!await customerSetup(state,onSave,{companyId,newCustomer:true,resumeAccounts:true,screen,
    onManageAccounts:setupReturn=>customerPermissions(state,onSave,{companyId,onAccountUpdated,setupReturn,screen}),
   }))throw new Error(t('Mağaza oluşturuldu. Kuruluma devam etmek için yeniden deneyin.'));
   dialog.removeEventListener('omnigo-dialog-dismiss',blockClose);
   return true;
  }catch(failure){
   if(current()&&!failure.cancelled)error.textContent=failure.message;
   return false;
  }finally{busy=false;if(current())paint();}
 };
 paint();
 return dialog;
}
