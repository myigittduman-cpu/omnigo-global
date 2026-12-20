import {contentError,loadingState} from './content-state.js';
import {inventoryModelDefinition} from './inventory-model-definitions.js';
import {inventoryModel} from './inventory-model.js';
import {inventoryView} from './inventory-view.js';
import {inventoryModelCapabilities,inventoryProductWorkflow} from './inventory-capabilities.js';
import {esc} from './ui.js';

const sections=[['cards','Ürün Kartları'],['categories','Kategoriler'],['settings','Stok Ayarları']];
export const stockCategoryShortcuts=Object.freeze({
 products:'Kategoriye göre ürünler',edit:'Kategori düzenle',templates:'Kanal şablonları',
});
const count=value=>Number(value).toLocaleString('tr-TR');
const categoryGroups={
 'Beyaz Eşya':['washer_dryer','dryers','washing_machines','dishwashers','refrigerators','freezers'],
 'Ankastre ve Pişirme':['built_in_sets','microwaves','ovens','hobs','hoods'],
 'Ev ve Yaşam':['water_purifiers','water_dispensers','vacuum_cleaners','small_appliances'],
 'Elektronik ve İklimlendirme':['televisions','air_conditioners']
};
const groupByCategory=new Map(Object.entries(categoryGroups).flatMap(([group,keys])=>keys.map(key=>[key,group])));

export function stockCardsView(model){
 const stockSettings=model.data?.settings??model.layout?.settings;
 const detailed=inventoryProductWorkflow(model);
 const canAdd=model.admin&&stockSettings&&(detailed||inventoryModel(stockSettings.mode,stockSettings).store);
 const enabled=!model.busy&&(detailed||model.data)?'':'disabled';
 const addButton=(kind,label)=>'<button type="button" class="btn secondary" data-manual-add="'+kind+'" '+enabled+'>'+label+'</button>';
 const add=canAdd?addButton('card','Stok Kartı Ekle')+addButton(detailed?'product':'legacy',detailed?'Yeni Ürün Aç':'Ayrıntılı Stok Kartı Ekle'):'';
 const sale=detailed?'<button type="button" class="btn secondary" data-listing-sale '+enabled+'>Pazaryerinde Ürün Aç/Kapat</button>':'';
 const listing=detailed?'<button type="button" class="btn secondary" data-stock-listing-create '+enabled+'>Yeni Pazaryeri İlanı</button>':'';
 const navigation=sections.map(([key,label])=>`<button type="button" class="btn ${model.section===key?'primary':'secondary'}" data-stock-cards-section="${key}" aria-pressed="${model.section===key}">${label}</button>`+(key==='cards'?add+listing+sale:'')).join('');
 const categoryActions=model.admin
  ? '<button type="button" class="btn secondary" data-stock-category-edit="">Kategori oluştur</button>'
   +Object.entries(stockCategoryShortcuts).map(([key,label])=>`<button type="button" class="btn secondary" data-stock-category-shortcut="${key}" ${model.busy?'disabled':''}>${label}</button>`).join('')
   +'<button type="button" class="btn secondary" data-supplier-xml-preview>Tedarikçi XML önizlemesi</button>'
  : '';
 const capabilities=inventoryModelCapabilities(model);
 const comparison=model.admin&&capabilities.viewMarketplaceStocks
  ? '<button type="button" class="btn secondary" data-marketplace-status '+(model.busy?'disabled':'')+'>Pazaryeri Durumları</button>':'';
 const movementAction=capabilities.viewMovements
  ? '<button type="button" class="btn secondary" data-stock-history-all>Stok hareketleri</button>' : '';
 let content;
 if(model.section==='cards')content=(model.stockCategory?`<div class="stock-cards-sections"><strong>${esc(model.stockCategoryLabel)}</strong><button type="button" class="btn secondary" data-stock-category-clear>Kategori filtresini kaldır</button></div>`:'')+inventoryView(model,{actionMenu:true,showManualAdd:false,showHistory:false});
 else if(model.section==='categories')content=model.categoryError?contentError(model.categoryError):model.categoryOptions?managedCategories(model.managedCategories||[],model)+categories(model.categoryOptions):loadingState('Kategoriler yükleniyor…');
 else if(!model.data)content=model.error?contentError(model.error):loadingState('Stok kayıtları yükleniyor…');
 else content=settings(model.data,model);
 return `<div class="stock-cards-sections stock-cards-tabbar workspace-control-panel" ${detailed?'data-listing-sale-enabled':''}><nav aria-label="Stok kartları bölümleri">${navigation}</nav><div class="stock-cards-shortcuts" role="group" aria-label="Stok kartları hızlı işlemleri">${categoryActions}${movementAction}${comparison}</div>${model.section==='cards'?'':'<div data-stock-cards-output></div>'}</div>${content}`;
}

