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
 let active=null,scroll=0;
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
   if(!tab.control?.hidden)tab.control?.querySelector('input')?.dispatchEvent(new Event('input',{bubbles:true}));
  }
 }
 list.onclick=()=>show(null);
 function open(button){
  const key=JSON.stringify([provider(),button.dataset.openPrice]);
  if(tabs.has(key)){update(tabs.get(key),button);show(tabs.get(key));return;}
  const group=document.createElement('span');
  group.innerHTML=html`<button type="button" data-offer-tab></button><button type="button" aria-label="Fiyat önerisini kapat">×</button>`;
  const label=button.textContent.trim(),sku=button.dataset.sku;
  const tabButton=group.firstElementChild;
  tabButton.textContent=provider()+' · '+(sku||label);
  tabButton.title=provider()+' · '+label;
  const panel=document.createElement('section');
  panel.dataset.offerPanel='';
  panel.innerHTML=html`<small></small><h3></h3><p></p><div class="offer-columns"><div><strong>Fiyat önerisi</strong><div class="offer-fields"></div></div><div class="offer-history"></div></div><small>Hesaplama yalnızca önizlemedir. Fiyatlarınız değişmez.</small>`;
  panel.querySelector('small').textContent=provider()+' · '+sku;
  panel.querySelector('h3').textContent=label;
  const item={button:tabButton,panel,control:null,key};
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

 }
 function update(item,button){
  const src=button.nextElementSibling.content.firstElementChild;
  const fields=item.panel.querySelector('.offer-fields');
  if(src&&!item.control){
   item.control=src.cloneNode(true);
   item.control.querySelector('summary').style.display='none';
   fields.replaceChildren(item.control);
   item.control.open=true;
  }
  if(!src){
   if(item.control)item.control.hidden=true;
   if(!fields.querySelector('p')){
    const note=document.createElement('p');
    note.textContent=t('Güncel fiyat doğrulanamadığı için öneri hesaplanamıyor.');
    fields.append(note);
   }
  }else{
   fields.querySelector('p')?.remove();
   item.control.hidden=false;
   item.control.dataset.offer=src.dataset.offer;
   item.control.dataset.observed=src.dataset.observed;
   if(active===item)item.control.querySelector('input')?.dispatchEvent(new Event('input',{bubbles:true}));
  }
  item.panel.querySelector('p').textContent=button.dataset.prices;
  const history=button.closest('tr').querySelector('[data-observations]');
  item.panel.querySelector('.offer-history').replaceChildren(history?history.content.cloneNode(true):t('Fiyat geçmişi henüz yok.'));
 }
 frame.addEventListener('click',event=>{
  const product=event.target.closest('[data-open-price]');
  if(product&&current())open(product);
 });
 dialog.addEventListener('close',()=>tabs.clear(),{once:true});
 return ()=>{
  if(!current())return;
  for(const button of frame.querySelectorAll('[data-open-price]')){
   const item=tabs.get(JSON.stringify([provider(),button.dataset.openPrice]));
   if(item)update(item,button);
  }
 };
}
