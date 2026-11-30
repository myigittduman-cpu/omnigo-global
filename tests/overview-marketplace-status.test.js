import test from 'node:test';
import assert from 'node:assert/strict';
import {marketplaceConnectionLabel,overviewMarketplaceStatus} from '../public/overview-marketplace-status.js';

test('Mağazanın aktif seçilmesi bağlantının çalıştığı anlamına gelmez',()=>{
 for(const [status,label] of [['not_configured','Bağlantı kurulmadı'],['error','Aktarım hatası'],['retry','Yeniden deneniyor'],['stale','Güncel aktarım bekleniyor'],['missing_queue','Aktarım kuyruğu eksik'],['waiting','İlk aktarım bekleniyor']]){
  assert.equal(marketplaceConnectionLabel({active:true,status}),label);
 }
 assert.equal(marketplaceConnectionLabel({active:true,status:'ready'}),'Bağlı');
 assert.equal(marketplaceConnectionLabel({active:false,status:'ready'}),'Pasif');
 assert.equal(marketplaceConnectionLabel({pending:true}),'Kontrol ediliyor…');
 assert.equal(marketplaceConnectionLabel({active:true}),'Bağlantı kontrolü bekleniyor');
});

test('Sipariş çalışırken soru veya hakediş hatası durum etiketinde kaybolmaz',()=>{
 assert.equal(marketplaceConnectionLabel({active:true,status:'ready',services:{questions:{status:'error'}}}),'Kısmi aktarım sorunu');
 assert.equal(marketplaceConnectionLabel({active:true,status:'ready',services:{payouts:{status:'manual'},questions:{status:'inbox_open'}}}),'Bağlı');
 const html=overviewMarketplaceStatus([{channel:'PTT AVM',active:true,status:'not_configured',salesTurnoverCents:null}]);
 assert.match(html,/Bağlantı kurulmadı/);
 assert.doesNotMatch(html,/>Aktif</);
});
