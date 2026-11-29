import {esc,icon,money,platform} from './ui.js';
import {loadingState} from './content-state.js';
import {inventoryModelDefinition} from './inventory-model-definitions.js';
import {inventorySalesDetails} from './inventory-sales-details.js';

const count=value=>Number.isSafeInteger(value)?value.toLocaleString('tr-TR'):'—';
const date=value=>value?new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}):'Henüz doğrulanmadı';
export const productWorkspaceTabs={information:'Ürün Bilgileri',prices:'Fiyat / Stok',history:'Hareketler',transfers:'Aktarım Sonuçları'};
export function productWorkspaceShell(item){
 return `<header class="product-workspace-identity"><div class="product-workspace-image">${item.imageUrl?`<img src="${esc(item.imageUrl)}" alt="${esc(item.title)}">`:icon('inventory')}</div><div><h3>${esc(item.title||'Ürün')}</h3><p>Stok kodu: <strong>${esc(item.sku||'—')}</strong></p></div></header>
 <nav class="product-workspace-tabs" role="tablist" aria-label="Ürün kartı bölümleri">${Object.entries(productWorkspaceTabs).map(([key,label])=>`<button type="button" class="btn" role="tab" id="product-tab-${key}" data-product-tab="${key}" aria-controls="product-panel-${key}" aria-selected="${key==='information'}" tabindex="${key==='information'?0:-1}" ${key==='information'?'':'disabled'}>${label}</button>`).join('')}</nav>
 <div class="product-workspace-panels">${Object.keys(productWorkspaceTabs).map(key=>`<section id="product-panel-${key}" data-product-panel="${key}" role="tabpanel" aria-labelledby="product-tab-${key}" ${key==='information'?'':'hidden'}>${loadingState('Ürün bilgileri yükleniyor…')}</section>`).join('')}</div>`;
}
export function productInformation(data){
 const {item,settings,capabilities:caps}=data;
 const facts=[['Ürün adı',item.title],['Stok kodu',item.sku],['Barkod',item.barcode],
  ...(item.brand?[['Marka',item.brand]]:[]),...(item.model?[['Model',item.model]]:[]),
  ['Stok modeli',inventoryModelDefinition(settings.mode).label],['Kayıt türü',item.manual?'Manuel ürün':'Pazaryerinden aktarılan ürün'],['Son güncelleme',date(item.updated)]];
 return `${item.removed?'<p class="form-help">Bu ürün tablodan kaldırılmış. Geçmiş bilgiler görüntülenir.</p>':''}<dl class="product-workspace-facts">${facts.map(([label,value])=>`<div><dt>${label}</dt><dd>${esc(value||'—')}</dd></div>`).join('')}</dl>
 ${caps.viewSales?`<section class="product-workspace-sales"><h4>Satış özeti</h4>${inventorySalesDetails(item)}</section>`:''}`;
}
export function productPriceSummary(data){
 const {item,settings,capabilities:caps}=data;
 return `<dl class="product-workspace-facts"><div><dt>${settings.mode==='horoz'?'Ortak stok':'Toplam stok'}</dt><dd>${count(settings.mode==='horoz'?item.quantity:item.totalQuantity)} adet</dd></div>
 ${caps.viewPurchasePrice?`<div><dt>Ortak alış fiyatı</dt><dd data-product-cost>${(item.purchaseGrossCents??item.purchasePriceCents)==null?'—':money(item.purchaseGrossCents??item.purchasePriceCents)}</dd></div>`:''}</dl>`;
}
export function productReadOnlyPrices(data){
 const {item,capabilities:caps}=data,stocks=item.marketplaceStocks||[];
 return `${productPriceSummary(data)}${caps.viewPurchasePrice&&caps.editPurchasePrice&&!item.removed?'<div class="listing-cost-controls"><button type="button" class="btn" data-product-purchase>Ortak alış fiyatını düzenle</button></div>':''}
 <p class="form-help">${item.removed?'Kaldırılan ürünlerde yeni stok veya fiyat işlemi yapılamaz.':'Bu görünüm mevcut stok modelini kullanır. Pazaryerine stok ve fiyat gönderimi için mağazanın mevcut modeli ve kullanıcı yetkileri esas alınır.'}</p>
 ${caps.viewMarketplaceStocks?`<div class="product-workspace-table" tabindex="0" aria-label="Ürünün pazaryeri fiyat ve stokları"><table class="corporate-table"><thead><tr><th>Pazaryeri</th><th>Stok kodu</th>${caps.viewSales?'<th>Satış fiyatı</th>':''}<th>Stok</th><th>Durum / Son kontrol</th></tr></thead><tbody>${stocks.map(stock=>`<tr><th scope="row">${platform(stock.provider)}</th><td>${esc(stock.sku||'—')}</td>${caps.viewSales?`<td>${Number.isSafeInteger(stock.offerPriceCents)?money(stock.offerPriceCents):'—'}</td>`:''}<td>${count(stock.quantity)}</td><td>${stock.saleActive===true?'Satışa açık':stock.saleActive===false?'Satışa kapalı':'Doğrulama bekliyor'}<small>${stock.health==='current'?'Güncel':'Güncellik doğrulanamadı'} · ${esc(date(stock.observedAt))}</small></td></tr>`).join('')||`<tr><td colspan="${caps.viewSales?5:4}">Bu ürün için pazaryeri stok kaydı bulunamadı.</td></tr>`}</tbody></table></div>`:'<p class="form-help">Pazaryeri stok ayrıntılarını görüntüleme yetkiniz bulunmuyor.</p>'}`;
}
