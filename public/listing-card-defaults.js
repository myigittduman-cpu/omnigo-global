const normalized=value=>String(value??'').trim().normalize('NFC').toLocaleLowerCase('tr-TR').replace(/\s+/g,' ');

// Source labels can describe a feature, never a target marketplace's identifiers.
function sourceFeatures(attributes){
 const values=new Map();
 for(const [name,value] of Object.entries(attributes??{})){
  const label=normalized(name);
  if(!label||typeof value!=='string'||!value.trim()||value.length>250||/[\r\n]/.test(value))continue;
  if(/barkod|barcode|gtin|ean|sku|kategori|category|menşe|menşei|origin|\bkod(u)?\b|\bid\b/.test(label))continue;
  if(values.has(label)&&normalized(values.get(label))!==normalized(value))values.set(label,'');
  else values.set(label,value.trim());
 }
 return values;
}

export function listingSourceDefaults({request,source,channels,item,profile,draft,imageLimit}){
 const target=channels.find(channel=>channel.id===request.target);
 const from=channels.find(channel=>channel.id===request.source);
 if(!target||!from||target===from||item.removed||source?.source!==from.id||source?.target!==target.id)
  throw new Error('Kaynak ilan veya hedef pazaryeri doğrulanamadı. Pazaryeri durumlarını yenileyin.');
 const title=source.title||target.title||item.title;
 const card={...item,title,brand:item.brand||source.brand,model:item.model||source.model,sourceFeatures:sourceFeatures(source.attributes)};
 const defaults={
  ...draft,title:draft?.title||title,description:draft?.description||source.description||target.description,
  quantity:profile?.quantity??draft?.quantity??source.quantity,
  priceCents:draft?.priceCents??source.priceCents??profile?.prices?.[target.id]??null,
  vatRate:draft?.vatRate??source.vatRate??profile?.vatRate??null
 };
 if(!defaults.categoryId&&!draft?.attributes?.length&&!Object.keys(draft?.publicationDraft?.fields??{}).length)
  defaults.categoryId=target.categoryId??'';
 if(!defaults.brandId&&['hepsiburada','pttavm'].includes(target.id))defaults.brandId=card.brand;
 const section=target.direct?'publicationDraft':'submissionFields';
 const existing=draft?.[section];
 const images=Array.isArray(source.images)?source.images.filter(url=>typeof url==='string'&&/^https:\/\//i.test(url)).slice(0,imageLimit):[];
 if(images.length&&!existing?.images?.length&&!existing?.image&&!draft?.sellerFields?.imageUrls?.trim()){
  defaults[section]={...existing,images};
 }
 return {target,from,card,defaults};
}

export function cardAttribute(field,item,category,provider=''){
 const details=item.manualDetails||{};
 const byLabel={
  'ürün ismi':item.title,'ürün adı':item.title,'barkod':item.barcode,'marka':item.brand,'model':item.model,'mpn':details.mpn,'gtin':details.gtin||item.barcode,
  'genişlik (cm)':details.widthCm,'yükseklik (cm)':details.heightCm,'derinlik (cm)':details.depthCm,
  'ürün başlığı':item.title,'marka adı':item.brand,'model kodu':item.model,'model adı':item.model,
  'satıcı stok kodu':item.sku,'mağaza stok kodu':item.sku,'stok kodu':item.sku,'ean':item.barcode,'ean barkodu':item.barcode,
  'ağırlık (kg)':details.weightKg,'desi':details.desi,'menşe ülke kodu':details.origin
 };
 const byRole={SHOP_SKU:item.sku,CATEGORY:category,BRAND:item.sourceFeatures?item.brand:undefined};
 const washerDimensions=provider==='n11'&&String(category)==='1000208'
  ?{'genişlik':details.widthCm,'yükseklik':details.heightCm,'derinlik':details.depthCm}:{};
 const label=normalized(field.label);
 const roleValue=Object.hasOwn(byRole,field.role)?byRole[field.role]:undefined;
 const labelValue=Object.hasOwn(byLabel,label)?byLabel[label]:washerDimensions[label];
 const value=String(roleValue??labelValue??item.sourceFeatures?.get(label)??'').trim();
 if(!value)return '';
 const unit=/\((cm|kg)\)$/.exec(label)?.[1]??(Object.hasOwn(washerDimensions,label)?'cm':'');
 function comparable(input){
  const text=normalized(input);
  if(!unit)return text;
  const numeric=text.endsWith(unit)?text.slice(0,-unit.length).trim():text;
  return /^\d+(?:[.,]\d+)?$/.test(numeric)?String(Number(numeric.replace(',','.'))):text;
 }
 const matches=(field.options??[]).filter(option=>comparable(option.label)===comparable(value));
 if(matches.length===1)return matches[0].id;
 return field.custom&&!matches.length&&!field.remoteOptions?value:'';
}

export function offerDefaults(item,channel,storeRules){
 const offers=(item.marketplaceStocks||[]).filter(row=>row.provider===channel.label&&row.catalogPresent!==false&&(storeRules||row.health==='current'));
 const exact=offers.filter(row=>row.sku===item.sku);
 const candidate=exact.length===1?exact[0]:storeRules&&offers.length===1?offers[0]:null;
 const current=candidate?.health==='current'?candidate:null;
 return {quantity:current?.quantity??(storeRules&&item.manual?item.storeQuantity:null),
  priceCents:current?.offerPriceCents??null};
}
