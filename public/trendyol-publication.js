import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';

const labels={
 queued:'Gönderim sırasına alındı.',
 sending:'Pazaryeri isteği işleniyor.',
 waiting:'İstek alındı. Pazaryeri onayı bekleniyor.',
 approved:'Pazaryerinde ürün onayı doğrulandı.',
 rejected:'İlan gönderilemedi veya pazaryeri başvuruyu reddetti.',
 action_required:'n11 katalog eşleşmesi için satıcı onayı gerekiyor.',
 uncertain:'Sonuç doğrulanamadı. Aynı barkod tekrar gönderilmeyecek.'
};
export function mountMarketplacePublication(details,{company,item,channel,current,signal,version}){
 const url='/inventory/product-publication?'+new URLSearchParams({company,productKey:item.key,provider:channel.id});
 const status=details.querySelector('[data-publication-status]');
 const form=details.querySelector('[data-publication-form]'),button=form.querySelector('button');
 let timer;
 const stop=()=>clearTimeout(timer);
 signal.addEventListener('abort',stop,{once:true});
 function show(job,connected=false){
  status.textContent=labels[job.state]||'İlan durumu okunuyor.';
  if(job.receipt)status.textContent+=' İşlem no: '+job.receipt;
  button.disabled=!(channel.id==='n11'&&job.state==='rejected'&&connected);
  if(['queued','sending','waiting','action_required'].includes(job.state)){
   stop();
   timer=setTimeout(()=>void refresh(),job.state==='action_required'?60000:12000);
  }
 }
 async function refresh(){
  try{
   const data=await api(url,'GET',undefined,{signal});
   if(!current())return;
   if(data.job){show(data.job,data.connected);return;}
   button.disabled=!data.ready||!data.connected;
   status.textContent=!data.ready?'İlan kuyruğu hazır değil.':data.connectionMessage||'';
  }catch(error){if(current())status.textContent=error.message;}
 }
 form.onsubmit=async event=>{
  event.preventDefault();
  if(!current()||button.disabled)return false;
  const input=new FormData(form);
  const images=input.get('images').split(/\r?\n/).map(value=>value.trim()).filter(Boolean);
  const savedVersion=version();
  const channelFields=channel.id==='trendyol'
   ?{origin:input.get('origin').trim().toUpperCase()}
   :{preparingDay:Number(input.get('preparingDay'))};
  button.disabled=true;
  const confirm=await confirmAction(`Kaydedilmiş ilan taslağını seçili mağazanın ${channel.label} hesabına göndermek istiyor musunuz?`,{scope:item.title});
  if(!current())return false;
  if(!confirm){button.disabled=false;return false;}
  try{
   const result=await api(url,'POST',{provider:channel.id,version:savedVersion,...channelFields,images,confirmed:true},{signal});
   if(current())show(result);
   return true;
  }catch(error){
   if(current()){status.textContent=error.message;button.disabled=false;}
   return false;
  }
 };
 void refresh();
}
