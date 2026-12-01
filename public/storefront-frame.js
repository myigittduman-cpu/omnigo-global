import {storePreview} from './storefront-view.js';
const root=document.querySelector('[data-site-frame-root]');
const height=()=>parent.postMessage({type:'omnigo-site-height',height:root.scrollHeight},location.origin);
window.addEventListener('message',event=>{
 if(event.origin!==location.origin||event.source!==parent||event.data?.type!=='omnigo-site-render')return;
 const {data,editing,cartCount,busy,font}=event.data;
 if(!data?.site||!Array.isArray(data.products))return;
 if(typeof font==='string')document.documentElement.style.setProperty('--site-font',font);
 root.dataset.siteTheme=data.site.theme;root.dataset.siteAccent=data.site.accent;
 root.innerHTML=storePreview(data,{editing});
 root.querySelectorAll('[data-site-cart-add]').forEach(button=>button.disabled=editing||busy||data.products.find(p=>p.key===button.dataset.siteCartAdd)?.available===false);
 const count=root.querySelector('[data-site-cart-count]');if(count)count.textContent=String(cartCount||0);
 requestAnimationFrame(height);
});
root.addEventListener('load',height,true);new ResizeObserver(height).observe(root);
root.addEventListener('click',event=>{
 const button=event.target.closest('button');if(!button||button.disabled)return;
 let action;
 if(button.dataset.siteScroll)action={action:'scroll',top:root.querySelector('[data-site-products]')?.offsetTop||0};
 if(button.hasAttribute('data-site-cart-open'))action={action:'cart'};
 if(button.dataset.siteCartAdd)action={action:'add',key:button.dataset.siteCartAdd};
 if(action)parent.postMessage({type:'omnigo-site-action',...action},location.origin);
});
