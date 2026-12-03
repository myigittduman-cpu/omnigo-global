import {websiteSiteView} from './website-site-view.js';
import {checkoutProducts,websitePreviewMethods} from './website-checkout.js';

const root=document.querySelector('[data-website-root]');
const preview=document.body.hasAttribute('data-website-frame');
const exported=document.body.hasAttribute('data-website-export');
const project=new URL(location.href).searchParams.get('site');
const storageKey='website-cart:'+project;
let data,query='',request,submitting=false;
const commerce={cart:new Map(),methods:[],preview,receipt:null};

function paint(){
 if(!data)return;
 const s=data.site;
 root.dataset.theme=s.theme;root.dataset.accent=s.accent;
 root.innerHTML=websiteSiteView(data,location.hash.slice(1)||'home',query,commerce);
 document.title=s.shop.seo.title||s.brand;
 let meta=document.head.querySelector('meta[name="description"]');
 if(!meta){meta=document.createElement('meta');meta.name='description';document.head.append(meta);}
 meta.content=s.shop.seo.description||'';
}

function persistCart(){
 if(preview||exported)return;
 try{sessionStorage.setItem(storageKey,JSON.stringify([...commerce.cart]));}catch{/* Sepet geçerli sayfa oturumunda kullanılabilir. */}
}

function applyData(value){
 data=value;
 commerce.methods=preview?websitePreviewMethods(data.site):exported?[]:data.checkoutMethods||[];
 commerce.cart=new Map(checkoutProducts(data,commerce.cart).map(p=>[p.key,p.quantity]));
 paint();
}

window.addEventListener('hashchange',()=>{
 if(!submitting)paint();
 window.scrollTo({top:0,behavior:'instant'});
});
root.addEventListener('click',event=>{
 const field=event.target.closest('button');
 if(!field||submitting||!commerce.methods.length)return;
 const key=field.dataset.webBuy;
 if(key&&data.site.catalog.some(p=>p.key===key&&p.priceCents>0)){
  if(!commerce.cart.has(key)&&commerce.cart.size>=50){location.hash='#cart';return;}
  commerce.cart.set(key,Math.min(99,(commerce.cart.get(key)||0)+1));persistCart();
  if(location.hash==='#cart')paint();else location.hash='#cart';
 }
 if(field.dataset.webRemove){commerce.cart.delete(field.dataset.webRemove);persistCart();paint();}
});
root.addEventListener('change',event=>{
 const key=event.target.dataset.webQuantity;
 if(!key||submitting||!commerce.cart.has(key))return;
 const quantity=Number(event.target.value);
 if(Number.isInteger(quantity)&&quantity>=1&&quantity<=99)commerce.cart.set(key,quantity);
 persistCart();paint();
});
root.addEventListener('submit',async event=>{
 const form=event.target;
 if(form.matches('[data-web-search]')){event.preventDefault();query=form.elements.query.value.trim();paint();return;}
 if(!form.matches('[data-web-order-form]'))return;
 event.preventDefault();
 if(preview||exported||submitting||!data||!commerce.methods.length)return;
 const fields=new FormData(form);
 const buyer=Object.fromEntries(['name','phone','email','city','district','address'].map(key=>[key,fields.get(key)]));
 const lines=checkoutProducts(data,commerce.cart).map(({key,quantity})=>({key,quantity}));
 const order={version:data.version,lines,buyer,method:fields.get('method'),accepted:fields.has('accepted')};
 const signature=JSON.stringify(order);
 if(!request||request.signature!==signature)request={signature,id:crypto.randomUUID().replaceAll('-','')};
 const button=form.querySelector('button[type=submit]'),message=form.querySelector('[data-web-order-status]');
 submitting=true;button.disabled=true;message.textContent='Sipariş kaydediliyor…';
 try{
  const response=await fetch('/api/website-public/orders?site='+project,{
   method:'POST',credentials:'omit',headers:{'Content-Type':'application/json'},body:JSON.stringify({...order,requestId:request.id}),
  });
  const payload=await response.json();
  if(!response.ok)throw Error(payload.error||'Sipariş kaydedilemedi.');
  commerce.receipt=payload;commerce.cart.clear();persistCart();request=null;
  if(location.hash==='#receipt')paint();else location.hash='#receipt';
 }catch(error){message.textContent=error.message==='Failed to fetch'?'Bağlantı kesildi. Siparişi aynı bilgilerle yeniden deneyin.':error.message;}
 finally{submitting=false;button.disabled=false;}
});

if(preview){
 window.addEventListener('message',event=>{
  if(event.origin===location.origin&&event.source===parent&&event.data?.type==='website-preview'&&event.data.data?.site)applyData(event.data.data);
 });
}else if(!exported&&!/^[a-f0-9]{32}$/.test(project||'')){
 root.textContent='Geçerli site bağlantısı kullanın.';
}else{
 if(!exported){
  try{
   const stored=JSON.parse(sessionStorage.getItem(storageKey)||'[]');
   commerce.cart=new Map(stored.filter(line=>Array.isArray(line)&&typeof line[0]==='string'&&Number.isInteger(line[1])&&line[1]>0&&line[1]<=99).slice(0,50));
  }catch{/* Bozuk sepet kaydı boş sepet olarak açılır. */}
 }
 fetch(exported?'./website-data.json':'/api/website-public?site='+project,{credentials:'omit',cache:'no-store'})
  .then(async response=>{if(!response.ok)throw Error('Yayımlanmış site bulunamadı.');return response.json();})
  .then(applyData).catch(error=>root.textContent=error.message);
}
