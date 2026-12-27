import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {healthResult} from '../public/connection-health.js';

test('Shopify Inbox is scoped to an active admin card and on-demand stock is not a transfer',()=>{
 const item={companyId:4,channel:'Shopify',provider:'shopify',active:true,direct:true,status:'ready',
  transfers:{catalog:{status:'unused'}},services:{catalog:{status:'on_demand'},questions:{status:'seller_panel'}}};
 const report={company:{id:4,name:'Fixture'},items:[item]};
 const render=(admin=true)=>healthResult(report,'',{admin,shopify:true});
 assert.match(render(),/İstek üzerine/);
 assert.doesNotMatch(render(),/data-health-transfer="catalog"/);
 assert.equal(render().split('https://inbox.shopify.com/').length,2);
 assert.doesNotMatch(render(false),/inbox.shopify.com/);
 report.readOnly=true;
 assert.doesNotMatch(render(),/inbox.shopify.com/);
 report.readOnly=false;
 item.active=false;
 assert.doesNotMatch(render(),/inbox.shopify.com/);
});

test('sistem sağlığı seçili mağaza ve yöneticiyle sınırlıdır',()=>{
 const report={company:{id:1,name:'Fiesta Ankastre',pendingListings:3},items:[
  {companyId:1,channel:'Amazon Türkiye',provider:'amazontr',active:true,direct:true,status:'ready',shippingReportStatus:'permission_required',updatesEnabled:true,updateResult:'error'},
  {companyId:2,channel:'PRIVATE',active:true,status:'error'}]};
 const html=healthResult(report,'',{admin:true});
 assert.match(html,/Stok eşitlemesi bekleyen yeni ilan 3/);
 assert.match(html,/Amazon teslimat raporuna erişim reddedildi/);
 assert.match(html,/Stok veya fiyat doğrulanamadı/);
 assert.doesNotMatch(html,/PRIVATE|Invalid Date/);
 assert.doesNotMatch(healthResult(report,'',{admin:false}),/Sistem Sağlığı|teslimat raporuna|bekleyen yeni ilan/);
 report.company.name='Vizyona';
 assert.doesNotMatch(healthResult(report,'',{admin:true}),/bekleyen yeni ilan|Stok veya fiyat doğrulanamadı/);
});

test('sağlıklı aktarım kartları geçici çalışma metni yerine son kesin sonucu kullanır',()=>{
 const php=fs.readFileSync(new URL('../php/src/ConnectionHealth.php',import.meta.url),'utf8');
 assert.match(php,/default=>'Son sipariş aktarımı başarılı\.'/);
 assert.match(php,/Satış özeti son doğrulanmış siparişlerden hesaplandı\./);
 assert.doesNotMatch(php,/status==='ready'\)\$message='Sipariş aktarımı çalışıyor/);
});

