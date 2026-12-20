const normalized=value=>String(value??'').trim().normalize('NFC').toLocaleLowerCase('tr-TR').replace(/\s+/g,' ');

// Trendyol Türkiye origin values. Display names come from the Turkish locale.
const originCodes='AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AZ BA BB BD BE BF BG BH BI BJ BM BN BO BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CX CY CZ DE DJ DK DM DO DZ EC EE EG ER ES ET FI FJ FK FM FO FR GA GB GD GE GH GI GL GM GN GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IN IO IQ IR IS IT JM JO JP KE KG KH KI KK KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MD ME MG MH MK ML MM MN MO MP MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PS PT PW PY QA RO RS RU RW SA SB SC SD SE SG SH SI SK SL SM SN SO SR SS ST SV SY SZ TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XC XK XL YE YT ZA ZM ZW'.split(' ');
let countries;
export function originCountries(){
 if(countries)return countries;
 const names=typeof Intl.DisplayNames==='function'?new Intl.DisplayNames(['tr'],{type:'region'}):null;
 const special={KK:'Kuzey Kıbrıs Türk Cumhuriyeti',XC:'Ceuta',XL:'Melilla',XK:'Kosova'};
 countries=originCodes.map(code=>({code,label:special[code]??names?.of(code)??code})).sort((a,b)=>a.label.localeCompare(b.label,'tr'));
 return countries;
}

export function verifiedOrigin(hints){
 if(!Array.isArray(hints)||!hints.length)return '';
 const codes=new Set();
 for(const value of hints){
  const name=normalized(value);
  if(!name)return '';
  const raw=String(value).trim();
  const code=/^[a-z]{2}$/i.test(raw)?raw.toUpperCase():originCountries().find(item=>normalized(item.label)===name)?.code;
  if(!code||!originCodes.includes(code))return '';
  codes.add(code);
 }
 return codes.size===1?[...codes][0]:'';
}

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
 const brandConflict=Boolean(item.brand&&source.brand&&normalized(item.brand)!==normalized(source.brand));
 const card={...item,title,brand:item.brand||source.brand,brandConflict,model:item.model||source.model,
  sourceFeatures:sourceFeatures(source.attributes),sourceOrigin:verifiedOrigin(source.originHints)};
 const defaults={
  ...draft,title:draft?.title||title,description:draft?.description||source.description||target.description,
  quantity:profile?.quantity??draft?.quantity??source.quantity,
  priceCents:draft?.priceCents??source.priceCents??profile?.prices?.[target.id]??null,
  vatRate:draft?.vatRate??source.vatRate??profile?.vatRate??null
 };
 if(!defaults.categoryId&&!draft?.attributes?.length&&!Object.keys(draft?.publicationDraft?.fields??{}).length)
  defaults.categoryId=target.categoryId??'';
 if(!defaults.brandId&&['hepsiburada','pttavm'].includes(target.id))defaults.brandId=card.brand;
 if(['trendyol','ciceksepeti'].includes(target.id)&&!card.barcode&&source.verifiedGtin){
  const saved=target.id==='trendyol'?defaults.submissionFields?.trendyolBarcode:defaults.publicationDraft?.sellerBarcode;
  if(!saved){
   card.channelGtinSource=from.label;
   card.verifiedGtin=source.verifiedGtin;
  }
 }
 if(['pttavm','pazarama'].includes(target.id)&&!card.barcode&&source.verifiedGtin&&!defaults.sellerFields?.barcode){
  defaults.sellerFields={...defaults.sellerFields,barcode:source.verifiedGtin};
  card.channelGtinSource=from.label;
 }
 const section=target.direct?'publicationDraft':'submissionFields';
 const existing=draft?.[section];
 const images=Array.isArray(source.images)?source.images.filter(url=>typeof url==='string'&&/^https:\/\//i.test(url)).slice(0,imageLimit):[];
 if(images.length&&!existing?.images?.length&&!existing?.image&&!draft?.sellerFields?.imageUrls?.trim()){
  defaults[section]={...existing,images};
 }
 return {target,from,card,defaults};
}

// These values must come from this product or from the target's own catalogue.
const amazonFields={
 brand:'Ürünün üzerindeki marka adını yazın.',
 recommended_browse_nodes:'Amazon’un ürününüze uygun kategori yolunu seçin.',
 bullet_point:'Ürünün doğrulanmış bir özelliğini kısa bir cümleyle yazın.',
 country_of_origin:'Ürün etiketindeki üretim ülkesini seçin.',
 supplier_declared_dg_hz_regulation:'Üreticinin güvenlik bilgisine göre seçim yapın.'
};
export function amazonListingDefaults(fields,item,saved){
 for(const field of fields){
  if(!Object.hasOwn(amazonFields,field.id)||Object.hasOwn(saved,field.id)||field.type==='json'||field.valuesList)continue;
  let value='';
  if(field.id==='brand'&&!item.brandConflict)value=item.brand;
  if(field.id==='country_of_origin'){
   const card=verifiedOrigin([item.manualDetails?.origin]);
   if(card&&item.sourceOrigin&&card!==item.sourceOrigin)continue;
   value=card||item.sourceOrigin;
  }
  if(field.id==='bullet_point'){
   const feature=item.sourceFeatures?.get('öne çıkan özellik')||item.sourceFeatures?.get('ürünün öne çıkan özelliği');
   if(feature&&feature.length<=200)value=feature;
  }
  if(!value)continue;
  if(field.options?.length){
   const matches=field.options.filter(opt=>field.id==='country_of_origin'?String(opt.id).toUpperCase()===value:normalized(opt.label)===normalized(value));
   if(matches.length===1)saved[field.id]=matches[0].id;
  }else if(!field.codeOnly)saved[field.id]=value;
 }
}
export function amazonFieldHelp(grid){
 for(const [key,text] of Object.entries(amazonFields)){
  const field=grid.querySelector('[name="direct.'+key+'"]');
  if(!field||field.tagName==='TEXTAREA')continue;
  const container=field.closest('[data-value-picker]')?.querySelector('label')||field.closest('label');
  if(!container)continue;
  const hint=grid.ownerDocument.createElement('small');
  hint.className='form-help';
  hint.textContent=key==='recommended_browse_nodes'&&field.tagName==='INPUT'?
   'Amazon Satıcı Merkezi’ndeki kategori ağacından sayısal kategori kodunu alın.':text;
  container.append(hint);
 }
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
