import {test} from 'node:test';
import assert from 'node:assert/strict';
import {clientSummaryDestination,notificationView} from '../public/notification-destination.js';
import {notificationList} from '../public/notification-view.js';

const summary={clientSummary:true,companyId:9,type:'operation',id:12,noticeId:88,view:'inventory',message:'Yeni <ürün>',actorName:'Hidden',buyerName:'Hidden'};
const client={user:{role:'client',companyId:9},company:9};
test('Mağaza özetlerinde yalnız güvenli mesaj gösterilir',()=>{
 for(const type of ['order','shipment','user','operation']){
  const row=notificationList({items:[{...summary,type}]});
  assert.match(row,/Yeni &lt;ürün&gt;/);
  assert.doesNotMatch(row,/Hidden|<ürün>|undefined/);
 }
});
test('Mağaza özeti yalnız yetkili sayfayı açar ve yönetici kaydının kimliğini taşımaz',()=>{
 for(const view of ['orders','returns','shipments','deliveries','inventory','support']){
  const state={...client,data:{workspaceAccess:{pages:{[view]:'shown'},grants:{[view]:{view:true,viewReturnedRecords:true}}}}};
  const target=clientSummaryDestination({...summary,view},state);
  assert.equal(notificationView(target,'client'),view);
  assert.deepEqual(Object.keys(target).sort(),['companyId','type','view']);
  state.data.workspaceAccess.grants[view].view=false;
  assert.equal(clientSummaryDestination({...summary,view},state),null);
 }
 assert.equal(notificationView({view:'returns',type:'order',noticeId:9},'client'),null);
 for(const override of [{companyId:8},{clientSummary:false},{view:'connections'},{view:'https://example.org'}]){
  assert.equal(clientSummaryDestination({...summary,...override},client),null);
 }
 assert.equal(clientSummaryDestination(summary,{...client,user:{companyId:8,role:'client'}}),null);
 assert.equal(clientSummaryDestination(summary,{...client,user:{companyId:9,role:'admin'}}),null);
});
