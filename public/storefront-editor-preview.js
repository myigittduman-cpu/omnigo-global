import {parseMoneyAmount} from './money-value.js';
import {mountStorefrontFrame} from './storefront-frame-host.js';

/** Kaydedilmemiş taslağın görünümü; sunucuya veya stok kartlarına yazmaz. */
export function storefrontDraftPreview(data,draft,metadata){
 const site={...data.site,...draft,products:[]};
 const products=draft.products.map(item=>{
  const product=metadata.get(item.key)||{key:item.key,title:'Kullanılamayan ürün',sku:'',available:false};
  let price=0;try{price=parseMoneyAmount(item.price);}catch{/* Yazım sürerken eksik fiyat taslağı önizlemeyi durdurmaz. */}
  return {...product,imageUrl:data.media?.[item.imageKey]||product.imageUrl,priceCents:Number.isSafeInteger(price)&&price>0?price:0,priceMissing:!Number.isSafeInteger(price)||price<=0};
 });
 return {...data,site,products};
}

export function bindStorefrontEditorPreview(dialog,{data,company,read,metadata,current,signal}){
 const pane=dialog.querySelector('[data-site-live-preview]');
 const siteFrame=mountStorefrontFrame(pane,{company,data:storefrontDraftPreview(data,read(),metadata),editing:true,current,signal});
 const mode=matchMedia('(max-width:760px)').matches?'mobile':'desktop';siteFrame.width(mode);dialog.querySelectorAll('[data-site-editor-width]').forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.siteEditorWidth===mode)));
 let frame=0;
 const paint=()=>{
  frame=0;if(!current())return;
  siteFrame.update(storefrontDraftPreview(data,read(),metadata));
 };
 const update=()=>{if(!frame)frame=requestAnimationFrame(paint);};
 dialog.addEventListener('input',event=>{if(event.target.closest('[data-site-fields],[data-site-selected]'))update();},{signal});
 dialog.addEventListener('click',event=>{
  if(!current())return;
  const jump=event.target.closest('button[data-shop-preview-kind]');
  if(jump)siteFrame.navigate(jump.dataset.shopPreviewKind,jump.dataset.shopPreviewId);
  const button=event.target.closest('button[data-site-editor-width]');
  if(button){siteFrame.width(button.dataset.siteEditorWidth);dialog.querySelectorAll('[data-site-editor-width]').forEach(el=>el.setAttribute('aria-pressed',String(el===button)));}
 },{signal});
 signal.addEventListener('abort',()=>cancelAnimationFrame(frame),{once:true});
 paint();return {update};
}
