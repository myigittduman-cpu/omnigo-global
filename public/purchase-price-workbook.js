import {parseMoneyAmount} from './money-value.js';

const columns={
 sku:['stok kodu','sku','ürün kodu','satıcı stok kodu'],
 barcode:['barkod','gtin','ean','ean13'],
 title:['ürün adı','ürün ismi','malzeme adı','ürün açıklaması'],
 price:['alış fiyatı','alış tutarı','birim alış fiyatı','alış bedeli','maliyet','birim maliyet','alış fiyatı tl','alış fiyatı try']
};
const headerName=value=>String(value??'').normalize('NFC').toLocaleLowerCase('tr-TR').replace(/[^\p{L}\p{N}]+/gu,' ').trim();
const fileLimit=8*1024*1024;
const rowLimit=2500;

function priceColumn(name){
 const qualifier=name.match(/\bkdv (dahil|hariç)\b/u);
 if(!qualifier)return columns.price.includes(name)?'price':null;
 const label=name.replace(qualifier[0],'').replace(/\s+/g,' ').trim();
 if(!columns.price.includes(label)&&!['birim fiyat','birim fiyat tl','birim fiyat try','alış','birim alış'].includes(label))return null;
 return qualifier[1]==='dahil'?'grossPrice':'netPrice';
}

export async function readPurchasePriceWorkbook(file){
 if(!file||!file.name.toLowerCase().endsWith('.xlsx'))throw new Error('Excel dosyasını .xlsx biçiminde seçin.');
 if(file.size>fileLimit)throw new Error('Excel dosyası en fazla 8 MB olabilir.');
 const {Workbook}=await import('./vendor/report-xlsx-070.js');
 const book=new Workbook();
 try{await book.xlsx.load(await file.arrayBuffer());}
 catch{throw new Error('Excel dosyası okunamadı. Dosyayı .xlsx biçiminde yeniden kaydedin.');}
 const rows=[];
 for(const sheet of book.worksheets){
  if(sheet.state!=='visible')continue;
  let fields,header;
  for(let index=1;index<=Math.min(15,sheet.rowCount);index++){
   fields={};
   sheet.getRow(index).eachCell((cell,column)=>{
    const name=headerName(cell.text);
    const match=priceColumn(name)??Object.entries(columns).find(([field,labels])=>field!=='price'&&labels.includes(name))?.[0];
    if(match)fields[match]=Object.hasOwn(fields,match)?0:column;
   });
   const priceField=Object.hasOwn(fields,'grossPrice')?'grossPrice':'price';
   if(!Object.hasOwn(fields,priceField)||!['sku','barcode','title'].some(key=>Object.hasOwn(fields,key)))continue;
   if(priceField==='price'&&Object.hasOwn(fields,'netPrice'))continue;
   if([priceField,'sku','barcode','title'].some(key=>fields[key]===0))throw new Error('Aynı başlığa sahip birden fazla sütun var. Excel başlıklarını kontrol edin.');
   fields.price=fields[priceField];
   header=index;
   break;
  }
  if(!header)continue;
  sheet.eachRow((row,index)=>{
   if(index<=header)return;
   const unit=field=>fields[field]?row.getCell(fields[field]).value:null;
   const text=field=>fields[field]?row.getCell(fields[field]).text.trim():'';
   const input={sku:text('sku'),barcode:text('barcode'),title:text('title')};
   const priceValue=unit('price');
   const amount=priceValue&&typeof priceValue==='object'&&('formula' in priceValue||'sharedFormula' in priceValue)
    ?priceValue.result:priceValue;
   if(!Object.values(input).some(Boolean)&&(amount===null||amount===''))return;
   if(rows.length>=rowLimit)throw new Error('Bir dosyada en fazla '+rowLimit+' ürün satırı aktarılabilir.');
   let amountCents=null;
   try{
    if(typeof amount==='number'){
     const cents=Math.round(amount*100);
     if(Number.isSafeInteger(cents)&&cents>=0&&cents<=100000000000&&Math.abs(amount-cents/100)<0.0000001)amountCents=cents;
    }else if(typeof amount==='string')amountCents=parseMoneyAmount(amount);
   }catch{ /* Invalid prices stay visible for review in the report. */ }
   // Formulas and dates cannot serve as identifiers for an automatic price change.
   const invalidIdentity=['sku','barcode','title'].some(field=>{
    const value=unit(field);
    return value!==null&&typeof value==='object'&&!Array.isArray(value.richText);
   });
   rows.push({...input,source:sheet.name+' · '+index,amountCents,manualIdentity:invalidIdentity});
  });
 }
 if(!rows.length)throw new Error('KDV Dahil Alış Fiyatı ile Stok Kodu, Barkod veya Ürün Adı sütunlarını kontrol edin.');
 return {filename:file.name,rows};
}
