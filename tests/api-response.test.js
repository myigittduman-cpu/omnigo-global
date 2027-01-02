import test from 'node:test';import assert from 'node:assert/strict';
import {readApiResponse,sharePendingApiRead} from '../public/api-response.js';
const response=(body,status=200)=>new Response(body,{status,headers:{'content-type':'text/html'}});

test('Eşzamanlı aynı kapsamlı okumalar tek bağlantı kullanır, yanıtlar birbirinden bağımsızdır',async()=>{
 let calls=0,complete;
 const reading=new Promise(resolve=>{complete=resolve;});
 const read=()=>{calls++;return reading;};
 const requests=Array.from({length:6},()=>sharePendingApiRead('company:1/version:7',read));
 const separate=sharePendingApiRead('company:2/version:7',read);
 assert.equal(calls,2);
 complete({response:{ok:true},result:{items:[{id:1}]}});
 const [first,second]=await Promise.all(requests);
 first.result.items[0].id=2;
 assert.equal(second.result.items[0].id,1);
 assert.equal((await separate).result.items[0].id,1);
 await sharePendingApiRead('company:1/version:7',read);
 assert.equal(calls,3);
});

test('Başarısız ortak okuma, sonraki yenilemeye taşınmaz',async()=>{
 const failure=new Error('Bağlantı kesildi.');
 await assert.rejects(sharePendingApiRead('retry',async()=>{throw failure;}),error=>error===failure);
 assert.equal((await sharePendingApiRead('retry',async()=>({result:1}))).result,1);
});

test('HTML, boş veya bozuk hata yanıtları sunucu metnini göstermeden Türkçe açıklanır',async()=>{
 for(const status of [401,403,413,429,500,502,503,504])for(const body of ['<html>PRIVATE server traceback</html>','','{"error":']){
  const result=await readApiResponse(response(body,status));assert.equal(typeof result.error,'string');assert.ok(result.error.length>15);assert.doesNotMatch(result.error,/PRIVATE|traceback|Unexpected token|SyntaxError/);
 }
});
test('Geçerli sunucu hataları ve başarılı nesne/dizi yanıtları aynen korunur',async()=>{
 const failure={error:'Seçiminizi kontrol edin.',details:{field:'query'}};
 assert.deepEqual(await readApiResponse(response(JSON.stringify(failure),400)),failure);
 for(const value of [{saved:true},[{id:1}],null,0])assert.deepEqual(await readApiResponse(response(JSON.stringify(value))),value);
 assert.equal(await readApiResponse(new Response(null,{status:204})),null);
});
test('Başarılı HTTP yanıtındaki bozuk gövde kayıt başarısı gibi kabul edilmez',async()=>{
 await assert.rejects(readApiResponse(response('<html>PRIVATE</html>')),error=>error.name==='Error'&&error.status===200&&/geçerli bir yanıt/.test(error.message)&&!error.message.includes('PRIVATE'));
});
test('Boş veya hatalı biçimdeki JSON hata mesajı güvenli açıklamaya döner',async()=>{
 for(const value of [null,[],{error:null},{error:{private:'trace'}},{error:'  '},'private trace'])assert.match((await readApiResponse(response(JSON.stringify(value),503))).error,/Sunucuya şu anda ulaşılamıyor/);
 assert.equal((await readApiResponse(response('',400),{fallback:'Dosya yüklenemedi.'})).error,'Dosya yüklenemedi.');
});
test('İptal ve zaman aşımı sinyalleri farklı bir hataya dönüştürülmez',async()=>{
 for(const name of ['AbortError','TimeoutError']){const failure=Object.assign(new Error('cancelled'),{name});await assert.rejects(readApiResponse({ok:true,status:200,json:async()=>{throw failure;}}),error=>error===failure);}
});
