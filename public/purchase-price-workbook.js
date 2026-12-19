import {parseMoneyAmount} from './money-value.js';
import {openPurchasePriceArchive,readOversizedPurchasePriceSheets} from './purchase-price-xlsx-stream.js';

const columns={
 sku:['stok kodu','sku','ürün kodu','satıcı stok kodu','ürün hizmet kodu'],
 barcode:['barkod','gtin','ean','ean13'],
 title:['ürün adı','ürün ismi','malzeme adı','ürün açıklaması','ürün hizmet ismi','ürün hizmet adı'],
 price:['alış fiyatı','alış tutarı','birim alış fiyatı','alış bedeli','maliyet','birim maliyet','alış fiyatı tl','alış fiyatı try']
};
const headerName=value=>String(value??'').normalize('NFC').toLocaleLowerCase('tr-TR').replace(/[^\p{L}\p{N}]+/gu,' ').trim();
const fileLimitMb=100;
const fileLimit=fileLimitMb*1024*1024;
const rowLimit=2500;
const workbookMoney=new Intl.NumberFormat('en-US',{useGrouping:false,minimumFractionDigits:2,maximumFractionDigits:2});

function priceColumn(name){
 const qualifier=name.match(/\bkdv (dahil|hariç)\b/u);
 if(!qualifier)return columns.price.includes(name)?'price':null;
 const label=name.replace(qualifier[0],'').replace(/\s+/g,' ').trim();
 if(!columns.price.includes(label)&&!['birim fiyat','birim fiyat tl','birim fiyat try','alış','birim alış'].includes(label))return null;
 return qualifier[1]==='dahil'?'grossPrice':'netPrice';
}

export async function readPurchasePriceWorkbook(file){
 if(!file||!file.name.toLowerCase().endsWith('.xlsx'))throw new Error('Excel dosyasını .xlsx biçiminde seçin.');
 if(file.size>fileLimit)throw new Error(`Excel dosyası en fazla ${fileLimitMb} MB olabilir.`);
 const rows=[];
 const consume=sheet=>purchasePriceSheet(sheet,rows);
 const archive=await openPurchasePriceArchive(file);
 const largeSheet=[...archive.entries].some(([name,entry])=>/^xl\/worksheets\/[^/]+\.xml$/i.test(name)&&entry.size>32*1024*1024);
 if(largeSheet)await readOversizedPurchasePriceSheets(archive,consume);
 else{
  const {Workbook}=await import('./vendor/report-xlsx-070.js');
  const book=new Workbook();
  try{await book.xlsx.load(await file.arrayBuffer());}
  catch{throw new Error('Excel dosyası okunamadı. Dosyayı .xlsx biçiminde yeniden kaydedin.');}
  for(const sheet of book.worksheets){
   if(sheet.state!=='visible')continue;
   const process=consume(sheet.name);
   sheet.eachRow((row,index)=>{
    const cells=new Map();
    row.eachCell((cell,column)=>{
     const data=cell.value;
     const formula=data!==null&&typeof data==='object'&&('formula' in data||'sharedFormula' in data);
     cells.set(column,{text:cell.text,value:formula?data.result:data,
      invalidIdentity:data!==null&&typeof data==='object'&&!Array.isArray(data.richText)});
    });
    process(index,cells);
   });
  }
 }
 if(!rows.length)throw new Error('KDV Dahil Alış Fiyatı ile Stok Kodu, Barkod veya Ürün Adı sütunlarını kontrol edin.');
 return {filename:file.name,rows};
}

function purchasePriceSheet(sheet,rows){
 let fields;
 return (index,cells)=>{
  if(!fields){
   if(index>15)return false;
   fields=purchasePriceColumns(cells);
   return;
  }
  const cell=field=>cells.get(fields[field]);
  const text=field=>cell(field)?.text.trim()??'';
  const input={sku:text('sku'),barcode:text('barcode'),title:text('title')};
  const amount=cell('price')?.value??null;
  if(!Object.values(input).some(Boolean)&&(amount===null||amount===''))return;
  if(rows.length>=rowLimit)throw new Error('Bir dosyada en fazla '+rowLimit+' ürün satırı aktarılabilir.');
  let amountCents=null;
  try{
   if(typeof amount==='number'&&amount>=0&&amount<=1000000000)amountCents=parseMoneyAmount(workbookMoney.format(amount));
   else if(typeof amount==='string')amountCents=parseMoneyAmount(amount);
  }catch{ /* Invalid prices stay visible for review in the report. */ }
  const invalidIdentity=['sku','barcode','title'].some(field=>cell(field)?.invalidIdentity);
  rows.push({...input,source:sheet+' · '+index,amountCents,manualIdentity:invalidIdentity});
 };
}

function purchasePriceColumns(cells){
 const fields={};
 for(const [column,cell] of cells){
  const name=headerName(cell.text);
  const match=priceColumn(name)??Object.entries(columns).find(([field,labels])=>field!=='price'&&labels.includes(name))?.[0];
  if(match)fields[match]=Object.hasOwn(fields,match)?0:column;
 }
 const priceField=Object.hasOwn(fields,'grossPrice')?'grossPrice':'price';
 if(!Object.hasOwn(fields,priceField)||!['sku','barcode','title'].some(key=>Object.hasOwn(fields,key)))return;
 if(priceField==='price'&&Object.hasOwn(fields,'netPrice'))return;
 if([priceField,'sku','barcode','title'].some(key=>fields[key]===0))throw new Error('Aynı başlığa sahip birden fazla sütun var. Excel başlıklarını kontrol edin.');
 return {...fields,price:fields[priceField]};
}
