import {html,text,t} from './i18n.js';
import {esc} from './ui.js';

const reasons={error:'bağlantı kontrolü gerekli',retry:'yeniden deneme bekliyor',stale:'son okuma güncel değil',missing_queue:'aktarımı henüz başlamadı'};
export function payoutSourceWarning(warnings=[]){
 if(!warnings.length)return '';
 const missing=item=>item.channel==='Pazarama'&&item.status==='no_records';
 const details=warnings.filter(item=>!missing(item)).map(item=>text`${item.channel} · ${t(reasons[item.status]??'kontrol gerekiyor')}`).join(', ');
 const warning=details?html`<p class="report-warning payout-source-warning" role="status">Hakediş API bağlantısı: ${esc(details)}</p>`:'';
 const note=warnings.some(missing)?html`<p class="report-note" role="status">Pazarama · Henüz hakediş kaydı bulunmuyor.</p>`:'';
 return warning+note;
}
