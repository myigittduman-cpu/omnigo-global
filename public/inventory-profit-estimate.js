import {api} from './api.js';
import {esc,openDialog} from './ui.js';
import {beginContentLoad,contentError} from './content-state.js';
import {tableSizeControl} from './table-size.js';
import {paginationButtons} from './pagination-controls.js';

import {enhanceMoneyInputs} from './money-inputs.js';
import {displayMoneyAmount,parseMoneyAmount,formatMoneyEntry} from './money-value.js';

const percent=new Intl.NumberFormat('tr-TR',{style:'percent',minimumFractionDigits:2,maximumFractionDigits:2});
const currency=new Intl.NumberFormat('tr-TR',{style:'currency',currency:'TRY'});
const money=cents=>cents===null?'—':currency.format(cents/100);
const decimal=value=>value==null?'':String(value).replace('.',',');
function parse(text,digits){
 const value=String(text).trim();
 if(!/^\d{1,9}([,.]\d+)?$/.test(value)||value.split(/[,.]/)[1]?.length>digits)return null;
 return Number(value.replace(',','.'));
}
function cents(text){
 try{return parseMoneyAmount(text,{optional:true});}
 catch{return null;}
}

export function estimate({purchase,sale,desi,rate}){
 const cost=cents(purchase),price=cents(sale),volume=parse(desi,9);
 const auto=volume>=10,unit=auto?2000:cents(rate);
 const freight=volume>0&&unit!==null?Math.round(unit*volume):null;
 const commission=price===null?null:Math.round(price/5);
 const profit=cost===null||price===null||freight===null?null:price-cost-commission-freight;
 const margin=price>0&&profit!==null?profit/price:null;
 return {auto,freight,commission,profit,margin};
}

const defaults=item=>({
 purchase:displayMoneyAmount(item.purchaseCents),sale:displayMoneyAmount(item.saleCents),desi:decimal(item.desi),rate:''
});
function update(row,values){
 const {auto,freight,commission,profit,margin}=estimate(values);
 const rate=row.querySelector('[data-field="rate"]');
 if(rate.readOnly!==auto){
  rate.readOnly=auto;rate.removeAttribute('aria-invalid');
  rate.value=auto?'20,00':formatMoneyEntry(values.rate,{final:true});
 }
 row.querySelector('[data-fee]').textContent=money(commission);
 row.querySelector('[data-freight]').textContent=money(freight);
 const result=row.querySelector('[data-profit]');
 const label=margin===null?'—':percent.format(margin);
 result.textContent=label;
 result.disabled=profit===null;
 result.setAttribute('aria-label',profit===null?'Eksik bilgi':label+' · '+money(profit));
 row.querySelector('[data-profit-amount]').textContent=money(profit);
 result.classList.toggle('loss',profit<0);
}

function renderRow(item,index,values){
 const input=(name,label)=>`<input type="text" inputmode="decimal" autocomplete="off" maxlength="19" ${name==='desi'?'':'data-money-input'} data-field="${name}" aria-label="${esc(label+' · '+item.sku)}" value="${esc(values[name])}" placeholder="Girin">`;
 return `<tr data-row="${index}"><td>${esc(item.title)}</td><td>${esc(item.sku)}</td>
  <td>${input('purchase','Alış fiyatı')}</td><td data-fee></td>
  <td>${input('desi','Desi')}</td><td>${input('rate','Desi başı ücret')}</td>
  <td data-freight></td><td>${input('sale','Satış fiyatı')}</td><td><span class="estimate-margin"><button type="button" data-profit></button><span aria-hidden="true" data-profit-amount></span></span></td></tr>`;
}

