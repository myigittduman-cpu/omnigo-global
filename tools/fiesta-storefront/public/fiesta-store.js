import {storeModel,view,results,drawer,icon,project} from './fiesta-store-view.js';
import {acceptsCard,orderController} from './fiesta-checkout.js';
import {storefrontAudience} from './website-audience.js';
import {setupBlocks,bindBlocks} from './website-blocks.js';
const root=document.getElementById('app'),preview=document.body.hasAttribute('data-preview');
const find=query=>document.querySelector(query);
const panel=find('dialog'),status=find('[role=status]');
const state={cart:new Map(),compare:new Map(),favorites:new Map()};
const reduced=matchMedia('(prefers-reduced-motion: reduce)');
let model,activeRoute,toastTimer,slideTimer,paused=reduced.matches||preview,activeSlide=0;
let selection=document.body.dataset.product?'product/'+document.body.dataset.product:'home';
const route=()=>preview?selection:location.hash.slice(1)||'home';
const audience=preview?null:storefrontAudience(root,project,()=>paint(true));
const order=orderController({preview,cart:state.cart,save,credential:()=>audience?.credential()});
let shared=false;
const cartKey='website-cart:'+project;
const storage='fiesta.store.v1:'+project;
function notify(message){
 status.textContent=message;
 clearTimeout(toastTimer);
 toastTimer=setTimeout(()=>{status.textContent='';},2600);
}
function restore(){
 if(preview)return;
 try{
  const entries=JSON.parse(localStorage.getItem(storage)||'{}');
  for(const [kind,rows] of Object.entries(state)){
   const records=kind==='cart'?JSON.parse(sessionStorage.getItem(cartKey)||'[]'):entries[kind];
   if(!Array.isArray(records)||records.length>50)continue;
   for(const [key,n] of records)if(model.items.has(key)&&Number.isInteger(n)&&n>0&&n<=99)rows.set(key,n);
  }
 }catch{notify('Kayıtlı seçimler okunamadı.');}
 const url=new URL(location.href),basket=url.searchParams.get('basket');
 if(!basket)return;
 const rows=basket.split('~');
 if(rows.length<=50&&rows.every(row=>/^[a-f0-9]{64}\.[1-9][0-9]?$/.test(row))){
  const linked=new Map(rows.map(row=>row.split('.')).map(([k,n])=>[k,Number(n)]));
  if(linked.size===rows.length&&rows.every(row=>model.items.get(row.split('.')[0])?.priceCents>0)){
   state.cart.clear();
   for(const [key,n] of linked)state.cart.set(key,n);
   shared=true;save();
  }
 }
 url.searchParams.delete('basket');
 history.replaceState(null,'',url);
}
function save(){
 if(preview)return;
 audience?.updateCart(state.cart);
 try{
  sessionStorage.setItem(cartKey,JSON.stringify([...state.cart]));
  localStorage.setItem(storage,JSON.stringify({favorites:[...state.favorites],compare:[...state.compare]}));
 }
 catch{notify('Seçimleriniz yalnızca bu sekmede tutuluyor.');}
}
function updateButtons(){
 for(const btn of root.querySelectorAll('[data-key]')){
  const {action,key}=btn.dataset;
  if(action!=='favorites'&&action!=='compare')continue;
  const selected=state[action].has(key);
  btn.setAttribute('aria-pressed',String(selected));
  btn.title=btn.ariaLabel=action==='favorites'?(selected?'Favorilerimden kaldır':'Favorilerime ekle'):(selected?'Karşılaştırmadan çıkar':'Karşılaştırmaya ekle');
 }
 for(const name of Object.keys(state)){
  const badge=find('.tool.'+name+' b');
  if(!badge)continue;
  const n=[...state[name].values()].reduce((a,b)=>a+b,0);
  badge.textContent=String(n);badge.hidden=!n;
 }
}
// Preserve the live image, video, form and focus nodes when a draft changes.
function reconcile(target,next){
 if(target.isEqualNode(next))return;
 if(target.nodeName!==next.nodeName){target.replaceWith(next.cloneNode(true));return;}
 if(target.nodeType!==1){target.nodeValue=next.nodeValue;return;}
 const open=target.tagName==='DETAILS'?target.open:null;
 for(const attr of [...target.attributes])if(!next.hasAttribute(attr.name))target.removeAttribute(attr.name);
 for(const attr of next.attributes)if(target.getAttribute(attr.name)!==attr.value)target.setAttribute(attr.name,attr.value);
 if(open!==null)target.open=open;
 while(target.childNodes.length>next.childNodes.length)target.lastChild.remove();
 for(const [i,node] of next.childNodes.entries()){
  if(!target.childNodes[i])target.append(node.cloneNode(true));
  else reconcile(target.childNodes[i],node);
 }
}
function renderInto(el,html){
 const next=el.cloneNode(false);
 next.innerHTML=html;
 reconcile(el,next);
}
function cycle(n){
 const slides=[...root.querySelectorAll('.scene')];
 if(!slides.length)return;
 activeSlide=(n+slides.length)%slides.length;
 slides.forEach((slide,i)=>{slide.inert=i!==activeSlide;});
 root.querySelectorAll('[data-to]').forEach((btn,i)=>btn.setAttribute('aria-pressed',String(i===activeSlide)));
 const play=find('[data-play]');
 if(play){
  play.ariaLabel=paused?'Oynat':'Durdur';
  play.innerHTML=icon(paused?'play':'pause');
 }
}
function schedule(){
 clearInterval(slideTimer);
 if(!find('[data-play]')||paused)return;
 slideTimer=setInterval(()=>{
  if(!document.hidden&&!panel.open&&!find('.hero:focus-within,.hero:hover')&&!find('.search:focus-within'))cycle(activeSlide+1);
 },8000);
}
function paint(draft=false){
 if(!model)return;
 const hash=route(),changed=hash!==activeRoute;
 root.querySelectorAll(':scope > .web-notice,:scope > .web-faq').forEach(node=>node.remove());
 const result=view(model,hash,state);
 if(changed){panel.close();activeSlide=0;}
 if(!activeRoute||draft||model.s.modules&&Object.keys(model.s.modules).length){
  renderInto(find('#mast'),result.header);
  renderInto(find('#end'),result.footer);
 }
 const main=find('main');
 if(changed&&activeRoute)main.innerHTML=result.content;
 else renderInto(main,result.content);
 document.documentElement.classList.remove('inside');
 activeRoute=hash;
 document.title=model.s.brand+' | '+result.title;
 for(const a of root.querySelectorAll('.nav a')){
  if(a.hash.split('?')[0]==='#'+hash.split('?')[0])a.setAttribute('aria-current','page');
  else a.removeAttribute('aria-current');
 }
 const input=find('.search input');
 if(input&&changed)input.value=new URLSearchParams(hash.split('?')[1]||'').get('q')||'';
 cycle(activeSlide);schedule();updateButtons();
 if(model.s.modules&&Object.keys(model.s.modules).length)setupBlocks(root,model.data,result.kind,result.id,preview);
 audience?.paint(model.data,result.kind,result.id,state.cart,shared);
 order.connect(main.querySelector('[data-web-order-form]'),model);
 if(changed&&!draft){window.scrollTo(0,0);if(location.hash)main.focus({preventScroll:true});}
}
function closeMenus(){
 find('.burger')?.setAttribute('aria-expanded','false');find('.nav')?.classList.remove('open');
 const box=find('.results');if(box)box.hidden=true;
}
function showPanel(kind){
 panel.dataset.kind=kind;
 panel.innerHTML=drawer(model,kind,state);
 if(!panel.open)panel.showModal();
}
function toggleAction(button){
 const {action,key}=button.dataset;
 if(!model.items.has(key))return;
 if(action==='favorites'||action==='compare'){
  const selected=state[action].has(key);
  if(!selected&&state[action].size>=(action==='compare'?3:20)){notify(action==='compare'?'En fazla üç modeli karşılaştırabilirsiniz.':'En fazla 20 ürün seçebilirsiniz.');return;}
  if(selected)state[action].delete(key);else state[action].set(key,1);
  if(action==='compare'&&!selected&&state.compare.size>1)notify('Modeller eklendi. Üst menüden karşılaştırabilirsiniz.');
 }else{
  const old=state.cart.get(key)||0;
  if(!old&&action==='add'&&state.cart.size>=50){notify('Sepetinize en fazla 50 farklı ürün ekleyebilirsiniz.');return;}
  const n=action==='remove'?0:old+(action==='add'?Number(button.closest('.line')?.querySelector('.quantity output')?.value||1):-1);
  const limit=model.s.modules?.limits?.find(row=>row.product===key)?.limit||99;
  if(action==='add'&&n>limit){notify('Bu üründen en fazla '+limit+' adet seçebilirsiniz.');return;}
  if(n<=0)state.cart.delete(key);else state.cart.set(key,n);
 }
 save();updateButtons();
 if(['cart','favorites','compare','checkout'].includes(route().split('?')[0]))paint();
 if(panel.open)showPanel(panel.dataset.kind);
 else if(action==='add'&&route()!=='cart')showPanel('cart');
}
const go=to=>{closeMenus();panel.close();if(!preview&&location.hash!==to){location.hash=to;return;}
 selection=to.slice(1)||'home';paint();window.scrollTo(0,0);};
