import {bindPricePreview} from './competitor-price-preview.js';
import {html,t} from './i18n.js';

export function bindOfferTabs(dialog,frame,current,provider){
 const body=dialog.querySelector('.dialog-body');
 const bar=document.createElement('div');
 bar.className='offer-tabs';
 bar.hidden=true;
 bar.innerHTML=html`<button type="button" class="btn" data-offer-list>Ürün listesi</button>`;
 const list=bar.firstElementChild;
 const panels=document.createElement('div');
 panels.className='offer-panels';panels.hidden=true;
 body.prepend(bar,panels);
 const tabs=new Map();
 let active=null,scroll=0,popup;
 function show(tab){
  if(!current())return;
  if(!active)scroll=body.scrollTop;
  active=tab;
  panels.hidden=!tab;
  body.classList.toggle('offer-editing',!!tab);
  list.setAttribute('aria-pressed',String(!tab));
  for(const item of tabs.values()){
   item.button.setAttribute('aria-pressed',String(tab===item));
   item.panel.hidden=item!==tab;
  }
  body.scrollTop=tab?0:scroll;
  if(tab){
   tab.button.focus({preventScroll:true});
   tab.control.querySelector('input')?.dispatchEvent(new Event('input',{bubbles:true}));
  }
 }
 list.onclick=()=>show(null);
 function open(button){
  const key=JSON.stringify([provider(),button.dataset.openPrice]);
  if(tabs.has(key)){show(tabs.get(key));return;}
  const group=document.createElement('span');
  group.innerHTML=html`<button type="button" data-offer-tab></button><button type="button" aria-label="Fiyat önerisini kapat">×</button>`;
  const label=button.textContent.trim(),sku=button.dataset.sku;
  const tabButton=group.firstElementChild;
  tabButton.textContent=provider()+' · '+(sku||label);
  tabButton.title=provider()+' · '+label;
  const panel=document.createElement('section');
  panel.dataset.offerPanel='';
  panel.innerHTML=html`<small></small><h3></h3><p></p><div class="offer-fields"></div><small>Hesaplama yalnızca önizlemedir. Fiyatlarınız değişmez.</small>`;
  panel.querySelector('small').textContent=provider()+' · '+sku;
  panel.querySelector('h3').textContent=label;
  const control=button.nextElementSibling.content.firstElementChild.cloneNode(true);
  panel.querySelector('.offer-fields').append(control);
  control.querySelector('summary').style.display='none';
  const item={button:tabButton,panel,control,key};
  tabs.set(key,item);
  bar.append(group);bar.hidden=false;
  panels.append(panel);
  tabButton.onclick=()=>show(item);
  group.lastElementChild.onclick=()=>{
   if(!current())return;
   tabs.delete(key);group.remove();panel.remove();
   if(active===item)show(null);
   bar.hidden=!tabs.size;
  };
  bindPricePreview(panel,()=>current()&&active===item);
  update(item,button);
  show(item);
  control.open=true;
 }
 function update(item,button){
  const src=button.nextElementSibling.content.firstElementChild;
  item.control.dataset.offer=src.dataset.offer;
  item.control.dataset.observed=src.dataset.observed;
  const prices=item.panel.querySelector('p');
  const history=button.closest('tr').querySelector('[data-open-history]');
  prices.textContent=button.dataset.prices;
  if(history){
   prices.textContent=button.dataset.prices.slice(0,-history.textContent.length);
   const trigger=history.cloneNode(true);
   trigger.dataset.provider=provider();
   prices.append(trigger,history.nextElementSibling.cloneNode(true));
  }
  if(active===item)item.control.querySelector('input')?.dispatchEvent(new Event('input',{bubbles:true}));
 }
 dialog.addEventListener('click',event=>{
  if(!current())return;
  const product=event.target.closest('[data-open-price]');
  if(product){open(product);return;}
  const history=event.target.closest('[data-open-history]');
  if(!history)return;
  popup=document.createElement('dialog');
  popup.dataset.historyPopup='';
  popup.setAttribute('aria-label',t('Fiyat geçmişi'));
  popup.innerHTML=html`<div><strong>Fiyat geçmişi</strong><button type="button" aria-label="Kapat">×</button></div><p></p>`;
  popup.querySelector('p').textContent=(history.dataset.provider||provider())+' · '+history.dataset.sku;
  popup.append(history.nextElementSibling.content.cloneNode(true));
  const windowNode=popup;
  popup.querySelector('button').onclick=()=>windowNode.close();
  popup.onclose=()=>windowNode.remove();
  dialog.append(popup);
  popup.showModal();
 });
 dialog.addEventListener('close',()=>{popup?.close();tabs.clear();},{once:true});
 return ()=>{
  if(!current())return;
  for(const button of frame.querySelectorAll('[data-open-price]')){
   const item=tabs.get(JSON.stringify([provider(),button.dataset.openPrice]));
   if(item)update(item,button);
  }
 };
}
