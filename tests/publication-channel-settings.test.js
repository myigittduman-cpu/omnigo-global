import test from 'node:test';
import assert from 'node:assert/strict';
import {loadPublicationSettings} from '../public/new-product-publication.js';

const url='/inventory/product-publication?company=4&productKey=test';
const channelMap=new Map([['n11',{}],['pttavm',{}]]);
const channel={
 provider:'n11',label:'n11',listing:true,stock:false,mode:'Katalog ve yeni ürün',identity:'Mevcut ilan',
 issue:'Stok izni <kapalı>',states:{approved:2,waiting:1,rejected:3,unknown:50}
};

function fixture(){
 const calls=[],controller=new AbortController(),retry={};
 const body={innerHTML:'',querySelector:()=>retry};
 const panel={hidden:true,isConnected:true,querySelector:()=>body};
 const read=(path,method,data,options)=>{
  const request=Promise.withResolvers();
  calls.push({...request,path,method,data,signal:options.signal});
  return request.promise;
 };
 const load=()=>loadPublicationSettings(panel,{url,channelMap,active:()=>panel.isConnected,signal:controller.signal,read});
 return {calls,controller,retry,body,panel,load};
}

test('batch settings use one scoped read for every visible channel and distinguish permissions from history',async()=>{
 const {calls,panel,body,controller,load}=fixture();
 const loaded=load();
 assert.equal(calls.length,1);
 assert.equal(calls[0].path,url+'&action=channel-settings');
 assert.equal(calls[0].method,'GET');
 assert.equal(calls[0].data,undefined);
 assert.equal(calls[0].signal,controller.signal);
 calls[0].resolve({channels:[channel,{...channel,provider:'pttavm',label:'PTT AVM',states:{}},{...channel,provider:'other',label:'Hidden'}]});
 await loaded;
 assert.equal(panel.hidden,false);
 assert.equal(body.innerHTML.match(/scope="row"/g).length,2);
 assert.match(body.innerHTML,/role="region" tabindex="0"/);
 assert.match(body.innerHTML,/İlan izni.*Stok izni/);
 assert.match(body.innerHTML,/Açık.*Kapalı/);
 assert.match(body.innerHTML,/Katalog ve yeni ürün.*Stok izni &lt;kapalı&gt;/);
 assert.match(body.innerHTML,/Kanal geçmişi · Tüm ürünler/);
 assert.match(body.innerHTML,/Mevcut ilan.*Aç\/kapat · —.*Bekleyen 1 · Onaylanan 2 · Reddedilen 3/);
 assert.doesNotMatch(body.innerHTML,/Hidden|unknown|<kapalı>|başarılı/);
});

test('channel rules and software support stay distinct from grants and live results in six columns',async()=>{
 const {calls,body,load}=fixture();
 const loaded=load();
 calls[0].resolve({channels:[
  {...channel,listing:null,stock:true,issue:'',toggle:false,media:'10 görsel <img>',priceRule:'Fiyat < 15 & liste'},
  {...channel,provider:'pttavm',label:'PTT AVM',listing:false,stock:null,toggle:true,media:'8 görsel',priceRule:'1 TL üzeri'}
 ]});
 await loaded;
 assert.equal(body.innerHTML.match(/scope="col"/g).length,6);
 assert.match(body.innerHTML,/Stok izni fiyat gönderimini doğrulamaz/);
 assert.match(body.innerHTML,/stok ve fiyatı koruyarak/);
 assert.match(body.innerHTML,/Yeni ilan ve görsel/);
 assert.match(body.innerHTML,/Fiyat güncelleme koşulu/);
 const [,n11,ptt]=body.innerHTML.split('<th scope="row">');
 assert.match(n11,/İlan izni · İlk deneme.*Stok izni · Açık/);
 assert.match(n11,/Aç\/kapat · Desteklenmiyor/);
 assert.match(n11,/Görsel · 10 görsel &lt;img&gt;/);
 assert.match(n11,/Fiyat &lt; 15 &amp; liste/);
 assert.doesNotMatch(n11,/<img>|Fiyat <|Fiyat izni · Açık/);
 assert.match(ptt,/İlan izni · Kapalı.*Stok izni · İlk deneme/);
 assert.match(ptt,/Aç\/kapat · Destekleniyor/);
 assert.match(ptt,/Görsel · 8 görsel/);
 assert.match(ptt,/1 TL üzeri/);
});

test('stores without settings keep the panel hidden and empty',async()=>{
 const {calls,panel,body,load}=fixture();
 const loaded=load();
 calls[0].resolve({channels:[]});
 await loaded;
 assert.equal(panel.hidden,true);
 assert.equal(body.innerHTML,'');
});

test('failed settings can be retried independently with a read-only request',async()=>{
 const {calls,body,retry,load}=fixture();
 const loaded=load();
 calls[0].reject(new Error('offline'));
 await loaded;
 assert.match(body.innerHTML,/role="alert".*Gönderim ayarları alınamadı/);
 const retried=retry.onclick();
 assert.equal(calls[1].method,'GET');
 assert.equal(calls[1].path,calls[0].path);
 calls[1].resolve({channels:[channel]});
 await retried;
 assert.match(body.innerHTML,/Mevcut ilan/);
 assert.doesNotMatch(body.innerHTML,/role="alert"/);
});

test('closing a batch or changing stores prevents late results and errors from appearing',async()=>{
 for(const abort of [true,false]){
  const {calls,controller,panel,body,load}=fixture();
  const loaded=load();
  const previous=body.innerHTML;
  if(abort){
   controller.abort();
   assert.equal(calls[0].signal.aborted,true);
   calls[0].reject(new Error('offline'));
  }else{
   panel.isConnected=false;
   calls[0].resolve({channels:[channel]});
  }
  await loaded;
  assert.equal(panel.hidden,true);
  assert.equal(body.innerHTML,previous);
 }
});

test('operation receipts remain distinct from seller permissions and untrusted status values',async()=>{
 const {calls,body,load}=fixture();
 const loaded=load();
 calls[0].resolve({channels:[{...channel,evidence:{
  listing:'unverified',offer:'verified',stock:'unchanged',price:'uncertain',open:'unsupported',close:'<img>'
 }}]});
 await loaded;
 assert.match(body.innerHTML,/Yeni ürün.*Kayıt yok.*Katalogdan satış.*Doğrulandı.*Stok.*Değer zaten aynı.*Fiyat.*Sonuç belirsiz.*Desteklenmiyor.*Bilinmiyor/s);
 assert.doesNotMatch(body.innerHTML,/<img>/);
});
