import {inventoryModelCapabilities} from './inventory-capabilities.js';
import {inventorySortControl} from './inventory-sorting.js';
import {inventoryPagination} from './inventory-pagination.js';
import {inventorySku} from './inventory-copy.js';
import {inventoryRowActions} from './inventory-row-actions.js';
import {esc,icon} from './ui.js';
import {marketplaceStockQuantity} from './inventory-stock-details.js';
import {inventoryProgressView} from './inventory-progress-view.js';
import {loadingState} from './content-state.js';
import {inventoryModel} from './inventory-model.js';
import {inventoryPriceCell,inventoryPriceLabel} from './inventory-price-view.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {marketplaceStockRows,productMarketplaces} from './product-marketplaces.js';

const count=value=>Number(value||0).toLocaleString('tr-TR');
const quantity=value=>value==null?'—':count(value);
export function inventoryView(model,{actionMenu=false,showManualAdd=true,showHistory=true}={}){
 if(model.data?.parasut)return parasutInventory(model);
 const capabilities=inventoryModelCapabilities(model),showPrice=capabilities.viewPurchasePrice,showActions=model.admin||['viewMovements','viewSales','viewMarketplaceStocks','recordStoreSale'].some(action=>capabilities[action]),data=model.data,items=data?.items||[],settings=data?.settings??model.layout?.settings,mode=settings?.mode||'marketplace',layout=inventoryModel(mode,settings),{store,online,horoz,showStore,showTotal}=layout;
 const provider=capabilities.viewMarketplaceStocks?model.provider:'';
 const progress=inventoryProgressView(data??(mode==='store'?{settings}:null),model.admin);
 return `<div class="inventory-progress-slot">${progress}</div><div class="inventory-toolbar"><form data-inventory-search><label>Ürün ara<input name="query" value="${esc(model.query)}" placeholder="Ürün adı, stok kodu veya barkod" autocomplete="off"></label>${categoryFilter(model)}${marketplaceFilter(model)}${inventorySortControl(model)}${filters(model)}<button type="submit" class="btn secondary" ${model.busy?'disabled':''}>Ara</button></form>${showHistory&&capabilities.viewMovements||store&&model.admin&&showManualAdd?`<div class="inventory-tools">${showHistory&&capabilities.viewMovements?'<button type="button" class="btn secondary" data-stock-history-all>Stok hareketleri</button>':''}${store&&model.admin&&showManualAdd?'<button type="button" class="btn" data-manual-add>'+(data?.newProductWorkflow?'Yeni Ürün Aç':'Stok Kartı Ekle')+'</button>':''}</div>`:''}
 <div class="inventory-total"><span class="inventory-total-count"><strong>${data?count(data.total):'—'}</strong> ürün${model.provider&&Number.isSafeInteger(data?.providerListings)?` · <strong>${count(data.providerListings)}</strong> ilan`:''}</span><small>${settings?esc(layout.summary):''}</small></div></div>
 ${model.error?`<p role="alert" class="inventory-warning">${esc(model.error)}</p>`:''}
 ${data?.issues?`<p class="inventory-warning">${count(data.issues)} siparişin ürün/adet eşleştirmesi kontrol bekliyor. Satış istatistiklerinde eksik olabilir; doğrulanan stok bilgileri ayrıca gösterilir.</p>`:''}
 ${data?.persistentError&&data?.sync?.error?`<p class="inventory-warning">${esc(data.sync.error)}</p>`:''}
 ${data?.pendingProducts?.length?`<details class="inventory-warning"><summary>Katalog eşleştirmesi bekleyen ${count(data.pendingProducts.length)} ürün</summary><p>Bu ürünler siparişlerde bulundu. Katalogla eşleştirilene kadar canlı stok doğrulanamaz. ${horoz?'Sipariş hareketleri canlı stoğa ikinci kez uygulanmaz.':'Siparişler mağaza stoğundan düşülmez.'}</p><div class="inventory-pending-list">${data.pendingProducts.map(p=>`<div><span><strong>${esc(p.title)}</strong><small>${esc(p.sku)} · ${count(p.quantity)} adet sipariş</small></span><button type="button" class="btn secondary" data-pending-product="${esc(p.key)}">Listede göster</button></div>`).join('')}</div></details>`:''}
 ${selectionBar(model,items,actionMenu)}<div class="inventory-table-wrap" tabindex="0" aria-label="Stok yönetimi ürünleri" aria-busy="${Boolean(model.loading)}"><table class="inventory-table" role="table" ${actionMenu?'data-stock-card-action-menu':' '} data-stock-columns="${layout.stockColumns}" data-stock-model="${mode}" data-export-locale="tr-TR"><thead role="rowgroup"><tr role="row">${model.admin?'<th scope="col" class="inventory-selection-cell">Seç</th>':''}<th scope="col" class="inventory-image-column">Görsel</th><th scope="col" class="inventory-product-column">Ürün / stok kodu</th>${online?'<th scope="col" class="inventory-stock-column">'+esc(provider||(horoz?'Stok':'Pazaryeri stoğu'))+'</th>':''}${showStore?'<th scope="col" class="inventory-stock-column">Mağaza stoğu</th>':''}${showTotal?'<th scope="col" class="inventory-stock-column">Toplam stok</th>':''}${showPrice?'<th scope="col" class="inventory-price-column">Alış fiyatı</th>':''}${showActions?'<th scope="col" class="inventory-actions-column">İşlemler</th>':''}</tr></thead><tbody role="rowgroup">${items.map(item=>row(item,model.admin,{...layout,capabilities,showPrice,showActions,actionMenu,provider,channelPricePreview:data?.channelPricePreview},model.selected?.has(item.key),model.busy)).join('')||`<tr role="row" class="inventory-empty-row"><td role="cell" colspan="${2+layout.stockColumns+Number(model.admin)+Number(showPrice)+Number(showActions)}">${model.loading||model.busy?loadingState('Ürünler yükleniyor…',{compact:true}):model.query||model.category?'Seçtiğiniz filtrelere uygun ürün bulunmuyor.':model.filter==='stocked'?'Stoklu ve satışa açık olduğu doğrulanmış ürün yok. Diğer kayıtlar için Tüm ürünler seçeneğini kullanın.':'Bu görünümde ürün bulunmuyor.'}</td></tr>`}</tbody></table></div>
 <div class="inventory-footer"><span class="muted">${model.loading||model.busy?'Güncelleniyor…':data?.sync?.lastSuccess?`Son kontrol: ${esc(new Date(data.sync.lastSuccess).toLocaleString('tr-TR'))}`:'İlk kontrol bekleniyor.'}</span>${inventoryPagination(model)}</div>`;
}
function row(item,admin,{store,online,horoz,showStore,showTotal,capabilities,showPrice,showActions,channelPricePreview,actionMenu,provider},selected,busy){
 const active=item.links?.filter(x=>x.state==='active')||[];
 const barcode=item.barcode?`<small class="muted inventory-barcode">Barkod: ${esc(item.barcode)}</small>`:'';
 const marketplaces=capabilities.viewMarketplaceStocks&&online?productMarketplaces(item.listedOn,item.marketplaceStocks):'';
 const canOpen=admin||online&&capabilities.viewMarketplaceStocks&&Array.isArray(item.marketplaceIdentifiers)&&item.marketplaceIdentifiers.length>0;
 const open=canOpen?`data-product-open="${esc(item.key)}"`:'';
 const title=canOpen?`<button type="button" class="inventory-product" ${open} aria-haspopup="dialog" title="${admin?'Ürün kartını aç':'Pazaryeri barkod ve stok kodlarını göster'}"><strong>${esc(item.title||'Ürün kartı')}</strong></button>`:`<strong class="inventory-product">${esc(item.title)}</strong>`;
 const tracking=item.manual?`<small class="${active.length?'inventory-live':'inventory-history-note'}">${active.length?active.length+' pazaryerinde canlı':'Canlı bağlantı yok · Manuel ürün'}</small>${(item.links||[]).filter(x=>x.reason).map(x=>`<small class="inventory-history-note">${esc(x.provider)}: ${esc(x.reason)}</small>`).join('')}`:'';
 return `<tr role="row" class="inventory-product-row${admin?' inventory-product-selectable':''}">
  ${admin?`<td role="cell" class="inventory-selection-cell"><input type="checkbox" data-stock-select="${esc(item.key)}" aria-label="${esc(item.title)} ürününü seç" ${selected?'checked':''} ${item.pending||busy?'disabled':''}></td>`:''}
  <td role="cell" class="inventory-image-cell">${productImage(item,admin)}</td>
  <td role="cell" class="inventory-product-cell" ${open}>${title}${inventorySku(item.sku)}${barcode||marketplaces?`<div class="inventory-product-identifiers">${marketplaces}${barcode}</div>`:''}${item.removed?'<small class="inventory-history-note">Tablodan silindi</small>':''}${tracking}${!item.manual&&item.eligibility?.status==='review'?'<small class="inventory-history-note">Stok geçmişi doğrulanamadı</small>':''}</td>
  ${online?`<td role="cell" class="inventory-stock-cell"><span class="inventory-mobile-label" aria-hidden="true">${esc(provider||(horoz?'Stok':'Pazaryeri stoğu'))}</span>${provider?providerStock(item,provider):sourceStock(item,horoz)}</td>`:''}
  ${showStore?`<td role="cell" class="inventory-stock-cell"><span class="inventory-mobile-label" aria-hidden="true">Mağaza stoğu</span><strong class="inventory-quantity">${quantity(item.storeQuantity)}</strong><small class="inventory-unit">adet</small>${item.storeQuantity===null?'<small>Sayım bekliyor</small>':''}${item.pending?'<small class="inventory-history-note">Kayıt sırada</small>':''}</td>`:''}
  ${showTotal?`<td role="cell" class="inventory-stock-cell inventory-total-cell"><span class="inventory-mobile-label" aria-hidden="true">Toplam stok</span><strong class="inventory-quantity ${item.critical?'is-critical':''}">${quantity(item.totalQuantity)}</strong><small class="inventory-unit">adet</small>${item.totalQuantity==null?'<small>Bilgi doğrulanmalı</small>':item.critical?'<small>Stok tükendi</small>':''}</td>`:''}
  ${showPrice?inventoryPriceCell(item,{editable:capabilities.editPurchasePrice,preview:channelPricePreview}):''}${showActions?'<td role="cell" class="inventory-actions-cell">'+inventoryRowActions(item,admin,{store,online,horoz,capabilities,actionMenu})+'</td>':''}
 </tr>`;
}
function sourceStock(item,horoz){
 if(horoz&&item.quantity==null&&item.marketplaceStockDifferent)return '<small>Pazaryeri adetleri farklı</small>';
 return `<strong class="inventory-quantity">${quantity(horoz?item.quantity:item.marketplaceQuantity)}</strong><small class="inventory-unit">adet</small>${horoz&&Number.isSafeInteger(item.marketplaceQuantity)&&Number.isSafeInteger(item.quantity)&&item.marketplaceQuantity!==item.quantity?`<small class="inventory-stock-comparison" role="note">Pazaryeri: ${quantity(item.marketplaceQuantity)} adet<br>Manuel işlem sonrası: ${quantity(item.quantity)} adet</small>`:''}`;
}

