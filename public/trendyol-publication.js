import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';

const labels={
 queued:'Gönderim sırasına alındı.',
 sending:'Pazaryeri isteği işleniyor.',
 waiting:'İstek alındı. Pazaryeri onayı bekleniyor.',
 approved:'Pazaryerinde ürün onayı doğrulandı.',
 rejected:'İlan gönderilemedi veya pazaryeri başvuruyu reddetti.',
 action_required:'Pazaryeri katalog eşleşmesi için satıcı onayı gerekiyor.',
 stock_required:'Katalog onaylandı. Stok ve fiyat gönderim sırasına alındı.',
 stock_sending:'Stok ve fiyat gönderiliyor.',
 stock_waiting:'İdefix stok ve fiyat sonucu doğrulanıyor.',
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
  if(['queued','sending','waiting','action_required','stock_required','stock_sending','stock_waiting'].includes(job.state)){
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
  const channelFields=Object.fromEntries(['origin','preparingDay','desi'].filter(name=>input.has(name)).map(name=>[
   name,name==='origin'?input.get(name).trim().toUpperCase():Number(input.get(name))
  ]));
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
