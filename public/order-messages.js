import {html,t} from './i18n.js';
import {esc,platform} from './ui.js';
import {contentError} from './content-state.js';

export const orderMessagesView='orderMessages';

// The independent Hepsiburada chat service is not the Satıcıya Sor inbox API.
// Until its contract is confirmed, this page never reads questions or sends messages.
export function orderMessagesPage(state){
 if(state.user?.role!=='admin')return contentError('Bu alan yalnız Omnigo yöneticilerine açıktır.');
 const company=(state.companies||[]).find(row=>Number(row.id)===Number(state.company));
 if(!company||!state.company)return contentError('Önce çalışmak istediğiniz mağazayı seçin.');
 const channel=state.data?.channels?.find(row=>row.name==='Hepsiburada');
 const connected=Boolean(channel&&channel.connection!=='not_connected');
 const status=connected?'API erişimi bekleniyor':'Hepsiburada bağlantısı bulunmuyor';
 const message=connected
  ?'Hepsiburada’nın Mesajlarım / Sohbetler alanı için servis bilgileri bekleniyor. Henüz canlı sohbet mesajı alınmıyor.'
  :'Seçili mağazada Hepsiburada bağlantısı bulunmuyor. Henüz canlı sohbet mesajı alınmıyor.';
 return html`<section class="order-messages" aria-label="Sipariş Mesajları" data-order-messages>
  <header class="order-messages-header">
   <div class="order-messages-source">${platform('Hepsiburada')}<div><h2>Mesajlarım / Sohbetler</h2><p>${esc(company.name)}</p></div></div>
   <span class="order-messages-state" role="status">${t(status)}</span>
  </header>
  <p class="order-messages-notice" id="order-messages-availability">${t(message)}</p>
  <div class="order-messages-scroll" role="region" aria-label="Sipariş sohbetleri tablosu" tabindex="0">
   <table class="corporate-table order-messages-table" aria-describedby="order-messages-availability">
    <thead><tr><th scope="col">Sipariş / Ürün</th><th scope="col">Müşteri</th><th scope="col">Son mesaj</th><th scope="col">Son mesaj tarihi</th><th scope="col">Durum</th></tr></thead>
    <tbody><tr><td colspan="5" class="order-messages-empty"><strong>Sohbet bağlantısı henüz etkin değil</strong><p>Erişim sağlandığında sipariş sohbetleri ve konuşma geçmişi bu alanda gösterilecek.</p></td></tr></tbody>
   </table>
  </div>
 </section>`;
}
