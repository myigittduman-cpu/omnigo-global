import {html,t} from './i18n.js';
import {esc} from './ui.js';
import {customerOrderOptions} from './customer-order-notifications.js';
import {sectionAllowsRole,sectionHasStoreRole} from './customer-section-audience.js';
if(typeof document!=='undefined'&&!document.querySelector('link[data-notification-audiences]')){
 const style=document.createElement('link');style.rel='stylesheet';style.href='/notification-audiences.css';style.dataset.notificationAudiences='';document.head.append(style);
}

export const notificationOptions={
 imports:['Canlı aktarım bildirimleri',[],'Pazaryeri aktarımının başlaması, tamamlanması ve hata sonuçlarını bildirir.'],
 newOrder:['Yeni siparişler',[],'Bu mağazaya yeni bir pazaryeri siparişi geldiğinde Omnigo yöneticilerine bildirim gönderir.'],
 cancellation:['İptal bildirimleri',['orders'],'İptal talepleri ve gerçekleşen iptaller için genel seçimi yönetir.'],
 orderCancellationRequests:['Yeni iptal talebi',['orders'],'Pazaryerinden sipariş için iptal talebi geldiğinde bildirim gönderir.'],
 orderCancelled:['Sipariş iptal edildi',['orders'],'Pazaryerindeki sipariş iptali sisteme işlendiğinde bildirim gönderir.'],
 returns:['İade talepleri',['returns'],'Yeni iade taleplerini ve kayıtlı iade taleplerinin durum değişikliklerini bildirir.'],
 stock:['Stok bildirimleri',['inventory'],'Stok, pazaryeri ürün bilgileri ve alış fiyatı bildirimlerini yönetir.'],
 stockDepleted:['Stok tükendi',['inventory'],'Takip edilen ürünün stoğu sıfıra düştüğünde bildirim gönderir.'],
 stockRestocked:['Stok yeniden geldi',['inventory'],'Tükenmiş ürünün doğrulanmış toplam stoğu yeniden pozitif olduğunda bildirir.'],
 stockAdjusted:['Stok düzeltmesi ve farkı',['inventory'],'Ortak stok düzeltmelerini, stok farklarını ve pazaryerindeki ürün değişikliklerini Omnigo yöneticilerine bildirir.'],
 stockPurchasePrice:['Alış fiyatı güncellendi',['inventory'],'Ürünün alış fiyatı güncellendiğinde bildirim gönderir.'],
 documents:['Fatura ve teslimat evrağı işlemleri',['orders'],'Sipariş kayıtlarına eklenen veya sipariş kayıtlarından kaldırılan fatura ve teslimat evraklarını bildirir.'],
 transfer:['Siparişin operasyon listesine aktarılması',['shipments','deliveries'],'Siparişin sevkiyat veya teslimat işlem listesine alınmasını bildirir.'],
 shipment:['Sevkiyat değişiklikleri',['shipments'],'Sevkiyat kayıtlarındaki işlemleri, sevk onaylarını ve sevkiyata bağlı belge işlemlerini bildirir.'],
 payments:['Hakediş takvimi güncellemeleri',['payments'],'Omnigo’nun hakediş takvimindeki kayıt ekleme, düzeltme ve silme işlemlerini bildirir.'],
 support:['Destek bildirimleri',['support'],'Destek talebi açıldığında veya kapatıldığında Omnigo’ya, talep sonucu ilgili mağaza kullanıcısına bildirilir.'],
 users:['Kullanıcı işlemleri',['support'],'Mağaza kullanıcılarının hesap ve erişim işlemlerini bildirir.'],
 ...customerOrderOptions,
};

const groups=[
 ['Canlı aktarımlar',['imports']],
 ['Siparişler',['newOrder','cancellation','orderCancellationRequests','orderCancelled']],
 ['İptal & İade Talepleri',['returns']],
 ['Stok Yönetimi',['stock','stockDepleted','stockRestocked','stockAdjusted','stockPurchasePrice']],
 ['Faturalar',['documents']],
 ['Sevkiyatlar ve Teslimatlar',['transfer','shipment','shipmentAdded','deliveryAdded']],
 ['Hakedişlerim',['payments']],
 ['Destek ve kullanıcı işlemleri',['support','users']],
];
const audienceGroups=['admin','client'].map(audience=>groups.map(([label,keys])=>[
 label,keys.filter(key=>audience==='admin'?!Object.hasOwn(customerOrderOptions,key):Object.hasOwn(customerOrderOptions,key)||['payments','support'].includes(key))
]).filter(([,keys])=>keys.length));
// Pair shared categories first, then keep the remaining categories in their original order.
const sharedGroups=new Set(audienceGroups[1].map(([label])=>label));
audienceGroups[0].sort(([a],[b])=>Number(sharedGroups.has(b))-Number(sharedGroups.has(a)));
const parentSettings={orderCancellationRequests:'cancellation',orderCancelled:'cancellation',
 stockDepleted:'stock',stockRestocked:'stock',stockAdjusted:'stock',stockPurchasePrice:'stock'};
