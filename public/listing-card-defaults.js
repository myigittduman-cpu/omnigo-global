const normalized=value=>String(value??'').trim().normalize('NFC').toLocaleLowerCase('tr-TR');

export function cardAttribute(field,item,category){
 const details=item.manualDetails||{};
 const byLabel={
  'ürün ismi':item.title,'ürün adı':item.title,'barkod':item.barcode,'marka':item.brand,'model':item.model,'mpn':details.mpn,'gtin':details.gtin||item.barcode,
  'genişlik (cm)':details.widthCm,'yükseklik (cm)':details.heightCm,'derinlik (cm)':details.depthCm,
  'ağırlık (kg)':details.weightKg,'desi':details.desi,'menşe ülke kodu':details.origin
 };
 const byRole={SHOP_SKU:item.sku,CATEGORY:category};
 const value=String(byRole[field.role]??byLabel[normalized(field.label)]??'').trim();
 if(!value)return '';
 const matches=field.options.filter(option=>normalized(option.label)===normalized(value));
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