function providerStock(item,provider){
 const stocks=marketplaceStockRows(item.marketplaceStocks).filter(stock=>stock.provider===provider&&(item.removed||stock.catalogPresent!==false));
 return stocks.map(stock=>`<div>${stocks.length>1?`<small>${esc(stock.sku||'—')}</small>`:''}<strong class="inventory-quantity">${marketplaceStockQuantity(stock)}</strong><small class="inventory-unit">adet</small></div>`).join('')||'<strong class="inventory-quantity">—</strong>';
}

function filters(model){
 const options=[['stocked','Stoklu ve satışa açık'],['depleted','Stoğu bitenler'],['all','Tüm ürünler']];
 if(model.data?.settings?.mode&&model.data.settings.mode!=='store')options.push(['catalog-removed','Katalogdan çıkarılanlar']);
 if(model.data?.skuOnly)options.push(['legacy','Eşleşmemiş eski kayıtlar']);
 if(model.admin)options.push(['removed','Silinen ürünler']);
 return '<label class="inventory-filter inventory-visibility-filter">Görünüm<select name="filter" '+(model.busy?'disabled':'')+'>'+options.map(([value,label])=>'<option value="'+value+'" '+(model.filter===value?'selected':'')+'>'+label+'</option>').join('')+'</select></label>';
}

