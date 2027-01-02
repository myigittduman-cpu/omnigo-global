import {marketplaceBrand,marketplaceLogo} from './marketplace-branding.js';
import {contentError,loadingState} from './content-state.js';
import {inventoryModelDefinition} from './inventory-model-definitions.js';
import {inventoryModel} from './inventory-model.js';
import {inventoryView} from './inventory-view.js';
import {inventoryModelCapabilities,inventoryProductWorkflow} from './inventory-capabilities.js';
import {esc,icon} from './ui.js';

export const stockSectionTitles={cards:'Stok Kartları',categories:'Kategori Yönetimi',settings:'Stok Ayarları'};
const count=value=>Number(value).toLocaleString('tr-TR');
const categoryGroups={
 'Beyaz Eşya':['washer_dryer','dryers','washing_machines','dishwashers','refrigerators','freezers'],
 'Ankastre ve Pişirme':['built_in_sets','microwaves','ovens','hobs','hoods'],
 'Ev ve Yaşam':['water_purifiers','water_dispensers','vacuum_cleaners','small_appliances'],
 'Elektronik ve İklimlendirme':['televisions','air_conditioners']
};
const groupByCategory=new Map(Object.entries(categoryGroups).flatMap(([group,keys])=>keys.map(key=>[key,group])));

function stockMenu(model){
 const settings=model.data?.settings??model.layout?.settings;
 const detailed=inventoryProductWorkflow(model);
 const canAdd=model.admin&&settings&&(detailed||inventoryModel(settings.mode,settings).store);
 const grants=inventoryModelCapabilities(model);
 const ready=!model.busy&&(detailed||model.data);
 const entry=(attr,label,description,available=true)=>
  `<button type="button" class="btn secondary stock-operation" ${attr}${available?'':' disabled'} aria-label="${esc(label)}"><span>${esc(label)}</span><small>${esc(description)}</small></button>`;
 const group=(symbol,label,actions,report=false)=>actions||report?
  `<section class="panel stock-menu-group"><h2>${icon(symbol)}${label}</h2><div class="stock-cards-shortcuts"${report?' data-stock-reports':''}>${actions}</div></section>`:'';
 const addProduct=canAdd?'<details class="stock-add-product"><summary class="btn secondary stock-operation"><span>Ürün Ekle</span><small>Hızlı veya detaylı giriş seçin.</small></summary>'+
  '<div class="stock-cards-shortcuts">'+entry('data-manual-add="card"','Hızlı · Stok Kartı Ekle','Temel ürün bilgileriyle kart oluşturun.',ready)+
  (detailed?entry('data-manual-add="product"','Detaylı · Yeni Ürün Aç','Ürün bilgilerini ve görselleri ekleyin.',ready):
   entry('data-manual-add="legacy"','Detaylı · Stok Kartı Ekle','Stok ve ürün ayrıntılarını girin.',ready))+'</div></details>':'';
 const products=entry('data-stock-cards-section="cards"','Stok Kartları','Ürünleri, stokları ve fiyatları inceleyin.')+
  (model.admin?entry('data-supplier-xml-preview','Tedarikçi XML önizlemesi','Tedarikçi listesindeki ürünleri inceleyin.'):'')+addProduct;
 const markets=((model.admin||model.storeOverview)&&grants.viewMarketplaceStocks?
  entry('data-marketplace-status','Pazaryeri Analizi','İlanları, fiyatları ve adetleri karşılaştırın.',!model.busy):'')+
  (detailed?entry('data-stock-listing-create','Yeni Pazaryeri İlanı','Stok kartından ilan hazırlayın.',ready)+
   entry('data-listing-sale','Pazaryerinde Ürün Aç/Kapat','İlanların satış durumunu yönetin.',ready):'');
 const catalogue=entry('data-stock-cards-section="categories"','Kategori Yönetimi',model.admin?'Kategorileri oluşturun, düzenleyin ve kanal şablonlarını yönetin.':'Mağaza ve ürün gruplarını inceleyin.');
 const operations=entry('data-stock-cards-section="settings"','Stok Ayarları','Stok modelini ve aktarımı inceleyin.')+
  (grants.viewMovements?entry('data-stock-history-all','Stok hareketleri','Satışları ve stok değişikliklerini izleyin.'):'')+
  (model.admin&&model.data?.countListEnabled?entry('data-count-list','Sayım Listesi','Ürünlerin sayım adetlerini inceleyin.'):'');
 return `<nav class="stock-cards-tabbar stock-menu" aria-label="Stok kartları bölümleri">${group('inventory','Ürün yönetimi',products)}${group('store','Pazaryerleri',markets)}${group('overview','Kategoriler',catalogue)}${group('analytics','Stok ve aktarım',operations,model.admin&&!model.storeOperator)}</nav>`;
}

