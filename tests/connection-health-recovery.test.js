import assert from 'node:assert/strict';
import test from 'node:test';
import {healthResult} from '../public/connection-health.js';
import {payoutSourceWarning} from '../public/payout-source-warning.js';

const checkedAt='2026-12-20T09:12:02Z';
const rows=[
 {channel:'Pazarama',services:{payouts:{status:'retry',failedScans:340,
  nextRunAt:'2026-12-20T09:36:09Z',message:'Pazarama finans servisi MER-2 hatası bildirdi.'}}},
 {channel:'PTT AVM',services:{payouts:{status:'stale',readVerified:false,lastSuccessAt:'2026-12-13T14:02:59Z'}},
  healthGrace:{payouts:{issue:true,until:1797175983}}},
 {channel:'idefix',updatesEnabled:true,writeApprovalPending:true,updateOperations:{}}
];
const render=(items,admin=false,company='Mağaza')=>healthResult({
 company:{id:4,name:company},checkedAt,
 items:items.map(item=>({companyId:4,active:true,status:'ready',companyName:company,...item}))
},'',{admin});
const cell=(html,id)=>html.split('data-health-matrix-cell="'+id+'"')[1].split('</td>')[0];
const payoutCard=html=>html.match(/<li data-service="payouts">[\s\S]*?<\/li>/)[0];

