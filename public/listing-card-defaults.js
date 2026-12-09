const normalized=value=>String(value??'').trim().normalize('NFC').toLocaleLowerCase('tr-TR').replace(/\s+/g,' ');

export function cardAttribute(field,item,category,provider=''){
 const details=item.manualDetails||{};
 const byLabel={
  'ürün ismi':item.title,'ürün adı':item.title,'barkod':item.barcode,'marka':item.brand,'model':item.model,'mpn':details.mpn,'gtin':details.gtin||item.barcode,
  'genişlik (cm)':details.widthCm,'yükseklik (cm)':details.heightCm,'derinlik (cm)':details.depthCm,
  'ürün başlığı':item.title,'marka adı':item.brand,'model kodu':item.model,'model adı':item.model,
  'satıcı stok kodu':item.sku,'mağaza stok kodu':item.sku,'stok kodu':item.sku,'ean':item.barcode,'ean barkodu':item.barcode,
  'ağırlık (kg)':details.weightKg,'desi':details.desi,'menşe ülke kodu':details.origin
 };
 const byRole={SHOP_SKU:item.sku,CATEGORY:category};
 const washerDimensions=provider==='n11'&&String(category)==='1000208'
  ?{'genişlik':details.widthCm,'yükseklik':details.heightCm,'derinlik':details.depthCm}:{};
 const label=normalized(field.label);
 const value=String(byRole[field.role]??byLabel[label]??washerDimensions[label]??'').trim();
 if(!value)return '';
 const unit=/\((cm|kg)\)$/.exec(label)?.[1]??(Object.hasOwn(washerDimensions,label)?'cm':'');
 function comparable(input){
  const text=normalized(input);
  if(!unit)return text;
  const numeric=text.endsWith(unit)?text.slice(0,-unit.length).trim():text;
  return /^\d+(?:[.,]\d+)?$/.test(numeric)?String(Number(numeric.replace(',','.'))):text;
 }
 const matches=field.options.filter(option=>comparable(option.label)===comparable(value));
 if(matches.length===1)return matches[0].id;
 return field.custom&&!matches.length?value:'';
}

export function offerDefaults(item,channel,storeRules){
 const offers=(item.marketplaceStocks||[]).filter(row=>row.provider===channel.label&&row.catalogPresent!==false&&(storeRules||row.health==='current'));
 const exact=offers.filter(row=>row.sku===item.sku);
 const candidate=exact.length===1?exact[0]:storeRules&&offers.length===1?offers[0]:null;
 const current=candidate?.health==='current'?candidate:null;
 return {quantity:current?.quantity??(storeRules&&item.manual?item.storeQuantity:null),
  priceCents:current?.offerPriceCents??null};
}
