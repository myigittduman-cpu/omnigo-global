import test from 'node:test';
import assert from 'node:assert/strict';
import {priceResultLabel} from '../public/marketplace-price-group.js';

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
