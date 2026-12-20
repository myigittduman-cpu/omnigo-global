import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';

const labels={
 queued:'Gönderim sırasına alındı.',
 sending:'Pazaryeri isteği işleniyor.',
 waiting:'İstek alındı. Pazaryeri onayı bekleniyor.',
 approved:'Pazaryerinde ürün onayı doğrulandı.',
 rejected:'İlan gönderilemedi veya pazaryeri başvuruyu reddetti.',
 action_required:'Pazaryeri katalog eşleşmesi için satıcı onayı gerekiyor.',
 match_queued:'Katalog eşleşmesi onay sırasına alındı.',
 match_sending:'Katalog eşleşmesi onaylanıyor.',
 match_waiting:'Pazaryeri katalog onayının sonucu bekleniyor.',
 catalog_required:'Bu barkod Koçtaş kataloğunda yok. Önce bir katalog kaydı gerekiyor.',
 stock_required:'Katalog onaylandı. Stok ve fiyat gönderim sırasına alındı.',
 stock_sending:'Stok ve fiyat gönderiliyor.',
 stock_waiting:'İdefix stok ve fiyat sonucu doğrulanıyor.',
 shipping_required:'İlan onaylandı. Teslimat bilgileri sırada.',
 shipping_sending:'Teslimat bilgileri Hepsiburada’ya gönderiliyor.',
 shipping_waiting:'Teslimat bilgileri Hepsiburada’dan doğrulanıyor.',
 shipping_rejected:'İlan onaylandı. Hepsiburada teslimat bilgilerini reddetti.',
 shipping_unknown:'İlan onaylandı. Teslimat güncellemesi doğrulanamadı.',
 uncertain:'Sonuç doğrulanamadı. Aynı barkod tekrar gönderilmeyecek.'
};
// Leave control characters visible to the n11 validator instead of stripping them.
export const n11BarcodeValue=value=>value.replace(/^ +| +$/g,'');

export function publicationFields(form){
 const input=new FormData(form);
 const fields={};
 for(const key of ['origin','condition','preparingDay','desi','warranty','weight']){
  if(!input.has(key))continue;
  const value=String(input.get(key)).trim();
  if(value==='')continue;
  fields[key]=key==='origin'?value.toUpperCase():key==='condition'?value:Number(value);
 }
 if(input.has('trendyolBarcode'))fields.trendyolBarcode=String(input.get('trendyolBarcode')).trim();
 if(input.has('n11Barcode'))fields.n11Barcode=n11BarcodeValue(String(input.get('n11Barcode')));
 if(input.has('images'))fields.images=String(input.get('images')).split(/\r?\n/).map(value=>value.trim()).filter(Boolean);
 return fields;
}
export function mountMarketplacePublication(details,{company,item,channel,current,signal,version,detailed=false,onRefresh=()=>{}}){
 const url='/inventory/product-publication?'+new URLSearchParams({company,productKey:item.key,provider:channel.id});
 const status=details.querySelector('[data-publication-status]');
 const form=details.querySelector('[data-publication-form]'),button=form.querySelector('[type=submit]');
 const matchButton=document.createElement('button');
 matchButton.type='button';
 matchButton.className='btn';
 matchButton.textContent='Katalog eşleşmesini incele';
 matchButton.hidden=true;
 const reviewable=['idefix','hepsiburada','koctas'].includes(channel.id);
 if(reviewable)status.after(matchButton);
 let reviewingMatch=false;
 let timer;
 const stop=()=>clearTimeout(timer);
 signal.addEventListener('abort',stop,{once:true});
 function show(job,connected=false){
  status.textContent=labels[job.state]||'İlan durumu okunuyor.';
  if(job.shippingReceipt)status.textContent+=' Kargo işlem no '+job.shippingReceipt;
  else if(job.receipt&&!['catalog-review','catalog-missing'].includes(job.receipt))status.textContent+=' İşlem no: '+job.receipt;
  button.disabled=!(connected&&((['n11','pttavm'].includes(channel.id)&&job.state==='rejected')||(channel.id==='koctas'&&job.state==='catalog_required')));
  matchButton.hidden=!(reviewable&&job.state==='action_required'&&connected);
  stop();
  if(['queued','sending','waiting','action_required','match_queued','match_sending','match_waiting','stock_required','stock_sending','stock_waiting','shipping_required','shipping_sending','shipping_waiting'].includes(job.state)){
   stop();
   timer=setTimeout(()=>void refresh(),job.state==='action_required'?60000:12000);
  }
 }
 async function refresh(){
  try{
   const data=await api(url,'GET',undefined,{signal});
   if(!current())return;
   onRefresh(data.job);
   if(data.job){show(data.job,data.connected);return;}
   matchButton.hidden=true;
   button.disabled=!data.ready||!data.connected;
   status.textContent=!data.ready?'İlan kuyruğu hazır değil.':data.connectionMessage||'';
  }catch(error){if(current())status.textContent=error.message;}
 }
 matchButton.onclick=async()=>{
  if(!current()||reviewingMatch)return;
  reviewingMatch=true;
  matchButton.disabled=true;
  try{
   const match=await api(url+'&action=review-match','GET',undefined,{signal});
   if(!current())return;
   const description=[`${channel.label} kataloğu`,match.name,match.brand,match.category||match.catalogCode,`Barkod ${match.barcode}`].filter(Boolean).join(' · ');
   const approved=await confirmAction(
    `${description}. Bu ürün stok kartınızla eşleşiyorsa onaylayın. Onaydan sonra ilan taslaktaki stok ve fiyat ile satışa açılabilir.`,
    {scope:item.title,approveLabel:'Eşleşmeyi onayla'}
   );
   if(!current()||!approved)return;
   const result=await api(url,'POST',{provider:channel.id,action:'approve-match',fingerprint:match.fingerprint,confirmed:true},{signal});
   if(current())show(result);
  }catch(error){
   if(current())status.textContent=error.message;
  }finally{
   reviewingMatch=false;
   matchButton.disabled=false;
  }
 };
 form.onsubmit=async event=>{
  event.preventDefault();
  if(!current()||button.disabled)return false;
  const fields=publicationFields(form);
  const savedVersion=version();
  button.disabled=true;
  const confirm=channel.id==='koctas'||await confirmAction(`Kaydedilmiş ilan taslağını seçili mağazanın ${channel.label} hesabına göndermek istiyor musunuz?`,{scope:item.title});
  if(!current())return false;
  if(!confirm){button.disabled=false;return false;}
  try{
   const result=await api(url,'POST',{provider:channel.id,version:savedVersion,...fields,confirmed:true},{signal});
   if(current())show(result);
   return true;
  }catch(error){
   if(current()){status.textContent=error.message;button.disabled=false;}
   return false;
  }
 };
 if(detailed){
  button.hidden=true;
  form.querySelector('[data-save-publication]').hidden=true;
  details.addEventListener('toggle',()=>{if(details.open)void refresh();else stop();},{signal});
  if(details.open)void refresh();
 }else void refresh();
 return refresh;
}
