import {storePreview} from './storefront-view.js';
import {parseMoneyAmount} from './money-value.js';

/** Kaydedilmemiş taslağın görünümü; sunucuya veya stok kartlarına yazmaz. */
export function storefrontDraftPreview(data,draft,metadata){
 const site={...data.site,...draft,products:[]};
 const products=draft.products.map(item=>{
  const product=metadata.get(item.key)||{key:item.key,title:'Kullanılamayan ürün',sku:'',available:false};
  let price=0;try{price=parseMoneyAmount(item.price);}catch{/* Yazım sürerken eksik fiyat taslağı önizlemeyi durdurmaz. */}
  return {...product,priceCents:Number.isSafeInteger(price)&&price>0?price:0,priceMissing:!Number.isSafeInteger(price)||price<=0};
 });
 return {...data,site,products};
}

export function bindStorefrontEditorPreview(dialog,{data,read,metadata,current,signal}){
 const pane=dialog.querySelector('[data-site-live-preview]'),host=pane.querySelector('.storefront-preview');
 let frame=0;
 const paint=()=>{
  frame=0;if(!current())return;
  const value=storefrontDraftPreview(data,read(),metadata),top=pane.scrollTop;
  host.dataset.siteTheme=value.site.theme;host.dataset.siteAccent=value.site.accent;
  host.innerHTML=storePreview(value,{editing:true});pane.scrollTop=top;
 };
 const update=()=>{if(!frame)frame=requestAnimationFrame(paint);};
 dialog.addEventListener('input',event=>{if(event.target.closest('[data-site-fields],[data-site-selected]'))update();},{signal});
 dialog.addEventListener('click',event=>{
  if(!current())return;
  const button=event.target.closest('button[data-site-editor-width]');
  if(button){host.dataset.siteWidthMode=button.dataset.siteEditorWidth;dialog.querySelectorAll('[data-site-editor-width]').forEach(el=>el.setAttribute('aria-pressed',String(el===button)));}
  if(event.target.closest('[data-site-live-preview] [data-site-scroll]'))host.querySelector('[data-site-products]')?.scrollIntoView({block:'start'});
 },{signal});
 signal.addEventListener('abort',()=>cancelAnimationFrame(frame),{once:true});
 paint();return {update};
}
