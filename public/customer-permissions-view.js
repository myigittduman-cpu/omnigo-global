import {workspaceMenuLabelMarkup,workspaceMenuLabelText} from './workspace-menu-labels.js';
import {t,html} from './i18n.js';
import {esc} from './ui.js';
import {inventoryModeSetting} from './inventory-mode-setting.js';
import {inventoryPermissionAvailable} from './inventory-permission-model.js';
import {permissionDefaults} from './permission-user-application.js';
import {sectionAudiences,sectionAudienceSelection,sectionAllowsRole} from './customer-section-audience.js';
import {workspacePageRetired} from './customer-access.js';
import {customerWorkspaceGroups} from './customer-workspace-standard.js';
import {workspaceMenuHidden} from './customer-modules.js';
const obsolete=new Set(['channels','orderMessages','shipmentDeliveryDocuments']);
export function permissionPageEntries(catalog,configuration={},state){
 return Object.entries(catalog).filter(([page,definition])=>
  !definition.settingsOnly&&!definition.adminOnly&&!definition.legacyOnly&&!workspacePageRetired(page)&&!obsolete.has(page)&&
  !(page==='cityProducts'&&configuration.cityProductsAvailable===false)&&
  !(state&&page==='deliveries'&&workspaceMenuHidden(state,page))
 ).map(([page,definition])=>[page,page==='inventory'?{...definition,label:'Stok Yönetimi'}:definition]);
}
export const permissionHelp={viewCancellations:'Sevkiyatlar hariç sipariş, teslimat, satış ve analiz alanlarında iptal kayıtlarını ve tutarlarını görür.',viewReturns:'Sevkiyatlar hariç iade taleplerini, iade tutarlarını ve satış ayrıntılarını görür.',viewPurchasePrice:'Ürünlerin alış fiyatını görür.',editPurchasePrice:'Alış fiyatını değiştirir; müşteri değişikliğinde Omnigo’ya bildirim gider.',viewMovements:'Stok Yönetimi üzerinden işlem geçmişini ve işlemi yapan kullanıcıyı görür.',viewSales:'Pazaryeri ve mağaza satış dağılımını görür. Erişebildiği pazaryeri ürünlerinde satış fiyatlarını görür.',viewMarketplaceStocks:'Ana ekrandaki pazaryeri logolarından satışa açık ürünleri ve stok adetlerini görür. Fiyatları görmek için satış izni de gerekir.',editStock:'Seçili stok modelinde manuel sayım ve stok düzeltmesi yapar.',recordStoreSale:'Mağaza satışı veya satış iadesi kaydeder; ilgili stok değişir.',selectRows:'Tablodaki birden fazla satırı birlikte seçer.',bulkStatus:'Seçilen satırların durumunu tek onayla değiştirir. Toplu seçim izni de gerekir.',view:'Bu bölümdeki kayıtları görür.',create:'Yeni kayıt ekler.',edit:'Mevcut kaydı düzenler.',delete:'Kaydı siler.',status:'Kaydın durumunu değiştirir.',invoice:'Fatura durumunu işaretler.',selectDocuments:'Yazdırılacak sipariş ve evrakları seçer.',documents:'Yüklenen belgeyi açar ve cihazına indirir.',upload:'Boş belge alanına fatura veya teslimat evrakı ekler.',replaceDocuments:'Mevcut belgenin yerine yeni dosya yükler; yükleme izni de gerekir.',deleteDocuments:'Yüklenmiş belgeyi siler; diğer belge izinlerinden ayrıdır.',export:'PDF / Excel oluşturur, indirir ve yazdırır.',reply:'Destek talebine yanıt yazar.'};
Object.assign(permissionHelp,{
 viewCancelledStatus:'Listede kalan iptal edilmiş siparişi kırmızı gösterir. İptal tutarı ve iptal adedi için ayrı yetki gerekir.',
 viewCancelledRecords:'Yalnızca bu tablodaki iptal kayıtlarını ve iptal tutarlarını gösterir.',
 viewReturnedRecords:'Yalnızca bu tablodaki iade kayıtlarını ve iade tutarlarını gösterir.',
 viewAfterCancellationTurnover:'Yalnızca bu tablodaki iptal sonrası ciroyu gösterir.',
});

// Group existing entries without deriving new grants or losing non-menu permissions.
export function permissionGroups(keys){
 const remaining=new Set(keys);
 const nested={overview:['overviewSales','overviewTop'],shipments:['shipmentInvoices']};
 const groups=customerWorkspaceGroups.map(({id,label,pages})=>({id,label,pages:pages.flatMap(page=>[page,...(nested[page]||[])]).filter(page=>remaining.delete(page))}));
 if(remaining.size)groups.push({id:'',label:'Diğer izinler',pages:[...remaining]});
 return groups.filter(group=>group.pages.length);
}
export const permissionGroupLabel=({id,label},state)=>state&&id?workspaceMenuLabelMarkup(state,'group.'+id,t(label)):esc(t(label));
function groupedSections(entries,state,render){
 const catalog=new Map(entries);
 return permissionGroups(catalog.keys()).map(group=>
  '<h5 class="permission-home-group">'+permissionGroupLabel(group,state)+'</h5>'+
  group.pages.map(page=>render(page,catalog.get(page))).join('')
 ).join('');
}

