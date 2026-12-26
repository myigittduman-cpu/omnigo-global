import assert from 'node:assert/strict';
import test from 'node:test';
import {bindWebsiteOrderLinks} from '../public/website-order-links.js';
import {ordersView} from '../public/orders-view.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {customerPageVisible} from '../public/customer-access.js';
import {managementOrderRows,managementOrdersShell,managementOrdersPager} from '../public/management-orders-view.js';

test('Amazon sipariş tutarı ve sevkiyat durumu, müşteri bilgisi gelmediğinde de görünür',()=>{
 const rows=managementOrderRows([{id:-1,externalId:'403-0000000-0000000',provider:'Amazon Türkiye',
  state:'SHIPPING',displayRowStatus:'',grossCents:169900,products:[{sku:'SKU',title:'Test ürünü',quantity:1}]}]);
 assert.match(rows,/Alıcı bilgisi aktarılmadı/);
 assert.match(rows,/Sipariş tutarı/);
 assert.match(rows,/Sevk bekliyor/);
 assert.match(rows,/data-shipment-copy="grossCents"/);
 assert.doesNotMatch(rows,/data-shipment-copy="invoiceCents"/);
});

test('Pazaryeri filtresi mağazanın yeni sipariş kaynaklarını kayıt olmasa da gösterir',()=>{
 const data={total:0,directProviders:{amazontr:'Amazon Türkiye',ciceksepeti:'Çiçeksepeti',mediamarkt:'MediaMarkt Türkiye'}};
 const model={query:'',provider:'ciceksepeti',province:'all'};
 const shell=managementOrdersShell({...model,data});
 assert.match(shell,/<option value="amazontr"\s*>Amazon Türkiye<\/option>/);
 assert.match(shell,/<option value="ciceksepeti" selected>Çiçeksepeti<\/option>/);
 assert.match(shell,/<option value="mediamarkt"\s*>MediaMarkt Türkiye<\/option>/);
 assert.doesNotMatch(managementOrdersShell(model),/value="amazontr"/);
});

