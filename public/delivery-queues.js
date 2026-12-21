import {html as i18nHtml} from './i18n.js';
import {esc} from './ui.js';
export const isDeliveryQueue=model=>model.queue==='cancelled'||model.queue==='delivered';
export function deliveryQueueButtons(model){
 const history=model.queue==='delivered';
 const total=(model.navigation?.queues??model.data?.queues)?.delivered;
 const button=i18nHtml`<button type="button" data-delivery-queue="delivered" aria-pressed="${history}" class="delivery-queue-button ${history?'selected':''}"><span>Teslimat geçmişi</span><strong>${esc(total??'—')}</strong><small>Teslim edilen ve tamamlanan kayıtlar</small></button>`;
 const back=history&&model.shippingMode==='nationwide'?i18nHtml`<button type="button" data-city="all"><span class="delivery-city-name">Aktif teslimatlara dön</span></button>`:'';
 if(model.sensitiveVisibility?.cancellations===false)return button+back;
 const selected=model.queue==='cancelled',count=(model.navigation?.queues??model.data?.queues)?.cancelled;
 return button+back+i18nHtml`<button data-delivery-queue="cancelled" aria-pressed="${selected}" class="delivery-queue-button ${selected?'selected':''}"><span>İptal Edilen Siparişler</span><strong>${esc(count??'—')}</strong><small>Aktarılan siparişlerin iptal kayıtları</small></button>`;
}
export function deliveryQueueFooter(order){
 if(order.queue==='delivered')return i18nHtml`<footer class="delivery-queue-footer"><span>${esc(order.city)}</span></footer>`;
 return i18nHtml`<footer class="delivery-queue-footer"><span>${esc(order.city)} · İptal edilen ürünler teslimat evrağına eklenmez.</span><button class="btn" data-city="${esc(order.city)}">Şehrin siparişlerine git</button></footer>`;
}