const customerOnly=key=>Object.hasOwn(customerOrderOptions,key);
const enabled=(configuration,key)=>Object.hasOwn(customerOrderOptions,key)?configuration?.notifications?.[key]===true:configuration?.notifications?.[key]!==false;

export function notificationAvailable(state,key){
 const access=state.data?.workspaceAccess,[,pages]=notificationOptions[key]||[];
 if(!pages)return false;
 if(!pages.length)return state.user?.role==='admin';
 if(state.user?.role==='client'&&!customerOnly(key)&&!['payments','support'].includes(key))return false;
 if(state.user?.role==='admin'&&customerOnly(key))return false;
 return pages.some(page=>access?access.pages?.[page]==='shown'&&access.grants?.[page]?.view===true:state.user?.role==='admin'||page==='support');
}
export function notificationEnabled(state,key){
 const configuration=state.data?.workspaceAccess,parent=parentSettings[key];
 return notificationAvailable(state,key)&&enabled(configuration,key)&&(!parent||enabled(configuration,parent));
}

function notificationSetting(configuration,key,audience){
 const [label,pages,help]=notificationOptions[key];
 const recipients=[];
 if(!customerOnly(key)&&(!pages.length||pages.some(page=>sectionAllowsRole(page,configuration.pages?.[page],'admin')))){
  recipients.push(t('Omnigo operasyon ekibi'));
 }
 if((customerOnly(key)||['payments','support'].includes(key))&&pages.some(page=>sectionHasStoreRole(page,configuration.pages?.[page]))){
  recipients.push(t('Yetkili mağaza kullanıcıları'));
 }
 const id=`permission-notification-${audience}-${key}`;
 const settings={notifications:configuration.notificationAudiences[audience]};
 const available=audience==='admin'?!customerOnly(key):recipients.includes(t('Yetkili mağaza kullanıcıları'));
 return html`<label><input type="checkbox" data-customer-notification="${key}" data-notification-audience="${audience}" aria-labelledby="${id}-label" aria-describedby="${id}-help ${id}-recipient"
  ${enabled(settings,key)?'checked':''} ${available?'':'disabled'}>
  <span><span id="${id}-label">${t(label)}</span><small id="${id}-help" class="permission-help">${t(help)}</small>
   <small id="${id}-recipient" class="permission-notification-recipient">${available?t(audience==='admin'?'Omnigo Yöneticileri':'Mağaza Kullanıcıları'):t('İlgili sayfa erişime açıldığında uygulanır.')}</small>
  </span></label>`;
}

export function customerNotificationSettings(configuration,{accounts=[],selected={}}={}){
 configuration.notificationAudiences??={admin:{...configuration.notifications},client:{...configuration.notifications}};
 return html`<section class="permission-notification-settings" aria-label="Uygulama bildirimleri">
  <p class="form-help">Grup varsayılanını veya bir kullanıcıyı seçin. Kişiye özel tercihler, kullanıcının mevcut sayfa ve işlem yetkileri içinde uygulanır.</p>
  <div class="permission-notification-audiences" style="--notification-rows:${groups.length+2}">${[['admin','Omnigo Yöneticileri'],['client','Mağaza Kullanıcıları']].map(([audience,title],index)=>html`<section aria-label="${t(title)}"><h4>${t(title)} bildirimleri</h4>
   ${recipientSelector(accounts,audience,selected[audience])}
   ${audienceGroups[index].map(([label,keys])=>html`<fieldset class="permission-card permission-notification-area">
    <legend>${t(label)}</legend><div class="permission-notification-grid">${keys.map(key=>selected[audience]?recipientSetting(configuration,key,selected[audience]):notificationSetting(configuration,key,audience)).join('')}</div>
   </fieldset>`).join('')}</section>`).join('')}</div>
 </section>`;
}

function recipientSelector(accounts,audience,selected){
 const rows=accounts.filter(account=>account.role===audience);
 return html`<label class="settings-field"><span>Bildirim alıcısı</span>
  <select data-notification-recipient-select="${audience}"><option value="">Grup varsayılanları</option>
   ${rows.map(({id,name})=>html`<option value="${Number(id)}" ${String(id)===selected?'selected':''}>${esc(name)}</option>`).join('')}
  </select></label>`;
}

function recipientSetting(configuration,key,account){
 const [label,,help]=notificationOptions[key],value=configuration.notificationRecipients?.[account]?.[key];
 return html`<label class="settings-field"><span>${esc(t(label))}</span>
  <select data-recipient-event="${esc(key)}" data-notification-account="${Number(account)}">
   <option value="" ${value===undefined?'selected':''}>Grup ayarını kullan</option>
   <option value="true" ${value===true?'selected':''}>Bildirim al</option>
   <option value="false" ${value===false?'selected':''}>Bildirim alma</option>
  </select><small class="permission-help">${esc(t(help))}</small></label>`;
}
