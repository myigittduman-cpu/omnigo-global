import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {t} from './i18n.js';

export function marketplaceModelDescription(enabled){
 return enabled
  ?'Pazaryeri stok ve fiyat modeli açık. Yöneticiler etkin ilanları görüntüleyebilir; desteklenen ve doğrulanan ilanlarda ayrıca onay vererek stok ve fiyat gönderebilir. Bu seçeneği açmak tek başına fiyat veya stok göndermez.'
  :'Pazaryeri stok ve fiyat modeli kapalı. Bu modele ait etkin ilan listesi ve yeni stok/fiyat gönderimi kullanılamaz. Seçili temel stok modeli, mevcut stok kayıtları ve pazaryeri bağlantı bilgileri korunur.';
}

export function mountMarketplaceModelSetting(anchor,{company,current,blocked=()=>false,onChange}){
 const panel=document.createElement('section');panel.className='permission-card marketplace-model-setting';
 const title=document.createElement('h4');title.textContent=t('Pazaryeri stok ve fiyat modeli');
 const status=document.createElement('p');status.setAttribute('role','status');status.textContent=t('Kayıtlı durum okunuyor…');
 const help=document.createElement('p');help.className='form-help';
 const toggle=document.createElement('button');toggle.type='button';toggle.className='btn secondary';toggle.disabled=true;
 panel.append(title,status,help,toggle);anchor.after(panel);
 const url='/inventory/active-marketplace-listings?model=1&company='+encodeURIComponent(company);
 let enabled=null,running=false;
 const paint=()=>{
  status.textContent=t(marketplaceModelDescription(enabled));
  help.textContent=t(enabled
   ?'Kapatırsanız bu modele ait liste ve yeni gönderim işlemleri kapanır. Temel stok modeli ve bağlantı anahtarları değişmez. Değişiklik, aşağıdaki onaydan sonra hemen kaydedilir.'
   :'Açarsanız bu mağazada etkin ilan listesi ve desteklenen stok/fiyat gönderim işlemleri kullanılabilir. Pazaryerine gönderim için ayrıca işlem onayı gerekir. Değişiklik, aşağıdaki onaydan sonra hemen kaydedilir.');
  toggle.textContent=t(enabled?'Pazaryeri stok ve fiyat modelini kapat':'Pazaryeri stok ve fiyat modelini aç');toggle.disabled=false;
 };
 async function load(){
  toggle.disabled=true;
  try{const result=await api(url);if(current()){enabled=result.enabled;paint();}}
  catch(error){if(current()){status.textContent=error.message;toggle.textContent=t('Durumu yeniden kontrol et');toggle.disabled=false;}}
 }
 toggle.onclick=async()=>{
  if(!current()||running||blocked())return;
  if(enabled===null){await load();return;}
  running=true;toggle.disabled=true;
  try{
   const next=!enabled;
   const approved=await confirmAction(t(next
    ?'Pazaryeri stok ve fiyat modeli açılsın mı? Etkin ilan listesi ve desteklenen stok/fiyat gönderim işlemleri kullanılabilir. Bu işlem tek başına pazaryerine veri göndermez.'
    :'Pazaryeri stok ve fiyat modeli kapatılsın mı? Bu modele ait liste ve yeni stok/fiyat gönderimleri kullanılamaz. Temel stok modeli ve bağlantı bilgileri korunur.'),{scope:t('Yalnız seçili mağazaya uygulanır.')});
   if(!approved||!current()||blocked())return;
   const result=await api(url,'POST',{enabled:next},{confirmed:true});
   if(current()){enabled=result.enabled;paint();onChange?.(enabled);}
  }catch(error){if(current())status.textContent=error.message;}
  finally{running=false;if(current())toggle.disabled=false;}
 };
 void load();
 return {busy:()=>running};
}
