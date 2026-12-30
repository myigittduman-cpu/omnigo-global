import {storeMarketplaces} from './marketplace-visibility.js';
import {isWebLabel} from './marketplace-branding.js';
import {html,t,text,currentLocale} from './i18n.js';
import {esc} from './ui.js';

export const orderChannels={hepsiburada:'Hepsiburada',n11:'n11',idefix:'idefix',pttavm:'PTT AVM',pazarama:'Pazarama',koctas:'Koçtaş',trendyol:'Trendyol'};

// Store-specific web filters are supplied by the authorized workspace, not by cached API labels.
export function directOrderEntries(data,web){
 return Object.entries(data?.directProviders??{}).filter(([key,label])=>
  !Object.hasOwn(orderChannels,key)&&key.toLowerCase()!=='shopify'&&key!=='vizyona-web'&&key!==web?.id&&!isWebLabel(label));
}

// Recheck restored filters before the first request. The website source is scoped by the orders API.
export function scopeOrderMarketplaces(state,model,providers=orderChannels){
 if(state.view==='shopify')return;
 const names=storeMarketplaces(state);
 model.marketplaces=names;
 const key=model.provider;
 const name=providers?.[key]??model.data?.directProviders?.[key]??key;
 if(key&&key!=='all'&&key!=='website'&&!names.includes(name)){
  Object.assign(model,{provider:'all',page:0,data:null});
  if('draftProvider' in model)model.draftProvider='all';
 }
}

export function orderProviderEntries(entries,marketplaces){
 return entries.filter(([key,label])=>key==='all'||key==='website'||key==='shopify'||!marketplaces||marketplaces.includes(label));
}

const statuses={all:'Tüm durumlar',pending:'Kargoya verilecek',shipped:'Kargoda',delivered:'Teslim edilen',cancelled:'İptal edilen',returned:'İade edilen'};

export function orderStatusFilter(model){
 return html`<label>Sipariş durumu<select name="status">${orderStatusOptions(model)}</select></label>`;
}
export function orderStatusOptions(model){
 const allowed=model.data?.orderStatuses??['all','pending','shipped','delivered'];
 return Object.entries(statuses).filter(([key])=>allowed.includes(key)).map(([key,label])=>html`<option value="${key}" ${model.status===key?'selected':''}>${esc(t(label))}</option>`).join('');
}

export function remainingTime(value,now=Date.now()){
 const end=Date.parse(value);
 if(!Number.isFinite(end))return null;
 const minutes=Math.ceil((end-now)/60000);
 if(minutes<=0)return {tone:'expired',label:t('Süre doldu')};
 const hours=Math.floor(minutes/60);
 return {tone:minutes<=120?'soon':'normal',label:hours?text`${hours} sa ${minutes%60} dk kaldı`:text`${minutes} dk kaldı`};
}

export function deadlineView(value,shipment=false){
 const remaining=remainingTime(value);
 if(!remaining)return '';
 const date=new Date(value).toLocaleString(currentLocale(),{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Istanbul'});
 return html`${shipment?html`<small>Son sevk: ${esc(date)}</small>`:''}<omnigo-deadline data-end="${esc(value)}" data-tone="${remaining.tone}">${esc(remaining.label)}</omnigo-deadline>`;
}

// Each visible clock belongs to its row and releases its timer when a tab detaches.
if(globalThis.customElements&&!customElements.get('omnigo-deadline')){
 customElements.define('omnigo-deadline',class extends HTMLElement{
  connectedCallback(){
   const tick=()=>{
    clearTimeout(this.timer);
    const info=remainingTime(this.dataset.end);
    if(!info)return;
    this.textContent=info.label;
    this.dataset.tone=info.tone;
    if(info.tone!=='expired')this.timer=setTimeout(tick,Math.max(1,(Date.parse(this.dataset.end)-Date.now())%60000||60000));
   };
   tick();
  }
  disconnectedCallback(){clearTimeout(this.timer);}
 });
}