function selectionBar(model,items,stockCards){
 const output=stockCards?'<div data-stock-cards-output></div>':'';
 const purchaseImport=stockCards&&model.admin?'<button class="btn secondary" type="button" data-purchase-price-import>'+icon('reports')+'<span>Excel yükle</span></button>':'';
 if(!model.admin)return output?'<div class="inventory-selection-bar"><div class="inventory-selection-actions">'+output+'</div></div>':'';
 const eligible=items.filter(item=>!item.pending),selected=eligible.filter(item=>model.selected?.has(item.key)).length;
 return '<div class="inventory-selection-bar"><label><input type="checkbox" data-stock-select-page '+(eligible.length&&selected===eligible.length?'checked':'')+' '+(model.busy||!eligible.length?'disabled':'')+'>Bu sayfadaki ürünleri seç</label><span role="status">'+selected+' ürün seçili</span><div class="inventory-selection-actions">'+purchaseImport+output+
  '<button type="button" class="btn secondary" data-stock-bulk '+(model.busy||!selected?'disabled':'')+'>'+(model.filter==='removed'?'Seçilenleri geri al':'Ürünleri sil')+'</button></div></div>';
}

function productImage(item,admin){
 const editable=admin&&!item.removed;
 if(!item.imageUrl&&!editable)return '<div class="inventory-image">'+icon('inventory')+'<small>Görsel yok</small></div>';
 return '<button type="button" class="inventory-image" data-stock-image="'+esc(item.key)+'" aria-label="'+esc(item.title)+' görselini '+(editable?'düzenle':'görüntüle')+'">'+(item.imageUrl?'<img src="'+esc(item.imageUrl)+'" alt="'+esc(item.title)+'" loading="lazy">':icon('inventory')+'<small>Görsel ekle</small>')+'</button>';
}