test('Yönetim grubunda Siparişler, Pazaryeri Soruları’ndan önce gelir ve müşteri izni korunur',()=>{
 const names={orders:'Siparişler',inventory:'Stok Yönetimi',customers:'Mağazalar',overview:'Genel bakış',fileCenter:'Dosya Merkezi'};
 const state={company:2,user:{role:'admin'},view:'orders',data:{workspaceAccess:{pages:{orders:'hidden'},grants:{orders:{view:false}},setupOptions:{}}}};
 const nav=workspaceNavigation(names,state);
 const management=nav.split('data-menu-group="management"')[1].split('</section>')[0];
 assert.deepEqual([...management.matchAll(/data-nav="([^"]+)"/g)].map(match=>match[1]),['overview','fileCenter','orders','inbox']);
 assert.equal((nav.match(/data-nav="orders"/g)||[]).length,1);
 const client={...state,user:{role:'client',companyId:2}};
 assert.equal(customerPageVisible(client,'orders'),false);
 assert.doesNotMatch(workspaceNavigation(names,client),/data-nav="orders"/);
});

test('Teslimat adresleri doğru alıcılarla eşleşir, siparişin toplamı yalnız bir kere yazılır',()=>{
 const order={id:33,orderNumbers:['S-10'],createdAt:'2026-11-18T08:15:00+03:00',provider:'n11',displayRowStatus:'invoiced',invoiceCents:2000000,
  products:[{productCode:'SKU-1',title:'Ürün <1>',quantity:2}],destinations:[
   {recipientName:'Ayşe',email:'ayse@example.invalid',phone:'123',deliveryAddress:'Birinci Cadde',province:'Ankara',district:'Mamak',invoiceType:'Bireysel'},
   {recipientName:'Ali',phone:'456',deliveryAddress:'İkinci Cadde',province:'Kayseri',district:'Talas',invoiceType:'Kurumsal'}]};
 const rows=managementOrderRows([order]);
 assert.match(rows,/Ayşe[\s\S]*?ayse@example\.invalid[\s\S]*?Mamak \/ Ankara[\s\S]*?Ali[\s\S]*?Talas \/ Kayseri/);
 assert.equal((rows.match(/management-order-amount/g)||[]).length,1);
 assert.equal((rows.match(/data-order-detail=/g)||[]).length,1);
 assert.match(rows,/<\/details><button[^>]+data-shipment-copy="productCode"/);
 assert.match(rows,/2 adet/);assert.match(rows,/Ürün &lt;1&gt;/);
 assert.deepEqual([...rows.matchAll(/data-shipment-copy="([^"]+)" data-shipment-copy-value="([^"]+)"/g)].map(match=>match.slice(1)),[
  ['orderNumber','S-10'],['recipientName','Ayşe'],['productCode','SKU-1'],['deliveryAddress','Birinci Cadde\nMamak / Ankara'],
  ['billingType','Bireysel'],['invoiceCents','₺20.000,00'],['recipientName','Ali'],['deliveryAddress','İkinci Cadde\nTalas / Kayseri'],['billingType','Kurumsal'],
 ]);
 for(const tone of ['cancelled','completed','shipped','invoiced'])assert.ok(managementOrderRows([{...order,displayRowStatus:tone}]).includes('shipment-row-'+tone));
 const withoutAmount=managementOrderRows([{...order,invoiceCents:null}]);
 assert.match(withoutAmount,/management-order-amount" rowspan="2">—/);
 assert.doesNotMatch(withoutAmount,/data-shipment-copy="invoiceCents"/);
 assert.match(managementOrdersShell({query:'',provider:'all',province:'all'}),/name="query"[\s\S]*name="provider"[\s\S]*name="province"/);
 assert.doesNotMatch(rows,/Fatura adresi/);
 assert.match(managementOrdersPager({page:1,pageSize:25,total:26}),/data-orders-page="2" disabled/);
});

test('Shared website orders use the existing provider filter on both portals and stay out of Shopify',()=>{
 const data={items:[],total:0,sync:[],directProviders:{website:'Web sitesi'}};
 for(const render of [managementOrdersShell,ordersView]){
  const model={query:'',provider:'website',province:'all',status:'all',page:0,data};
  assert.match(render(model),/<option value="website" selected>Web sitesi<\/option>/);
  assert.doesNotMatch(render({...model,provider:'shopify'}),/value="website"/);
  assert.doesNotMatch(render({...model,provider:'all',data:{...data,directProviders:{}}}),/value="website"/);
 }
});

test('Website management links preserve the active store without requesting a duplicate order list',async()=>{
 const oldDocument=globalThis.document,oldFetch=globalThis.fetch;
 const calls=[],nodes=[],state={user:{id:42,role:'admin'},company:7,view:'orders'};
 const root={isConnected:true,before:node=>nodes.push(node)};
 try{
  globalThis.document={createElement:()=>({})};
  globalThis.fetch=async url=>{
   calls.push(url);
   return {ok:true,json:async()=>({items:[{key:'a'.repeat(32),brand:'Site <1>',sharedStock:true},{key:'b'.repeat(32),brand:'Other',sharedStock:false}]})};
  };
  await bindWebsiteOrderLinks(root,state);
  assert.deepEqual(calls,['/api/websites?company=7']);
  assert.equal(nodes.length,1);
  assert.ok(nodes[0].innerHTML.includes('/website-orders.html?company=7&amp;site='+'a'.repeat(32)));
  assert.match(nodes[0].innerHTML,/Site &lt;1&gt;/);
  assert.doesNotMatch(nodes[0].innerHTML,/<table|Other/);
  const pending=bindWebsiteOrderLinks(root,state);
  state.company=8;
  await pending;
  assert.equal(nodes.length,1);
 }finally{
  globalThis.fetch=oldFetch;
  if(oldDocument===undefined)delete globalThis.document;else globalThis.document=oldDocument;
 }
});