test('telefon bekleyen sevkiyat, başarılı aktarımı kırmızı hataya veya başarıya dönüştürmez',()=>{
 const report={company:{id:4,name:'Fiesta Ankastre'},checkedAt:'2026-12-13T13:02:00Z',
  items:[{companyId:4,channel:'Hepsiburada',active:true,status:'ready',reconciliation:{state:'issue',sourceAction:'missingPhone'}}]};
 const cell=html=>html.match(/data-health-matrix-cell="Hepsiburada:orders"[\s\S]*?<\/button>/)?.[0];
 for(const admin of [false,true]){
  const result=cell(healthResult(report,'',{admin}));
  assert.match(result,/health-neutral">Teslimat telefonu bekleniyor/);
  assert.match(result,/Teslimat telefonu pazaryerinden yeniden kontrol ediliyor/);
 }
 report.items[0].status='error';
 assert.match(cell(healthResult(report)),/needs-check">✕/);
});

const orderCell=item=>healthResult({company:{id:1,name:'Örnek mağaza'},checkedAt:'2026-11-22T00:00:00Z',items:[{companyId:1,channel:'n11',storeName:'Örnek',active:true,status:'ready',...item}]}).match(/<tbody>[\s\S]*?<td>([\s\S]*?)<\/td>/)?.[1];

test('Vizyona aktarım özetinde Entegra’nın yönettiği stok ve fiyat sütunu gösterilmez',()=>{
 const companies=[{id:1,name:'VİZYONA'},{id:4,name:'FIESTA ANKASTRE'},{id:5,name:'TERZİOĞLU SHOP'}];
 const items=companies.map(company=>({companyId:company.id,channel:'n11',active:true,status:'ready',updatesEnabled:true}));
 for(const admin of [false,true])for(const company of companies){
  const table=healthResult({company,items,checkedAt:'2026-12-18T00:00:00Z'},'',{admin}).match(/<table class="health-matrix">[\s\S]*?<\/table>/)?.[0];
  const expected=company.id!==1;
  assert.equal(table.includes('Stok ve fiyat güncelleme'),expected);
  assert.equal(table.includes('data-health-matrix-cell="n11:updates"'),expected);
  assert.match(table,/n11:catalog/);
  assert.match(table,/n11:payouts/);
 }
});

test('önceden doğrulanan hücre 30 dakikadan önce yeşil kalır ve tam sınırda süren hatayı gösterir',()=>{
 const until=Date.parse('2026-12-13T14:00:00Z')/1000;
 const scopes=['orders','catalog','updates','questions','requests','payouts'];
 const item={companyId:4,channel:'Hepsiburada',active:true,direct:true,status:'error',updatesEnabled:true,updateResult:'error',
  services:Object.fromEntries(scopes.map(scope=>[scope,{status:'error'}])),
  healthGrace:Object.fromEntries(scopes.map(scope=>[scope,{until,issue:true}]))};
 const render=(stamp,admin)=>healthResult({company:{id:4,name:'Fiesta Ankastre'},checkedAt:stamp,items:[item]},'',{admin}).split('</tbody>')[0];
 for(const admin of [false,true]){
  const waiting=render('2026-12-13T13:59:59Z',admin);
  assert.equal((waiting.match(/is-healthy">✓/g)||[]).length,6);
  assert.match(waiting,/Yeniden kontrol süresi/);
  const expired=render('2026-12-13T14:00:00Z',admin);
  assert.equal((expired.match(/needs-check">✕/g)||[]).length,6);
 }
});

test('stok ve fiyat özeti doğrulanmamış gönderim ile satışa kapalı ilanı ayırır',()=>{
 const row=(channel,fields,admin)=>healthResult({
  company:{id:1,name:'Fiesta Ankastre'},checkedAt:'2026-12-13T12:30:00Z',
  items:[{companyId:1,companyName:'Fiesta Ankastre',channel,active:true,status:'ready',updatesEnabled:true,updateOperations:{},...fields}],
 },'',{admin,shopify:channel==='Shopify'}).match(/data-health-matrix-cell="[^"]+:updates"[\s\S]*?<\/button>/)?.[0];
 for(const admin of [false,true]){
  assert.match(row('Amazon Türkiye',{updateResult:'price_closed',updateOperations:{stock:'succeeded',price:'closed'}},admin),/health-neutral">Son işlemde ilan kapalı/);
  assert.match(row('Koçtaş',{writeAvailability:'zero_stock'},admin),/health-neutral">Stok 0 · Fiyat testi bekliyor/);
  assert.match(row('Koçtaş',{writeAvailability:'zero_stock',updateResult:'price_only'},admin),/stok adedi sıfır[^>]*>✓/);
  assert.match(row('Teknosa',{writeAvailability:'no_listing'},admin),/güncellenebilecek bir ilan bulunamadı[^>]*>✓/);
  assert.match(row('Amazon Türkiye',{writeAvailability:'no_open_listing',updateResult:'price_closed',updateOperations:{price:'closed'}},admin),/Katalogdaki ilanlar satışa kapalı[^>]*>✓/);
  assert.doesNotMatch(row('idefix',{writeAvailability:'no_listing',writeApprovalPending:true},admin),/is-healthy">✓/);
  assert.match(row('Shopify',{writeAvailability:'catalog_running'},admin),/health-neutral">Katalog aktarılıyor/);
  assert.match(row('Shopify',{writeAvailability:'send_untested'},admin),/health-neutral">Gönderim testi bekliyor/);
  assert.match(row('n11',{updateResult:'ready',updateOperations:{stock:'succeeded',price:'succeeded'}},admin),/health-result is-healthy">✓/);
 }
});

test('Fiesta API erişim uyarısı yalnızca seçili kanallardaki hata hücrelerini değiştirir',()=>{
 const row=(channel,companyName='FIESTA ANKASTRE',error='Ürün sorgusu yanıtı: 401')=>healthResult({
  company:{id:1,name:companyName},checkedAt:'2026-12-08T00:00:00Z',items:[{
   companyId:1,companyName,channel,active:true,status:'error',catalogRead:{error,attempts:4},updateResult:'error',
   services:{questions:{status:'error'},requests:{status:'ready'},payouts:{status:'manual'}}
  }]
 }).match(/<tbody>[\s\S]*?<\/tbody>/)?.[0];
 for(const channel of ['idefix','PTT AVM']){
  const pending=row(channel);
  assert.equal((pending.match(/class="health-neutral">API Bekleniyor<\/span>/g)||[]).length,4);
  assert.match(pending,/is-healthy">✓/);
  assert.match(pending,/>Manuel<\/span>/);
  assert.doesNotMatch(row(channel,'VİZYONA'),/API Bekleniyor/);
  assert.doesNotMatch(row(channel,'FİESTA ANKASTRE',null),/API Bekleniyor/);
 }
 assert.doesNotMatch(row('Pazarama'),/API Bekleniyor/);
});

test('siparişsiz dönemde tik ve zaman alanı görünür, durum açıklaması erişilebilir kalır',()=>{
 const cell=orderCell({reconciliation:{directCheck:true,state:'empty'}});
 assert.match(cell,/title="[^"]*Taranan dönemde sipariş yok"/);
 assert.match(cell,/aria-label="[^"]*Taranan dönemde sipariş yok"/);
 assert.match(cell,/data-health-matrix-cell="n11:orders"[^>]+>[\s\S]*?class="health-result is-healthy">✓<\/span>\s*<small title="[^"]+">—<\/small><\/button>/);
 assert.match(cell,/<template>[\s\S]*?Sonraki deneme/);
});

test('pazaryeri kartı sipariş ve stok ilerlemesini gerçek sayfa bilgisiyle ayrı gösterir',()=>{
 const render=(orders,catalog)=>healthResult({
  company:{id:1,name:'Örnek mağaza'},checkedAt:'2026-11-22T00:00:00Z',
  items:[{companyId:1,channel:'Amazon Türkiye',active:true,direct:true,status:'ready',services:{catalog},transfers:{orders,catalog}}],
 });
 const reading=render({status:'running',pages:2},{status:'running',pages:2,totalPages:5});
 assert.match(reading,/<progress max="100"\s+aria-label="Sipariş aktarımı"/);
 assert.match(reading,/Okunan sayfa 2/);
 assert.match(reading,/<progress max="100" value="40" aria-label="Ürün ve stok aktarımı"/);
 assert.match(reading,/Okuma sürüyor · %40/);
 const starting=render({status:'running',pages:1,totalPages:200},{status:'ready'});
 assert.match(starting,/Okuma sürüyor · %1/);
 assert.match(starting,/Tamamlandı · %100/);
 const retry=render({status:'ready'},{status:'retry',pages:2,totalPages:5});
 assert.match(retry,/<progress max="100" value="100" aria-label="Sipariş aktarımı"/);
 assert.match(retry,/Yeniden deneme bekliyor/);
 assert.match(retry,/<progress max="100" value="40" aria-label="Ürün ve stok aktarımı" class="is-static"/);
 const stale=render({status:"stale"},{status:"retry",pages:2});
 assert.match(stale,/<progress max="100"\s+aria-label="Sipariş aktarımı" class="is-static"/);
 assert.match(stale,/Okunan sayfa 2/);
 assert.doesNotMatch(stale,/Tamamlandı · %100/);
});

test('son başarılı okuma 15 dakika dolana kadar sipariş ve servis göstergelerini korur',()=>{
 const checkedAt='2026-11-22T00:15:00Z';
 const render=last=>healthResult({company:{id:1,name:'Örnek'},checkedAt,items:[{
  companyId:1,channel:'n11',storeName:'Örnek',active:true,status:'stale',lastSuccessAt:last,
  message:'Son başarılı aktarım iki dakikadan eski; güncel veri bekleniyor.',
  catalogRead:{last_success:last},services:{questions:{status:'running',lastSuccessAt:last},
   payouts:{status:'ready',lastSuccessAt:'2026-11-21T23:45:00Z'},requests:{status:'probe',lastSuccessAt:last}}
 }]});
 const fresh=render('2026-11-22T00:00:01Z');
 assert.equal((fresh.match(/is-healthy">✓/g)||[]).length,4);
 assert.match(fresh,/class="health-badge ready">Aktarım sağlıklı/);
 assert.doesNotMatch(fresh,/iki dakikadan eski/);
 assert.match(fresh,/Kısmi kapsam/);
 const expired=render('2026-11-22T00:00:00Z');
 assert.equal((expired.match(/is-healthy">✓/g)||[]).length,1);
 assert.match(expired,/en az 15 dakika geçti/);
 assert.match(expired,/data-service="questions"[\s\S]*?class="health-badge stale">Güncel değil/);
});

test('sağlıklı kartta yalnız üçüncü başarısız tarama hata gösterir ve okunan yeni sayfalar ilerleme sayılır',()=>{
 const render=failedScans=>healthResult({company:{id:1,name:'Örnek'},checkedAt:'2026-11-22T00:45:00Z',items:[{
  companyId:1,channel:'n11',storeName:'Örnek',active:true,status:'retry',attempts:failedScans,
  lastSuccessAt:'2026-11-22T00:40:00Z',catalogRead:{last_success:'2026-11-22T00:40:00Z',error:'Ürün sorgusu yanıtı: 401',attempts:failedScans},
  services:{questions:{status:'running',lastSuccessAt:'2026-11-22T00:01:00Z',
   lastProgressAt:'2026-11-22T00:44:00Z',failedScans}}
 }]});
 const recovering=render(2);
 assert.equal((recovering.match(/is-healthy">✓/g)||[]).length,3);
 assert.doesNotMatch(recovering,/Aktarılıyor|401|needs-check/);
 const failed=render(3);
 assert.equal((failed.match(/needs-check">✕/g)||[]).length,3);
 assert.match(failed,/Ürün sorgusu yanıtı: 401/);
 assert.match(orderCell({status:'running',attempts:1,queueState:'running'}),/İlk aktarım bekleniyor/);
 const scanning={status:'error',attempts:1,queueState:'running',lastSuccessAt:'2026-11-21T23:58:00Z'};
 assert.match(orderCell(scanning),/is-healthy">✓/);
 assert.match(orderCell({...scanning,reconciliation:{state:'issue'}}),/needs-check">✕/);
});

test('bekleyen mutabakat son başarılı sipariş sonucunu gizlemez, mutabakatı tamamlandı saymaz',()=>{
 const cell=orderCell({reconciliation:{state:'waiting'}});
 assert.match(cell,/class="health-result is-healthy">✓/);
 assert.match(cell,/Mutabakat bekleniyor/);
 assert.doesNotMatch(cell,/Mutabakat sağlandı/);
});

test('doğrulanmış kısmi okuma özette tek tikle gösterilir, güncel olmayan okuma işaretlenmez',()=>{
 const render=status=>healthResult({company:{id:1,name:'Fiesta'},checkedAt:'2026-12-10T12:00:00Z',items:[{
  companyId:1,channel:'PTT AVM',active:true,status:'ready',services:{requests:{
   status,readVerified:true,lastSuccessAt:'2026-12-10T11:00:00Z',message:'Sipariş durumları okundu.'
  }}
 }]}).split('data-health-matrix-cell="PTT AVM:requests"')[1].split('</td>')[0];
 assert.match(render('probe'),/is-healthy">✓<\/span>/);
 assert.match(render('probe'),/Kısmi kapsam · Sipariş durumları okundu/);
 assert.doesNotMatch(render('stale'),/is-healthy/);
});

test('gerçek mutabakat farkı ve aktarım hatası başarı işaretine dönüşmez',()=>{
 for(const item of [{reconciliation:{state:'issue'}},{status:'error'},{status:'missing_queue'}]){
  const cell=orderCell(item);
  assert.match(cell,/class="health-result needs-check">✕/);
  assert.doesNotMatch(cell,/is-healthy/);
 }
 for(const item of [{active:false},{status:'retry'},{status:'waiting'}])assert.doesNotMatch(orderCell(item),/is-healthy/);
});

test('mutabakat beklemesi sağlıklı sonucu bozmaz, gerçek fark hata kalır',()=>{
 const source=fs.readFileSync(new URL('../public/connection-health.js',import.meta.url),'utf8');
 assert.match(source,/item\.reconciliation\?\.state\s*!==\s*'issue'/);
 assert.match(source,/item\.reconciliation\?\.state === 'issue'/);
});
test('sevkiyat uyarısı sipariş numarası, doğrulanmış neden ve kontrol bölümünü açar',()=>{
 const html=healthResult({company:{id:1,name:'Örnek'},checkedAt:'2026-12-07T11:26:24Z',items:[{
  companyId:1,channel:'Hepsiburada',active:true,status:'ready',reconciliation:{
   state:'waiting',checkedAt:'2026-12-07T11:19:24Z',total:2,counts:{missing:2},missingAreas:{shipments:2},
   shipmentDetails:[{order:'1234',count:1,reasons:['missingPhone']},{order:'1235',count:1,reasons:[]}]
  }
 }]});
 assert.match(html,/data-health-notice-title="Hepsiburada · Uyarılar"[\s\S]*Son tamamlanan sipariş mutabakatı/);
 assert.match(html,/Sipariş 1234[\s\S]*Teslimat telefonu eksik/);
 assert.match(html,/Sipariş 1235[\s\S]*Oluşmama nedeni doğrulanamadı/);
 assert.match(html,/Teslimatlar → Diğer \/ Kontrol/);
});

test('servis hatası açıklaması logodaki bildirim düğmesinden açılır ve HTML olarak çalıştırılamaz',()=>{
 const html=healthResult({company:{id:1,name:'Örnek'},checkedAt:'2026-12-01T00:00:00Z',items:[{companyId:1,channel:'Pazarama',storeName:'Örnek',active:true,status:'ready',services:{payouts:{status:'retry',message:'MER-2 <img src=x onerror=alert(1)>'}}}]});
 assert.match(html,/data-health-notice[\s\S]*<template data-health-notice-title="Pazarama · Uyarılar">[\s\S]*MER-2 &lt;img/);
 assert.doesNotMatch(html,/<img src=x/);
 const detail=html.match(/<li data-service="payouts">[\s\S]*?<\/li>/)?.[0];
 assert.match(detail,/class="health-badge retry"/);
 assert.doesNotMatch(detail,/MER-2/);
 assert.doesNotMatch(detail,/class="health-badge ready"/);
});

test('Bağlantı kontrolü her sütunun kendi saatini gösterir, rapor saatini kullanmaz',()=>{
 const stamp=n=>'2026-05-01T21:0'+n+':00Z';
 const item={companyId:4,channel:'n11',active:true,status:'ready',lastSuccessAt:stamp(1),
  catalogRead:{last_success:stamp(2)},marketplaceReadAt:stamp(3),
  services:Object.fromEntries(['questions','requests','payouts'].map((key,i)=>[key,{status:'ready',lastSuccessAt:stamp(i+4)}]))};
 for(const admin of [false,true]){
  const html=healthResult({company:{id:4,name:'Fiesta Ankastre'},checkedAt:stamp(8),items:[item]},'',{admin});
  const cells=[...html.matchAll(/data-health-matrix-cell="n11:([^"]+)"[^>]*>[^]*?<small title="([^"]+)">([^<]+)<\/small>/g)];
  assert.deepEqual(cells.map(c=>c[1]),['orders','catalog','updates','questions','requests','payouts']);
  cells.forEach(([,key,title,time],i)=>{
   assert.equal(time.replace(',',''),'02.05.2026 00:0'+(i+1));
   assert.ok(title.startsWith(key==='updates'?'Son pazaryeri okuması':'Son başarılı kontrol'));
  });
 }
 assert.match(orderCell({lastSuccessAt:'invalid'}),/<small title="[^"]+">—<\/small>/);
});