function marketplaceFilter(model){
 const options=(model.data?.providers||[]).map(provider=>'<option value="'+esc(provider)+'" '+(model.provider===provider?'selected':'')+'>'+esc(provider)+'</option>').join('');
 return '<label class="inventory-filter inventory-provider-filter">Pazaryeri<select name="provider" '+(model.busy?'disabled':'')+'><option value="">Tüm pazaryerleri</option>'+options+'</select></label>';
}

function categoryFilter(model){
 const options=(model.data?.categories||[]).map(category=>'<option value="'+esc(category.value)+'" '+(model.category===category.value?'selected':'')+'>'+esc(category.label)+'</option>').join('');
 return '<label class="inventory-filter inventory-category-filter">Ürün filtreleme<select name="category" '+(model.busy?'disabled':'')+'><option value="">Tüm Ürünler</option>'+options+'</select></label>';
}

const depotLabels={quantity:'Ana Depo miktarı',purchase:'Alış fiyatı',sale:'Genel satış fiyatı',web:'Fiesta Web fiyatı',channel:'Pazaryeri fiyatı'};
export function depotEditLabel(model,item,field,channel){
 if(!model.fiestaEditor||!item?.key||item.archived||model.data?.parasut?.aged!==false||!Object.hasOwn(depotLabels,field))return null;
 if(field==='channel'){
  if(channel?.editable!==true||!channel.provider||!channel.revision||!channel.label||!item.channelPrices?.includes(channel))return null;
  return channel.label+' fiyatı';
 }
 if(field==='web')return Number.isSafeInteger(item.webPrice?.version)&&Number.isSafeInteger(item.webPrice.priceCents)?depotLabels.web:null;
 if(!item.mainEdit?.revision||item.mainEdit[field==='quantity'?'stock':field]!==true)return null;
 if(field==='quantity'&&!Number.isSafeInteger(item.quantity))return null;
 if(field==='purchase'&&model.data.capabilities?.viewPurchasePrice!==true)return null;
 return depotLabels[field];
}

