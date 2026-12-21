import test from 'node:test';
import assert from 'node:assert/strict';
import {priceResultLabel} from '../public/marketplace-price-group.js';
import {resultStatus} from '../public/marketplace-transfer-progress.js';

const legacy={state:'failed',message:'Kullanıcı isteğiyle fiyat gönderimi durduruldu.'};

test('Yalnız sunucunun iptal olarak doğruladığı fiyat gönderimi iptal etiketi alır',()=>{
 assert.equal(priceResultLabel({state:'cancelled'}),'İptal edildi');
 for(const receipt of [null,''])assert.equal(priceResultLabel({...legacy,receipt}),'Başarısız');
});

test('Alındı kaydı bulunan veya gönderim durumu bilinmeyen hatalar iptal sayılmaz',()=>{
 for(const row of [legacy,{...legacy,receipt:'price-2'},{...legacy,receipt:' '},{...legacy,receipt:null,message:'Pazaryeri reddetti.'}])
  assert.equal(priceResultLabel(row),'Başarısız');
 assert.equal(priceResultLabel({...legacy,state:'uncertain',receipt:null}),'Kontrol gerekiyor');
 assert.equal(priceResultLabel({state:'succeeded'}),'Fiyat doğrulandı');
});

test('Fiyat doğrulansa da stok farkı sonuçlarda ve son fiyat kaydında görünür',()=>{
 const message='Stok 7 adetten 6 adede değişti.';
 const price={state:'succeeded',kind:'price',sku:'<SKU-1>',message};
 const row={state:'succeeded',details:[price]};
 assert.equal(priceResultLabel(price),'Fiyat doğrulandı · '+message);
 const html=resultStatus(row,false);
 assert.match(html,/Fiyat doğrulandı · Stoğu kontrol edin/);
 assert.match(html,/&lt;SKU-1&gt; · Stok 7 adetten 6 adede değişti/);
 assert.doesNotMatch(html,/data-tone="success"|<SKU-1>/);
 assert.match(resultStatus({...row,details:[{...price,message:null}]},false),/data-tone="success"/);
 assert.match(resultStatus({...row,details:[{...price,kind:'stock'}]},false),/data-tone="success"/);
});
