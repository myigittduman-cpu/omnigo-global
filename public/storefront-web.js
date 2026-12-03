import {enabledStorefrontPayments} from './storefront-payment-methods.js';
import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {mountStorefrontFrame} from './storefront-frame-host.js';
import {storefrontWebHref} from './storefront-web-link.js';
const main=document.querySelector('[data-site-web-main]'),button=document.querySelector('[data-site-web-reload]'),version=document.querySelector('[data-site-web-version]');
const paymentButton=document.querySelector('[data-site-web-payment]');
const raw=new URL(location.href).searchParams.get('company');let company=0,active,previewFrame,request=0;
try{if(!raw||!/^[1-9][0-9]{0,9}$/.test(raw))throw Error();storefrontWebHref(raw);company=Number(raw);}catch{main.innerHTML=contentError('Geçerli bir mağaza önizleme bağlantısı kullanın.');button.disabled=true;}
if(company){
 paymentButton.addEventListener('click',()=>previewFrame?.navigate('payment',''));
 document.querySelector('[data-site-web-editor]').href='/?siteEditor='+company;
 async function load(){
  const current=++request;button.disabled=true;paymentButton.hidden=true;
  try{
   const data=await api('/storefront?company='+company);if(current!==request)return;
   if(!data.version)throw Error('Önce oluşturucuda site taslağını kaydedin.');
   active?.abort();active=new AbortController();
   const canvas=document.createElement('div');canvas.className='site-web-canvas';main.replaceChildren(canvas);
   previewFrame=mountStorefrontFrame(canvas,{company,data,editing:true,signal:active.signal,current:()=>current===request});
   previewFrame.width('browser');
   paymentButton.hidden=enabledStorefrontPayments(data.site.shop).length===0;
   document.title=data.site.brand+' · Web önizlemesi';version.textContent='Kaydedilmiş taslak · Sürüm '+data.version+' · Gerçek satış kapalı';
  }catch(error){
   if(current!==request)return;active?.abort();
   main.innerHTML=error.status===401?`<section class="site-web-status"><h1>Yönetici girişi gerekli</h1><p>Kaydedilmiş siteyi görüntülemek için Omnigo yönetici hesabınızla giriş yapın. Girişten sonra bu önizleme açılır.</p><a href="/?sitePreview=${company}">Yönetici girişi yap</a></section>`:`<section class="site-web-status">${contentError(error.message)}</section>`;
   version.textContent='Yöneticiye özel · Gerçek satış kapalı';
  }finally{if(current===request)button.disabled=false;}
 }
 main.innerHTML=loadingState('Kaydedilmiş site hazırlanıyor…');button.addEventListener('click',load);void load();
}