function managedCategories(items,{desktopCategories,categorySearch=''}){
 const children=new Map();
 if(desktopCategories)for(const item of items)children.set(item.parentId,(children.get(item.parentId)||0)+1);
 const query=categorySearch.trim().toLocaleLowerCase('tr');
 const rows=items.map(item=>`<tr data-category-path="${esc(item.path)}"${desktopCategories&&!item.path.toLocaleLowerCase('tr').includes(query)?' hidden':''}><th scope="row" title="${esc(item.path)}">${esc(item.path)}</th>
  ${desktopCategories?`<td>${esc(item.name)}</td><td>${count(children.get(item.id)||0)}</td>`:''}
  <td>${count(item.count)}</td><td>${item.active?'Aktif':'Pasif'}</td>
  <td><div class="stock-cards-sections"><button type="button" class="btn secondary" data-stock-category-filter="${esc(item.id)}">Ürünleri göster</button><button type="button" class="btn secondary" data-stock-category-edit="${esc(item.id)}">Düzenle</button><button type="button" class="btn secondary" data-stock-channel-template="${esc(item.id)}">Kanal şablonları</button></div></td></tr>`).join('');
 return `<section class="panel stock-cards-panel" aria-labelledby="managed-category-heading">
  <h2 id="managed-category-heading">Mağaza kategorileri</h2>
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
 const model=data.settings?.marketplaceStockReadOnly
  ?{label:'Pazaryeri kaynaklı ortak stok',description:inventoryModel(data.settings.mode,data.settings).explanation}
  :inventoryModelDefinition(data.settings?.mode);
 return `<section class="panel stock-cards-panel" aria-labelledby="stock-card-settings-heading">
  <h2 id="stock-card-settings-heading">Mağazanın stok ayarları</h2>
  <div class="inventory-table-wrap" tabindex="0" aria-label="Mağazanın stok ayarları tablosu"><table class="inventory-table"><tbody>
   <tr><th scope="row">Stok modeli</th><td><strong>${esc(model.label)}</strong><br>${esc(model.description)}</td></tr>
   <tr><th scope="row">Stok aktarımı</th><td>${data.sync?.enabled?'Etkin':'Kapalı'}</td></tr>
   <tr><th scope="row">Pazaryeri stok ve fiyat yönetimi</th><td>${data.marketplaceManagement?'Etkin':'Kapalı'}</td></tr>
  </tbody></table></div>
  ${workspace.desktopCategories&&workspace.admin?warehouseReference(workspace):''}
 </section>`;
}

function warehouseReference(workspace){
 const reference=workspace.warehouseReference;
 if(workspace.warehouseError)return contentError(workspace.warehouseError);
 if(reference===undefined)return loadingState('Depo bilgileri okunuyor…',{compact:true});
 if(!reference)return '';
 const state=flag=>flag?'Açık':'Kapalı';
 return `<h3>Depo/Şube · Entegra</h3><p>Son doğrulama · ${esc(reference.date)}</p>
  <p>${reference.depots.map(d=>esc(d.name)+' · '+(d.active?'Aktif':'Pasif')+' (ID '+esc(d.id)+')').join(', ')}</p>
  <div class="inventory-table-wrap" tabindex="0" aria-label="Entegra depo kuralları"><table class="inventory-table"><thead><tr>
  <th>Pazaryeri</th><th>Ürün deposu</th><th>Sipariş deposu</th><th>Kritik stok kullan</th><th>Kritik stok</th><th>Sanal stok kullan</th>
  </tr></thead><tbody>${reference.rules.map(row=>`<tr><th scope="row">${esc(row.channel)}</th><td>${esc(row.productDepot)}</td><td>${esc(row.orderDepot)}</td><td>${state(row.criticalEnabled)}</td><td>${esc(row.threshold)}</td><td>${state(row.virtualEnabled)}</td></tr>`).join('')}</tbody></table></div>`;
}
