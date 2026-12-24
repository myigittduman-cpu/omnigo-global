import test from 'node:test';
import assert from 'node:assert/strict';
import {Workbook} from '../public/vendor/report-xlsx-070.js';
import {comparisonWorkbook} from '../public/marketplace-status-xlsx.js';

const fixture=()=>({
 companyName:'Örnek Mağaza',company:2,provider:'Trendyol',target:'n11',filter:'closed',presence:'missing',query:'0012',
 providers:['Shopify','idefix','n11','Trendyol','Koçtaş'].map(name=>({name})),
 items:[{name:'=1+1',sku:'0012',barcode:'0001234567890',markets:{
  Trendyol:{presence:'present',status:'closed',quantity:0,priceCents:12345,offerCount:2},
  n11:{presence:'missing',status:'not_found',quantity:9,priceCents:98877},
  idefix:{presence:'review',status:'unmatched'},
 }}],total:1,
});

async function load(data){
 const blob=await comparisonWorkbook(data);
 assert.equal(blob.type,'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
 const workbook=new Workbook();
 await workbook.xlsx.load(await blob.arrayBuffer());
 return workbook.getWorksheet(1);
}

test('comparison workbook preserves source, target, filters, exact colors and literal identifiers',async()=>{
 const sheet=await load(fixture());
 assert.equal(sheet.getCell('A2').text,'Örnek Mağaza');
 assert.match(sheet.getCell('A4').text,/Trendyol.*n11/);
 assert.match(sheet.getCell('A5').text,/Kapalı veya stoksuz.*Eksik.*1 ürün.*0012/);
 assert.deepEqual(sheet.getRow(7).values.slice(1),['Ürün','Stok kodu','Barkod','Trendyol','n11','idefix','Koçtaş']);
 assert.equal(sheet.getCell('A8').value,'=1+1');
 assert.equal(sheet.getCell('B8').value,'0012');
 assert.equal(sheet.getCell('C8').value,'0001234567890');
 assert.equal(sheet.getCell('C8').numFmt,'@');
 assert.match(sheet.getCell('D8').text,/^Var\nSatışa kapalı\n0 adet\n.*123,45\n2 ilan$/);
 assert.deepEqual(['E8','F8','G8'].map(k=>sheet.getCell(k).text),['Yok','Kontrol','Veri yok']);
 assert.deepEqual(['D8','E8','F8','G8'].map(k=>sheet.getCell(k).fill.fgColor.argb),['FFFFAD55','FFAD283B','FFB5D6FF','FF465469']);
 assert.equal(sheet.views[0].xSplit,2);
 assert.equal(sheet.views[0].ySplit,7);
 assert.ok(sheet.getTable('ReportTable1'));
});

test('comparison workbook omits hidden prices, includes every page and rejects partial results',async()=>{
 const data=fixture();
 data.showPrices=false;
 data.total=103;
 await assert.rejects(comparisonWorkbook(data));
 data.items=Array.from({length:data.total},(_,index)=>({...data.items[0],sku:String(index)}));
 const sheet=await load(data);
 assert.equal(sheet.rowCount,110);
 assert.equal(sheet.getCell('B110').text,'102');
 assert.equal(sheet.getCell('D110').text,'Var\nSatışa kapalı\n0 adet\n2 ilan');
});