test('Finans hücresi ve kartı yalnızca hakediş kontrol saatini İstanbul saatinde gösterir',()=>{
 for(const admin of [true,false])for(const channel of ['idefix','PTT AVM','Çiçeksepeti']){
  const payouts={status:channel==='Çiçeksepeti'?'ready':'probe',coverage:'estimated_payouts',readVerified:true,lastSuccessAt:'2026-12-19T22:32:01Z'};
  const html=render([{channel,lastSuccessAt:checkedAt,services:{payouts}}],admin);
  const detail=cell(html,channel+':payouts');
  const card=payoutCard(html);
  assert.match(detail,/is-healthy">✓/);
  assert.match(card,/health-badge ready/);
  for(const content of [detail.split('</button>')[0],card]){
   assert.match(content,/<small[^>]*>[^<]*20\.12\.2026.*01:32/);
   assert.doesNotMatch(content,/12:12|Kısmi kapsam/);
  }
 }
});

test('Boş rapor, doğrulanmamış takvim ve geçersiz saat başarı olarak sunulmaz',()=>{
 const channel='Çiçeksepeti';
 const html=render([{channel,lastSuccessAt:checkedAt,services:{payouts:{status:'no_records',coverage:'estimated_payouts',lastSuccessAt:'invalid'}}}]);
 for(const content of [cell(html,channel+':payouts'),payoutCard(html)]){
  assert.match(content,/Taranan dönemde hakediş kaydı bulunmuyor/);
  assert.doesNotMatch(content,/12:12|Invalid Date|is-healthy|health-badge ready/);
 }
 const apiOnly=render([{channel:'idefix',services:{payouts:{status:'probe',readVerified:true,lastSuccessAt:checkedAt}}}]);
 assert.match(payoutCard(apiOnly),/Kısmi kapsam/);
});
const links=html=>[...html.matchAll(/<a [^>]*data-health-recovery [^>]*href="([^"]+)".*?<\/a>/g)];

test('Pazarama empty payout stays neutral while other payment source failures remain visible',()=>{
 const empty={channel:'Pazarama',status:'no_records'};
 const note=payoutSourceWarning([empty]);
 assert.match(note,/report-note.*Pazarama · Henüz hakediş kaydı bulunmuyor/);
 assert.doesNotMatch(note,/report-warning|Hakediş API bağlantısı/);
 const combined=payoutSourceWarning([empty,{channel:'n11',status:'retry'}]);
 assert.ok(combined.includes(note));
 assert.match(combined,/Hakediş API bağlantısı: n11 · yeniden deneme bekliyor<\/p>/);
 assert.match(payoutSourceWarning([{channel:'Pazarama',status:'error'}]),/Pazarama · bağlantı kontrolü gerekli/);
 assert.equal(payoutSourceWarning([]),'');
 for(const admin of [true,false]){
  const html=render([{channel:empty.channel,healthGrace:{payouts:{issue:true}},
   services:{payouts:{status:empty.status,failedScans:20,message:'Henüz hakediş kaydı bulunmuyor.'}}}],admin);
  const detail=cell(html,'Pazarama:payouts');
  assert.match(detail,/health-neutral">Hakediş kaydı yok/);
  assert.match(detail,/Henüz hakediş kaydı bulunmuyor/);
  assert.doesNotMatch(detail,/needs-check|is-healthy|MER-2|data-health-recovery/);
 }
});

test('İki rolde de eylemler yalnız ilgili aktarım ayrıntısında yer alır ve sağlık durumunu değiştirmez',()=>{
 for(const admin of [true,false]){
  const html=render(rows,admin);
  assert.equal(links(html).length,3);
  const ptt=cell(html,'PTT AVM:payouts');
  assert.equal(ptt.includes('Oturumu Yenile'),admin);
  assert.equal(ptt.includes('Omnigo ekibinden'),!admin);
  for(const [id,expected,copy,state] of [
   ['Pazarama:payouts','https://isortagim.pazarama.com/invoice/reconciliation-report',/MER-2.*Mutabakat raporunu/,/needs-check">✕/],
   ['PTT AVM:payouts','https://merchant.pttavm.com/accounting/payoff/future-payments',admin?/Oturumu Yenile/:/Hakediş Aktarımı.*Şimdi kontrol et/,/needs-check">✕/],
   ['idefix:updates','https://satici.idefix.com/support',/test ortamında stok\/fiyat gönderimini doğrulayın/,/health-neutral">Gönderim yetkisi bekleniyor/]
  ]){
   const [button,detail]=cell(html,id).split('<template>');
   assert.match(button,state);
   assert.doesNotMatch(button,/href=|data-health-recovery/);
   assert.match(detail,copy);
   const [link]=links(detail);
   assert.equal(link[1],expected);
   assert.match(link[0],/target="_blank" rel="noopener noreferrer"/);
   assert.match(link[0],/Yeni sekmede açılır.*aç ↗/);
   assert.doesNotMatch(link[0],/onclick|[?&#]|data-health-action/);
  }
 }
});
test('Başarılı aktarımda, pasif bağlantıda ve kapsam dışı bir mağazada çözüm bağlantısı çıkmaz',()=>{
 const healthy=rows.slice(0,2).map(({channel})=>({channel,services:{payouts:{status:'probe',readVerified:true,lastSuccessAt:checkedAt}}}));
 for(const items of [healthy,rows.map(row=>({...row,active:false})),rows.map(row=>({...row,companyId:2})),
  [{...rows[2],updatesEnabled:false}],[{...rows[2],writeApprovalPending:false}],
  [{...rows[0],channel:'n11'}],[{...rows[1],status:'not_configured'}]]){
  assert.equal(links(render(items)).length,0);
 }
 assert.equal(links(render([rows[2]],true,'VİZYONA')).length,0);
});
test('MER-2 dışında ödeme bağlantısı çıkmaz ve servis mesajı hedefi belirleyemez',()=>{
 const report=message=>render([{channel:'Pazarama',services:{payouts:{status:'error',message}}}]);
 assert.equal(links(report('MER-20')).length,0);
 assert.equal(links(report('Erişim engellendi')).length,0);
 const html=report('MER-2 <a href="https://example.invalid/?key=secret">Test</a>');
 assert.doesNotMatch(html,/<a href="https:\/\/example\.invalid/);
 assert.deepEqual(links(html).map(match=>match[1]),['https://isortagim.pazarama.com/invoice/reconciliation-report']);
});


test('read-only store health keeps the selected marketplace matrix without management actions',()=>{
 const items=rows.map(item=>({companyId:4,active:true,status:'ready',...item}));
 items.push({companyId:9,channel:'other-store',active:true,status:'ready'});
 const html=healthResult({company:{id:4,name:'Store'},checkedAt,items,readOnly:true},'',{admin:false});
 assert.match(html,/data-health-matrix-cell="idefix:updates"/);
 assert.match(html,/health-marketplace-grid/);
 assert.doesNotMatch(html,/other-store|data-health-refresh|data-health-manual|data-health-recovery|data-health-section-button/);
});

test('Trendyol connection cards support legacy portal calls and explicit customer scope',()=>{
 const report={company:{id:4,name:'Fixture'},checkedAt,items:[{companyId:4,active:true,status:'ready',channel:'Trendyol'}]};
 assert.doesNotMatch(healthResult(report,'',{shopify:false}),/data-health-refresh/);
 const managed={...report,commerce:{items:[]}};
 assert.match(healthResult(managed,'',{shopify:false}),/data-health-refresh/);
 assert.doesNotMatch(healthResult(managed,'',{admin:false}),/data-health-refresh/);
 assert.doesNotMatch(healthResult({...managed,readOnly:true}),/data-health-refresh/);
});

test('Panel renewal is scoped to active managed stores and never appears to customers',()=>{
 for(const [id,store] of [[4,'fiesta'],[1,'vizyona'],[2,'terzioglu'],[9,'']]){
  const items=['idefix','PTT AVM','Çiçeksepeti'].map(channel=>({companyId:id,channel,active:true,status:'ready',
   services:{payouts:{lastSuccessAt:checkedAt,status:'ready',coverage:'estimated_payouts'}}}));
  const view=(admin,readOnly=false)=>healthResult({company:{id,name:'Test'},items,checkedAt,readOnly},'',{admin});
  assert.doesNotMatch(view(false)+view(true,true),/data-panel-session/);
  const html=view(true);
  assert.equal((html.match(/data-panel-session/g)||[]).length,id===4?3:store?2:0);
  if(store){
   assert.ok(html.includes('omnigo-'+store+'-idefix://renew/'));
   assert.match(html,/Hakediş kontrolü güncel/);
   items[0].services.payouts.status='retry';
   assert.match(view(true),/Ek ödeme takvimi henüz doğrulanmadı/);
   items[0].services.payouts={status:'probe',readVerified:true,lastSuccessAt:checkedAt};
   const panel=view(true).split('data-panel-session')[1].split('</section>')[0];
   assert.match(panel,/API sipariş kazançlarını doğruladı/);
   assert.doesNotMatch(panel,/Hakediş kontrolü güncel|Son başarılı kontrol/);
   items.forEach(item=>item.active=false);
   assert.doesNotMatch(view(true),/data-panel-session/);
  }
 }
});
