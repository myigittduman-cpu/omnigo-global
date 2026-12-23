import {api} from './api.js';
import {esc,openDialog} from './ui.js';
import {beginContentLoad,contentError} from './content-state.js';
import {tableSizeControl} from './table-size.js';
import {paginationButtons} from './pagination-controls.js';

const currency=new Intl.NumberFormat('tr-TR',{style:'currency',currency:'TRY'});
const money=cents=>cents===null?'—':currency.format(cents/100);
const decimal=value=>value==null?'':String(value).replace('.',',');
function parse(text,digits){
 const value=String(text).trim();
 if(!/^\d{1,9}([,.]\d+)?$/.test(value)||value.split(/[,.]/)[1]?.length>digits)return null;
 return Number(value.replace(',','.'));
}
function cents(text){
 const value=parse(text,2);
 return value===null?null:Math.round(value*100);
}

export function estimate({purchase,sale,desi,rate}){
 const cost=cents(purchase),price=cents(sale),volume=parse(desi,9);
 const auto=volume>=10,unit=auto?2000:cents(rate);
 const freight=volume>0&&unit!==null?Math.round(unit*volume):null;
 const commission=price===null?null:Math.round(price/5);
 const profit=cost===null||price===null||freight===null?null:price-cost-commission-freight;
 return {auto,freight,commission,profit};
}

const defaults=item=>({
 purchase:decimal(item.purchaseCents==null?null:item.purchaseCents/100),
 sale:decimal(item.saleCents==null?null:item.saleCents/100),desi:decimal(item.desi),rate:''
});
function update(row,values){
 const {auto,freight,commission,profit}=estimate(values);
 const rate=row.querySelector('[data-field="rate"]');
 if(rate.readOnly!==auto){
  rate.readOnly=auto;rate.removeAttribute('aria-invalid');
  rate.value=auto?'20':values.rate;
 }
 row.querySelector('[data-fee]').textContent=money(commission);
 row.querySelector('[data-freight]').textContent=money(freight);
 const result=row.querySelector('[data-profit]');
 result.textContent=money(profit);
 result.classList.toggle('loss',profit<0);
}

function renderRow(item,index,values){
 const input=(name,label)=>`<input type="text" inputmode="decimal" autocomplete="off" maxlength="19" data-field="${name}" aria-label="${esc(label+' · '+item.sku)}" value="${esc(values[name])}" placeholder="Girin">`;
 return `<tr data-row="${index}"><td>${esc(item.title)}</td><td>${esc(item.sku)}</td>
  <td>${input('purchase','Alış fiyatı')}</td><td data-fee></td>
  <td>${input('desi','Desi')}</td><td>${input('rate','Desi başı ücret')}</td>
  <td data-freight></td><td>${input('sale','Satış fiyatı')}</td><td><strong data-profit></strong></td></tr>`;
}

export function openProfitEstimate({endpoint,current}){
 const dialog=openDialog('Tahmini Kâr',`<section class="profit-estimate">
  <div class="estimate-tools"><input type="search" placeholder="Ürün adı veya kodu" aria-label="Ürün ara" maxlength="180"><button class="btn" data-find>Ara</button><span role="status"></span></div>
  <p>Komisyon satışın %20’sidir. 10 desi ve üzeri için KDV dahil 20 ₺/desi uygulanır. Altında birim ücreti girin. Boş alanları doldurun. Değişiklikler deneme amaçlıdır ve pencere kapanınca silinir.</p>
  <div data-estimate-results></div><div class="estimate-tools" data-pages></div>
 </section>`,{className:'inventory-dialog profit-estimate-dialog'});
 const root=dialog.querySelector('.profit-estimate'),target=root.querySelector('[data-estimate-results]');
 const search=root.querySelector('input'),pages=root.querySelector('[data-pages]'),status=root.querySelector('[role=status]');
 const edits=new Map();
 let items=[],controller,query='',size=20;
 dialog.addEventListener('close',()=>controller?.abort(),{once:true});
 async function load(page){
  controller?.abort();
  controller=new AbortController();
  const {signal}=controller;
  const finish=beginContentLoad(target,'Stok kartları yükleniyor…');
  try{
   const params=new URLSearchParams({detail:'profit-estimate',query,page,pageSize:size});
   const data=await api(endpoint('?'+params),'GET',undefined,{signal});
   if(signal.aborted||!root.isConnected||!current())return;
   items=data.items;
   root.closest('.dialog-body').scrollTop=0;
   status.textContent=data.total+' ürün';
   target.innerHTML=items.length?`<div class="inventory-table-wrap" tabindex="0" aria-label="Tahmini kâr tablosu"><table class="inventory-table">
    <thead><tr><th>Ürün adı</th><th>Ürün kodu</th><th>Alış fiyatı (₺)</th><th>Komisyon (%20)</th><th>Desi</th><th>Desi başı (₺)</th><th>Kargo ücreti</th><th>Satış fiyatı (₺)</th><th>Tahmini kâr</th></tr></thead>
    <tbody>${items.map((item,i)=>renderRow(item,i,edits.get(item.key)??defaults(item))).join('')}</tbody></table></div>`:'<p>Ürün bulunamadı.</p>';
   target.querySelectorAll('tbody tr').forEach((row,i)=>update(row,edits.get(items[i].key)??defaults(items[i])));
   pages.innerHTML=tableSizeControl(size)+paginationButtons({page:data.page,count:Math.ceil(data.total/size),attribute:'data-profit-page'});
  }catch(error){
   if(signal.aborted||!root.isConnected||!current())return;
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
  event.target.setAttribute('aria-invalid',String(Boolean(event.target.value)&&(parse(values[field],field==='desi'?9:2)===null||(field==='desi'&&parse(values[field],9)===0))));
  update(row,values);
 };
 const find=()=>{query=search.value.trim();void load(0);};
 root.querySelector('[data-find]').onclick=find;
 search.onkeydown=event=>{if(event.key==='Enter')find();};
 search.onsearch=()=>{if(search.value.trim()!==query)find();};
 pages.onchange=event=>{size=Number(event.target.value);void load(0);};
 pages.onclick=event=>{
  const button=event.target.closest('[data-profit-page]');
  if(button)void load(Number(button.dataset.profitPage));
 };
 void load(0);
}
