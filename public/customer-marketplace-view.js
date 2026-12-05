import {html,t} from './i18n.js';
import {esc,platform} from './ui.js';

export function marketplaceCard(item){
 const status=item.direct?(item.selected?'Mağaza eklendi':'Henüz eklenmedi'):(item.selected?(item.hidden?'Kart gizli':'Kart görünür'):'Henüz eklenmedi');
 return html`<article class="marketplace-setting" data-marketplace="${esc(item.provider)}">
 <header>${platform(item.name)}<span class="marketplace-card-status" data-visible="${item.selected&&!item.hidden}">${t(status)}</span></header>
 <p class="form-help" data-marketplace-credentials>${credentialStatus(item)}</p>
 <div class="marketplace-card-actions">
 <button class="btn" type="button" data-marketplace-add ${item.selected?'disabled':''} aria-label="${esc(t(item.selected?'Mağaza eklendi':'Mağazayı Ekle'))}">Mağazayı Ekle <span aria-hidden="true" data-marketplace-check ${item.selected?'':'hidden'}>✓</span></button>
 <button class="btn" type="button" data-marketplace-configure ${item.selected?'':'disabled'}>Mağaza Ayarları</button>
 <button class="btn" type="button" data-marketplace-api ${item.selected||item.direct?'':'disabled'}>API Bağlantısı</button>
 </div></article>`;
}
const credentialStatus=item=>t(item.configured?'API bilgileri kayıtlı.':'API bilgileri bekleniyor.');

export function marketplaceSettingsView(items,directConnections=[]){
 return html`<div class="market-list-content"><p class="form-help">Kartı gizlediğinizde canlı aktarım devam eder.</p>
 <div class="marketplace-settings-list">${items.map(marketplaceCard).join('')}${directConnections.map(item=>marketplaceCard({...item,direct:true})).join('')}</div></div><footer class="market-list-footer"></footer>`;
}
