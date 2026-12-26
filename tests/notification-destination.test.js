import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {notificationView,hasNotificationDetail,marketplaceChangeDestination} from '../public/notification-destination.js';
import {workspaceToken} from '../public/workspace-context.js';
import {categoryForNotification} from '../public/notification-category.js';
import {notificationList} from '../public/notification-view.js';
import {operationNotificationTitle,operationNotificationDetail} from '../public/operation-notification.js';

const change={
 type:'operation',id:78,companyId:1,events:['marketplace_product_changed'],
 message:'n11 · TEST-1 · Güncellendi · Fiyat, Stok',
 marketplaceChange:{companyId:1,auditId:91,provider:'n11',productKey:'b'.repeat(64),title:'Kahve <ürün>',sku:'TEST-1'}
};
test('Ürün değişikliği zilde stok grubunda ürün adı, pazaryeri, kod ve değişen alanlarıyla görünür',()=>{
 assert.equal(categoryForNotification(change),'stocks');
 const list=notificationList({items:[change]},'','all','stocks',true);
 assert.match(list,/data-notification="operation:78"/);
 assert.match(list,/Kahve &lt;ürün&gt;/);
 assert.match(list,/n11 · TEST-1 · Güncellendi · Fiyat, Stok/);
 assert.doesNotMatch(list,/Sipariş|<ürün>/);
 assert.doesNotMatch(notificationList({items:[change]},'','all','marketplaces',true),/operation:78/);
 assert.equal(operationNotificationTitle(change),'Pazaryeri ürün bilgileri değişti');
});
test('Satış bildirimi yalnız pazaryeri grubunda görünür ve tüm kanallar için erken başarı bildirmez',()=>{
 const sale={...change,saleStock:{orderNumber:'TEST-314',count:1,source:'n11',target:0,status:'pending',channels:[]}};
 assert.equal(categoryForNotification(sale),'marketplaces');
 const list=notificationList({items:[sale]},'','all','marketplaces',true);
 assert.match(list,/Satış nedeniyle stok 1 adet azaldı\. Diğer pazaryerlerinde aktarım sorunu olursa ayrıca bildirilecek\./);
 assert.doesNotMatch(list,/tüm pazaryerlerinde|Güncellenemeyen|Fiyat, Stok/);
 assert.doesNotMatch(notificationList({items:[sale]},'','all','stocks',true),/operation:78/);
 assert.match(operationNotificationDetail(sale),/TEST-314/);
 assert.match(operationNotificationDetail({...sale,stockOrderId:14}),/data-stock-order>TEST-314<\/button>/);
 assert.match(operationNotificationDetail(sale),/Satış sonrası stok<\/dt><dd>0<\/dd>/);
 assert.equal(notificationView(sale,'client'),null);
 const state={user:{role:'admin',id:2},company:2};
 assert.equal(marketplaceChangeDestination(sale,state,workspaceToken(state)),null);
});
test('Aktarım uyarısı başarısız kanalları nedenleriyle güvenli biçimde gösterir',()=>{
 const failure={...change,saleStock:{count:1,source:'n11',target:0,status:'failed',channels:[
  {provider:'<kanal>',status:'failed',quantity:1,reason:'<img onerror=alert(1)>'},
  {provider:'Teknosa',status:'failed',quantity:null,reason:'Doğrulama bekleniyor'},
  {provider:'Amazon',status:'verified',quantity:0},{provider:'PTT AVM',status:'pending',quantity:3}
 ]}};
 const list=notificationList({items:[failure]},'','all','marketplaces',true);
 const detail=operationNotificationDetail(failure);
 for(const html of [list,detail]){
  assert.match(html,/is-error">Güncellenemeyen pazaryeri var/);
  assert.doesNotMatch(html,/Amazon|PTT AVM|<img onerror|<kanal>|<ürün>|null adet/);
 }
 assert.match(detail,/&lt;kanal&gt;.*&lt;img onerror=alert\(1\)&gt;/);
 assert.match(detail,/Son okunan stok 1 adet/);
 assert.match(detail,/Teknosa.*Doğrulama bekleniyor/);
});
test('Değişiklik hedefi doğrulanmış stok kartı, işlem ve şirket bilgilerini korur',()=>{
 const state={user:{role:'admin',id:2},company:1},token=workspaceToken(state);
 const target=marketplaceChangeDestination(change,state,token);
 assert.equal(target.endpoint('/marketplace-changes?auditId=91'),'/inventory/marketplace-changes?auditId=91&company=1');
 assert.deepEqual(target.notice,change.marketplaceChange);
 assert.equal(target.current(),true);
 for(const invalid of [{companyId:2},{auditId:0},{productKey:'h'.repeat(64)},{provider:''},{provider:'Shopify'}]){
  assert.equal(marketplaceChangeDestination({...change,marketplaceChange:{...change.marketplaceChange,...invalid}},state,token),null);
 }
 assert.equal(marketplaceChangeDestination({...change,companyId:2},state,token),null);
 state.data={workspaceAccess:{grants:{inventory:{viewMarketplaceStocks:false}}}};
 assert.equal(target.current(),false);
 state.data=null;
 state.user.role='client';
 assert.equal(marketplaceChangeDestination(change,state,token),null);
 state.user.role='admin';
 state.contextRevision=1;
 assert.equal(target.current(),false);
 assert.equal(marketplaceChangeDestination(change,state,token),null);
});

test('Bildirim hedefi stok, iade ve hakediş sayfasını korur; müşteri yönetici sayfalarına yönlenmez',()=>{
 for(const view of ['payments','inventory','returns','orders','shipments','support','connections'])assert.equal(notificationView({view,type:'operation'},'admin'),view);
 assert.equal(notificationView({view:'payments',type:'order'},'client'),'payments');
 assert.equal(notificationView({url:'/?view=inventory&orderCompany=2',type:'operation'},'client'),'inventory');
 for(const view of ['returns','connections','customers','https://outside.test'])assert.equal(notificationView({view,type:'operation'},'client'),null);
 assert.equal(notificationView({},'client','channels'),'channels');
 assert.equal(notificationView({events:['payment_updated'],type:'operation'},'client'),'payments');
 assert.equal(hasNotificationDetail({noticeId:0}),false);
 assert.equal(hasNotificationDetail({noticeId:'8'}),true);
});

function handlerFixture(file,{role='client',allowed=['orders','payments','support'],allowDraftLeave=true,maintenance=false}={}){
 const source=fs.readFileSync(new URL('../'+file,import.meta.url),'utf8');
 const start=source.indexOf("window.addEventListener('omnigo-order-open'");
 const end=source.indexOf('\nwatchWebVersion(',start);
 assert.ok(start>=0&&end>start,'Bildirim işleyicisinin sınırları bulunmalı.');
 const calls=[],state={user:{role,companyId:1},company:1,companies:[{id:1},{id:2}],view:'orders'};
 let handler;
 vm.runInNewContext(source.slice(start,end),{
  window:{addEventListener:(_type,callback)=>handler=callback},state,notificationView,hasNotificationDetail,
  hasWorkspace:()=>true,customerCan:(_state,page)=>allowed.includes(page),
  canLeaveDialogDrafts:async()=>allowDraftLeave,portalMaintenanceBlocked:()=>maintenance,
  document:{querySelector:()=>({close:()=>calls.push('close')})},
  openPushDetail:async detail=>calls.push(['detail',detail.noticeId]),
  navigate:async view=>{calls.push(['navigate',view]);return allowDraftLeave&&allowed.includes(view);},
  changeWorkspace:async(company,options)=>{calls.push(['switch',company,options.view]);return false;},
  notificationDialogClass:()=>null,toast:message=>calls.push(['error',message])
 });
 return {calls,dispatch:detail=>handler({detail})};
}

test('Pazaryeri değişikliklerinde aynı mağazadaki taslaklar korunur ve başka mağazaya yalnız yönetici geçebilir',async()=>{
 const item={...change,noticeId:change.id};
 for(const [role,companyId,allowDraftLeave,expected] of [
  ['admin',1,true,['close',['detail',78]]],['admin',1,false,[]],['admin',2,true,[['switch',2,'inventory']]],
  ['admin',3,true,[]],['client',1,true,[]]
 ]){
  const fixture=handlerFixture('public/app.js',{role,allowed:['inventory'],allowDraftLeave});
  await fixture.dispatch({...item,companyId});
  assert.deepEqual(fixture.calls,expected);
 }
});

test('Bakım açıkken bildirim sayfa veya mağaza değiştirmez',async()=>{
 const fixture=handlerFixture('public/app.js',{role:'admin',maintenance:true});
 await fixture.dispatch({companyId:2,view:'orders',type:'order',noticeId:9});
 assert.deepEqual(fixture.calls,[]);
});
for(const file of ['public/app.js','public/demo/app.js']){
 test(`${file}: açık müşteri penceresinde hakediş bildirimi siparişlere değil ödemelere gider`,async()=>{
  const fixture=handlerFixture(file);await fixture.dispatch({companyId:1,view:'payments',type:'order',noticeId:0});
  assert.deepEqual(fixture.calls[0],['navigate','payments']);assert.equal(fixture.calls.some(call=>Array.isArray(call)&&call[1]==='orders'),false);
 });
 test(`${file}: ayrıntı mevcut sayfayı korur, kaydedilmemiş veri ve firma sınırı geçerlidir`,async()=>{
  const fixture=handlerFixture(file);await fixture.dispatch({companyId:1,view:'orders',type:'order',noticeId:9});
  assert.deepEqual(fixture.calls,['close',['detail',9]]);
  const blocked=handlerFixture(file,{allowDraftLeave:false});await blocked.dispatch({companyId:1,view:'orders',type:'order',noticeId:9});assert.deepEqual(blocked.calls,[]);
  const other=handlerFixture(file);await other.dispatch({companyId:2,view:'payments',type:'order',noticeId:0});assert.deepEqual(other.calls,[]);
  const hidden=handlerFixture(file);await hidden.dispatch({companyId:1,view:'returns',type:'operation',noticeId:9});assert.deepEqual(hidden.calls,[]);
 });
 test(`${file}: yönetici başka müşteri stok/iade hedefine doğru sayfayla geçer`,async()=>{
  for(const view of ['inventory','returns']){
   const fixture=handlerFixture(file,{role:'admin'});await fixture.dispatch({companyId:2,view,type:'operation',noticeId:9});
   assert.deepEqual(fixture.calls[0],['switch',2,view]);
  }
 });
 test(`${file}: ilk açılış ve service worker hedef sayfasını taşır`,()=>{
  const source=fs.readFileSync(new URL('../'+file,import.meta.url),'utf8');
  assert.match(source,/state\.view=notificationView\(\{view:new URL\(location.href\)\.searchParams\.get\('view'\),type:new URL\(location.href\)\.searchParams\.get\('noticeType'\)\},'admin','orders'\)/);
  assert.match(source,/view:event\.data\.view,noticeId:event\.data\.noticeId/);
 });
}