export function stockCardsView(model){
 if(model.section==='menu')return stockMenu(model);
 let content;
 if(model.section==='cards')content=(model.stockCategory?`<div class="stock-cards-sections"><strong>${esc(model.stockCategoryLabel)}</strong><button type="button" class="btn secondary" data-stock-category-clear>Kategori filtresini kaldır</button></div>`:'')+inventoryView(model,{actionMenu:true,showManualAdd:false,showHistory:false});
 else if(model.section==='categories')content=model.categoryError?contentError(model.categoryError):model.categoryOptions?managedCategories(model.managedCategories||[],model)+categories(model.categoryOptions):loadingState('Kategoriler yükleniyor…');
 else if(!model.data)content=model.error?contentError(model.error):loadingState('Stok kayıtları yükleniyor…');
 else content=settings(model.data,model);
 return (model.section==='categories'?'<div class="stock-output" data-stock-cards-output></div>':'')+content;
}

function managedCategories(items,{admin,storeOperator,desktopCategories,categorySearch=''}){
 const children=new Map();
 if(desktopCategories)for(const item of items)children.set(item.parentId,(children.get(item.parentId)||0)+1);
 const query=categorySearch.trim().toLocaleLowerCase('tr');
 const rows=items.map(item=>`<tr data-category-path="${esc(item.path)}"${desktopCategories&&!item.path.toLocaleLowerCase('tr').includes(query)?' hidden':''}><th scope="row" title="${esc(item.path)}">${esc(item.path)}</th>
  ${desktopCategories?`<td>${esc(item.name)}</td><td>${count(children.get(item.id)||0)}</td>`:''}
  <td>${count(item.count)}</td><td>${item.active?'Aktif':'Pasif'}</td>
  <td><div class="stock-cards-sections"><button type="button" class="btn secondary" data-stock-category-filter="${esc(item.id)}">Ürünleri göster</button>${admin?`<button type="button" class="btn secondary" data-stock-category-edit="${esc(item.id)}">Düzenle</button>${storeOperator?'':'<button type="button" class="btn secondary" data-stock-channel-template="'+esc(item.id)+'">Kanal şablonları</button>'}` : ''}</div></td></tr>`).join('');
 return `<section class="panel stock-cards-panel" aria-labelledby="managed-category-heading">
  <div class="stock-cards-sections"><h2 id="managed-category-heading">Mağaza kategorileri</h2>
   ${admin?'<button type="button" class="btn secondary" data-stock-category-edit="">Kategori oluştur</button>':''}</div>
  ${desktopCategories?`<label>Kategori ara<input type="search" data-category-search value="${esc(categorySearch)}"></label>`:''}
  <div class="inventory-table-wrap" tabindex="0" aria-label="Mağaza kategorileri tablosu"><table class="inventory-table">
   <thead><tr><th scope="col">Kategori yolu</th>${desktopCategories?'<th scope="col">Kategori adı</th><th scope="col">Alt kategori sayısı</th>':''}<th scope="col">Ürün sayısı</th><th scope="col">Durum</th><th scope="col">İşlemler</th></tr></thead>
   <tbody>${rows||`<tr><td colspan="${desktopCategories?6:4}">Henüz mağaza kategorisi oluşturulmadı.</td></tr>`}</tbody>
  </table></div>
 </section>`;
}

