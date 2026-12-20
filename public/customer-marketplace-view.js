import {html,t} from './i18n.js';
import {catalogNoticeButton} from './catalog-notices.js';
import {esc,platform} from './ui.js';

export function marketplaceCard(item){
 const status=item.selected?(item.hidden?'Kartı göster':'Kartı gizle'):'Henüz eklenmedi';
 return html`<article class="marketplace-setting" data-marketplace="${esc(item.provider)}">
 <header>${platform(item.name)}<button type="button" class="marketplace-card-status" data-marketplace-visibility aria-pressed="${item.selected&&!item.hidden}" aria-label="${esc(item.name)} · ${t('Kart görünürlüğü')}" ${item.selected?'':'disabled'}>${t(status)}</button></header>
 <p class="form-help" data-marketplace-credentials>${credentialStatus(item)}</p>
 <div class="marketplace-card-actions">
 <button class="btn" type="button" data-marketplace-add ${item.selected?'disabled':''} aria-label="${esc(t(item.selected?'Mağaza eklendi':'Mağazayı Ekle'))}">Mağazayı Ekle <span aria-hidden="true" data-marketplace-check ${item.selected?'':'hidden'}>✓</span></button>
 <button class="btn" type="button" data-marketplace-configure ${item.selected?'':'disabled'}>Mağaza Ayarları</button>
 <button class="btn" type="button" data-marketplace-api ${item.selected?'':'disabled'}>API Bağlantısı</button>
 ${catalogNoticeButton(item.catalogChanges,item.name)}</div></article>`;
}
const credentialStatus=item=>t(item.configured?'API bilgileri kayıtlı.':'API bilgileri bekleniyor.');

export function marketplaceSettingsView(items,directConnections=[]){
 const general=item=>item.provider!=='shopify'&&item.name!=='Shopify';
 return html`<div class="market-list-content"><p class="form-help">Kartı gizlediğinizde canlı aktarım devam eder.</p>
 <div class="marketplace-settings-list">${items.filter(general).map(marketplaceCard).join('')}${directConnections.filter(general).map(item=>marketplaceCard({...item,direct:true})).join('')}</div></div><footer class="market-list-footer"></footer>`;
}