function depotInventory(model){
 const {data}=model,{parasut,items,sync}=data,{stats,aged}=parasut;
 const updated=new Date(sync.lastSuccess).toLocaleString('tr-TR',{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Istanbul'});
 const canSeeCost=data.capabilities?.viewPurchasePrice===true;
 const showWeb=model.fiestaEditor||items.some(item=>item.webPrice!=null);
 const showChannels=items.some(item=>item.channelPrices?.length);
 const headers=['Ürün / stok kodu','Depo','Stok',...(canSeeCost?['Alış fiyatı']:[]),'Genel satış fiyatı',...(showWeb?['Fiesta Web fiyatı']:[]),...(showChannels?['Pazaryeri fiyatları']:[])];
 const show=v=>v==null||v===''?'—':esc(String(v));
 const amount=(v,unit)=>{
  if(v==null||v==='')return '—';
  if(['TRY','TRL'].includes(unit)&&/^\d+(?:\.\d{1,2}0*)?$/.test(v))return esc(inventoryPriceLabel(Math.round(Number(v)*100)));
  return show(String(v).replace('.',','))+(unit?' '+show(unit):'');
 };
 const rows=items.map(item=>{
  const control=(field,value,channel)=>{
   const label=depotEditLabel(model,item,field,channel);
   if(!label)return value;
   if(value==='—')value='Fiyat gir';
   const provider=channel?` data-depot-provider="${esc(channel.provider)}"`:'';
   return `<button type="button" class="btn secondary inventory-price-button" data-depot-edit="${field}" data-depot-key="${esc(item.key)}"${provider} aria-haspopup="dialog" aria-label="${esc(item.sku||item.title)} · ${esc(label)} · ${value} · Düzenle" ${model.busy?'disabled':''}>${value}</button>`;
  };
  const web=aged?null:item.webPrice;
  const channels=item.channelPrices?.length?`<details class="inventory-source-details" data-channel-prices><summary>Fiyatlar (${count(item.channelPrices.length)})</summary>
   <div class="inventory-source-stocks">${item.channelPrices.map(channel=>{
    const price=channel.priceCents==null?'—':esc(inventoryPriceLabel(channel.priceCents));
    return `<div><span class="warehouse-channel">${marketplaceLogo(channel.label,'')}${esc(channel.label)}</span>
     ${control('channel',price,channel)}
     <small>${channel.override?'Özel fiyat':'Genel fiyat'}${channel.status?' · '+esc(channel.status):''}</small></div>`;
   }).join('')}</div></details>`:'—';
  const details=`<details class="inventory-source-details" data-product-info><summary>Ürün bilgileri</summary>
   <div>Barkod · ${show(item.barcode)}</div><div>Grup · ${show(item.group)}</div><div>KDV · ${item.vat==null?'—':'%'+show(item.vat)}</div>
   ${item.depots?.length?`<details data-other-depots><summary>Diğer depolar (${count(item.depots.length)})</summary>
    <div class="inventory-source-stocks">${item.depots.map(d=>`<div><span>${show(d.name)}</span><strong>${quantity(aged?null:d.quantity)}</strong></div>`).join('')}</div></details>`:''}</details>`;
  const cells=[`<strong>${show(item.title)}</strong>${inventorySku(item.sku)}${details}`,'ANA DEPO',
   `${control('quantity',quantity(aged?null:item.quantity))}<small class="muted">${show(item.unit)}</small>`];
  if(canSeeCost)cells.push(control('purchase',amount(item.purchase,item.purchaseUnit)));
  cells.push(control('sale',amount(item.sale,item.saleUnit)));
  if(showWeb)cells.push(web?`${control('web',esc(inventoryPriceLabel(web.priceCents)))}<small class="inventory-history-note">${web.override?'Özel fiyat':web.automatic===true?'Otomatik':web.automatic===false?'Alış eksik':'Genel fiyat'}</small>`:'—');
  if(showChannels)cells.push(channels);
  return `<tr role="row">${cells.map((cell,index)=>`<td role="cell"><span class="depot-caption" aria-hidden="true">${headers[index]}</span>${cell}</td>`).join('')}</tr>`;
 }).join('');
 const filters=[['all','Tüm ürünler'],['warehouse','Ana Depo kaydı olanlar'],['positive','Pozitif stok'],['depleted','Sıfır stok'],['negative','Negatif stok'],['missing','Miktarı bilinmeyen'],['review','Kontrol gerekenler']];
 const sorts=[['name_asc','Ürün adı A–Z'],['name_desc','Ürün adı Z–A'],['sku','Stok kodu']];
 const options=(pairs,current)=>pairs.map(([key,label])=>'<option value="'+key+'"'+(current===key?' selected':'')+'>'+esc(label)+'</option>').join('');
 return `<section aria-label="Paraşüt ürün ve depo bilgileri" data-parasut-stock data-depot-stock>
  <div class="inventory-footer"><strong>Paraşüt · Ana Depo</strong><span class="muted">${count(stats.total)} kart · Son okuma ${esc(updated)} (TSİ)</span></div>
  <p class="muted">Stok ve filtreler yalnızca Ana Depo’yu esas alır. Diğer depoları Ürün bilgileri altında inceleyebilirsiniz.</p>
  ${aged?'<p role="alert" class="inventory-warning">Güncelleme gecikti. Miktarlar doğrulanana kadar gizlenir.</p>':''}
  ${model.error?`<p role="alert" class="inventory-warning">${esc(model.error)}</p>`:''}
  <div class="inventory-toolbar"><form data-inventory-search>
   <label>Ürün ara<input name="query" value="${esc(model.query||'')}" placeholder="Ürün, kod, barkod, grup veya depo" autocomplete="off"></label>
   <input type="hidden" name="category" value=""><input type="hidden" name="provider" value="">
   <label class="inventory-filter">Stok durumu<select name="filter">${options(filters,data.filter==='stocked'?'positive':data.filter)}</select></label>
   <label class="inventory-filter">Sıralama<select name="sort">${options(sorts,model.sort)}</select></label>
   <button type="submit" class="btn secondary" ${model.busy?'disabled':''}>Ara</button></form>
   <div class="inventory-total"><span class="inventory-total-count"><strong>${count(data.total)}</strong> ürün</span><small>${count(stats.issues)} kart kontrol bekliyor</small></div>
  </div>

  <div class="inventory-table-wrap" tabindex="0" aria-label="Paraşüt stok kartları" aria-busy="${Boolean(model.loading)}">
  <table class="inventory-table" role="table" data-export-locale="tr-TR"><thead role="rowgroup"><tr role="row">${headers.map(label=>'<th role="columnheader" scope="col">'+esc(label)+'</th>').join('')}</tr></thead>
  <tbody role="rowgroup">${rows||'<tr class="inventory-empty-row"><td colspan="'+headers.length+'">Aramanıza uygun ürün bulunamadı.</td></tr>'}</tbody></table></div>
  <div class="inventory-footer"><span class="muted">Satılabilir stok, rezervasyonlara ve satış kurallarına bağlıdır.</span>${inventoryPagination(model)}</div></section>`;
}

function parasutInventory(model) {
 if(model.data?.parasut?.stats?.depotCount)return depotInventory(model);
 const {data}=model,{parasut,items,sync}=data,{stats,aged}=parasut;
 const options=(pairs,current)=>pairs.map(([key,label])=>`<option value="${key}"${current===key?' selected':''}>${esc(label)}</option>`).join('');
 const filters=[['all','Tüm ürünler'],['warehouse','Ana depo kayıtları'],['archived','Paraşüt’te arşivli'],['missing','Miktarı bilinmeyen'],['positive','Pozitif stok'],['depleted','Sıfır stok'],['review','Kontrol gerekenler']];
 const sorts=[['name_asc','Ürün adı A–Z'],['name_desc','Ürün adı Z–A'],['sku','Stok kodu']];
 const updated=new Date(sync.lastSuccess).toLocaleString('tr-TR',{dateStyle:'short',timeStyle:'short',timeZone:'Europe/Istanbul'});
 const rows=items.map(item=>{
  const details=[item.unit,item.vat==null?'':'KDV %'+item.vat].filter(Boolean).join(' · ');
  const note=item.reasons.length?item.reasons.join(' · '):item.quantity===0?'Stok yok':'Pozitif stok';
  return `<tr role="row"><td class="inventory-product-column"><strong>${esc(item.title)}</strong>${inventorySku(item.sku)}</td>
   <td>${esc(item.parasutId)}<div class="muted">${esc(details)}</div></td>
   <td>${esc(item.barcode||'—')}</td><td class="inventory-stock-column"><strong class="inventory-quantity">${quantity(item.quantity)}</strong></td>
   <td>${esc(note)}</td></tr>`;
 }).join('');
 return `<section aria-label="Paraşüt ana depo" data-parasut-stock>
  <div class="inventory-footer"><strong>Paraşüt · ${esc(parasut.warehouse)}</strong>
   <span class="muted">${count(stats.total)} kart · ${count(stats.matchedLevels)} depo kaydı · ${count(stats.positive)} pozitif · ${count(stats.zero)} sıfır · ${count(stats.negative)} negatif · ${count(stats.missing)} miktarı bilinmiyor</span></div>
  ${stats.archived?`<p class="muted">Paraşüt’te arşivli ${count(stats.archived)} kart listede yer alır. Bu kartlarda görünen ${count(stats.archivedUnits)} pozitif adet satışa kapalıdır.</p>`:''}
  <p class="muted">Son okuma ${esc(updated)} (TSİ) · Ürün ve miktar kaynağı Paraşüt Ana Depo. Kanal eşleşmeleri Dosya Merkezi’nde gösterilir.</p>
  ${aged?'<p role="alert" class="inventory-warning">Güncelleme gecikti. Miktarlar doğrulanana kadar gizlenir.</p>':''}
  ${model.error?`<p role="alert" class="inventory-warning">${esc(model.error)}</p>`:''}
  <div class="inventory-toolbar"><form data-inventory-search>
   <label>Ürün ara<input name="query" value="${esc(model.query||'')}" placeholder="Ürün, kod, barkod veya kayıt no" autocomplete="off"></label>
   <input type="hidden" name="category" value=""><input type="hidden" name="provider" value="">
   <label class="inventory-filter">Stok durumu<select name="filter">${options(filters,data.filter==='stocked'?'positive':data.filter)}</select></label>
   <label class="inventory-filter">Sıralama<select name="sort">${options(sorts,model.sort)}</select></label>
   <button type="submit" class="btn secondary" ${model.busy?'disabled':''}>Ara</button></form>
   <div class="inventory-total"><span class="inventory-total-count"><strong>${count(data.total)}</strong> ürün</span><small>${count(stats.issues)} kart kontrol bekliyor</small></div>
  </div>
  <div class="inventory-table-wrap" tabindex="0" aria-label="Paraşüt stok kartları" aria-busy="${Boolean(model.loading)}">
   <table class="inventory-table" role="table" data-export-locale="tr-TR"><thead><tr>
    <th scope="col">Ürün / stok kodu</th><th scope="col">Paraşüt kayıt no</th><th scope="col">Barkod</th><th scope="col">Ana depo</th><th scope="col">Durum</th>
   </tr></thead><tbody>${rows||'<tr class="inventory-empty-row"><td colspan="5">Aramanıza uygun ürün bulunamadı.</td></tr>'}</tbody></table></div>
  <div class="inventory-footer"><span class="muted">Miktarı bilinmeyen ürünler “—” ile gösterilir.</span>${inventoryPagination(model)}</div></section>`;
}