function categories(options){
 const groups=new Map();
 for(const category of options){
  const group=groupByCategory.get(category.value)||'Diğer';
  if(!groups.has(group))groups.set(group,[]);
  groups.get(group).push(category);
 }
 const rows=[...groups].map(([group,categories])=>`<tbody>
  <tr class="stock-cards-category-group"><th scope="rowgroup" colspan="3">${esc(group)}</th></tr>
  ${categories.map(category=>`<tr><th scope="row">${esc(category.label)}</th><td>${count(category.count)}</td><td><button type="button" class="btn secondary" data-stock-cards-category="${esc(category.value)}" aria-label="${esc(category.label)} ürünlerini göster">Ürünleri göster</button></td></tr>`).join('')}
 </tbody>`).join('');
 return `<section class="panel stock-cards-panel" aria-labelledby="stock-card-category-heading">
  <h2 id="stock-card-category-heading">Otomatik ürün grupları</h2>
  <div class="inventory-table-wrap" tabindex="0" aria-label="Ürün kategorileri tablosu"><table class="inventory-table">
   <thead><tr><th scope="col">Kategori</th><th scope="col">Ürün sayısı</th><th scope="col">İşlem</th></tr></thead>
   ${rows||'<tbody><tr><td colspan="3">Henüz kategorilendirilen ürün bulunmuyor.</td></tr></tbody>'}
  </table></div>
 </section>`;
}

function settings(data,workspace){
 const model=data.parasut?{label:'Paraşüt · '+(data.parasut.warehouse||'ANA DEPO'),description:'Stok miktarı Paraşüt Ana Depo’dan alınır. Rezerve edilen adetler satışa açık stoktan ayrılır.'}:data.settings?.marketplaceStockReadOnly
  ?{label:'Pazaryeri kaynaklı ortak stok',description:inventoryModel(data.settings.mode,data.settings).explanation}
  :inventoryModelDefinition(data.settings?.mode);
 const state=enabled=>`<span class="stock-setting-state${enabled?' is-enabled':''}">${enabled?'Etkin':'Kapalı'}</span>`;
 return `<section class="panel stock-cards-panel stock-settings-panel" aria-labelledby="stock-card-settings-heading">
  <div class="stock-settings-head"><h2 id="stock-card-settings-heading">${icon('store')}Mağazanın stok ayarları</h2><div class="stock-output" data-stock-cards-output></div></div>
  <div class="inventory-table-wrap" tabindex="0" aria-label="Mağazanın stok ayarları tablosu"><table class="inventory-table stock-model-table"><tbody>
   <tr><th scope="row">Stok modeli</th><td><strong>${esc(model.label)}</strong><p>${esc(model.description)}</p></td></tr>
   <tr><th scope="row">${data.parasut?'Paraşüt okuması':'Stok aktarımı'}</th><td>${state(data.sync?.enabled)}</td></tr>
   <tr><th scope="row">Pazaryeri stok ve fiyat yönetimi</th><td>${state(data.marketplaceManagement)}</td></tr>
  </tbody></table></div>
  ${!data.parasut&&workspace.desktopCategories&&workspace.admin&&!workspace.storeOperator?warehouseReference(workspace):''}
 </section>`;
}

function warehouseReference(workspace){
 const reference=workspace.warehouseReference;
 if(workspace.warehouseError)return contentError(workspace.warehouseError);
 if(reference===undefined)return loadingState('Depo bilgileri okunuyor…',{compact:true});
 if(!reference)return '';
 const state=flag=>`<span class="stock-setting-state${flag?' is-enabled':''}">${flag?'Açık':'Kapalı'}</span>`;
 return `<div class="warehouse-heading">
  <h3>Depo/Şube · Entegra</h3><span>Son doğrulama · ${esc(reference.date)}</span>
  </div>
  <div class="warehouse-depots">${reference.depots.map(d=>`<span><strong>${esc(d.name)}</strong> · ${d.active?'Aktif':'Pasif'} (ID ${esc(d.id)})</span>`).join('')}</div>
  <div class="inventory-table-wrap" tabindex="0" aria-label="Entegra depo kuralları"><table class="inventory-table warehouse-rules"><thead><tr>
  <th scope="col">Pazaryeri</th><th scope="col">Ürün deposu</th><th scope="col">Sipariş deposu</th><th scope="col">Kritik stok kullan</th><th scope="col">Kritik stok</th><th scope="col">Sanal stok kullan</th>
  </tr></thead><tbody>${reference.rules.map(row=>`<tr><th scope="row"><span class="warehouse-channel">${marketplaceBrand(row.channel)?marketplaceLogo(row.channel,''):''}${esc(row.channel)}</span></th><td>${esc(row.productDepot)}</td><td>${esc(row.orderDepot)}</td><td>${state(row.criticalEnabled)}</td><td>${esc(row.threshold)}</td><td>${state(row.virtualEnabled)}</td></tr>`).join('')}</tbody></table></div>`;
}