export function openProfitEstimate({endpoint,current}){
 const dialog=openDialog('Tahmini Kâr',`<section class="profit-estimate">
  <div class="estimate-tools"><input type="search" placeholder="Ürün adı veya kodu" aria-label="Ürün ara" maxlength="180"><button class="btn" data-find>Ara</button><span role="status"></span></div>
  <p>Kâr oranı satış fiyatına göre hesaplanır. TL tutarı için oranın üzerine gelin veya dokunun. Komisyon %20’dir. 10 desi ve üzeri için KDV dahil 20 ₺/desi uygulanır. Altında birim ücreti girin. Boş alanları doldurun. Değişiklikler deneme amaçlıdır ve pencere kapanınca silinir.</p>
  <div data-estimate-results></div><div class="estimate-tools" data-pages></div>
 </section>`,{className:'inventory-dialog profit-estimate-dialog'});
 const root=dialog.querySelector('.profit-estimate'),target=root.querySelector('[data-estimate-results]');
 const search=root.querySelector('input'),pages=root.querySelector('[data-pages]'),status=root.querySelector('[role=status]');
 const edits=new Map();
 let items=[],query='',size=20,revision=0;
 const cache=new Map();
 function clear(){
  revision++;
  for(const entry of cache.values())entry.controller.abort();
  cache.clear();
 }
 dialog.addEventListener('close',clear,{once:true});
 function read(page){
  const entry=cache.get(page);
  if(entry&&entry.until>Date.now())return entry.request;
  const controller=new AbortController();
  const params=new URLSearchParams({detail:'profit-estimate',query,page,pageSize:size});
  const request=api(endpoint('?'+params),'GET',undefined,{signal:controller.signal}).catch(error=>{
   if(cache.get(page)?.controller===controller)cache.delete(page);
   throw error;
  });
  cache.delete(page);
  cache.set(page,{request,controller,until:Date.now()+45000});
  if(cache.size>6){
   const oldest=cache.keys().next().value;
   cache.get(oldest).controller.abort();cache.delete(oldest);
  }
  return request;
 }
 async function load(page){
  const ticket=++revision;
  const active=()=>ticket===revision&&root.isConnected&&current();
  const finish=beginContentLoad(target,'Stok kartları yükleniyor…');
  try{
   const data=await read(page);
   if(!active())return;
   items=data.items;

   status.textContent=data.total+' ürün'+(data.source==='parasut'?' · Paraşüt Ana Depo · '+new Date(data.readAt*1000).toLocaleString('tr-TR')+(data.aged?' · Yenileme gecikti':'')+' · TL kart fiyatları kullanılır. KDV ayrıca eklenmez. Eksik ve dövizli fiyatlar boş bırakılır.':'');
   if(!items.length)target.innerHTML='<p>Ürün bulunamadı.</p>';
   else{
    if(!target.querySelector('tbody'))target.innerHTML=`<div class="inventory-table-wrap" tabindex="0" aria-label="Tahmini kâr tablosu"><table class="inventory-table">
    <thead><tr><th>Ürün adı</th><th>Ürün kodu</th><th>Alış fiyatı (₺)</th><th>Komisyon (%20)</th><th>Desi</th><th>Desi başı (₺)</th><th>Kargo ücreti</th><th>Satış fiyatı (₺)</th><th>Tahmini kâr (%)</th></tr></thead>
    <tbody></tbody></table></div>`;
    target.querySelector('tbody').innerHTML=items.map((item,i)=>renderRow(item,i,edits.get(item.key)??defaults(item))).join('');
    target.querySelector('.inventory-table-wrap').scrollTop=0;
   }
   enhanceMoneyInputs(target);
   target.querySelectorAll('tbody tr').forEach((row,i)=>update(row,edits.get(items[i].key)??defaults(items[i])));
   pages.innerHTML=tableSizeControl(size)+paginationButtons({page:data.page,count:Math.ceil(data.total/size),attribute:'data-profit-page'});
   for(let node=root.parentElement;node;node=node.parentElement){
    if(node.scrollTop)node.scrollTo({top:0,behavior:'instant'});
    if(node===dialog)break;
   }
   if((page+1)*size<data.total)void read(page+1).catch(()=>{ /* Retry on demand. */ });
  }catch(error){
   if(!active())return;
   target.innerHTML=contentError(error.message);pages.replaceChildren();status.textContent='';
  }finally{finish();}
 }
 target.oninput=event=>{
  const field=event.target.dataset.field;
  if(!field||!current())return;
  const row=event.target.closest('tr'),item=items[row.dataset.row];
  const values=edits.get(item.key)??defaults(item);
  values[field]=event.target.value;
  edits.set(item.key,values);
  const invalid=field==='desi'?!(parse(values[field],9)>0):cents(values[field])===null;
  event.target.setAttribute('aria-invalid',String(Boolean(values[field])&&invalid));
  update(row,values);
 };
 target.onclick=event=>{
  const button=event.target.closest('[data-profit]');
  if(button)button.focus({preventScroll:true});
 };
 const find=()=>{clear();query=search.value.trim();void load(0);};
 root.querySelector('[data-find]').onclick=find;
 search.onkeydown=event=>{if(event.key==='Enter')find();};
 search.onsearch=()=>{if(search.value.trim()!==query)find();};
 pages.onchange=event=>{clear();size=Number(event.target.value);void load(0);};
 pages.onclick=event=>{
  const button=event.target.closest('[data-profit-page]');
  if(button)void load(Number(button.dataset.profitPage));
 };
 void load(0);
}
