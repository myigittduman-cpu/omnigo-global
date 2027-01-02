'use strict';

// The panel bundle keeps its existing API, session checks and detail actions.
function mountOrderTools() {
  const mode=returnsOnly?'returns':classic?'classic':'orders';
  const sections=siteDirectory(company,site,session.customer&&!session.panel).flatMap(g=>g.sections);
  const item=id=>sections.flatMap(s=>s.items).find(i=>i.id===id&&i.href);
  const parent=sections.find(s=>s.items.some(i=>i.id===mode));
  const target=parent?siteLink(parent.url):'/admin';
  const go=document.querySelector('[data-web-orders-back]');
  go.href=target;
  go.textContent='← Geri';
  go.title=parent?.name||'Ana sayfa';
  const title=returnsOnly?'İptal ve iadeler':classic?'Siparişler (Klasik)':'Siparişler (Modern)';
  document.title=title+' · '+document.querySelector('[data-web-orders-brand]').textContent;
  const links=['orders','classic','pending','returns'].map(id=>{
    const entry=item(id);
    if(!entry)return '';
    const current=mode===id?' aria-current="page"':'';
    return '<a href="'+esc(siteLink(entry.href))+'"'+current+'>'+esc(({orders:'Modern',classic:'Klasik',pending:'Sonuçlanmamış',returns:'İptal ve iadeler'})[id])+'</a>';
  }).join('');
  const head=document.createElement('section');
  head.className='sale-heading';
  head.innerHTML='<div><h1>'+esc(title)+'</h1><button type="button" aria-expanded="false" aria-controls="sale-info">Yardım</button></div>'+
    '<nav aria-label="Sipariş görünümleri">'+links+'</nav>'+
    '<p hidden id="sale-info">Sipariş numarası, tarih ve durum filtrelerini seçip Uygula düğmesine basın. Satırlardan seçim yaparak yalnızca seçili siparişleri Excel’e aktarabilirsiniz. Sayfayı veya filtreyi değiştirdiğinizde seçim temizlenir.</p>';
  head.querySelector('button').onclick=e=>{
    const panel=head.querySelector('p');
    panel.hidden=!panel.hidden;
    e.currentTarget.setAttribute('aria-expanded',String(!panel.hidden));
  };
  controls.before(head);
  if(mode==='orders'){
    const status=document.createElement('div');
    status.setAttribute('aria-label','Ödeme durumuna göre filtrele');
    status.setAttribute('role','group');
    status.className='sale-statusbar';
    status.innerHTML=['',...states].map(key=>'<button type="button" data-sale-state="'+esc(key)+'">'+esc(key?websiteOrderStatus[key]:'Tümü')+'</button>').join('');
    head.append(status);
    const buttons=status.querySelectorAll('[data-sale-state]');
    const highlight=value=>{
      for(const button of buttons)button.setAttribute('aria-pressed',String(button.dataset.saleState===value));
    };
    for(const button of buttons)button.onclick=()=>{
      if(loading)return;
      controls.elements.status.value=button.dataset.saleState;
      controls.requestSubmit();
    };
    controls.addEventListener('submit',()=>highlight(new URLSearchParams(filters).get('status')||''));
    controls.addEventListener('reset',()=>{if(!loading)highlight('');});
    highlight('');
    const view=document.createElement('div');
    view.className='sale-layout';
    view.setAttribute('role','group');
    view.setAttribute('aria-label','Sipariş görünümü');
    view.innerHTML='<button type="button" data-sale-view="cards">Kart</button><button type="button" data-sale-view="list">Liste</button>';
    head.append(view);
    const key='og.order.layout.'+scope;
    const switches=view.querySelectorAll('[data-sale-view]');
    const applyLayout=value=>{
      root.classList.toggle('sale-cards',value==='cards');
      for(const button of switches)button.setAttribute('aria-pressed',String(button.dataset.saleView===value));
    };
    for(const button of switches)button.onclick=()=>{
      const value=button.dataset.saleView;
      applyLayout(value);
      try{localStorage.setItem(key,value);}catch{/* Preserve this page's layout. */}
    };
    let layout='cards';
    try{if(localStorage.getItem(key)==='list')layout='list';}catch{/* Use the initial layout. */}
    applyLayout(layout);
  }
  controls.setAttribute('aria-label','Sipariş filtreleri');
  const {from,until}=controls.elements;
  const validate=()=>{
    until.setCustomValidity(from.value&&until.value&&until.value<from.value?'Bitiş tarihi başlangıçtan önce olamaz.':'');
  };
  controls.addEventListener('input',validate);
  controls.addEventListener('reset',()=>until.setCustomValidity(''));
}