document.addEventListener('click',event=>{
 const el=event.target;
 if(order.isBusy()){event.preventDefault();return;}
 if(!el.closest('.search,.burger,.nav'))closeMenus();
 if(el===panel||el.closest('[data-close]')){panel.close();return;}
 if(el.closest('[data-retry]')){location.reload();return;}
 if(el.closest('.burger')){
  const open=find('.nav').classList.toggle('open');find('.burger').setAttribute('aria-expanded',String(open));return;
 }
 const a=el.closest('a');
 if(a){
  closeMenus();
  if(!a.getAttribute('href')?.startsWith('#')){if(preview)event.preventDefault();return;}
  if(!preview&&(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey))return;
  event.preventDefault();
  if(model&&(a.matches('.tool.cart,.tool.favorites'))){event.preventDefault();showPanel(a.hash.slice(1));return;}
  panel.close();
  go(a.getAttribute('href'));
  return;
 }
 const btn=el.closest('button');
 if(!btn)return;
 const d=btn.dataset;
 if(d.step||d.to!=null||d.play!=null){
  paused=d.play!=null?!paused:true;
  cycle(d.to!=null?Number(d.to):activeSlide+Number(d.step||0));schedule();return;
 }
 if(!model)return;
 if(d.action){toggleAction(btn);return;}
 if(d.layout){
  find('.listing-body').classList.toggle('as-list',d.layout==='list');
  root.querySelectorAll('[data-layout]').forEach(b=>b.setAttribute('aria-pressed',String(b===btn)));
 }
 if(btn.matches('.toggle-filter'))btn.setAttribute('aria-expanded',String(find('.facets').classList.toggle('open')));
 if(d.count){
  const output=find('.quantity output');output.value=String(Math.min(99,Math.max(1,Number(output.value)+Number(d.count))));
 }
 if(d.thumb!=null){
  find('[data-zoom] img').src=btn.querySelector('img').src;
  root.querySelectorAll('[data-thumb]').forEach(b=>b.setAttribute('aria-pressed',String(b===btn)));
 }
 if(d.zoom!=null){
  panel.dataset.kind='zoom';panel.innerHTML='<button data-close aria-label="Kapat">'+icon('close')+'</button>';
  panel.append(btn.querySelector('img').cloneNode());panel.showModal();
 }
});
root.addEventListener('input',event=>{
 if(!event.target.matches('.search input')||!model)return;
 const area=find('.results');area.innerHTML=results(model,event.target.value);area.hidden=!area.innerHTML;
});
root.addEventListener('submit',event=>{
 const form=event.target;
 if(!form.matches('.search,.scope'))return;
 event.preventDefault();
 const data=new FormData(form);
 if(form.matches('.search')){
  const q=String(data.get('q')||'').trim();
  go('#catalog'+(q?'?q='+encodeURIComponent(q):''));return;
 }
 const [path,query]=route().split('?'),params=new URLSearchParams(query);
 for(const key of ['min','max','label','p'])params.delete(key);
 for(const [k,v] of data)if(v)params.append(k,v);
 go('#'+path+(params.size?'?'+params:''));
});
root.addEventListener('change',event=>{
 const el=event.target;if(!el.closest('.filters'))return;
 let [path,query]=route().split('?');
 const params=new URLSearchParams(query);params.delete('p');
 if(el.name==='category')path=el.value?'category/'+encodeURIComponent(el.value):'catalog';
 else if(el.value)params.set('sort',el.value);else params.delete('sort');
 go('#'+path+(params.size?'?'+params:''));
});
document.addEventListener('keydown',e=>{if(e.key==='Escape')closeMenus();});
document.addEventListener('focusin',e=>{if(!e.target.closest('.search,.burger,.nav'))closeMenus();});
window.addEventListener('hashchange',()=>{if(!order.isBusy())paint();});
window.addEventListener('pageshow',e=>{if(e.persisted&&!preview)location.reload();});
bindBlocks(root);
function apply(data){
 if(data.key!==project||!data.site?.shop||!Array.isArray(data.site.catalog))throw Error('Invalid store');
 model=storeModel(data);
 model.canPay=acceptsCard(model,preview);
 for(const rows of Object.values(state))for(const key of rows.keys())if(!model.items.has(key))rows.delete(key);
 if(!activeRoute)restore();
 paint(preview);
}
function errorView(){
 document.documentElement.classList.remove('inside');
 const el=document.createElement('div');el.className='empty';
 el.innerHTML='<p>Mağaza bilgilerine şu anda ulaşılamıyor.</p><button data-retry class="gold">Tekrar dene</button>';
 if(route()==='home')find('main').append(el);else find('main').replaceChildren(el);
}
async function load(){
 try{
  const r=await fetch('/api/website-public?site='+project,{signal:AbortSignal.timeout(15000),cache:'no-store',credentials:'omit'});
  if(!r.ok)throw Error('Store unavailable');
  apply(await r.json());
 }catch{errorView();}
}
if(preview){
 let request;
 window.addEventListener('message',event=>{
  if(event.source!==parent||event.origin!==window.origin||event.data?.type!=='website-preview'||event.data.data?.key!==project)return;
  cancelAnimationFrame(request);
  request=requestAnimationFrame(()=>{
   try{apply(event.data.data);}catch{notify('Taslak görüntülenemedi.');}
  });
 });
}else load();
