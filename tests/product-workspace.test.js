import test from 'node:test';
import assert from 'node:assert/strict';
import {productInformation,productReadOnlyPrices,productWorkspaceShell,productPriceSummary} from '../public/product-workspace-view.js';
import {transferState,transferTable} from '../public/transfer-status.js';
import {productTrail} from '../public/product-workspace.js';
import {watchProductReads} from '../public/product-identifiers.js';

test('Geri düğmesi yalnız ziyaret edilen yetkili ürün ekranlarına döner',()=>{
 const allowed=()=>true;
 for(const first of ['prices','listings','configuration']){
  const trail=productTrail();
  trail.enter(first);trail.enter(first);
  assert.equal(trail.back(allowed),null);
 }
 const trail=productTrail();
 trail.enter('menu');trail.enter('transfers');trail.enter('prices');
 assert.equal(trail.hasPrevious(allowed),true);
 assert.equal(trail.hasPrevious(()=>false),false);
 assert.equal(trail.current(),'prices');
 assert.equal(trail.back(allowed),'transfers');
 assert.equal(trail.back(allowed),'menu');
 trail.enter('configuration');trail.enter('media');
 assert.equal(trail.back(allowed),'configuration');
 trail.enter('history');trail.enter('prices');
 assert.equal(trail.back(key=>key!=='history'),'configuration');
 assert.equal(trail.back(allowed),'menu');
 assert.equal(trail.back(allowed),null);
});

test('Ürün kartı yalnız kendi mağazasını yeniler, düzenleme bitmeden veya eski istekle içerik değiştirmez',async t=>{
 const globals={window:globalThis.window,document:globalThis.document};
 Object.assign(globalThis,{window:new EventTarget(),document:new EventTarget()});
 t.mock.timers.enable({apis:['setTimeout']});
 const reads=[],painted=[];
 let editing=false,current=true;
 const watcher=watchProductReads({company:4,current:()=>current,ready:()=>!editing,
  read:signal=>{const task=Promise.withResolvers();reads.push({...task,signal});return task.promise;},
  apply:result=>painted.push(result),fail:assert.fail});
 t.after(()=>{watcher.dispose();Object.assign(globalThis,globals);});
 const change=company=>{
  window.dispatchEvent(new CustomEvent('omnigo-inventory-changed',{detail:{company}}));
  t.mock.timers.tick(100);
 };
 const finish=async index=>{reads[index].resolve(index);await Promise.resolve();};
 change(3);assert.equal(reads.length,0);
 change(4);change(4);
 assert.equal(reads[0].signal.aborted,true);
 await finish(0);editing=true;await finish(1);
 t.mock.timers.tick(800);assert.equal(reads.length,2);
 editing=false;t.mock.timers.tick(800);await finish(2);
 assert.deepEqual(painted,[2]);
 change(4);current=false;await finish(3);
 current=true;change(4);watcher.dispose();await finish(4);
 change(4);assert.equal(reads.length,5);
 assert.deepEqual(painted,[2]);
});

const item={key:'a'.repeat(64),title:'Tam <ürün> adı',sku:'SKU&1',barcode:'123',quantity:7,totalQuantity:7,updated:'2026-11-29T00:00:00Z',marketplaceStocks:[{provider:'n11',sku:'SKU&1',quantity:0,offerPriceCents:123456,health:'current',saleActive:false}]};
const base={item,settings:{mode:'horoz'},capabilities:{view:true}};
test('ürün kartı tam kimliği güvenle gösterir ve yalnız onaylı dört bölümü sunar',()=>{
 const shell=productWorkspaceShell(item),info=productInformation(base);
 for(const title of ['Ürün Bilgileri','Fiyat / Stok','Hareketler','Aktarım Durumu'])assert.ok(shell.includes(title));
 assert.ok(shell.indexOf('data-product-tab="prices"')<shell.indexOf('data-product-tab="information"'));
 assert.match(shell,/data-product-tab="prices"[^>]*aria-selected="true"/);
 assert.match(info,/<table/);assert.doesNotMatch(info,/<dl/);
 assert.match(info,/Tam &lt;ürün&gt; adı/);assert.match(info,/SKU&amp;1/);
 assert.doesNotMatch(shell+info,/Varyant|çoklu depo|rekabet fiyatı|ilan aç|Kargo süresi/i);
});
test('salt okunur fiyat görünümü maliyet ve satış iznini ayrı tutar',()=>{
 const hidden=productReadOnlyPrices(base);assert.doesNotMatch(hidden,/Ortak alış fiyatı|Satış fiyatı|1.234|data-product-purchase/);
 const stock=productReadOnlyPrices({...base,capabilities:{viewMarketplaceStocks:true}});assert.match(stock,/<td>0<\/td>/);assert.doesNotMatch(stock,/Satış fiyatı|1.234/);
 const price=productReadOnlyPrices({...base,item:{...item,purchasePriceCents:0},capabilities:{viewPurchasePrice:true,viewSales:true,viewMarketplaceStocks:true}});
 assert.ok(price.indexOf('Bu görünüm')>price.indexOf('</table>'));
 assert.match(price,/Ürün bazlı fiyat/);assert.match(price,/Gönderim kapalı/);assert.doesNotMatch(price,/data-product-local-price/);
 assert.match(price,/Satış fiyatı/);assert.match(price,/1.234/);assert.match(price,/0,00/);assert.doesNotMatch(price,/data-product-purchase/);
 const edit=productReadOnlyPrices({...base,capabilities:{viewPurchasePrice:true,editPurchasePrice:true}});assert.match(edit,/data-product-purchase/);
 assert.doesNotMatch(productReadOnlyPrices({...base,item:{...item,removed:true},capabilities:{viewPurchasePrice:true,editPurchasePrice:true}}),/data-product-purchase/);
});
test('aktarımı olmayan ürün başarı olarak gösterilmez',()=>{
 assert.match(transferTable({items:[]}),/Kayıtlı stok veya fiyat aktarımı bulunmuyor/);
 assert.match(transferState({state:'queued'}),/data-tone="waiting".*Sırada/);
 assert.match(transferState({state:'succeeded'}),/data-tone="success".*Aktarıldı/);
 assert.match(transferState({state:'rejected'}),/data-tone="error".*Reddedildi/);
});

test('stok sayımı yalnız izinli, görünür ve elle sayım destekleyen ürün kartında açılır',()=>{
 const rights={...base,capabilities:{editStock:true}};
 assert.match(productPriceSummary(rights),/data-product-stock/);
 for(const item of [{...base.item,removed:true},{...base.item,pending:true}])assert.doesNotMatch(productPriceSummary({...rights,item}),/data-product-stock/);
 assert.doesNotMatch(productPriceSummary({...rights,settings:{mode:'marketplace'}}),/data-product-stock/);
 assert.doesNotMatch(productPriceSummary(base),/data-product-stock/);
 assert.match(productPriceSummary({...rights,item:{...item,storeQuantity:3,totalQuantity:10},settings:{mode:'both'}}),/Mağaza stoğu[\s\S]*3 adet[\s\S]*Toplam stok[\s\S]*10 adet/);
});
