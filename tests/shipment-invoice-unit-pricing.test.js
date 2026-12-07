import test from 'node:test';import assert from 'node:assert/strict';
import {invoiceShipmentCells} from '../public/shipment-invoice-view.js';
import {shipmentProductMode} from '../public/shipment-product-policy.js';
import {shipmentInvoiceUnitAmounts} from '../public/shipment-invoice-unit-pricing.js';
const row={id:1,productCode:'SKU-A',productName:'Birinci ürün',quantity:2,invoiceCents:24000};
const productCell=value=>value.match(/<td class="shipment-cell-productCode">[\s\S]*?<\/td>/)[0];
const amountCell=value=>value.match(/<td class="shipment-cell-billingAmount">[\s\S]*?<\/td>/)[0];
test('Vizyona çoklu üründe SKU birim fiyatlarını ve ayrı sütunda siparişin fatura toplamını gösterir',()=>{
 const rows=[row,{...row,id:2,productCode:'SKU-B',productName:'İkinci ürün',quantity:1,invoiceCents:17000}],before=structuredClone(rows);
 const html=invoiceShipmentCells(row,'',rows,'<button>Fatura onayı</button>','',shipmentProductMode(1));
 assert.match(productCell(html),/SKU-A[\s\S]*₺120,00/);assert.match(productCell(html),/SKU-B[\s\S]*₺170,00/);
 assert.match(amountCell(html),/₺410,00/);assert.doesNotMatch(amountCell(html),/Birim fatura tutarı/);assert.match(amountCell(html),/Fatura onayı/);assert.deepEqual(rows,before);
});
test('Aynı SKU farklı fiyatlarla gelirse fiyatları ortalamaz; her tutarı kendi adediyle korur',()=>{
 const items=[row,{...row,id:2,quantity:1,invoiceCents:17000}],html=invoiceShipmentCells(row,'',items);
 assert.match(productCell(html),/2 adet · Birim fatura tutarı[\s\S]*₺120,00/);
 assert.match(productCell(html),/1 adet · Birim fatura tutarı[\s\S]*₺170,00/);
 assert.doesNotMatch(productCell(html),/₺136,67/);
});
test('Tek adet Vizyona ve diğer mağazalar mevcut fatura hücresini korur',()=>{
 const single=invoiceShipmentCells({...row,quantity:1});assert.doesNotMatch(productCell(single),/Birim fatura tutarı/);assert.match(amountCell(single),/₺240,00/);
 for(const company of [2,3,9999]){const html=invoiceShipmentCells(row,'',[row],'','',shipmentProductMode(company));assert.doesNotMatch(productCell(html),/Birim fatura tutarı/);assert.match(amountCell(html),/₺240,00/);}
});
test('Eksik, iptal edilmiş veya geçersiz satırdan birim fiyat uydurulmaz; sıfır geçerli bir fatura tutarıdır',()=>{
 for(const change of [{invoiceCents:null},{quantity:0},{quantity:null},{rowStatus:'cancelled'},{invoiceCents:-1}])assert.equal(shipmentInvoiceUnitAmounts([{...row,...change}])[0].lineCents,null);
 assert.equal(shipmentInvoiceUnitAmounts([{...row,invoiceCents:0}])[0].unitCents,0);
});
test('Kuruşa tam bölünmeyen tutar yuvarlanıp farklı fatura fiyatına dönüştürülmez',()=>{
 const html=invoiceShipmentCells({...row,quantity:3,invoiceCents:10000});assert.match(productCell(html),/₺100,00 ÷ 3/);assert.doesNotMatch(productCell(html),/₺33,33/);
});
test('Vizyona İdefix siparişinde çoklu ürün indirimleri ve net fatura toplamı birlikte görünür',()=>{
 const first={...row,provider:'idefix',quantity:1,invoiceCents:943406,
  marketplaceAmounts:{productCents:1024900,platformDiscountCents:81494,netProductCents:943406}};
 const second={...first,id:2,productCode:'SKU-B'};
 const render=items=>amountCell(invoiceShipmentCells(items[0],'',items,'','',shipmentProductMode(1)));
 assert.match(render([first,second]),/Ürün tutarı[\s\S]*₺20\.498,00[\s\S]*Pazaryeri indirimi[\s\S]*₺1\.629,88[\s\S]*İndirim sonrası ürün tutarı[\s\S]*₺18\.868,12[\s\S]*Fatura tutarı[\s\S]*₺18\.868,12/);
 assert.doesNotMatch(render([first,second].map(item=>({...item,provider:'n11'}))),/Pazaryeri indirimi/);
});
