import {html,t} from './i18n.js';

const stockModels=Object.freeze({
 manual:'Manuel Mağaza Stoğu',
 marketplace:'Pazaryeri Stoğu — Takip',
 omnigo:'Omnigo Ortak Stok + Pazaryeri',
 parasut:'Paraşüt Ana Depo + Pazaryeri'
});
const services={
 price:{label:'Fiyat gönderimi',choices:{external:'Mevcut sistemden yönet',omnigo:'Omnigo üzerinden gönder'}},
 invoice:{label:'Fatura',choices:{manual:'Manuel veya mevcut sistemden kes',accounting:'Bağlı muhasebe programıyla düzenle'}},
 shipping:{label:'Kargo',choices:{marketplace:'Pazaryerinden yönet',manual:'Manuel takip et',carrier:'Kargo firması bağlantısıyla yönet'}}
};
const select=(name,label,choices)=>html`<label>${t(label)}<select name="${name}" required>
 <option value="">${t('Seçin')}</option>
 ${Object.entries(choices).map(([value,caption])=>html`<option value="${value}">${t(caption)}</option>`).join('')}
</select></label>`;

export function setupOperationFields(){
 return html`${select('stockSourceModel','Stok kaynağı modeli',stockModels)}
  ${Object.entries(services).map(([key,{label,choices}])=>select(key,label,choices)).join('')}
  <p class="form-help">Fiyat, fatura ve kargo seçimi stok modelinden bağımsızdır. Entegrasyon kullanılan işlemler, ilgili bağlantı kurulup doğrulandıktan sonra devreye alınır.</p>`;
}

export function setupOperationSelection(fields){
 return {
  stockSourceModel:fields.get('stockSourceModel'),
  servicePreferences:{...Object.fromEntries(Object.keys(services).map(key=>[key,fields.get(key)])),
   ...(fields.get('fulfillment')?{fulfillment:fields.get('fulfillment')}:{})}
 };
}

export function setupOperationSummary(stockSourceModel,preferences){
 const label=stockSourceModel==='standard'?'Standart stok yönetimi':stockModels[stockSourceModel];
 if(!label)return '';
 const rows=preferences?Object.entries(services).map(([key,{label,choices}])=>[label,choices[preferences[key]]]).filter(([,value])=>value):[];
 if(preferences?.fulfillment)rows.unshift(['Sevkiyat modeli',preferences.fulfillment==='own'?'Kendi araçlarıyla sevkiyat':'Kargo firmasıyla gönderim']);
 const note=stockSourceModel==='parasut'?'Paraşüt ana depo eşleştirmesi ve bağlantısı bekleniyor.':
  stockSourceModel==='omnigo'?'Pazaryerine stok gönderimi için bağlantı ve ürün eşleşmesi ayrıca doğrulanır.':'';
 return html`<dl class="store-setup-fixed">${[['Stok kaynağı modeli',label],...rows].map(([heading,value])=>html`<div><dt>${t(heading)}</dt><dd>${t(value)}</dd></div>`).join('')}</dl>
 ${note?html`<p class="form-help">${t(note)}</p>`:''}`;
}
