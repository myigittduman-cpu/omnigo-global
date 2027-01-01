import test from 'node:test';
import assert from 'node:assert/strict';
import {closingCell,closingDeductions,monthClosingLayout,createMonthClosingFile,shareMonthClosing} from '../public/admin-month-share.js';
import {canUseAdminClosing,closingDocument,matchingRevenue,shareable} from '../public/admin-month-closing.js';

function report(admin,month='2026-12'){
 const stats={orders:3,gross:140050,returned:9000,customer:10000,
  ...(admin?{panel:5100,unclassified:0}:{}),revenue:admin&&month<'2027-01'?115950:121050};
 return {store:'Örnek Mağaza',month,from:month+'-01',to:month+'-31',
  admin,rows:[{channel:'Çiçeksepeti',...stats}],stats};
}

test('The report month determines whether adjustments are split in the table and PDF',async()=>{
 for(const admin of [true,false]){
  for(const month of ['2025-01','2026-12','2027-01','2028-12']){
   const data=report(admin,month),html=closingDocument(data);
   const {columns,meters,grouped}=monthClosingLayout(data);
   const combined=month>='2027-01';
   const adjustments=combined?['İade / İptal']:['İade','İptal'];
   const expected=['Pazaryeri','Sipariş adedi','Toplam satış',...adjustments,...(admin?['Omnigo iptali']:[]),'Ciro'];
   assert.equal(grouped,admin&&!combined);
   assert.deepEqual(columns.map(([,name])=>name),expected);
   assert.equal(columns.reduce((width,[,,size])=>width+size,0),242);
   assert.equal(meters.length,combined&&!admin?4:5);
   assert.equal((html.match(/scope="col"/g)||[]).length,expected.length);
   assert.equal((html.match(/data-panel/g)||[]).length,admin?2:0);
   assert.equal((html.match(/190,00/g)||[]).length,combined?3:admin?1:0);
   if(combined){
    assert.doesNotMatch(html,/rowspan=|colspan=|>İade<|>İptal</);
    assert.deepEqual(columns.slice(2).map(([key])=>closingCell(data.stats,key)),
     admin?[140050,19000,5100,121050]:[140050,19000,121050]);
    assert.deepEqual(closingDeductions(data),['combined']);
   }else{
    assert.match(html,/>İade</);
    assert.match(html,/>İptal</);
   }
   if(!admin)assert.doesNotMatch(html,/Omnigo iptali|51,00/);
   assert.equal(shareable(data),true);
   const file=await createMonthClosingFile(data);
   assert.equal(await file.blob.slice(0,5).text(),'%PDF-');
   assert.ok(file.filename.includes(month));
  }
 }
});

test('From January the gross sale already includes missing manual amounts and neither PDF deducts them',async()=>{
 const manager=report(true,'2027-01'),store=report(false,'2027-01');
 for(const data of [manager,store]){
  const amounts={orders:0,gross:12500,returned:0,customer:0,revenue:12500};
  if(data.admin)Object.assign(amounts,{panel:12500});
  for(const row of [data.stats,...data.rows])Object.assign(row,amounts);
  assert(shareable(data));
  assert.equal(await (await createMonthClosingFile(data)).blob.slice(0,5).text(),'%PDF-');
 }
 assert.match(closingDocument(manager),/Omnigo iptali/);
 assert.match(closingDocument(store),/125,00/);
 assert.doesNotMatch(closingDocument(store),/Omnigo iptali/);
 assert.ok(matchingRevenue(manager,store));
 assert.equal(matchingRevenue(manager,report(false,'2027-01')),false);
 for(const [data,change] of [[store,{customer:1,revenue:-1}],[manager,{revenue:0}],[manager,{panel:-1}]]){
  const bad=structuredClone(data);
  for(const row of [bad.stats,...bad.rows])Object.assign(row,change);
  assert.equal(shareable(bad),false);
  await assert.rejects(createMonthClosingFile(bad));
 }
 Object.assign(manager,{month:'2026-12',from:'2026-12-01',to:'2026-12-31'});
 assert.deepEqual(closingDeductions(manager),['returned','customer','panel']);
 assert.equal(shareable(manager),false);
 await assert.rejects(createMonthClosingFile(manager));
});

test('A missing adjustment cannot become a zero in a combined statement',async()=>{
 for(const key of ['customer','returned']){
  const data=report(true,'2027-01');
  data.rows[0][key]=data.stats[key]=null;
  assert.equal(closingCell(data.stats,'combined'),null);
  assert.match(closingDocument(data),/>İade \/ İptal<\/span><strong>—</);
  assert.equal(shareable(data),false);
  await assert.rejects(createMonthClosingFile(data));
 }
});

test('Ay kapanışı ilk aşamada yalnız yetkili yöneticiye açılır',()=>{
 const user={role:'admin'};
 assert.equal(canUseAdminClosing({user}),true);
 for(const state of [{user:{role:'client'}},{user:{...user,websiteOnly:true}},{user,demo:true},
  {user,data:{publicDemo:true}},{user,data:{workspaceAccess:{overviewSections:['attention']}}}]){
  assert.equal(canUseAdminClosing(state),false);
 }
});

