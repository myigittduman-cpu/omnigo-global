import test from 'node:test';
import assert from 'node:assert/strict';
import {shopifyContent,shopifySales,shopifySections,shopifyNoticeSection} from '../public/shopify-workspace.js';
import {productsTable} from '../public/shopify-products.js';
import {ordersView} from '../public/orders-view.js';
import {managementOrdersShell} from '../public/management-orders-view.js';
import {analysisShell} from '../public/report-view.js';
import {healthResult} from '../public/connection-health.js';
import {bindTablePageActions} from '../public/table-page-actions.js';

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

test('Shopify çıktı alanı her iki rolde sekmelerin altında, değişen içerikten bağımsızdır',()=>{
 for(const role of ['admin','client']){
  const html=shopifyContent(workspace(role));
  assert.match(html,/class="shopify-toolbar"[\s\S]+class="shopify-actions"[\s\S]+data-shopify-panel>\s*<div data-shopify-output><\/div>\s*<div data-shopify-view>/);
  assert.equal(html.match(/data-shopify-output/g).length,1);
 }
});

test('Shopify tablo çıktısı başlığı kaydırmadan sekmeler arasında eklenir ve kaldırılır',t=>{
 let notify,sync,hasTable=false,loading=false,toolbar;
 const observer=globalThis.MutationObserver,raf=globalThis.requestAnimationFrame;
 t.after(()=>{
  if(observer)globalThis.MutationObserver=observer;else delete globalThis.MutationObserver;
  if(raf)globalThis.requestAnimationFrame=raf;else delete globalThis.requestAnimationFrame;
 });
 globalThis.MutationObserver=class {constructor(fn){notify=fn;}observe(){}disconnect(){}};
 globalThis.requestAnimationFrame=fn=>{sync=fn;return 1;};
 const output={
  append(element){assert.equal(toolbar,undefined);toolbar=element;element.parentElement=output;element.isConnected=true;}
 };
 const ownerDocument={
  defaultView:{getComputedStyle:()=>({visibility:'visible'})},
  createElement:()=>({content:{firstElementChild:{classList:{add(){}},removeAttribute(){},remove(){toolbar=undefined;}}}})
 };
 const table={tHead:{},tBodies:[{}],parentElement:{closest:()=>null},getClientRects:()=>[{}],ownerDocument};
 const main={ownerDocument,isConnected:true,addEventListener(){},
  querySelector:selector=>selector==='[data-shopify-output]'?output:selector==='[data-file-center-result][aria-busy=true]'&&loading,
  querySelectorAll:selector=>selector==='table'&&hasTable?[table]:[]
 };
 bindTablePageActions({querySelector:()=>main},workspace());
 sync();
 assert.equal(toolbar,undefined);
 const update=()=>{notify([{type:'attributes'}]);sync();};
 hasTable=true;update();
 assert.equal(toolbar.parentElement,output);
 const existing=toolbar;
 update();assert.equal(toolbar,existing);
 loading=true;update();assert.equal(toolbar,undefined);
 loading=false;update();assert.equal(toolbar.parentElement,output);
 hasTable=false;update();assert.equal(toolbar,undefined);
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
 // The status and province selectors can each offer "all" independently of the provider.
 const choices=(html,name)=>{
  const matches=[...html.matchAll(/<select\b[^>]*\bname="([^"]+)"[^>]*>([\s\S]*?)<\/select>/g)].filter(match=>match[1]===name);
  assert.equal(matches.length,1,name);
  return [...matches[0][2].matchAll(/<option\b[^>]*\bvalue="([^"]*)"[^>]*>([^<]*)<\/option>/g)].map(([,value,label])=>[value,label]);
 };
 for(const render of [managementOrdersShell,ordersView]){
  const model={data,status:'all',province:'all',query:'',page:0,from:'2026-12-01',to:'2026-12-12'};
  const regular=render({...model,provider:'all'}),dedicated=render({...model,provider:'shopify'});
  assert.doesNotMatch(regular,/shopify/i);
  const channels=choices(regular,'provider');
  assert.ok(channels.some(([id])=>id==='all'));
  assert.ok(channels.some(([id])=>id==='amazontr'));
  assert.deepEqual(choices(dedicated,'provider'),[['shopify','Shopify']]);
  assert.ok(choices(dedicated,'status').some(([id])=>id==='all'));
  assert.deepEqual(choices(dedicated,'status'),choices(regular,'status'));
 }
 const state=workspace(),report=analysisShell(state);
 assert.equal(state.reportFilters.channel,'Shopify');
 assert.deepEqual(choices(report,'channel'),[['Shopify','Shopify']]);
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