function orderGrid(items) {
  const labels=['Sipariş','Tarih','Ödeme','Toplam','Ödeme durumu','Sipariş durumu'];
  const pref='og.order.columns.v1.'+scope+'.'+(returnsOnly?'returns':classic?'classic':'modern');
  const configurable=[1,2,3,4,5];
  let hidden=new Set();
  try{
    const stored=JSON.parse(localStorage.getItem(pref)||'[]');
    if(Array.isArray(stored))hidden=new Set(configurable.filter(n=>stored.includes(n)));
  }catch{/* Column visibility is optional when storage is disabled. */}
  const toolbar=document.createElement('div');
  toolbar.className='sale-tools';
  const exportAll=root.querySelector('[data-export-orders]');
  exportAll.before(toolbar);
  toolbar.innerHTML='<span aria-live="polite"></span><button type="button" data-columns aria-expanded="false" aria-controls="sale-cols">Sütunlar</button>'+
    '<button type="button" data-picked-export disabled>Seçilenleri Excel’e aktar</button>';
  toolbar.append(exportAll);
  const columns=document.createElement('div');
  columns.id='sale-cols';
  columns.hidden=true;
  columns.innerHTML=configurable.map(n=>'<label><input type="checkbox" data-index="'+n+'" '+(hidden.has(n)?'':'checked')+'>'+labels[n]+'</label>').join('')+
    '<button type="button">Tümünü göster</button>';
  toolbar.after(columns);
  const toggle=toolbar.querySelector('[data-columns]');
  toggle.onclick=()=>{
    columns.hidden=!columns.hidden;
    toggle.setAttribute('aria-expanded',String(!columns.hidden));
  };
  const table=root.querySelector('.corporate-table');
  const rows=Array.from(table.tBodies[0].rows);
  const headers=Array.from(table.tHead.rows[0].cells);
  const cells=items.map((o,i)=>Array.from(rows[i].cells));
  table.setAttribute('aria-label',returnsOnly?'İptal ve iadeler':'Siparişler');
  table.parentElement.tabIndex=0;
  for(const th of headers)th.scope='col';
  const all=document.createElement('th');
  all.scope='col';
  all.innerHTML='<input type="checkbox" aria-label="Sayfadaki siparişleri seç">';
  if(!classic&&!returnsOnly)all.innerHTML+='<span class="sale-select-title">Sayfadaki siparişleri seç</span>';
  table.tHead.rows[0].prepend(all);
  const master=all.firstElementChild;
  master.disabled=!items.length;
  const checks=items.map((order,index)=>{
    const selected=rows[index].insertCell(0);
    selected.innerHTML='<input type="checkbox" aria-label="'+esc(order.reference)+' seç">';
    const status=cells[index][4];
    const tag=document.createElement('span');
    tag.className='sale-state';
    tag.dataset.status=order.status;
    tag.textContent=status.textContent;
    status.replaceChildren(tag);
    return selected.firstElementChild;
  });
  function display(){
    for(const n of configurable){
      headers[n].hidden=hidden.has(n);
      for(const row of cells)row[n].hidden=hidden.has(n);
    }
    if(!items.length&&rows[0])rows[0].cells[0].colSpan=headers.length+1-hidden.size;
  }
  function save(){
    display();
    try{localStorage.setItem(pref,JSON.stringify([...hidden]));}catch{/* Retain in memory only. */}
  }
  columns.onchange=e=>{
    const n=Number(e.target.dataset.index);
    if(!configurable.includes(n))return;
    if(e.target.checked)hidden.delete(n);else hidden.add(n);
    save();
  };
  columns.querySelector('button').onclick=()=>{
    for(const input of columns.querySelectorAll('input'))input.checked=true;
    hidden.clear();save();
  };
  display();
  const exportPicked=toolbar.querySelector('[data-picked-export]');
  const selected=()=>items.filter((_,index)=>checks[index].checked);
  let busy=false;
  function sync(){
    const count=selected().length;
    master.checked=count>0&&count===items.length;
    master.indeterminate=count>0&&count<items.length;
    exportPicked.disabled=busy||!count;
    toolbar.querySelector('span').textContent='Bu sayfada '+items.length+' kayıt · '+count+' seçili';
  }
  master.onchange=()=>{
    for(const check of checks)check.checked=master.checked;
    sync();
  };
  for(const check of checks)check.onchange=sync;
  sync();
  exportPicked.onclick=async()=>{
    const records=selected();
    if(!records.length||busy||loading)return;
    busy=true;sync();
    try{
      const {saveBook}=await import('./website-workbook.js');
      const out=records.map(o=>[o.reference,dateText(o.created),storefrontPaymentLabel(o.method),o.totalCents/100,websiteOrderStatus[o.status],stageLabel(o)]);
      await saveBook(returnsOnly?'secili-iptal-iadeler':'secili-siparisler',[[returnsOnly?'İptal ve iadeler':'Siparişler',['Sipariş','Tarih (İstanbul)','Ödeme','Toplam (TL)','Ödeme durumu','Sipariş durumu'],out]]);
    }catch(error){root.insertAdjacentHTML('afterbegin',contentError(error.message));}
    finally{busy=false;sync();}
  };
}

