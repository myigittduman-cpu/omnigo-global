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
 assert.match(body.innerHTML,/Mevcut ilan.*Bekleyen 1 · Onaylanan 2 · Reddedilen 3/);
 assert.doesNotMatch(body.innerHTML,/Hidden|unknown|<kapalı>|başarılı/);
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
