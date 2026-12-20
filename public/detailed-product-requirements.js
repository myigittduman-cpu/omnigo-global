import {hasValidGtin} from './direct-listing-publication.js';
import {previewListingPrice} from './detailed-product-prices.js';

// Only the listing editor can resolve the live category schema and seller options.
const shipping=['Ürün durum kodu','Lojistik sınıfı kodu','Kargoya hazırlık süresi'];
const listingFields={
 hepsiburada:['Garanti süresi (ay)'],
 n11:['Teslimat şablonu','Kargoya hazırlık süresi'],
 idefix:['Marka kodu','Kargoya hazırlık süresi'],
 pttavm:[],
 pazarama:['Marka kodu'],
 trendyol:['Marka kodu'],
 koctas:shipping,mediamarkt:shipping,teknosa:shipping,
 ciceksepeti:['Teslimat tipi','Teslimat süresi'],
 amazontr:[]
};
const ean13=new Set(['hepsiburada','koctas','mediamarkt','teknosa']);
const sellerCode=new Set(['trendyol','pttavm','pazarama','ciceksepeti']);
const length=value=>Array.from(value).length;
const decimal=(value,min)=>/^\d+(?:[.,]\d{1,2})?$/.test(value)&&
 Number(value.replace(',','.'))>=min&&Number(value.replace(',','.'))<=300;

export function productRequirements(values,channels,imageCount,description){
 const read=name=>String(values[name]??'').trim();
 const common=[];
 const add=(field,label)=>common.push({field,label});
 for(const [field,label] of Object.entries({categoryId:'Mağaza kategorisi',sku:'Ürün kodu',title:'İlan başlığı',brand:'Marka',vat:'KDV',amount:'İlk ilan stok adedi'})){
  if(!read(field))add(field,label);
 }
 const amount=Number(read('amount'));
 if(read('amount')&&(!Number.isInteger(amount)||amount<0||amount>100000000))add('amount','Stok adedini kontrol edin');
 if(!imageCount)add('images','Ürün görselleri');
 if(!description)add('description0','Ana açıklama');
 const code=read('barcode'),valid=hasValidGtin(code);
 if(code&&!valid)add('barcode','Geçerli barkod (GTIN)');
 if(read('gtin')&&!hasValidGtin(read('gtin')))add('gtin','Geçerli GTIN');
 if(channels.length&&read('status')==='draft')add('status','Yayın için aktif durum');
 const sku=read('sku'),title=length(read('title'));
 const rows=channels.map(channel=>{
  const id=channel.id,missing=[],later=[...(listingFields[id]??[])];
  const issue=(field,label)=>missing.push({field,label});
  if(id!=='koctas')later.unshift('Pazaryeri kategorisi');
  if(!code||valid){
   if(ean13.has(id)&&code.length!==13)issue('barcode','Kart barkodu (EAN-13)');
   if(!valid&&['idefix','amazontr'].includes(id))issue('barcode','Kart barkodu (GTIN)');
   if(!valid&&sellerCode.has(id))later.push('Kanal barkodu veya kart GTIN’i');
  }
  if(id==='hepsiburada'){
   if(sku&&!/^[A-Z0-9._-]{1,100}$/.test(sku))issue('sku','Ürün kodu (A–Z, rakam, nokta, tire veya alt çizgi, en çok 100 karakter)');
   if(!decimal(read('weightKg'),0.01))issue('weightKg','Paket ağırlığı (0,01–300 kg)');
  }
  if(id==='trendyol'&&!/^[a-z]{2}$/i.test(read('origin')))issue('origin','Menşe ülke kodu');
  if(id==='trendyol'&&length(sku)>40)issue('sku','Ürün kodu (en çok 40 karakter)');
  if(id==='pazarama'&&length(sku)>100)issue('sku','Ürün kodu (en çok 100 karakter)');
  if(id==='pazarama'&&(!decimal(read('desi'),1)||!Number.isInteger(Number(read('desi').replace(',','.')))))issue('desi','Paket desisi (1–300, tam sayı)');
  if(id==='pttavm'&&!decimal(read('desi'),0.01))issue('desi','Paket desisi (0,01–300)');
  if(id==='pttavm'&&read('amount')&&(amount<1||amount>9999))issue('amount','Stok (1–9.999 adet)');
  if(id==='n11'&&amount>999999)issue('amount','Stok (en çok 999.999 adet)');
  if(id==='n11'&&title&&(title<15||title>255))issue('title','İlan başlığı (15–255 karakter)');
  const maxTitle={trendyol:100,pazarama:100,pttavm:200}[id];
  if(maxTitle&&title>maxTitle)issue('title','İlan başlığı (en çok '+maxTitle+' karakter)');
  if(id==='ciceksepeti'&&description&&length(description)<30)issue('description0','Ana açıklama (en az 30 karakter düz metin)');
  const priceField='price-'+id;
  const price=previewListingPrice(read,id);
  if(price.error)issue(price.field,price.error);
  else if(price.cents===null||price.cents<=(id==='pttavm'?100:0))issue(priceField,id==='pttavm'?'Satış fiyatı (1 ₺ üzeri)':'Satış fiyatı');
  return {channel,missing,later};
 });
 return {common,rows};
}
