import {storefrontPaymentFields} from './storefront-payment-methods.js';
import {storePreview} from './storefront-view.js';
import {shopSiteView} from './storefront-shop-view.js';
import {shopContext} from './storefront-shop-model.js';
import {bindShopRuntime,createShopState} from './storefront-shop-runtime.js';
const root=document.querySelector('[data-site-frame-root]'),state=createShopState();let data,scrollRevision=0,paymentPreview=false;
const height=()=>parent.postMessage({type:'omnigo-site-height',height:root.scrollHeight},location.origin);
const send=action=>{if(action.action==='scroll'){scrollRevision++;window.scrollTo({top:action.top,behavior:'instant'});return;}parent.postMessage({type:'omnigo-site-action',...action},location.origin);};
function paint(){
 if(!data)return;const scroll=window.scrollY,revision=scrollRevision,video=root.querySelector('video[data-shop-video-src]');
 root.className='storefront-preview'+(data.site.shop?.layout==='showcase'?' site-shop':'');root.dataset.siteTheme=data.site.theme;root.dataset.siteAccent=data.site.accent;root.dataset.shopHeadings=data.site.shop?.headingStyle||'interface';
 root.innerHTML=paymentPreview?paymentView():data.site.shop?.layout==='showcase'?shopSiteView(data,state):storePreview(data,{editing:state.editing});
 root.querySelectorAll('[data-site-cart-add]').forEach(button=>button.disabled=state.editing||state.busy||data.products.find(p=>p.key===button.dataset.siteCartAdd)?.available===false);
 const count=root.querySelector('[data-site-cart-count]');if(count)count.textContent=String(state.cart.reduce((n,l)=>n+l.quantity,0));
 root.querySelectorAll('[data-shop-x]').forEach(point=>{point.style.left=Math.max(0,Math.min(100,Number(point.dataset.shopX)||0))+'%';point.style.top=Math.max(0,Math.min(100,Number(point.dataset.shopY)||0))+'%';});
 const next=root.querySelector('video[data-shop-video-src]');if(next){let active=next;if(video?.dataset.shopVideoSrc===next.dataset.shopVideoSrc){next.replaceWith(video);active=video;}else active.src=active.dataset.shopVideoSrc;if(!matchMedia('(prefers-reduced-motion:reduce)').matches)void active.play().catch(()=>{});else active.pause();}
 document.title=data.site.shop?.seo.title||data.site.brand;
 const seo=data.site.shop?.seo||{};
 for(const [name,content] of [['description',seo.description||''],['og:title',seo.title||data.site.brand],['og:description',seo.description||''],['og:image',data.media?.[seo.imageKey]||'']]){
  let meta=document.head.querySelector('meta['+(name.startsWith('og:')?'property':'name')+'="'+name+'"]');
  if(!meta){meta=document.createElement('meta');meta.setAttribute(name.startsWith('og:')?'property':'name',name);document.head.append(meta);}meta.content=content;
 }
 requestAnimationFrame(()=>{if(revision===scrollRevision)window.scrollTo({top:scroll,behavior:'instant'});height();});
}
function paymentView(){
 const fields=storefrontPaymentFields(data.site.shop,{name:'previewPaymentMethod'});
 return '<section class="site-payment-preview"><h2>Ödeme adımı</h2>'+
  (fields||'<p>Havale/EFT ve Kapıda Ödeme kapalı.</p>')+
  '<button type="button" class="btn" data-site-payment-back>Siteye dön</button></section>';
}
const shopRuntime=bindShopRuntime(root,{state,context:()=>data?.site.shop?.layout==='showcase'?shopContext(data):null,paint,send});
window.addEventListener('message',event=>{
 if(event.origin!==location.origin||event.source!==parent)return;
 if(event.data?.type==='omnigo-site-scroll'){if(Number.isFinite(event.data.top)){scrollRevision++;window.scrollTo({top:Math.max(0,event.data.top),behavior:'instant'});}return;}
 if(event.data?.type==='omnigo-site-navigate'&&data){
  paymentPreview=event.data.kind==='payment'&&state.editing;
  if(paymentPreview){scrollRevision++;window.scrollTo({top:0,behavior:'instant'});paint();}
  else shopRuntime.navigate(event.data.kind,event.data.id);
  return;
 }
 if(event.data?.type!=='omnigo-site-render'||!event.data.data?.site||!Array.isArray(event.data.data.products))return;
 const message=event.data,layout=data?.site.shop?.layout;data=message.data;state.editing=message.editing;state.busy=message.busy;state.cart=Array.isArray(message.cart)?message.cart:[];
 if(layout!==data.site.shop?.layout)Object.assign(state,{route:'home',category:'',brand:'',query:'',page:0});
 state.favorites=new Set([...state.favorites].filter(key=>data.products.some(p=>p.key===key)));
 if(message.feedback&&message.feedback!==state.feedback){state.feedback=message.feedback;if(/^Deneme #\d+ kaydedildi/.test(state.feedback))state.route='complete';}
 if(typeof message.font==='string')document.documentElement.style.setProperty('--site-font',message.font);
 paint();
});
root.addEventListener('load',height,true);new ResizeObserver(height).observe(root);
root.addEventListener('click',event=>{
 const button=event.target.closest('button');if(!button||button.disabled)return;
 if(button.hasAttribute('data-site-payment-back')){paymentPreview=false;paint();return;}
 if(button.dataset.siteScroll)send({action:'scroll',top:root.querySelector('[data-site-products]')?.offsetTop||0});
 if(button.hasAttribute('data-site-cart-open'))send({action:'cart'});
 if(button.dataset.siteCartAdd)send({action:'add',key:button.dataset.siteCartAdd});
});

matchMedia('(prefers-reduced-motion:reduce)').addEventListener('change',paint);
