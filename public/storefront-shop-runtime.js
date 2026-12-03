export const createShopState=()=>({route:'home',category:'',brand:'',query:'',sort:'default',page:0,product:'',imageIndex:0,pageId:'',favorites:new Set(),cart:[],editing:true,busy:false,feedback:'',paymentMethod:''});
export function bindShopRuntime(root,{state,context,paint,send}){
 const navigate=(route,values={})=>{Object.assign(state,{route,page:0,imageIndex:0,...values});paint();send({action:'scroll',top:0});};
 const target=(kind,id)=>{
  if(kind==='category')navigate('catalog',{category:id,brand:'',query:''});
  else if(kind==='brand')navigate('catalog',{brand:id,category:'',query:''});
  else if(kind==='product')navigate('product',{product:id});
  else if(kind==='page')navigate('page',{pageId:id});
  else navigate('catalog',{category:'',brand:'',query:''});
 };
 root.addEventListener('click',event=>{
  if(!context())return;const button=event.target.closest('button');if(!button||button.disabled)return;const d=button.dataset;
  if(button.hasAttribute('data-shop-home'))navigate('home');
  else if(button.hasAttribute('data-shop-all'))target('all','');
  else if(d.shopCategory)target('category',d.shopCategory);
  else if(d.shopBrand)target('brand',d.shopBrand);
  else if(d.shopProduct)target('product',d.shopProduct);
  else if(d.shopPage)target('page',d.shopPage);
  else if(button.hasAttribute('data-shop-brands'))navigate('brands');
  else if(button.hasAttribute('data-shop-account'))navigate('account');
  else if(button.hasAttribute('data-shop-favorites'))navigate('favorites',{category:'',brand:'',query:''});
  else if(button.hasAttribute('data-shop-cart'))navigate('cart');
  else if(button.hasAttribute('data-shop-checkout'))navigate('checkout');
  else if(d.shopTargetKind)target(d.shopTargetKind,d.shopTargetId);
  else if(d.shopFavorite){if(state.favorites.has(d.shopFavorite))state.favorites.delete(d.shopFavorite);else state.favorites.add(d.shopFavorite);paint();}
  else if(d.shopCartRemove)send({action:'remove',key:d.shopCartRemove});
  else if(d.shopPageNo!==undefined){state.page=Math.max(0,Number(d.shopPageNo)||0);paint();send({action:'scroll',top:0});}
  else if(d.shopImageIndex!==undefined){state.imageIndex=Math.max(0,Number(d.shopImageIndex)||0);paint();}
  else if(button.hasAttribute('data-shop-top'))send({action:'scroll',top:0});
 });
 root.addEventListener('submit',event=>{
  const form=event.target;if(!context())return;
  if(form.hasAttribute('data-shop-search')){event.preventDefault();navigate('catalog',{query:form.elements.query.value.trim(),category:'',brand:''});}
  if(form.hasAttribute('data-shop-checkout-form')){event.preventDefault();if(!state.editing&&!state.busy&&state.cart.length)send({action:'checkout',paymentMethod:form.elements?.paymentMethod?.value||undefined});}
  if(form.hasAttribute('data-shop-newsletter')){event.preventDefault();state.feedback='Deneme bülten formu kontrol edildi. E-posta gönderilmedi.';paint();}
 });
 root.addEventListener('change',event=>{
  const field=event.target;if(field.name==='paymentMethod')state.paymentMethod=field.value;
  if(['category','brand','sort'].includes(field.dataset.shopFilter)){state[field.dataset.shopFilter]=field.value;state.page=0;paint();}
  if(field.dataset.shopCartQuantity){const value=Number(field.value);if(Number.isInteger(value)&&value>=1&&value<=99)send({action:'quantity',key:field.dataset.shopCartQuantity,quantity:value});}
 });
 root.addEventListener('toggle',event=>{const menu=event.target;if(menu.matches?.('.shop-mega[open]'))root.querySelectorAll('.shop-mega[open]').forEach(other=>{if(other!==menu)other.open=false;});},true);
 root.addEventListener('mouseover',event=>{if(matchMedia('(hover:hover) and (pointer:fine)').matches){const menu=event.target.closest('.shop-mega');if(menu)menu.open=true;}});
 root.addEventListener('mouseout',event=>{const menu=event.target.closest('.shop-mega');if(menu&&!menu.contains(event.relatedTarget))menu.open=false;});
 return {navigate:target};
}
