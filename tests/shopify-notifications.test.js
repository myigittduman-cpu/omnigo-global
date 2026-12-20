import test from 'node:test';
import assert from 'node:assert/strict';
import {notificationList} from '../public/notification-view.js';
import {notificationView} from '../public/notification-destination.js';

test('Shopify bildirimleri zil geçmişinde marka ve logo olmadan kalır',()=>{
 const payout={type:'operation',provider:'portal',payoutChannel:'Shopify',payoutDate:'2026-12-20'};
 const items=[
  {...payout,id:1,events:['upcoming_payout_amount_changed']},
  {...payout,id:2,events:['payment_updated'],operation:'approval_overdue',message:'Shopify’dan beklenen ödeme'},
  {id:3,type:'order',provider:'shopify'},
  {...payout,id:4,payoutChannel:'n11',events:['upcoming_payout_amount_changed']},
 ];
 const html=notificationList({items});
 assert.equal((html.match(/data-notification="/g)||[]).length,4);
 assert.doesNotMatch(html,/shopify/i);
 assert.match(html,/hakediş tutarı değişti/);
 assert.match(html,/Hakediş onayı bekleniyor/);
 assert.match(html,/n11/);
});

test('Bildirim hedefi yalnızca desteklenen iki sekmeyi kabul eder',()=>{
 for(const role of ['admin','client']){
  for(const [type,shopifySection] of [['operation','payments'],['order','orders']]){
   assert.equal(notificationView({view:'shopify',type,shopifySection},role),'shopify');
  }
  assert.equal(notificationView({view:'shopify',type:'operation',shopifySection:'connections'},role),null);
  assert.equal(notificationView({view:'shopify',type:'operation',shopifySection:'orders'},role),null);
  assert.equal(notificationView({view:'shopify',type:'support',shopifySection:'payments'},role),null);
  assert.equal(notificationView({url:'/?view=shopify',type:'operation'},role),null);
 }
});
