import {api} from './api.js';
import {esc,money,platform} from './ui.js';
import {html as i18nHtml,t as i18nT,currentLocale} from './i18n.js';
import {contentError} from './content-state.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
const timestamp=value=>value?new Date(value).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
export function marketplaceConnectionLabel(item){
 if(item.pending)return 'Kontrol ediliyor…';
 if(!item.active)return 'Pasif';
 const labels={not_configured:'Bağlantı kurulmadı',error:'Aktarım hatası',retry:'Yeniden deneniyor',missing_queue:'Aktarım kuyruğu eksik',waiting:'İlk aktarım bekleniyor',running:'Aktarım sürüyor',stale:'Güncel aktarım bekleniyor',probe:'İlk doğrulama sürüyor'};
 if(labels[item.status])return labels[item.status];
 if(item.status!=='ready')return 'Bağlantı kontrolü bekleniyor';
 if(Object.values(item.services??{}).some(service=>['error','retry','stale','missing_queue'].includes(service.status)))return 'Kısmi aktarım sorunu';
 return 'Bağlı';
}
export function overviewMarketplaceStatus(items){
 return i18nHtml`<section class="report-panel marketplace-status"><div class="report-section-title"><h2>Pazaryerlerinin durumu</h2><span>Bu ay</span></div>
  <div class="table-scroll"><table class="corporate-table"><thead><tr><th scope="col">Pazaryeri</th><th scope="col">Mağaza durumu</th><th scope="col">Sonraki sipariş kontrolü</th><th scope="col">İptaller Sonrası Ciro</th></tr></thead>
  <tbody>${items.map(item=>i18nHtml`<tr><th scope="row">${platform(item.channel)}</th><td>${i18nT(marketplaceConnectionLabel(item))}</td>
  <td>${timestamp(item.nextRunAt)}</td><td>${Number.isSafeInteger(item.salesTurnoverCents)?money(item.salesTurnoverCents):'—'}</td></tr>`).join('')}</tbody></table></div>
 </section>`;
}

export const overviewMarketplaceShell=state=>'<div data-overview-marketplace-status aria-busy="true">'+overviewMarketplaceStatus((state.data?.channels||[]).filter(channel=>channel.name!=='Trendyol'||channel.selected).map(channel=>({channel:channel.name,pending:true})))+'</div>';
export function bindOverviewMarketplaceStatus(root,state){
 const target=root.querySelector('[data-overview-marketplace-status]');if(!target||state.user?.role!=='admin'||state.view!=='overview')return;
 const token=workspaceToken(state);
 const valid=()=>target.isConnected&&sameWorkspace(state,token)&&state.view==='overview';
 void api('/admin/connection-health?'+new URLSearchParams({company:token.company})).then(report=>{if(valid()){target.innerHTML=overviewMarketplaceStatus(report.items.filter(item=>Number(item.companyId)===Number(token.company)));target.setAttribute('aria-busy','false');}}).catch(error=>{if(valid()){target.insertAdjacentHTML('beforeend',contentError(error.message));target.setAttribute('aria-busy','false');}});
}
