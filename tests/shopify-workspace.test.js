import test from 'node:test';
import assert from 'node:assert/strict';
import {shopifyContent,shopifySales,shopifySections,shopifyNoticeSection} from '../public/shopify-workspace.js';
import {productsTable} from '../public/shopify-products.js';
import {ordersView} from '../public/orders-view.js';
import {managementOrderProviderOptions} from '../public/management-orders-view.js';
import {analysisShell} from '../public/report-view.js';
import {healthResult} from '../public/connection-health.js';

function workspace(role='admin'){
 return {company:7,month:'2026-12',view:'shopify',user:{id:3,role},data:{company:{id:7},shopifyAvailable:true,
  channels:[{name:'Shopify'}],workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}};
}

test('Shopify sekmeleri kişisel yetkiye ve mağaza kapsamına bağlıdır',()=>{
 const admin=workspace(),client=workspace('client');
 assert.deepEqual(shopifySections(admin).map(([id])=>id),['sales','fileCenter','archive','orders','returns','analytics','payments','connections']);
 assert.deepEqual(shopifySections(client).map(([id])=>id),['orders']);
 assert.doesNotMatch(shopifyContent(client),/data-shopify-settings|Dosya Merkezi|Hakedişler/);
 admin.data.workspaceAccess.setupOptions={live:[]};
 assert.doesNotMatch(shopifyContent(admin),/Dosya Merkezi/);
 admin.company=8;
 assert.equal(shopifyContent(admin),'');
});

test('Shopify bildirimleri yalnızca doğru mağazanın yetkili sekmesine gider',()=>{
 const client=workspace('client'),admin=workspace();
 const order={type:'order',shopifySection:'orders',companyId:7};
 const payment={type:'operation',shopifySection:'payments',companyId:7};
 assert.equal(shopifyNoticeSection(client,order),'orders');
 assert.equal(shopifyNoticeSection(client,payment),null);
 assert.equal(shopifyNoticeSection(admin,payment),'payments');
 assert.equal(shopifyNoticeSection(admin,{...order,companyId:8}),null);
 assert.equal(shopifyNoticeSection(admin,{...payment,shopifySection:'orders'}),null);
 admin.data.shopifyAvailable=false;
 assert.equal(shopifyNoticeSection(admin,order),null);
});

test('Sipariş ve rapor seçimleri kanal kapsamının dışına çıkmaz',()=>{
 const data={directProviders:{shopify:'Shopify',amazontr:'Amazon Türkiye'},items:[],total:0,page:0};
 for(const render of [provider=>managementOrderProviderOptions(data,provider),provider=>ordersView({data,provider,page:0,from:'2026-12-01',to:'2026-12-12'})]){
  assert.doesNotMatch(render('all'),/shopify/i);
  assert.match(render('shopify'),/value="shopify"/);
  assert.doesNotMatch(render('shopify'),/value="all"|Amazon Türkiye/);
 }
 const state=workspace(),report=analysisShell(state);
 assert.equal(state.reportFilters.channel,'Shopify');
 assert.doesNotMatch(report,/Tüm pazaryerleri/);
});

test('Bağlantı kontrolünde diğer kanallar ve Shopify ayrı görüntülenir',()=>{
 const report={company:{id:7,name:'Test'},items:['n11','Shopify'].map(channel=>({companyId:7,companyName:'Test',channel,direct:true,active:false,services:{}}))};
 for(const admin of [true,false]){
  const regular=healthResult(report,'',{admin}),dedicated=healthResult(report,'',{admin,shopify:true});
  assert.match(regular,/alt="n11"/);
  assert.doesNotMatch(regular,/shopify/i);
  assert.match(dedicated,/alt="Shopify"/);
  assert.doesNotMatch(dedicated,/alt="n11"/);
 }
});

test('Yetkisiz ciro gizlenir, diğer kanal satışları özete eklenmez',()=>{
 const data={sales:[{channel:'n11',orders:99},{channel:'Shopify',grossCents:3400,orders:2}],sensitiveVisibility:{turnover:false}};
 const result=shopifySales(data);
 assert.match(result,/<dd>2<\/dd>/);
 assert.doesNotMatch(result,/99|₺|ciro/);
 assert.match(shopifySales({sales:[]}),/kayıt|kaydı/);
});

test('Ürün listesi barkodu, sıfır stoğu ve indirme iznini korur',()=>{
 const page={currency:'TRY',items:[{name:'<test>',sku:'001',barcode:'001700',quantity:0,price:'17.34',status:'ACTIVE'}]};
 const table=productsTable(page,1,false);
 assert.match(table,/&lt;test&gt;.*\s*<td>001<\/td><td>001700<\/td><td>0<\/td>/);
 assert.doesNotMatch(table,/data-shopify-download|<test>/);
 assert.match(productsTable(page,1,true),/data-shopify-download/);
});
