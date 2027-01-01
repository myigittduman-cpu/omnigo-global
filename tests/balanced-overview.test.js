import test from 'node:test';
import assert from 'node:assert/strict';
import {overviewDailyData,overviewSalesDistribution} from '../public/balanced-overview.js';
import {overviewSections} from '../public/overview-sections.js';
import {monthlySales} from '../public/monthly-sales.js';
import {applyWorkspaceDesign,workspaceDesign,applyWorkspaceProfile,resetWorkspaceProfile} from '../public/workspace-design-state.js';
test('policy charts and channel table include direct, web and Shopify sales from the selected financial snapshot',()=>{
 const month='2027-01';
 const names=['Amazon Türkiye','Çiçeksepeti','MediaMarkt Türkiye','Shopify','Fiesta Web','n11'];
 const sales=names.map(channel=>({channel,month,orders:2,policyRevenueCents:1250,turnoverCents:99500}));
 for(const role of ['client','admin']){
  const state={company:4,month,user:{role,companyId:4},view:'overview',data:{
   company:{id:4,name:'FİESTA ANKASTRE'},salesPolicy:true,dateRange:{from:month+'-01',to:month+'-15'},
   workspaceAccess:{grants:{orders:{view:true}},pages:{orders:'shown'}},sensitiveVisibility:{turnover:true},
   channels:[{name:'n11',status:'active'}],sales:[...sales,{...sales[0]},{...sales[0],month:'2026-12',policyRevenueCents:89900}],
  }};
  const summary=overviewSalesDistribution(state),table=monthlySales(state);
  const page=overviewSections(state,{summary,sales:table});
  assert.equal(summary.match(/data-sales-segment=/g)?.length,names.length);
  assert.match(summary,/data-default="₺75,00"/);
  assert.match(table,/₺75,00/);
  assert.equal(page.match(/data-web-distribution/g)?.length,1);
  assert.doesNotMatch(page,/dahil değildir|899,00|995,00/);
  state.data.salesPartial=true;
  assert.match(overviewSalesDistribution(state),/Bilinen ciro/);
  state.data.sensitiveVisibility.turnover=false;
  const counts=overviewSalesDistribution(state);
  assert.match(counts,/data-default="12"/);
  assert.doesNotMatch(counts,/₺/);
 }
});
test('Günlük grafik aktarılan verileri kullanır, eksik bir günü sıfıra dönüştürmez',()=>{
 const data={channels:[{name:'Hepsiburada',status:'active'},{name:'n11',status:'active'},{name:'Koçtaş',status:'inactive'}],marketplaceSales:{channels:[
  {channel:'Hepsiburada',available:true,days:[{date:'2026-10-30',turnoverCents:11550,amountCents:10050},{date:'2026-10-31',turnoverCents:5000}]},
  {channel:'n11',available:true,days:[{date:'2026-10-30',turnoverCents:8450,amountCents:-2050}]},
  {channel:'Koçtaş',available:true,days:[{date:'2026-10-30',amountCents:9000000}]}
 ]}};
 const before=JSON.stringify(data),result=overviewDailyData(data);
 assert.deepEqual(result.days,[{date:'2026-10-30',amountCents:20000},{date:'2026-10-31',amountCents:null}]);
 assert.equal(result.known,2);assert.equal(result.total,2);assert.equal(JSON.stringify(data),before);
});
test('Pazaryeri kapsamı ve doğrulanmış ciro günlük grafiğe taşınır',()=>{
 const data={channels:[{name:'Hepsiburada',status:'active'},{name:'idefix',status:'active'}],marketplaceSales:{channels:[{channel:'Hepsiburada',available:true,refundsVerified:true,days:[{date:'2026-10-31',amountCents:1000}]}]}};
 assert.equal(overviewDailyData(data).known,1);
 data.marketplaceSales.channels.push({channel:'idefix',available:true,refundsVerified:false,days:[{date:'2026-10-31',turnoverCents:500}]});
 assert.deepEqual(overviewDailyData(data),{days:[{date:'2026-10-31',amountCents:1500}],known:2,total:2});
 assert.deepEqual(overviewDailyData({channels:[],sales:[]}).days,[]);
});
test('Geciken ağ yanıtı yeni tasarım seçimini geri çeviremez',()=>{
 assert.equal(applyWorkspaceDesign({mode:'classic',version:1}),true);
 assert.equal(applyWorkspaceDesign({mode:'balanced',version:0}),false);
 assert.deepEqual(workspaceDesign(),{mode:'classic',version:1});
 assert.equal(applyWorkspaceDesign({mode:'balanced',version:2}),true);
 assert.equal(applyWorkspaceDesign({mode:'other',version:3}),false);
 assert.deepEqual(workspaceDesign(),{mode:'balanced',version:2});
});
test('Satış halkası seçili dönemin pozitif cirosunu böler ve eksik veriyi sıfır göstermez',()=>{
 const state={month:'2026-12',data:{
  channels:['Hepsiburada','n11','idefix','Pazarama'].map(name=>({name,status:'active'})),
  sales:[
   {channel:'Hepsiburada',month:'2026-11',turnoverCents:90000},
   {channel:'Hepsiburada',month:'2026-12',turnoverCents:20000},
   {channel:'n11',month:'2026-12',turnoverCents:10000},
   {channel:'Pazarama',month:'2026-12',turnoverCents:-1500},
  ],
 }};
 const markup=overviewSalesDistribution(state);
 assert.match(markup,/data-start="0" data-end="0\.6666666666666666" data-share="%66,7"/);
 assert.match(markup,/data-end="1" data-share="%33,3"/);
 assert.match(markup,/Veri bekleniyor/);
 assert.match(markup,/-₺15,00/);
 assert.match(markup,/data-default="₺300,00"/);
 assert.doesNotMatch(markup,/₺900,00/);
});
test('Ciro erişimi olmayan kullanıcı için satış halkası yalnızca sipariş sayılarını işler',()=>{
 const state={month:'2026-12',data:{
  sensitiveVisibility:{turnover:false},
  channels:[{name:'Hepsiburada',status:'active'},{name:'n11',status:'active'}],
  sales:[{channel:'Hepsiburada',month:'2026-12',turnoverCents:100000,orders:3},
   {channel:'n11',month:'2026-12',turnoverCents:200000,orders:1}],
 }};
 const markup=overviewSalesDistribution(state);
 assert.match(markup,/Pazaryeri sipariş sayıları/);
 assert.match(markup,/data-default="4"/);
 assert.match(markup,/data-share="%75"/);
 assert.doesNotMatch(markup,/₺|ciro/i);
});

test('one global version across valid store contexts rejects slow responses',()=>{
 const admin={user:{role:'admin'},company:1},client={user:{role:'client',companyId:1},company:1};
 const profile={company:1,audience:'admin',mode:'classic',version:7};
 assert.equal(applyWorkspaceProfile(admin,profile),true);
 assert.equal(applyWorkspaceProfile(client,profile),false);
 assert.equal(applyWorkspaceProfile(admin,{...profile,version:6}),false);
 assert.equal(applyWorkspaceProfile({...admin,company:2},profile),false);
 assert.equal(applyWorkspaceProfile(client,{...profile,version:1,audience:'client',mode:'balanced'}),false);
 assert.equal(applyWorkspaceDesign({mode:'balanced',version:8}),true);
 assert.equal(workspaceDesign().mode,'balanced');
 resetWorkspaceProfile();
 assert.equal(workspaceDesign().mode,'balanced');
});
