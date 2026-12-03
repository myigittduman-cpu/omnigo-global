import {contentError,loadingState} from './content-state.js';
import {inventoryModelDefinition} from './inventory-model-definitions.js';
import {inventoryView} from './inventory-view.js';
import {esc} from './ui.js';

const sections=[['cards','Ürün Kartları'],['categories','Kategoriler'],['settings','Stok Ayarları']];
const count=value=>Number(value).toLocaleString('tr-TR');
const categoryGroups={
 'Beyaz Eşya':['washer_dryer','dryers','washing_machines','dishwashers','refrigerators','freezers'],
 'Ankastre ve Pişirme':['built_in_sets','microwaves','ovens','hobs','hoods'],
 'Ev ve Yaşam':['water_purifiers','water_dispensers','vacuum_cleaners','small_appliances'],
 'Elektronik ve İklimlendirme':['televisions','air_conditioners']
};
const groupByCategory=new Map(Object.entries(categoryGroups).flatMap(([group,keys])=>keys.map(key=>[key,group])));

export function stockCardsView(model){
 const navigation=sections.map(([key,label])=>`<button type="button" class="btn ${model.section===key?'primary':'secondary'}" data-stock-cards-section="${key}" aria-pressed="${model.section===key}">${label}</button>`).join('');
 let content;
 if(model.section==='cards')content=inventoryView(model);
 else if(model.section==='categories')content=model.categoryError?contentError(model.categoryError):model.categoryOptions?categories(model.categoryOptions):loadingState('Kategoriler yükleniyor…');
 else if(!model.data)content=model.error?contentError(model.error):loadingState('Stok kayıtları yükleniyor…');
 else content=settings(model.data);
 return `<nav class="stock-cards-sections" aria-label="Stok kartları bölümleri">${navigation}</nav>${content}`;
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
  <h2 id="stock-card-category-heading">Ürün kategorileri</h2>
  <div class="inventory-table-wrap" tabindex="0" aria-label="Ürün kategorileri tablosu"><table class="inventory-table">
   <thead><tr><th scope="col">Kategori</th><th scope="col">Ürün sayısı</th><th scope="col">İşlem</th></tr></thead>
   ${rows||'<tbody><tr><td colspan="3">Henüz kategorilendirilen ürün bulunmuyor.</td></tr></tbody>'}
  </table></div>
 </section>`;
}

function settings(data){
 const model=inventoryModelDefinition(data.settings?.mode);
 return `<section class="panel stock-cards-panel" aria-labelledby="stock-card-settings-heading">
  <h2 id="stock-card-settings-heading">Mağazanın stok ayarları</h2>
  <div class="inventory-table-wrap" tabindex="0" aria-label="Mağazanın stok ayarları tablosu"><table class="inventory-table"><tbody>
   <tr><th scope="row">Stok modeli</th><td><strong>${esc(model.label)}</strong><br>${esc(model.description)}</td></tr>
   <tr><th scope="row">Stok aktarımı</th><td>${data.sync?.enabled?'Etkin':'Kapalı'}</td></tr>
   <tr><th scope="row">Pazaryeri stok ve fiyat yönetimi</th><td>${data.marketplaceManagement?'Etkin':'Kapalı'}</td></tr>
  </tbody></table></div>
 </section>`;
}