export function permissionSections(catalog,configuration,{includeInventoryMode=true,state}={}){
 const sections=permissionPageEntries(catalog,configuration,state);
 const fixed=Object.entries(catalog).filter(([,definition])=>definition.adminOnly&&definition.fixedAudience);
 return groupedSections([...sections,...fixed],state,(page,definition)=>{
  if(definition.adminOnly){
   const {label,audienceLabel='Yalnız Omnigo'}=definition;
   return html`<label class="permission-section"><span>${state?workspaceMenuLabelMarkup(state,page,label):esc(t(label))}</span><select disabled aria-label="${esc(state?workspaceMenuLabelText(state,page,label):t(label))}"><option>${esc(t(audienceLabel))}</option></select></label>`;
  }
  const stored=configuration.pages[page],selected=sectionAudienceSelection(page,stored);
  // Keep a legacy audience selected until the administrator explicitly changes it.
  const choices=['admin',sectionAudienceSelection(page,'store_roles'),sectionAudienceSelection(page,'all_roles'),'hidden'];
  const options=[...new Set([...choices,selected])].map(value=>{
   const label=choices.includes(value)?sectionAudiences[value][0]:
    (sectionAllowsRole(page,value,'admin')?'Omnigo / mevcut özel kapsam':'Mevcut özel kapsam');
   const optionValue=value==='hidden'&&stored==='removed'?'removed':value;
   return html`<option value="${optionValue}" ${value===selected?'selected':''}>${esc(t(label))}</option>`;
  }).join('');
  return html`<label class="permission-section"><span>${state?workspaceMenuLabelMarkup(state,page,definition.label):esc(t(definition.label))}</span><select data-section="${page}" aria-label="${esc(state?workspaceMenuLabelText(state,page,definition.label):t(definition.label))}">${options}</select></label>`;
 })+
  (catalog.inventory&&includeInventoryMode?inventoryModeSetting(configuration.inventory?.mode||'marketplace',configuration.inventoryManagement,configuration.inventory):'');
}
export function permissionMatrix(catalog,actions,configuration,userId,{state}={}){
 const storeRole=configuration.roles?.[userId]||'store_manager';
 const grants=configuration.users[userId]||permissionDefaults(configuration,userId);
 const sections=permissionPageEntries(catalog,configuration,state).filter(([page])=>sectionAllowsRole(page,'all_roles',storeRole));
 return html`<div class="permission-grid">${groupedSections(sections,state,(page,definition)=>{
  const available=sectionAllowsRole(page,configuration.pages[page],storeRole);
  const visible=available&&grants[page]?.view;
  const options=definition.actions.filter(action=>action!=='view'&&
    (!['orders','shipments'].includes(page)||!['upload','replaceDocuments','deleteDocuments'].includes(action))&&
    (page!=='orders'||action!=='documents'));
  return html`<fieldset class="permission-card" ${available?'':'disabled'}><legend>${state?workspaceMenuLabelMarkup(state,page,definition.label):esc(t(definition.label))}</legend>
  <label class="permission-view-choice"><span>Görüntüleme</span><select data-page="${page}" data-permission="view" aria-label="${esc(state?workspaceMenuLabelText(state,page,definition.label):t(definition.label))} · ${t('Görüntüleme')}">
   <option value="shown" ${visible?'selected':''}>Görüntüleyebilir</option>
   <option value="hidden" ${visible?'':'selected'}>Gizli</option>
  </select></label>
  ${['overviewSales','overviewTop','overviewWork'].includes(page)?html`<small class="permission-help">${state?workspaceMenuLabelMarkup(state,'overview',catalog.overview?.label||'Mağaza Özeti'):t(catalog.overview?.label||'Mağaza Özeti')} içindeki bölüm.</small>`:''}
  ${!available?html('<small>Bölüm bu role açıldığında uygulanır.</small>'):''}
  ${options.length?html`<section class="permission-actions" data-permission-actions="${page}"><h6>İşlem izinleri</h6><div>${options.map(action=>{
   const compatible=page!=='inventory'||inventoryPermissionAvailable(configuration.inventory?.mode||'marketplace',action);
   return html`<label><input type="checkbox" data-page="${page}" data-permission="${action}" ${compatible&&grants[page]?.[action]?'checked':''} ${!visible||!compatible?'disabled':''}><span>${esc(t(actions[action]))}<small class="permission-help">${esc(t(compatible?(permissionHelp[action]||''):'Seçili stok modelinde kullanılmaz.'))}</small></span></label>`;
  }).join('')}</div></section>`:''}</fieldset>`;
 })}</div>`;
}
