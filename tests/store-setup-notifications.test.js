import test from 'node:test';
import assert from 'node:assert/strict';
import {categoryForNotification} from '../public/notification-category.js';
import {operationNotificationDetail,operationNotificationLabel,operationNotificationTitle} from '../public/operation-notification.js';
import {notificationView} from '../public/notification-destination.js';
import {canInterruptWithNotification} from '../public/mobile-notification-policy.js';

test('Setup notifications display separate start, issue and completion texts',()=>{
 for(const [event,title,detail] of [
  ['store_setup_started','Mağaza aktarımı başladı','ilk aktarımı başlatıldı'],
  ['store_setup_issue','Mağaza aktarımında sorun oluştu','bağlantı bilgilerini kontrol edin'],
  ['store_setup_completed','Mağaza kurulumu tamamlandı','canlı veri aktarımları doğrulandı']
 ]){
  const item={events:[event],type:'operation',createdAt:'2026-12-28T08:00:00Z'};
  assert.equal(operationNotificationTitle(item),title);
  assert.equal(operationNotificationLabel(item),title);
  assert.ok(operationNotificationDetail(item).includes(detail));
  assert.equal(categoryForNotification(item),'marketplaces');
  assert.equal(notificationView(item,'admin'),'overview');
  assert.equal(canInterruptWithNotification(item),true);
 }
});
