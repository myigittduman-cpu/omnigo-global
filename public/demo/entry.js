import './app.js';
import {inventory} from './workspace-data.js';
import {providers,period,shift,today} from './data.js';

const modules=[
 ['Rakip Fiyat Analizi','Pazaryeri tekliflerini karşılaştır'],
 ['Kârlılık Analizi','Maliyet ve kesintileri incele'],
 ['Omnigo AI','Örnek sorularla mağazanı keşfet']
];
const currency=new Intl.NumberFormat('tr-TR',{style:'currency',currency:'TRY'});
const price=cents=>currency.format(cents/100);
const percent=value=>value.toLocaleString('tr-TR',{style:'percent',maximumFractionDigits:1});

function exampleRows(channel){
 const offset=providers.indexOf(channel);
 return inventory(new URLSearchParams()).items.map((item,index)=>{
  const sale=item.netCents/item.netQuantity;
  const offer=Math.round(sale*(0.91+((index+offset)%5)*0.05));
  const cost=Math.round(sale*(0.58+index*0.035));
  const fees=Math.round(sale*(0.12+offset*0.01))+12500;
  return {title:item.title,sale,offer,cost,fees,profit:sale-cost-fees,stock:item.totalQuantity};
 });
}
function showExamples(index){
 const dialog=document.createElement('dialog');
 dialog.className='demo-insights';
 dialog.setAttribute('aria-labelledby','demo-module-title');
 dialog.innerHTML='<header><h2 id="demo-module-title">'+modules[index][0]+'</h2><button type="button" class="btn">Kapat</button></header>'+
  '<p>Örnek mağaza · Tanıtım verileri · Gerçek işlem yapılmaz.</p>'+
  '<label>Pazaryeri <select>'+providers.map(name=>'<option>'+name+'</option>').join('')+'</select></label>'+
  '<div class="demo-results"></div>';
 const select=dialog.querySelector('select'),output=dialog.querySelector('.demo-results');
 function render(){
  const rows=exampleRows(select.value);
  if(index===2){
   const date=today(),sales=period(select.value,shift(date,-29),date);
   const best=rows.reduce((a,b)=>a.profit>b.profit?a:b);
   const low=rows.reduce((a,b)=>a.stock<b.stock?a:b);
   const questions=[
    ['Son 30 günlük cirom ne kadar?',select.value+' için son 30 günün toplam cirosu '+price(sales.netCents)+'.'],
    ['Birim kârı en yüksek ürün hangisi?',best.title+' ürünü birim başına '+price(best.profit)+' kâr sağlıyor.'],
    ['En az stok hangi üründe?',low.title+' için toplam '+low.stock+' adet stok var.']
   ];
   output.innerHTML='<p>Bu önizlemede hazır örnek yanıtlar kullanılır.</p><div class="demo-questions"></div><p role="status"></p>';
   const answer=output.querySelector('[role=status]');
   for(const [question,response] of questions){
    const button=document.createElement('button');
    button.type='button';button.className='btn';button.textContent=question;
    button.onclick=()=>{answer.textContent=response;};
    output.querySelector('.demo-questions').append(button);
   }
   output.querySelector('button').click();
   return;
  }
  const headings=index===0?['Ürün','Satış fiyatı','En düşük rakip','Rakibe göre fark']:['Ürün','Satış fiyatı','Maliyet','Komisyon ve kargo','Birim kâr','Marj'];
  const body=rows.map(row=>{
   const cells=index===0?[row.title,price(row.sale),price(row.offer),percent((row.sale-row.offer)/row.offer)]:
    [row.title,price(row.sale),price(row.cost),price(row.fees),price(row.profit),percent(row.profit/row.sale)];
   return '<tr>'+cells.map(value=>'<td>'+value+'</td>').join('')+'</tr>';
  }).join('');
  output.innerHTML='<div class="demo-scroll" tabindex="0"><table><thead><tr>'+headings.map(name=>'<th scope="col">'+name+'</th>').join('')+'</tr></thead><tbody>'+body+'</tbody></table></div>';
 }
 select.onchange=render;
 dialog.querySelector('button').onclick=()=>dialog.close();
 dialog.addEventListener('close',()=>dialog.remove(),{once:true});
 document.body.append(dialog);
 render();
 dialog.showModal();
}
function installExamples(){
 const summary=document.querySelector('#workspace-directory .home-sales-summary');
 if(!summary||summary.querySelector('.demo-modules'))return;
 const group=document.createElement('div');
 group.className='demo-modules';
 modules.forEach(([title,hint],index)=>{
  const button=document.createElement('button');
  button.type='button';
  button.innerHTML='<strong>'+title+'</strong><span>'+hint+'</span>';
  button.onclick=()=>showExamples(index);
  group.append(button);
 });
 summary.prepend(group);
}
const controls='#logout,[data-shipment-add],[data-shipment-undo],[data-shipment-restore],[data-shipment-edit-mode],[data-shipment-save],[data-shipment-status],[data-shipment-document],[data-shipment-select-all],[data-shipment-select],[data-support="new"],[data-support-status],.support-reply textarea,.support-reply [type="submit"],input[type="file"],[data-shipment-status-select],[data-shipment-status-save],[data-shipment-delete]';
function refreshDemoControls(){
 installExamples();
 document.querySelectorAll(controls).forEach(element=>{element.disabled=true;element.title='Demo yalnızca örnek içerikleri incelemek içindir.';});
 document.querySelectorAll('.connection-status').forEach(element=>{element.textContent='Demo görünümü · Gerçek bağlantı veya otomatik aktarım yapılmaz.';});
 document.querySelectorAll('.channel-health strong').forEach(element=>{element.textContent='Örnek bağlantı durumu';});
 document.querySelectorAll('.context-sector').forEach(element=>{element.textContent='4 örnek mağaza · Tanıtım verileri';});
 document.querySelectorAll('a[href="/notification-settings.html"],a[href="/account-deletion.html"]').forEach(element=>element.remove());
}
let scheduled=false;
const observer=new MutationObserver(()=>{if(scheduled)return;scheduled=true;requestAnimationFrame(()=>{scheduled=false;observer.disconnect();refreshDemoControls();observer.observe(document.body,{childList:true,subtree:true});});});
refreshDemoControls();observer.observe(document.body,{childList:true,subtree:true});
