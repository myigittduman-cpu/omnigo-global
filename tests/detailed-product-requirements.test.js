import test from 'node:test';
import assert from 'node:assert/strict';
import {productRequirements} from '../public/detailed-product-requirements.js';
import {detailedPlatformPreview} from '../public/detailed-product-view.js';

const valid={categoryId:'c',brand:'Marka',sku:'TEST-1',title:'Örnek ürün başlığı',barcode:'4006381333931',
 vat:'0',amount:'1',currency:'TRY',salePrice:'2.000,00',weightKg:'0,25',desi:'2',origin:'TR'};
const providers=['hepsiburada','n11','pttavm','idefix','pazarama','trendyol','koctas','amazontr','ciceksepeti','teknosa','mediamarkt'];
const check=(changes={},ids=providers,description='En az otuz karakterlik deneme açıklaması')=>
 productRequirements({...valid,...changes},ids.map(id=>({id,label:id})),1,description);
const fields=(result,id)=>result.rows.find(row=>row.channel.id===id).missing.map(issue=>issue.field);

test('marketplace checks cover the selected channels without marking a listing ready',()=>{
 const complete=check();
 assert.deepEqual(complete.common,[]);
 assert.equal(complete.rows.length,11);
 assert.ok(complete.rows.every(row=>row.missing.length===0&&row.later.length>0));
 assert.doesNotMatch(detailedPlatformPreview(complete),/Gönderime hazır|type="submit"/);
 assert.deepEqual(check({},[]).rows,[]);
 assert.match(detailedPlatformPreview(check({},[])),/data-select-platforms/);
});

test('card EAN, GTIN, optional n11 and seller barcodes have distinct rules',()=>{
 const missing=check({barcode:'',gtin:valid.barcode});
 for(const id of ['hepsiburada','koctas','teknosa','mediamarkt','amazontr','idefix'])assert.deepEqual(fields(missing,id),['barcode']);
 assert.deepEqual(fields(missing,'n11'),[]);
 for(const id of ['pttavm','pazarama','trendyol','ciceksepeti']){
  assert.deepEqual(fields(missing,id),[]);
  assert.match(missing.rows.find(row=>row.channel.id===id).later.join(' '),/Kanal barkodu/);
 }
 const short=check({barcode:'96385074'});
 assert.deepEqual(fields(short,'amazontr'),[]);
 assert.deepEqual(fields(short,'teknosa'),['barcode']);
 assert.equal(check({barcode:'4006381333932'}).common[0].field,'barcode');
});

test('shared card fields are listed once and optional publication fields never block saving',()=>{
 const result=check({desi:'0',weightKg:'',origin:'',title:'Kısa',amount:'0'},providers,'Kısa metin');
 assert.deepEqual(fields(result,'pttavm'),['desi','amount']);
 assert.deepEqual(fields(result,'pazarama'),['desi']);
 assert.deepEqual(fields(result,'trendyol'),['origin']);
 assert.deepEqual(fields(result,'hepsiburada'),['weightKg']);
 assert.deepEqual(fields(result,'ciceksepeti'),['description0']);
 assert.deepEqual(fields(result,'n11'),['title']);
 const preview=detailedPlatformPreview(productRequirements({},[{id:'n11',label:'<em>n11</em>'}],0,''));
 assert.doesNotMatch(preview,/<em>|type="submit"|<input/);
 assert.match(preview,/data-correct-field="images"/);
 assert.match(preview,/publication-missing/);
 assert.match(preview,/Teslimat şablonu/);
});

test('price checks respect channel overrides, conversion, critical prices and n11 discounts',()=>{
 const data=check({salePrice:'', 'price-n11':'50,00'},['n11','idefix']);
 assert.deepEqual(fields(data,'n11'),[]);
 assert.deepEqual(fields(data,'idefix'),['price-idefix']);
 assert.deepEqual(fields(check({salePrice:'1,00'}),'pttavm'),['price-pttavm']);
 assert.deepEqual(fields(check({salePrice:'1,00',currency:'USD',rate:'30'}),'pttavm'),[]);
 assert.deepEqual(fields(check({currency:'USD',rate:''}),'idefix'),['rate']);
 assert.deepEqual(fields(check({criticalPrice:'1800',discountType:'percent',discountValue:'20'}),'n11'),['price-n11']);
 assert.deepEqual(fields(check({discountType:'amount',discountValue:'2000'}),'n11'),['discountValue']);
});
