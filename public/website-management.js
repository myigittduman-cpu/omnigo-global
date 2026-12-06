import {api} from './api.js';
import {escapeWebsite as esc,websiteMoney} from './website-format.js';
import {websiteEditorAreas,websiteManagementHref,websiteScope} from './website-management-links.js';

const params=new URL(location.href).searchParams;
const company=Number(params.get('company')),site=params.get('site');
const scope=websiteScope(company,site);
const hub=websiteManagementHref(company,site);
const reports=params.get('view')==='reports';
const root=document.querySelector('[data-management-main]');
const orders='/website-orders.html?'+scope;
const reportsHref=hub+'&view=reports';
const link=(href,label)=>'<a href="'+esc(href)+'">'+esc(label)+'</a>';

async function loadReport(panel){
 panel.textContent='Sipariş kayıtları okunuyor…';
 try{
  const report=await api('/websites/orders?'+scope+'&summary=1');
  const labels={paid:'Tahsil edilen',awaiting_transfer:'Havale bekleyen',due_on_delivery:'Teslimatta ödeme bekleyen',cancelled:'İptal edilen'};
  panel.innerHTML='<dl class="management-grid">'+Object.entries(labels).map(([status,label])=>{
   const total=report.statuses[status]??{count:0,totalCents:0};
   return '<div><dt>'+esc(label)+'</dt><dd>'+esc(websiteMoney(total.totalCents))+'</dd><dd>'+total.count+' sipariş</dd></div>';
  }).join('')+'</dl><p>Son okuma '+esc(new Date().toLocaleTimeString('tr-TR'))+'</p>';
 }catch(error){panel.textContent=error.message;}
}

try{
 if(!Number.isSafeInteger(company)||company<1||!/^[a-f0-9]{32}$/.test(site||''))throw Error('Geçerli bir site yönetim bağlantısı kullanın.');
 const data=await api('/websites?'+scope);
 document.querySelector('[data-management-back]').href='/?siteEditor='+company;
 document.querySelector('[data-management-nav]').innerHTML=link(hub,'Site yönetimi')+link(orders,'Siparişler')+link(reportsHref,'Satış raporu');
 const brand=esc(data.site.brand||'İsimsiz site');
 if(reports){
  root.innerHTML='<p>'+brand+'</p><h1>Site satış raporu</h1><p>Bu siteye ait tüm siparişler. Ekran açıkken 30 saniyede bir yenilenir.</p><button type="button">Yenile</button><section data-report aria-live="polite"></section>';
  const refresh=root.querySelector('button'),panel=root.querySelector('[data-report]');
  const reload=async()=>{refresh.disabled=true;try{await loadReport(panel);}finally{refresh.disabled=false;}};
  refresh.addEventListener('click',reload);
  window.setInterval(()=>{if(!document.hidden&&!refresh.disabled)void reload();},30000);
  await reload();
 }else{
  const areas=Object.entries(websiteEditorAreas).map(([id,area])=>link('/website-builder.html?'+scope+'&area='+id,area.title));
  root.innerHTML='<p>Omnigo · E-Ticaret Sitesi</p><h1>'+brand+'</h1><p>Taslak '+esc(data.version)+(data.publishedVersion?' · Yayında '+esc(data.publishedVersion):' · Henüz yayımlanmadı')+'</p><ul class="management-grid">'+[link(orders,'Site siparişleri'),link(reportsHref,'Satış raporu'),...areas].map(item=>'<li>'+item+'</li>').join('')+'</ul>';
 }
}catch(error){
 root.textContent=error.message;
 if(error.status===401)root.insertAdjacentHTML('beforeend',' <a href="/">Omnigo’ya giriş yap</a>');
}
