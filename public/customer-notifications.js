import {html,t} from './i18n.js';
import {esc} from './ui.js';
import {customerOrderOptions} from './customer-order-notifications.js';
import {sectionHasStoreRole} from './customer-section-audience.js';
if(typeof document!=='undefined'&&!document.querySelector('link[data-notification-audiences]')){
 const style=document.createElement('link');style.rel='stylesheet';style.href='/notification-audiences.css';style.dataset.notificationAudiences='';document.head.append(style);
}

export const notificationOptions={
 imports:['Canlı aktarım bildirimleri',[],'Pazaryeri aktarımının başlaması, tamamlanması ve hata sonuçlarını bildirir.'],
 newOrder:['Yeni siparişler',[],'Bu mağazaya yeni bir pazaryeri siparişi geldiğinde bildirir.'],
 cancellation:['İptal bildirimleri',['orders'],'İptal talepleri ve gerçekleşen iptaller için genel seçimi yönetir.'],
 orderCancellationRequests:['Yeni iptal talebi',['orders'],'Pazaryerinden sipariş için iptal talebi geldiğinde bildirim gönderir.'],
 orderCancelled:['Sipariş iptal edildi',['orders'],'Pazaryerindeki sipariş iptali sisteme işlendiğinde bildirim gönderir.'],
 returns:['İade talepleri',['returns'],'Yeni iade taleplerini ve kayıtlı iade taleplerinin durum değişikliklerini bildirir.'],
 stock:['Stok bildirimleri',['inventory'],'Stok, pazaryeri ürün bilgileri ve alış fiyatı bildirimlerini yönetir.'],
 stockDepleted:['Stok tükendi',['inventory'],'Takip edilen ürünün stoğu sıfıra düştüğünde bildirim gönderir.'],
 stockRestocked:['Stok yeniden geldi',['inventory'],'Tükenmiş ürünün doğrulanmış toplam stoğu yeniden pozitif olduğunda bildirir.'],
 stockAdjusted:['Stok düzeltmesi ve farkı',['inventory'],'Ortak stok düzeltmelerini, stok farklarını ve pazaryerindeki ürün değişikliklerini bildirir.'],
 stockPurchasePrice:['Alış fiyatı güncellendi',['inventory'],'Ürünün alış fiyatı güncellendiğinde bildirim gönderir.'],
 documents:['Fatura ve teslimat evrağı işlemleri',['orders'],'Sipariş kayıtlarına eklenen veya sipariş kayıtlarından kaldırılan fatura ve teslimat evraklarını bildirir.'],
 transfer:['Siparişin operasyon listesine aktarılması',['shipments','deliveries'],'Siparişin sevkiyat veya teslimat işlem listesine alınmasını bildirir.'],
 shipment:['Sevkiyat değişiklikleri',['shipments'],'Sevkiyat kayıtlarındaki işlemleri, sevk onaylarını ve sevkiyata bağlı belge işlemlerini bildirir.'],
 payments:['Hakediş takvimi güncellemeleri',['payments'],'Omnigo’nun hakediş takvimindeki kayıt ekleme, düzeltme ve silme işlemlerini bildirir.'],
 support:['Destek bildirimleri',['support'],'Destek talebi açıldığında veya kapatıldığında Omnigo’ya, talep sonucu ilgili mağaza kullanıcısına bildirilir.'],
 users:['Kullanıcı işlemleri',['support'],'Destek taleplerindeki kullanıcı yanıtlarını ve yeniden açılan talepleri bildirir.'],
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
const customerOnly=key=>Object.hasOwn(customerOrderOptions,key);
const sharedByDefault=key=>['payments','support'].includes(key);
const audienceGroups=[
 groups.map(([label,keys])=>[label,keys.filter(key=>!customerOnly(key))]),
 groups
];
const clientAction={
 cancellation:'viewCancelledRecords',orderCancellationRequests:'viewCancelledRecords',orderCancelled:'viewCancelledRecords',
 returns:'viewReturnedRecords',documents:'documents',stockPurchasePrice:'viewPurchasePrice'
};
const clientPages=key=>({imports:['inventory'],newOrder:['orders']})[key]??notificationOptions[key][1];
const parentSettings={orderCancellationRequests:'cancellation',orderCancelled:'cancellation',
 stockDepleted:'stock',stockRestocked:'stock',stockAdjusted:'stock',stockPurchasePrice:'stock'};
const enabled=(preferences,key,audience)=>customerOnly(key)||audience==='client'&&!sharedByDefault(key)
 ?preferences?.[key]===true:preferences?.[key]!==false;

export function notificationAvailable(state,key){
 const access=state.data?.workspaceAccess,role=state.user?.role;
 if(!Object.hasOwn(notificationOptions,key)||!['admin','client'].includes(role))return false;
 if(role==='admin'&&customerOnly(key))return false;
 const pages=role==='client'?clientPages(key):notificationOptions[key][1];
 if(!pages.length)return role==='admin';
 const action=role==='client'?clientAction[key]:null;
 return pages.some(page=>access?access.pages?.[page]==='shown'&&access.grants?.[page]?.view===true&&
  (!action||access.grants[page][action]===true):role==='admin'||key==='support');
}
export function notificationEnabled(state,key){
 const preferences=state.data?.workspaceAccess?.notifications,parent=parentSettings[key],role=state.user?.role;
 return notificationAvailable(state,key)&&enabled(preferences,key,role)&&(!parent||enabled(preferences,parent,role));
}

function notificationSetting(configuration,key,audience){
 const [label,,help]=notificationOptions[key];
 const available=audience==='admin'||clientPages(key).some(page=>sectionHasStoreRole(page,configuration.pages?.[page]));
 const id=`permission-notification-${audience}-${key}`;
 const settings=configuration.notificationAudiences[audience];
 return html`<label><input type="checkbox" data-customer-notification="${key}" data-notification-audience="${audience}" aria-labelledby="${id}-label" aria-describedby="${id}-help${available?'':' '+id+'-recipient'}"
  ${enabled(settings,key,audience)?'checked':''} ${available?'':'disabled'}>
  <span><span id="${id}-label">${t(label)}</span><small id="${id}-help" class="permission-help">${t(help)}</small>
   ${available?'':html`<small id="${id}-recipient" class="permission-notification-recipient">İlgili sayfa erişime açıldığında uygulanır.</small>`}
  </span></label>`;
}

export function customerNotificationSettings(configuration,{accounts=[],selected={}}={}){
 configuration.notificationAudiences??={
  admin:{...configuration.notifications},
  client:Object.fromEntries(Object.entries(configuration.notifications??{}).filter(([key])=>customerOnly(key)||sharedByDefault(key)))
 };
 return html`<section class="permission-notification-settings" aria-label="Uygulama bildirimleri">
  <p class="form-help">Grup veya kişi seçin. Bildirimler yalnızca izin verilen sayfalardan gelir. İptal ve stok ayrıntıları için ilgili ana bildirimi de açın.</p>
  <div class="permission-notification-audiences">${[['admin','Omnigo Yöneticileri'],['client','Mağaza Kullanıcıları']].map(([audience,title],index)=>html`<section aria-label="${t(title)}"><h4>${t(title)} bildirimleri</h4>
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
