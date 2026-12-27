import {api} from './api.js';
import {showDesktopDialog} from './desktop-dialog.js';
import {watchDialogDrafts} from './dialog-drafts.js';
import {esc,money} from './ui.js';
import {currentLocale,html,t} from './i18n.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {preserveTablePosition} from './table-page-scroll.js';

const strategies={equal:'Rakibe eşitle',below:'Rakibin altında kal',profit:'Yalnız fiyatı artır',buybox:'Buybox kazanılmadıysa rakibin altına in',clearance:'Stok erit · yalnız düşür',fixed:'Fiyatı sabit tut'};
const statuses={blocked:'Engellendi',hold:'Koru',up:'Artır',down:'Düşür'};
const fields=[
 ['costCents','Birim alış maliyeti (₺)',1],['expenseCents','Kargo ve diğer birim giderler (₺)',0],
 ['commissionBps','Komisyon (%)',0,9999],['marginBps','En düşük kâr marjı (%)',0,9999],
 ['floorCents','Taban fiyat (₺)',0],['ceilingCents','Tavan fiyat (₺)',1],
 ['differenceCents','Rakipten düşülecek tutar (₺)',0],['maxDropBps','Günlük düşüş sınırı (%)',0,10000],
 ['maxChanges','Günlük değişiklik sınırı (adet)',1,100]
];
const defaults={strategy:'equal',enabled:true,differenceCents:0,maxDropBps:300,maxChanges:3,intervalMinutes:30};
const validKey=key=>typeof key==='string'&&/^[a-f0-9]{64}$/.test(key);
const undercuts=value=>['below','clearance','buybox'].includes(value);
const label=row=>[row.sku,row.name].filter(Boolean).join(' · ')||'—';
const clock=value=>Number.isInteger(value)?new Date(value*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'}):'—';
const amount=value=>Number.isSafeInteger(value)?money(value):'—';
const status=value=>Object.hasOwn(statuses,value)?esc(t(statuses[value])):'—';

export function parseSmartRule(values){
 const rule={strategy:values.strategy,intervalMinutes:Number(values.intervalMinutes),enabled:values.enabled==='on'};
 if(!Object.hasOwn(strategies,rule.strategy)||![30,60,120,360].includes(rule.intervalMinutes))throw Error(t('Strateji ve kontrol aralığı seçin.'));
 for(const [key,title,min,max=100000000000] of fields){
  if(key==='differenceCents'&&!undercuts(rule.strategy)){rule[key]=0;continue;}
  const raw=String(values[key]??'').trim(),whole=key==='maxChanges';
  const number=whole?Number(raw):Math.round(Number(raw.replace(',','.'))*100);
  if(!(whole?/^\d+$/:/^\d+(?:[.,]\d{1,2})?$/).test(raw)||!Number.isSafeInteger(number)||number<min||number>max)
   throw Error(t(title)+' · '+t('Geçerli bir değer girin.'));
  rule[key]=number;
 }
 if(rule.costCents+rule.expenseCents>100000000000)throw Error(t('Birim maliyet ve gider toplamı sınırı aşıyor.'));
 if(rule.floorCents>rule.ceilingCents)throw Error(t('Tavan fiyat taban fiyatın altında olamaz.'));
 if(rule.marginBps+rule.commissionBps>=10000)throw Error(t('Kâr marjı ile komisyon toplamı %100’den az olmalı.'));
 if(undercuts(rule.strategy)&&!rule.differenceCents)throw Error(t('Rakipten düşülecek tutar sıfırdan büyük olmalı.'));
 return rule;
}

function ruleEditor(item){
 const rule=item.rule??defaults;
 const options=(list,selected)=>Object.entries(list).map(([key,title])=>`<option value="${key}" ${key===String(selected)?'selected':''}>${esc(t(title))}</option>`).join('');
 return html`<form class="form-grid smart-editor">
  <h3>${esc(label(item))}</h3>
  <p>Maliyet ve giderleri satış fiyatıyla aynı vergi bazında girin. Kâr tahmini bir ürün içindir.</p>
  <label>Strateji<select name="strategy">${options(strategies,rule.strategy)}</select></label>
  <label>Kontrol aralığı<select name="intervalMinutes">${options({30:'30 dakika',60:'1 saat',120:'2 saat',360:'6 saat'},rule.intervalMinutes)}</select></label>
  ${fields.map(([key,title])=>`<label>${esc(t(title))}<input name="${key}" required maxlength="14" inputmode="${key==='maxChanges'?'numeric':'decimal'}" value="${Number.isInteger(rule[key])?rule[key]/(key==='maxChanges'?1:100):''}"></label>`).join('')}
  <label class="smart-active"><input type="checkbox" name="enabled" ${rule.enabled?'checked':''}>Simülasyona dahil et</label>
  <p role="alert" class="form-error"></p>
  <div class="smart-actions"><button type="submit" class="btn primary">Kuralı kaydet</button><button type="button" class="btn" data-smart-cancel>Vazgeç</button></div>
 </form>`;
}
function table(items,history=false){
 if(!items.length)return html`<p>Henüz sonuç yok.</p>`;
 return html`<div class="competitor-scroll" tabindex="0" role="region" aria-label="Simülasyon sonuçları"><table><thead><tr>
 <th>${history?t('Kontrol zamanı'):t('Ürün')}</th><th>Karar</th><th>Satış</th><th>Rakip</th><th>Öneri</th><th>Birim kâr</th><th>Kâr farkı</th><th>Gerekçe</th></tr></thead><tbody>
 ${items.map(item=>{
 const record=history?item:item.history.at(-1);
 const title=history?clock(item.at):`<button type="button" data-smart-key="${item.listingKey}">${esc(label(item))}</button>`;
 const decision=!history&&!item.rule.enabled?t('Pasif'):record?status(record.status):t('Bekliyor');
 return `<tr><td>${title}</td><td>${decision}</td><td>${amount(record?.priceCents)}</td><td>${amount(record?.competitorCents)}</td><td>${amount(record?.suggestedCents)}</td><td>${amount(record?.profitCents)}</td><td>${amount(record?.deltaProfitCents)}</td><td>${esc(record?.reason||'—')}</td></tr>`;
 }).join('')}</tbody></table></div>`;
}
export function smartOverview(data,rows){
 const latest=data.items.filter(item=>item.rule.enabled).map(item=>item.history.at(-1));
 const cards=[['Aktif kurallar',latest.length],['Artış önerisi',latest.filter(r=>r?.status==='up').length],['Düşüş önerisi',latest.filter(r=>r?.status==='down').length],['Engellenen',latest.filter(r=>r?.status==='blocked').length]];
 const used=new Set(data.items.map(i=>i.listingKey));
 const available=rows.filter(r=>validKey(r.listingKey)&&!used.has(r.listingKey));
 const expired=!!data.endsAt&&data.endsAt*1000<=Date.now();
 return html`<div class="smart-actions">
 <strong>${esc(data.provider)} · ${expired?t('Tamamlandı'):data.paused?t('Duraklatıldı'):t('Yalnızca simülasyon')}</strong>
 <button type="button" class="btn" data-smart-action="refresh">Yenile</button>
 ${expired?'':`<button type="button" class="btn" data-smart-action="${data.paused?'resume':'pause'}">${data.paused?t('Mağazada sürdür'):t('Mağazada durdur')}</button>`}
 ${!expired&&!data.paused&&latest.length?html`<button type="button" class="btn" data-smart-action="run">Şimdi simüle et</button>`:''}
 </div>
 <p>Gerçek fiyatlara müdahale edilmez. İlk etkin kural mağazanın 7 günlük süresini başlatır. Süre sonunda yalnızca sonuçlar görüntülenir.</p>
 ${data.startedAt?`<p>${esc(clock(data.startedAt))} – ${esc(clock(data.endsAt))} · ${t('Türkiye saati')}</p>`:''}
 <div class="smart-counts">${cards.map(([title,count])=>`<div>${esc(t(title))}<strong>${count}</strong></div>`).join('')}</div>
 ${expired?'':html`<label>Rakip Fiyat Analizi · Geçerli sayfadaki ilanlar
 <select data-smart-new><option value="">Yeni kural için ürün seçin</option>${available.map(r=>`<option value="${r.listingKey}">${esc(label(r))}</option>`).join('')}</select></label>
 <small>Başka bir ürün için geri dönerek stok koduyla arayın. Mağaza başına en fazla 50 kural tanımlayabilirsiniz.</small>`}
 <h3>Kurallar ve son kararlar</h3>
 ${data.items.length?table(data.items):html`<p>Bu pazaryerinde kayıtlı kural yok.</p>`}`;
}

export function openSmartPrices(state,parent,provider,source,allowed){
 const rows=typeof source==='function'?source:()=>source;
 const token=workspaceToken(state),company=Number(token.company);
 const available=()=>parent.open&&sameWorkspace(state,token)&&state.user?.role==='admin'&&!state.user.websiteOnly&&!state.demo&&!state.data?.publicDemo&&allowed();
 if(!available())return null;
 const dialog=document.createElement('dialog');
 dialog.className='inventory-dialog competitor-analysis smart-price-dialog';
 dialog.setAttribute('aria-labelledby','smart-title');
 dialog.innerHTML=html`<div class="dialog-head"><h2 id="smart-title">Akıllı Fiyat Yönetimi</h2><button type="button" class="btn close">Geri</button></div><div class="dialog-body"><div role="status"></div><section class="smart-content"></section></div>`;
 const body=dialog.querySelector('.dialog-body'),content=dialog.querySelector('section'),message=dialog.querySelector('[role=status]');
 const request=new AbortController();
 let model,busy=false,editing=false,pending=false,reading=false,generation=0,markup='';
 const active=()=>dialog.open&&available();
 document.body.append(dialog);
 const drafts=watchDialogDrafts(dialog,t('Akıllı Fiyat Yönetimi'));
 dialog.canLeaveWorkspace=options=>!busy&&drafts.canLeave(options);
 function list(){
  editing=false;content.innerHTML=markup=smartOverview(model,rows());body.scrollTop=0;
  if(pending)void refresh();
 }
 function updated(){pending=true;void refresh();}
 async function refresh(){
  if(!pending||busy||reading||editing||!active()||document.hidden)return;
  pending=false;reading=true;
  const ticket=generation;
  try{
   const data=await readOverview();
   if(ticket!==generation||!active())return;
   if(editing||document.hidden){pending=true;return;}
   validate(data);
   const view=smartOverview(data,rows());
   model=data;
   if(view===markup)return;
   const focus=content.querySelector(':focus');
   const selector=focus?.dataset.smartKey?'[data-smart-key="'+focus.dataset.smartKey+'"]':
    focus?.dataset.smartAction?'[data-smart-action="'+focus.dataset.smartAction+'"]':
    focus?.matches('[data-smart-new]')?'[data-smart-new]':focus?.matches('.competitor-scroll')?'.competitor-scroll':null;
   const restore=preserveTablePosition(content);
   content.innerHTML=markup=view;
   if(selector)content.querySelector(selector)?.focus({preventScroll:true});
   restore();
   message.textContent='';
  }catch(error){
   if(ticket===generation&&active()&&!editing)message.textContent=error.message||t('Simülasyon verileri alınamadı.');
  }finally{reading=false;if(pending)void refresh();}
 }
 function readOverview(){
  return api('/smart-prices?'+new URLSearchParams({company,provider}),'GET',undefined,{signal:request.signal});
 }
 function validate(data){
  if(data?.simulationOnly!==true||Number(data.company)!==company||data.provider!==provider||!Number.isSafeInteger(data.revision)||!Array.isArray(data.items)||
     data.items.some(i=>!validKey(i?.listingKey)||!i.rule||!Array.isArray(i.history)))throw Error(t('Mağaza veya simülasyon verisi doğrulanamadı.'));
 }
 async function back(){
  if(!await dialog.canLeaveWorkspace({withinDialog:editing})||!dialog.open)return;
  if(editing&&active()){message.textContent='';list();}else dialog.close();
 }
 dialog.querySelector('.close').onclick=back;
 dialog.addEventListener('cancel',event=>{event.preventDefault();void back();});
 const close=()=>dialog.close();
 parent.addEventListener('close',close);
 parent.addEventListener('omnigo-competitor-updated',updated);
 document.addEventListener('visibilitychange',refresh);
 dialog.addEventListener('close',()=>{
  parent.removeEventListener('omnigo-competitor-updated',updated);
  document.removeEventListener('visibilitychange',refresh);
  request.abort();parent.removeEventListener('close',close);dialog.remove();
 },{once:true});
 async function load(action='refresh',extra={}){
  if(busy||!active())return false;
  generation++;busy=true;content.inert=true;
  message.textContent=t('Simülasyon bilgileri hazırlanıyor…');
  try{
   const signal=request.signal;
   const data=action==='refresh'
    ?await readOverview()
    :await api('/smart-prices','POST',{company,provider,revision:model.revision,action,...extra},{signal});
   if(!active())return false;
   validate(data);
   model=data;list();
   message.textContent=action==='save'?t('Kural kaydedildi. Gerçek fiyatlar değişmedi.'):'';
   return true;
  }catch(error){
   if(active()){
    message.textContent=error.message||t('Simülasyon verileri alınamadı.');
    if(!model)content.innerHTML=html`<button type="button" class="btn" data-smart-action="refresh">Tekrar dene</button>`;
   }
   return false;
  }finally{
   content.inert=false;busy=false;
   if(pending)void refresh();
   if(dialog.open&&!available())dialog.close();
  }
 }
 function edit(key){
  if(!active()||busy||!validKey(key))return;
  const item=model.items.find(i=>i.listingKey===key)||rows().find(i=>i.listingKey===key);
  if(!item)return;
  const expired=!!model.endsAt&&model.endsAt*1000<=Date.now();
  if(reading)pending=true;
  generation++;editing=true;message.textContent='';
  content.innerHTML=html`<div class="smart-actions"><button type="button" class="btn" data-smart-cancel>Kurallara dön</button><strong>${esc(provider)} · Yalnızca simülasyon</strong></div>
   ${expired?`<h3>${esc(label(item))}</h3>`:ruleEditor(item)}
   <h3>Karar geçmişi · Türkiye saati</h3>${table([...(item.history||[])].reverse(),true)}`;
  body.scrollTop=0;
  const form=content.querySelector('form');
  if(!form)return;
  const difference=form.elements.differenceCents;
  const sync=()=>{difference.disabled=!undercuts(form.elements.strategy.value);difference.closest('label').hidden=difference.disabled;};
  form.elements.strategy.onchange=sync;sync();
  form.onsubmit=async event=>{
   event.preventDefault();
   try{
    const rule=parseSmartRule(Object.fromEntries(new FormData(form)));
    const saved=await load('save',{listingKey:key,rule});
    if(!saved)form.querySelector('[role=alert]').textContent=message.textContent;
    return saved;
   }catch(error){form.querySelector('[role=alert]').textContent=error.message;return false;}
  };
 }
 content.addEventListener('click',event=>{
  const button=event.target.closest('button');
  if(!button||!active()||busy)return;
  if(button.hasAttribute('data-smart-cancel'))void back();
  else if(button.dataset.smartKey)edit(button.dataset.smartKey);
  else if(button.dataset.smartAction)void load(button.dataset.smartAction);
 });
 content.addEventListener('change',event=>{if(event.target.matches('[data-smart-new]'))edit(event.target.value);});
 showDesktopDialog(dialog,parent);void load();
 return dialog;
}
