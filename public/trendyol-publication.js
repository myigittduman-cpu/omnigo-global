import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';

const labels={
 queued:'Gönderim sırasına alındı.',
 sending:'Pazaryeri isteği işleniyor.',
 waiting:'İstek alındı. Trendyol onayı bekleniyor.',
 approved:'Trendyol ürün onayını doğruladı.',
 rejected:'İlan gönderilemedi veya Trendyol başvuruyu reddetti.',
 uncertain:'Sonuç doğrulanamadı. Aynı barkod tekrar gönderilmeyecek.'
};
export function mountTrendyolPublication(details,{company,item,current,signal,version}){
 const url='/inventory/product-publication?'+new URLSearchParams({company,productKey:item.key});
 const status=details.querySelector('[data-publication-status]');
 const form=details.querySelector('[data-publication-form]'),button=form.querySelector('button');
 let timer;
 const stop=()=>clearTimeout(timer);
 signal.addEventListener('abort',stop,{once:true});
 function show(job){
  status.textContent=labels[job.state]||'İlan durumu okunuyor.';
  if(job.receipt)status.textContent+=' İşlem no: '+job.receipt;
  button.disabled=true;
  if(['queued','sending','waiting'].includes(job.state)){stop();timer=setTimeout(()=>void refresh(),12000);}
 }
 async function refresh(){
  try{
   const data=await api(url,'GET',undefined,{signal});
   if(!current())return;
   if(data.job){show(data.job);return;}
   button.disabled=!data.ready||!data.connected;
   status.textContent=!data.ready?'İlan kuyruğu hazır değil.':!data.connected?'Bu mağazanın doğrudan Trendyol bağlantısı yok.':'';
  }catch(error){if(current())status.textContent=error.message;}
 }
 form.onsubmit=async event=>{
  event.preventDefault();
  if(!current()||button.disabled)return false;
  const input=new FormData(form);
  const images=input.get('images').split(/\r?\n/).map(value=>value.trim()).filter(Boolean);
  const savedVersion=version(),origin=input.get('origin').trim().toUpperCase();
  button.disabled=true;
  const confirm=await confirmAction('Kaydedilmiş ilan taslağını seçili mağazanın canlı Trendyol hesabına göndermek istiyor musunuz?',{scope:item.title});
  if(!current())return false;
  if(!confirm){button.disabled=false;return false;}
  try{
   const result=await api(url,'POST',{provider:'trendyol',version:savedVersion,origin,images,confirmed:true},{signal});
   if(current())show(result);
   return true;
  }catch(error){
   if(current()){status.textContent=error.message;button.disabled=false;}
   return false;
  }
 };
 void refresh();
}