const style=`
body:has(.web-orders){--order-width:calc(100% - clamp(20px,4vw,64px));background:#f5f7fb}
.sale-heading{margin:22px auto 0;width:var(--order-width);display:flex;gap:10px 20px;align-items:center;flex-wrap:wrap;color:#142e4d}
.sale-heading>div,.sale-heading nav,.sale-tools,#sale-cols:not([hidden]){display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.sale-heading nav{margin-left:auto}
.sale-heading h1{font-size:clamp(18px,2vw,22px);margin:0 8px 0 0;color:#122743;line-height:1.3}
.sale-heading p{flex:1 0 100%;margin:0;font-size:14px;color:#4a5f7a}
.sale-heading :is(button,a),.sale-tools button,#sale-cols button,.web-orders .sale-tools .btn{background:#fff;color:#243c5b;padding:9px 13px;border:1px solid #d8e2ee;border-radius:9px;font:600 13px/1.4 "Segoe UI",Arial,sans-serif;cursor:pointer;text-decoration:none;min-height:38px;box-sizing:border-box;white-space:normal}
.sale-heading [aria-current=page],.sale-heading :is(button,a):hover,.sale-tools button:enabled:hover,.web-orders .sale-tools .btn:enabled:hover,#sale-cols button:hover{color:#15375b;background:#e8eff9;border-color:#c1d1e6}
.sale-tools button:disabled{opacity:.58;cursor:default}
.sale-tools span{margin-right:auto;font-size:13px;color:#526682}
#sale-cols:not([hidden]){margin-top:12px;padding:10px 14px;background:#f3f7fc;border-radius:10px;font-size:13px;gap:10px 18px}
#sale-cols label{display:flex;align-items:center;gap:8px}
.web-orders input[type=checkbox]{width:17px;height:17px;margin:0;accent-color:#2859c6;cursor:pointer}
body>.order-filters{border-color:#d9e3ee;box-shadow:none;gap:10px}
body>.order-filters :is(input,select){min-height:42px}
body>.order-filters .btn{min-height:42px;background:#122b4c;color:#fff;border:1px solid #122b4c;border-radius:9px}
body>.order-filters .btn[type=reset]{background:#fff;color:#213c5b;border-color:#c4d2e1}
body>.web-orders,body>.order-filters{margin-top:14px;box-shadow:none}
.web-orders .corporate-table{display:table;min-width:860px}
.web-orders .corporate-table thead{position:static;clip-path:none;width:auto;height:auto;display:table-header-group;overflow:visible}
.web-orders .corporate-table tbody{display:table-row-group}
.web-orders .corporate-table tr{display:table-row}
.web-orders .corporate-table tr+tr{border-top:0}
.web-orders .corporate-table :is(td,th)[hidden],#sale-cols[hidden],.sale-heading [hidden]{display:none!important}
.web-orders .corporate-table td{display:table-cell;vertical-align:middle;text-align:left}
.web-orders .corporate-table td:first-child{background:white}
.web-orders .corporate-table td[data-label]::before{content:none}
.web-orders .corporate-table th{font-size:12px;background:#f7f9fc;color:#4c627e;white-space:nowrap}
.web-orders .corporate-table [data-label="Toplam"],.web-orders .corporate-table [data-label="Sipariş"]{white-space:nowrap;font-weight:600;font-variant-numeric:tabular-nums}
.web-orders .corporate-table [data-label="Toplam"]{text-align:right}
.web-orders .corporate-table [data-order]{white-space:nowrap;background:#f5f8fc;border-color:#dbe4f0;color:#213f67}
.web-orders .corporate-table [data-order]:hover{background:#d9e7fa}
.web-orders .corporate-table tr:has(input:checked) td{background:#edf5ff}
.sale-state{display:inline-block;padding:4px 9px;border-radius:9px;background:#fff5dc;color:#774915;font-size:12px;font-weight:600}
.sale-state[data-status=paid]{background:#e5f8ef;color:#14654c}
.sale-state:is([data-status=returned],[data-status=cancelled]){background:#fff0f0;color:#a23232}
.web-orders nav{max-width:100%;overflow-wrap:anywhere}
.sale-heading .sale-statusbar{flex:1 1 100%;gap:6px}
.sale-heading .sale-statusbar button{font-size:12px;padding:7px 11px;min-height:34px}
.sale-heading .sale-layout,.sale-select-title{display:none}
.sale-heading button[aria-pressed=true]{background:#14375b;border-color:#14375b;color:#ffe4af}
@media(min-width:1025px) and (pointer:fine){
 .sale-heading .sale-statusbar{flex:1 1 84%}
 .sale-heading .sale-layout{display:flex;margin-left:auto;gap:4px}
 .sale-heading .sale-layout button{padding:7px 12px;min-height:34px}
 .web-orders.sale-cards .table-scroll{border:0;border-radius:0}
 .web-orders.sale-cards .corporate-table{display:block;min-width:0}
 .web-orders.sale-cards .corporate-table thead,.web-orders.sale-cards .corporate-table thead tr{display:block}
 .web-orders.sale-cards .corporate-table th:not(:first-child){display:none}
 .web-orders.sale-cards .corporate-table th:first-child{display:flex;align-items:center;gap:9px;background:#fff;border:0;padding:8px 0 12px}
 .web-orders.sale-cards .sale-select-title{display:inline}
 .web-orders.sale-cards .corporate-table tbody{display:grid;grid-template-columns:repeat(auto-fill,minmax(310px,1fr));gap:14px}
 .web-orders.sale-cards .corporate-table tbody tr{display:grid;grid-template-columns:auto minmax(0,1fr);padding:14px;gap:9px 10px;align-content:start;background:#fff;border:1px solid #d9e3ef;border-radius:12px}
 .web-orders.sale-cards .corporate-table tbody tr:has(input:checked){background:#edf5ff;border-color:#84a6ce}
 .web-orders.sale-cards .corporate-table tbody tr:hover{border-color:#caaa71}
 .web-orders.sale-cards .corporate-table tbody tr td{display:flex;align-items:center;gap:10px;justify-content:space-between;white-space:normal;overflow-wrap:anywhere;text-align:right;padding:0;background:transparent;border:0}
 .web-orders.sale-cards .corporate-table tbody td:nth-child(n+3){grid-column:1/-1}
 .web-orders.sale-cards .corporate-table tbody td:nth-child(n+3)[data-label]::before{content:attr(data-label);color:#546782;text-align:left;font-weight:400;flex-shrink:0}
 .web-orders.sale-cards .corporate-table tbody td:nth-child(2){font-size:15px;color:#15375b}
 .web-orders.sale-cards .corporate-table tbody tr:has([colspan]){grid-column:1/-1;display:block}
 .web-orders.sale-cards .corporate-table [data-order]{width:100%;margin-top:4px}
}
@media(max-width:1024px),(pointer:coarse){
 .web-orders .corporate-table th{font-size:13px}
 .web-orders .corporate-table td{font-size:14px}
 body>.order-filters :is(input,select){font-size:16px}
 .sale-heading nav{margin-left:0}
 .sale-tools span{flex-basis:100%}
}
@media(max-width:480px){
 .sale-heading :is(a,button),.sale-tools button,.web-orders .sale-tools .btn{padding:8px 10px}
 .sale-tools button,.web-orders .sale-tools .btn{flex:1 0 100%}
 .sale-heading nav a{flex:1 1 38%;text-align:center}
}
`;

module.exports=function sales({change,once}){
  change('website-orders.js',source=>{
    let s="import {siteDirectory} from './website-directory.js';\n"+source;
    s=once(s," document.querySelector('[data-web-orders-back]').href='/admin';"," mountOrderTools();");
    s=once(s,"  bindExport(result.items);","  bindExport(result.items);\n  orderGrid(result.items);");
    return s+'\n'+mountOrderTools.toString()+'\n'+orderGrid.toString()+'\n';
  });
  change('website-orders.css',source=>source+'\n'+style);
};

