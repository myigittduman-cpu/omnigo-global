import {html} from './i18n.js';
import {esc,money} from './ui.js';
import {turnoverValue,salesTurnoverVisible} from './sales-turnover.js';

const names='Teka|Profilo|Bosch|Arçelik|Beko|Altus|Grundig|Vestel|Regal|Seg|Siemens|Samsung|LG|Sharp|Philips|Whirlpool|Indesit|Hotpoint|Hoover|Candy|Electrolux|AEG|Ariston|Franke|Schock|Blanco|VitrA|ECA|Faber|Kumtel|Luxell|Ferre|Simfer|Silverline|Dominox|Alveus|Uğur|Miele|Haier|Hisense|Gorenje|Tefal|Karaca|Fakir|Arzum|Dyson|Xiaomi|Roborock|Delonghi|KitchenAid|Smeg|Liebherr|Daikin|Mitsubishi|Baymak|Demirdöküm|Vaillant|Ariete|Braun|Rowenta|Kärcher|Jura|Korkmaz|Emsan|Berghoff|Neff|Bertazzoni|Elica|Pyramis|Vestfrost|Buderus|Viessmann'.split('|');
const fold=s=>s.toLowerCase().normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i');
const brands=new Map(names.map(name=>[fold(name),name]));
function identify(p){
 const explicit=typeof p.brand==='string'?p.brand.trim():'';
 if(explicit&&explicit.length<=64)return brands.get(fold(explicit))||explicit;
 const title=fold(String(p.title??''));
 const words=title.match(/[a-z0-9]+/g)||[];
 if(!brands.has(words[0])||/uyumlu|muadil|yedek parca/.test(title))return null;
 if(words.some(w=>brands.has(w)&&w!==words[0]))return null;
 return brands.get(words[0]);
}
export function brandTotals(report){
 const totals=new Map();
 let omitted=0;
 if(!salesTurnoverVisible(report))return {rows:[],omitted};
 for(const p of report.products||[]){
  const name=identify(p),amount=turnoverValue(p);
  if(!name||!Number.isSafeInteger(amount)||amount<0){omitted++;continue;}
  if(amount)totals.set(name,(totals.get(name)||0)+amount);
 }
 return {rows:[...totals].sort((a,b)=>b[1]-a[1]),omitted};
}
export function brandTurnover(report,state){
 if(state?.view!=='analytics'||Number(report.company?.id)!==Number(state.company)||!salesTurnoverVisible(state.data))return '';
 const {rows,omitted}=brandTotals(report);
 if(!rows.length)return '';
 return html`<details class="report-panel"><summary><strong>Marka bazında ciro</strong> · Seçili dönem</summary>
 <p class="report-note">Marka alanı veya ürün başlığının ilk sözcüğü kullanılır. Marka ya da tutarı belirsiz ${omitted} satır hariçtir. Manuel satışlar dahil değildir.</p>
 <div class="report-table-scroll"><table><thead><tr><th>Marka</th><th>Toplam Ciro</th></tr></thead>
 <tbody>${rows.map(([name,total])=>`<tr><th scope="row">${esc(name)}</th><td>${money(total)}</td></tr>`).join('')}</tbody></table></div></details>`;
}
