import test from 'node:test';
import assert from 'node:assert/strict';
import {inventoryView} from '../public/inventory-view.js';
import {productInformation} from '../public/product-workspace-view.js';
import {productIdentifiers} from '../public/product-identifiers.js';
import {fileCenterProducts} from '../public/file-center-view.js';
import {marketplaceDetail} from '../public/marketplace-status-view.js';
import {resolvedComparisonItem} from '../public/marketplace-status.js';

const item={key:'k42',title:'Ürün <1>',sku:'ORTAK-KOD',barcode:'ORTAK-BARKOD',marketplaceIdentifiers:[
 {provider:'n11',sku:'mk-003-0004',barcode:'0000123456789',ean:'0000123456789'},
 {provider:'n11',sku:'MK-003-0004.2',barcode:null,ean:'0123456789012',gtin:'00123456789012'},
 {provider:'Yeni & Kanal',sku:'ab<C>&"D',barcode:'x-00001',catalogId:'P-300'},
 {provider:'PTT AVM',sku:null,barcode:null}
]};
test('Birleşen ürünün yeni kartını yalnızca sunucunun doğruladığı anahtarla açar',()=>{
 const result={providers:[],items:[item]};
 assert.equal(resolvedComparisonItem(result,item.key),item);
 assert.equal(resolvedComparisonItem({...result,resolvedKey:item.key},'old'),item);
 assert.equal(resolvedComparisonItem({providers:[],items:[]},'old'),null);
 assert.throws(()=>resolvedComparisonItem(result,'old'));
 assert.throws(()=>resolvedComparisonItem({...result,resolvedKey:'unrelated'},item.key));
 assert.throws(()=>resolvedComparisonItem({...result,items:[item,item]},item.key));
 assert.throws(()=>resolvedComparisonItem({providers:[]},item.key));
});
test('Aynı kanaldaki her ilanın özgün SKU ve barkodu korunur, ortak kodla boşluk doldurulmaz',()=>{
 const html=productIdentifiers(item);
 assert.equal((html.match(/<th scope="row"/g)||[]).length,4);
 assert.match(html,/data-product-code-copy="mk-003-0004"/);
 assert.match(html,/data-product-code-copy="MK-003-0004\.2"/);
 assert.equal((html.match(/data-product-code-copy="0000123456789"/g)||[]).length,1);
 assert.match(html,/EAN <\/span><bdi[^>]*>0123456789012/);
 assert.match(html,/GTIN <\/span><bdi[^>]*>00123456789012/);
 assert.match(html,/Yeni &amp; Kanal/);
 assert.match(html,/data-product-code-copy="ab&lt;C&gt;&amp;&quot;D"/);
 assert.match(html,/Katalog kodu/);
 assert.match(html,/data-product-code-copy="P-300"/);
 assert.doesNotMatch(html,/ORTAK-|ab<C>/);
 assert.match(html,/PTT AVM<\/span><\/th><td>—<\/td><td>—<\/td>/);
 const comparison=marketplaceDetail({providers:[{name:'n11'}]},item,false);
 assert.match(comparison,/data-product-code-copy="mk-003-0004"/);
});
test('Kimlikler yalnız ilgili yetkiyle ve geçerli kaynak satırlarıyla görünür',()=>{
 for(const marketplaceIdentifiers of [null,{},[],[null,{}]])assert.equal(productIdentifiers({marketplaceIdentifiers}),'');
 for(const allowed of [true,false]){
  const capabilities={view:true,viewMarketplaceStocks:allowed};
  const settings={mode:'marketplace'};
  const html=inventoryView({admin:false,capabilities,query:'',data:{items:[item],settings}});
  assert.equal(html.includes('data-product-open="k42"'),allowed);
  assert.equal(html.includes('aria-haspopup="dialog"'),allowed);
  assert.equal(productInformation({capabilities,item,settings}).includes('mk-003-0004'),allowed);
  assert.doesNotMatch(html,/mk-003-0004/);
  const files=fileCenterProducts({items:[{...item,name:item.title}],page:0,pageSize:10,total:1},{allowIdentifiers:allowed});
  assert.equal(files.includes('data-file-center-codes="k42"'),allowed);
  assert.match(files,/data-file-center-copy-order/);
  assert.doesNotMatch(files,/mk-003-0004/);
 }
});
