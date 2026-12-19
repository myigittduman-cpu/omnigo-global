import {transferBadge} from './transfer-status.js';
import {esc,icon,money,platform} from './ui.js';
import {manualProductDetails} from './inventory-manual-view.js';
import {loadingState} from './content-state.js';
import {inventoryModelDefinition} from './inventory-model-definitions.js';
import {inventorySalesDetails} from './inventory-sales-details.js';
import {marketplaceStockQuantity,marketplaceStockSaleLabel} from './inventory-stock-details.js';

const count=value=>Number.isSafeInteger(value)?value.toLocaleString('tr-TR'):'—';
const date=value=>value?new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}):'Henüz doğrulanmadı';
export const productWorkspaceTabs={prices:'Fiyat / Stok',information:'Ürün Bilgileri',history:'Hareketler',transfers:'Aktarım Durumu'};
export const stockCardWorkspaceTabs={information:'Genel',category:'Kategori',media:'Görseller ve Açıklamalar',prices:'Fiyat / Stok',listings:'Pazaryeri İlanları',configuration:'Varyantlar ve Yeni İlan',channelPreview:'Kanal Önizlemesi',erp:'ERP / Paraşüt',history:'Hareketler',transfers:'Aktarım Durumu'};
export function productWorkspaceShell(item,{tabs=productWorkspaceTabs,initialTab='prices'}={}){
 return `<header class="product-workspace-identity"><div class="product-workspace-image">${item.imageUrl?`<img src="${esc(item.imageUrl)}" alt="${esc(item.title)}">`:icon('inventory')}</div><div><h3>${esc(item.title||'Ürün')}</h3><p>Stok kodu: <strong>${esc(item.sku||'—')}</strong></p></div></header>
 <nav class="product-workspace-tabs" role="tablist" aria-label="Ürün kartı bölümleri">${Object.entries(tabs).map(([key,label])=>`<button type="button" class="btn" role="tab" id="product-tab-${key}" data-product-tab="${key}" aria-controls="product-panel-${key}" aria-selected="${key===initialTab}" tabindex="${key===initialTab?0:-1}" ${key===initialTab?'':'disabled'}>${label}${key==='transfers'?transferBadge:''}</button>`).join('')}</nav>
 <div class="product-workspace-panels">${Object.keys(tabs).map(key=>`<section id="product-panel-${key}" data-product-panel="${key}" role="tabpanel" aria-labelledby="product-tab-${key}" ${key===initialTab?'':'hidden'}>${loadingState('Ürün bilgileri yükleniyor…')}</section>`).join('')}</div>`;
}
function listingContent(content){
 if(!content)return '';
 const {title,description,brand,model,category,categoryId,attributes,images=[]}=content;
 const facts=[['Marka',brand],['Model',model],['Kategori',category||categoryId],...Object.entries(attributes||{})].filter(([,value])=>value);
 const links=images.filter(url=>typeof url==='string'&&url.startsWith('https://'));
 if(!title&&!description&&!facts.length&&!links.length)return '';
 return `<details class="marketplace-listing-content"><summary>İlan bilgileri</summary>${title?`<strong>${esc(title)}</strong>`:''}${description?`<p>${esc(description)}</p>`:''}${facts.length?`<dl>${facts.map(([label,value])=>`<dt>${esc(label)}</dt><dd>${esc(value)}</dd>`).join('')}</dl>`:''}${links.length?`<ul>${links.map((url,index)=>`<li><a href="${esc(url)}" target="_blank" rel="noopener noreferrer">Görsel ${index+1}</a></li>`).join('')}</ul>`:''}</details>`;
}
export function stockCardListings(stocks,relatedStocks=[],selectedProvider='',includeHistorical=false){
 const listings=[...stocks.filter(stock=>includeHistorical||stock.catalogPresent!==false),...relatedStocks.map(stock=>({...stock,differentSku:true}))];
 const providers=[...new Set(listings.map(stock=>stock.provider))].sort((a,b)=>a.localeCompare(b,'tr'));
 const provider=providers.includes(selectedProvider)?selectedProvider:'';
 return `${providers.length?`<div class="inventory-toolbar"><label class="inventory-filter">Pazaryeri<select data-card-listings-provider><option value="">Tüm pazaryerleri</option>${providers.map(name=>`<option value="${esc(name)}" ${name===provider?'selected':''}>${esc(name)}</option>`).join('')}</select></label></div>`:''}<div class="product-workspace-table" tabindex="0" aria-label="Pazaryeri ilanları tablosu"><table class="corporate-table">
  <thead><tr><th scope="col">Pazaryeri</th><th scope="col">İlan stok kodu</th><th scope="col">Stok</th><th scope="col">Satış durumu</th><th scope="col">Son kontrol</th></tr></thead>
  <tbody>${listings.map(stock=>`<tr data-card-listing-provider="${esc(stock.provider)}" ${provider&&stock.provider!==provider?'hidden':''}><th scope="row" ${stock.saleActive===false?'class="listing-sale-closed"':''}>${platform(stock.provider)}</th><td>${esc(stock.sku||'—')}${stock.differentSku?'<small>Aynı barkod · Farklı ilan kodu</small>':''}${listingContent(stock.content)}</td><td>${marketplaceStockQuantity(stock)}</td><td>${marketplaceStockSaleLabel(stock)}</td><td>${esc(date(stock.observedAt))}</td></tr>`).join('')||'<tr><td colspan="5">Bu ürüne bağlı pazaryeri ilanı bulunmuyor.</td></tr>'}</tbody>
 </table></div>`;
}
export function productInformation(data){
 const {item,settings,capabilities:caps}=data;
 const facts=[['Ürün adı',item.title],['Stok kodu',item.sku],['Barkod',item.barcode],
  ...Object.entries(manualProductDetails).filter(([key])=>item.manualDetails?.[key]).map(([key,label])=>[label,item.manualDetails[key]]),
  ...(item.brand?[['Marka',item.brand]]:[]),...(item.model?[['Model',item.model]]:[]),
  ['Stok modeli',settings.marketplaceStockReadOnly?'Pazaryeri kaynaklı ortak stok':inventoryModelDefinition(settings.mode).label],['Kayıt türü',item.manual?'Manuel ürün':'Pazaryerinden aktarılan ürün'],['Son güncelleme',date(item.updated)]];
 return `${item.removed?'<p class="form-help">Bu ürün tablodan kaldırılmış. Geçmiş bilgiler görüntülenir.</p>':''}<div class="product-information-table"><table class="corporate-table"><tbody>${facts.map(([label,value])=>`<tr><th scope="row">${label}</th><td>${esc(value||'—')}</td></tr>`).join('')}</tbody></table></div>
 ${caps.viewSales?`<section class="product-workspace-sales"><h4>Satış özeti</h4>${inventorySalesDetails(item)}</section>`:''}`;
}
export function productPriceSummary(data){
 const {item,settings,capabilities:caps,sharedSale=false}=data,shared=settings.mode==='horoz',manual=settings.mode!=='marketplace';
 const quantity=shared?item.quantity:manual?item.storeQuantity:item.totalQuantity;
 const editable=caps.editStock&&manual&&!item.removed&&!item.pending;
 return `<dl class="product-workspace-facts"><div><dt>${shared?'Ortak stok':manual?'Mağaza stoğu':'Toplam stok'}</dt><dd ${editable?'data-product-stock':''}>${item.marketplaceStockSynchronizing?count(quantity)+' adet · Eşitleniyor':item.marketplaceStockDifferent&&settings.marketplaceStockReadOnly?'Pazaryeri adetleri farklı':count(quantity)+' adet'}</dd></div>
 ${caps.viewPurchasePrice?`<div><dt>Ortak alış fiyatı</dt><dd ${caps.editPurchasePrice&&!item.removed?'data-product-purchase':'data-product-cost'}>${(item.purchaseGrossCents??item.purchasePriceCents)==null?'—':money(item.purchaseGrossCents??item.purchasePriceCents)}</dd></div>`:''}
 ${sharedSale?'<div><dt>Ortak satış fiyatı</dt><dd data-product-shared-sale></dd></div>':''}
 ${settings.mode==='both'?`<div><dt>Toplam stok</dt><dd data-product-total>${count(item.totalQuantity)} adet</dd></div>`:''}</dl>`;
}
export function productReadOnlyPrices(data){
 const {item,capabilities:caps}=data,stocks=item.marketplaceStocks||[];
 return `${productPriceSummary(data)}
 ${caps.viewMarketplaceStocks?`<div class="product-workspace-table" tabindex="0" aria-label="Ürünün pazaryeri fiyat ve stokları"><table class="corporate-table product-price-table" data-price-columns="${caps.viewSales?6:4}"><thead><tr><th>Pazaryeri</th><th>Stok kodu</th>${caps.viewSales?'<th>Satış fiyatı</th><th>Ürün bazlı fiyat</th>':''}<th>Stok</th><th>Durum / Son kontrol</th></tr></thead><tbody>${stocks.map(stock=>`<tr><th scope="row">${platform(stock.provider)}</th><td>${esc(stock.sku||'—')}</td>${caps.viewSales?`<td>${Number.isSafeInteger(stock.offerPriceCents)?money(stock.offerPriceCents):'—'}</td><td >Gönderim kapalı</td>`:''}<td>${marketplaceStockQuantity(stock)}</td><td>${marketplaceStockSaleLabel(stock)}<small>${stock.health==='current'?'Güncel':'Güncellik doğrulanamadı'} · ${esc(date(stock.observedAt))}</small></td></tr>`).join('')||`<tr><td colspan="${caps.viewSales?6:4}">Bu ürün için pazaryeri stok kaydı bulunamadı.</td></tr>`}</tbody></table></div>`:'<p class="form-help">Pazaryeri stok ayrıntılarını görüntüleme yetkiniz bulunmuyor.</p>'}
 <p class="form-help product-price-note">${item.removed?'Kaldırılan ürünlerde yeni stok veya fiyat işlemi yapılamaz.':'Bu görünüm mevcut stok modelini kullanır. Pazaryerine stok ve fiyat gönderimi için mağazanın mevcut modeli ve kullanıcı yetkileri esas alınır.'}</p>
 <p class="form-help">Pazaryerine satış fiyatı ve stok göndermek için mağazanın pazaryeri yönetimi açık olmalıdır. Alış maliyeti pazaryerine gönderilmez.</p>`;
}
