import {esc,icon,money,platform} from './ui.js';
import {loadingState} from './content-state.js';
import {inventoryModelDefinition} from './inventory-model-definitions.js';
import {inventorySalesDetails} from './inventory-sales-details.js';

const count=value=>Number.isSafeInteger(value)?value.toLocaleString('tr-TR'):'—';
const date=value=>value?new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}):'Henüz doğrulanmadı';
export const productWorkspaceTabs={prices:'Fiyat / Stok',information:'Ürün Bilgileri',history:'Hareketler',transfers:'Aktarım Sonuçları'};
export function productWorkspaceShell(item){
 return `<header class="product-workspace-identity"><div class="product-workspace-image">${item.imageUrl?`<img src="${esc(item.imageUrl)}" alt="${esc(item.title)}">`:icon('inventory')}</div><div><h3>${esc(item.title||'Ürün')}</h3><p>Stok kodu: <strong>${esc(item.sku||'—')}</strong></p></div></header>
 <nav class="product-workspace-tabs" role="tablist" aria-label="Ürün kartı bölümleri">${Object.entries(productWorkspaceTabs).map(([key,label])=>`<button type="button" class="btn" role="tab" id="product-tab-${key}" data-product-tab="${key}" aria-controls="product-panel-${key}" aria-selected="${key==='prices'}" tabindex="${key==='prices'?0:-1}" ${key==='prices'?'':'disabled'}>${label}</button>`).join('')}</nav>
 <div class="product-workspace-panels">${Object.keys(productWorkspaceTabs).map(key=>`<section id="product-panel-${key}" data-product-panel="${key}" role="tabpanel" aria-labelledby="product-tab-${key}" ${key==='prices'?'':'hidden'}>${loadingState('Ürün bilgileri yükleniyor…')}</section>`).join('')}</div>`;
}
export function productInformation(data){
 const {item,settings,capabilities:caps}=data;
 const facts=[['Ürün adı',item.title],['Stok kodu',item.sku],['Barkod',item.barcode],
  ...(item.brand?[['Marka',item.brand]]:[]),...(item.model?[['Model',item.model]]:[]),
  ['Stok modeli',inventoryModelDefinition(settings.mode).label],['Kayıt türü',item.manual?'Manuel ürün':'Pazaryerinden aktarılan ürün'],['Son güncelleme',date(item.updated)]];
 return `${item.removed?'<p class="form-help">Bu ürün tablodan kaldırılmış. Geçmiş bilgiler görüntülenir.</p>':''}<div class="product-information-table"><table class="corporate-table"><tbody>${facts.map(([label,value])=>`<tr><th scope="row">${label}</th><td>${esc(value||'—')}</td></tr>`).join('')}</tbody></table></div>
 ${caps.viewSales?`<section class="product-workspace-sales"><h4>Satış özeti</h4>${inventorySalesDetails(item)}</section>`:''}`;
}
export function productPriceSummary(data){
 const {item,settings,capabilities:caps}=data,shared=settings.mode==='horoz',manual=settings.mode!=='marketplace';
 const quantity=shared?item.quantity:manual?item.storeQuantity:item.totalQuantity;
 const editable=caps.editStock&&manual&&!item.removed&&!item.pending;
 return `<dl class="product-workspace-facts"><div><dt>${shared?'Ortak stok':manual?'Mağaza stoğu':'Toplam stok'}</dt><dd ${editable?'data-product-stock':''}>${count(quantity)} adet</dd></div>
 ${caps.viewPurchasePrice?`<div><dt>Ortak alış fiyatı</dt><dd ${caps.editPurchasePrice&&!item.removed?'data-product-purchase':'data-product-cost'}>${(item.purchaseGrossCents??item.purchasePriceCents)==null?'—':money(item.purchaseGrossCents??item.purchasePriceCents)}</dd></div>`:''}
 ${settings.mode==='both'?`<div><dt>Toplam stok</dt><dd data-product-total>${count(item.totalQuantity)} adet</dd></div>`:''}</dl>`;
}
export function productReadOnlyPrices(data){
 const {item,capabilities:caps}=data,stocks=item.marketplaceStocks||[];
 return `${productPriceSummary(data)}
 ${caps.viewMarketplaceStocks?`<div class="product-workspace-table" tabindex="0" aria-label="Ürünün pazaryeri fiyat ve stokları"><table class="corporate-table product-price-table" data-price-columns="${caps.viewSales?6:4}"><thead><tr><th>Pazaryeri</th><th>Stok kodu</th>${caps.viewSales?'<th>Satış fiyatı</th><th>Ürün bazlı fiyat</th>':''}<th>Stok</th><th>Durum / Son kontrol</th></tr></thead><tbody>${stocks.map(stock=>`<tr><th scope="row">${platform(stock.provider)}</th><td>${esc(stock.sku||'—')}</td>${caps.viewSales?`<td>${Number.isSafeInteger(stock.offerPriceCents)?money(stock.offerPriceCents):'—'}</td><td ${!item.removed?`data-product-local-price="${esc(stock.provider)}"`:''}>${item.localPrices?.[stock.provider]?.amountCents==null?'—':money(item.localPrices[stock.provider].amountCents)}</td>`:''}<td>${count(stock.quantity)}</td><td>${stock.saleActive===true?'Satışa açık':stock.saleActive===false?'Satışa kapalı':'Doğrulama bekliyor'}<small>${stock.health==='current'?'Güncel':'Güncellik doğrulanamadı'} · ${esc(date(stock.observedAt))}</small></td></tr>`).join('')||`<tr><td colspan="${caps.viewSales?6:4}">Bu ürün için pazaryeri stok kaydı bulunamadı.</td></tr>`}</tbody></table></div>`:'<p class="form-help">Pazaryeri stok ayrıntılarını görüntüleme yetkiniz bulunmuyor.</p>'}
 <p class="form-help product-price-note">${item.removed?'Kaldırılan ürünlerde yeni stok veya fiyat işlemi yapılamaz.':'Bu görünüm mevcut stok modelini kullanır. Pazaryerine stok ve fiyat gönderimi için mağazanın mevcut modeli ve kullanıcı yetkileri esas alınır.'}</p>
 <p class="form-help">Ürün bazlı fiyat yalnız Omnigo içinde saklanır; pazaryerine gönderilmez. Boş bırakarak kayıtlı ürün bazlı fiyatı kaldırabilirsiniz.</p>`;
}