test('Yönetici iptallerinin tamamı tek sütuna alınır ve yalnız yönetici cirosundan düşülür',async()=>{
 const manager=report(true);
 const customer=report(false);
 assert.ok(shareable(manager)&&shareable(customer));
 assert.match(closingDocument(manager),/data-panel/);
 assert.doesNotMatch(closingDocument(manager),/belirsiz|data-unclassified/i);
 assert.equal(customer.stats.revenue-manager.stats.revenue,manager.stats.panel);
 assert.doesNotMatch(closingDocument(customer),/belirsiz|Omnigo iptali|satıcı|data-panel|data-unclassified/i);
 assert.equal((closingDocument(customer).match(/scope="col"/g)||[]).length,6);
 assert.ok((await createMonthClosingFile(manager)).blob.size>0);
 for(const data of [customer,manager]){
  data.rows[0].revenue-=2050;
  data.stats.revenue-=2050;
  assert.equal(shareable(data),false);
  await assert.rejects(createMonthClosingFile(data),/doğrulanamadı/);
 }
});

test('İki farklı ciro hesabı yalnız kendi PDF görünümünde paylaşılır',async()=>{
 const files=[];
 const web={File,navigator:{canShare:()=>true,share:async payload=>files.push(...payload.files)}};
 for(const admin of [true,false]){
  const button={disabled:false};
  const pending=shareMonthClosing(report(admin),button,()=>true,web);
  assert.equal(button.disabled,true);
  assert.equal(await shareMonthClosing(report(admin),button,()=>true,web),'stale');
  assert.equal(await pending,'opened');
  assert.equal(button.disabled,false);
  const file=files.at(-1);
  assert.equal(file.type,'application/pdf');
  assert.equal(await file.slice(0,5).text(),'%PDF-');
  assert.ok(file.name.endsWith(admin?'Yönetici.pdf':'Mağaza.pdf'));
 }
 assert.equal(files.length,2);
});

test('Önizlemenin dosyası korunur, paylaşım kapsamı değişirse yeni PDF üretilir',async()=>{
 const data=report(true);
 const first=await createMonthClosingFile(data);
 assert.equal(first,await createMonthClosingFile(data));
 Object.assign(data,report(false));
 const next=await createMonthClosingFile(data);
 assert.notEqual(next.blob,first.blob);
 assert.ok(next.filename.endsWith('Mağaza.pdf'));
 data.stats.gross++;
 await assert.rejects(createMonthClosingFile(data),/doğrulanamadı/);
});

test('Mağaza çıktısı yönetici kesintisini içeremez, uyumsuz veya eksik toplam paylaşılamaz',async()=>{
 for(const mutate of [
  r=>{r.admin=false;},
  r=>{r.stats.unclassified=r.rows[0].unclassified=2050;},
  r=>{r.issues=['Eksik veri'];},
  r=>{r.partial=true;},
  r=>{r.stats.revenue=null;},
  r=>{r.rows[0].revenue+=r.stats.panel;},
  r=>{r.rows[0].orders++;},
  r=>{r.rows.push(r.rows[0]);},
 ]){
  const data=report(true);
  mutate(data);
  await assert.rejects(createMonthClosingFile(data),/doğrulanamadı/);
 }
});

test('Görünüm değiştiğinde paylaşım durur, vazgeçme başarı sayılmaz',async()=>{
 const web={File,navigator:{canShare:()=>true,share:async()=>{throw new DOMException('cancel','AbortError');}}};
 let active=true;
 const pending=shareMonthClosing(report(false),{},()=>active,web);
 active=false;
 assert.equal(await pending,'stale');
 assert.equal(await shareMonthClosing(report(false),{},()=>true,web),'cancelled');
 await assert.rejects(shareMonthClosing(report(false),{},()=>true,{File,navigator:{}}),/desteklemiyor/);
});

test('Windows köprüsüne yalnız doğrulanmış PDF ve uyumlu dosya adı verilir',async()=>{
 class Reader{
  readAsDataURL(blob){
   blob.arrayBuffer().then(data=>{
    this.result='data:application/pdf;base64,'+Buffer.from(data).toString('base64');
    this.onload();
   }).catch(()=>this.onerror());
  }
 }
 const desktop={File,FileReader:Reader,__OMNIGO_DESKTOP__:true,__OMNIGO_SHARE_REPORT__:async(name,encoded)=>{
  assert.equal(name,'Omnigo-Ornek Magaza 2026-12 Ay Kapanisi Magaza.pdf');
  assert.equal(Buffer.from(encoded,'base64').subarray(0,5).toString(),'%PDF-');
  return 'opened';
 }};
 assert.equal(await shareMonthClosing(report(false),{},()=>true,desktop),'opened');
});
