import test from 'node:test';
import assert from 'node:assert/strict';
import {buyboxChanges,competitorChannels,competitorTable} from '../public/competitor-analysis.js';
import {money} from '../public/ui.js';

const sourceChannels=['n11','idefix','PTT AVM','Pazarama','Çiçeksepeti'];
const providers=['Trendyol','Amazon Türkiye','Hepsiburada','Koçtaş','MediaMarkt Türkiye','Teknosa',...sourceChannels];
const state=(role='client',inventory={},vizyonaClient=false,channels=providers)=>({
 company:91,user:{role,id:123,companyId:91},data:{company:{id:91},inventoryLayout:{marketplaceChannels:channels},
  workspaceAccess:{vizyonaClient,pages:{inventory:'shown'},grants:{inventory:{view:true,viewSales:true,viewMarketplaceStocks:true,...inventory}}}}
});
const now=Date.parse('2026-03-01T04:00:00Z');
const stamp=offset=>new Date(now+offset).toISOString();
const row={name:'Product',sku:'ABC-02',listingKey:'a'.repeat(64),quantity:2,status:'active',
 priceCents:166600,competitorCents:155500,ownOfferRank:2,buyboxWon:false,competitorAt:stamp(-30000)};
const page={provider:'Trendyol',filter:'active',ready:true,showPrices:true,pageSize:100,page:0,total:1,items:[row]};
const render=(changes,user=state())=>competitorTable(user,'Trendyol',{...page,...changes},now);
test('Hepsiburada separates seller rank from verified competitor prices',()=>{
 const provider='Hepsiburada';
 const ranked={...row,sku:'ONLYRANK',competitorCents:null,ownOfferRank:1,buyboxWon:null};
 const data={...page,provider,total:2,items:[ranked,{...row,listingKey:'b'.repeat(64)}]};
 const view=competitorTable(state(),provider,data,now);
 assert.ok(view.indexOf('ABC-02')>=0&&view.indexOf('ABC-02')<view.indexOf('ONLYRANK'));
 assert.match(view,/Veri alınamadı/);
 assert.match(competitorTable(state(),provider,data,now,'mine'),/ONLYRANK/);
 assert.doesNotMatch(competitorTable(state(),provider,data,now,'priced'),/ONLYRANK/);
});
const changed=patch=>render({items:[{...row,...patch}]});
test('Only a fresh confirmed sole seller receives the solo label',()=>{
 const solo={singleSeller:true,competitorCents:null,ownOfferRank:null,buyboxWon:null};
 assert.match(changed(solo),/En düşük rakip · Tek satıcı sizsiniz/);
 assert.match(changed(solo),/<small>Tek satıcı sizsiniz<\/small>/);
 for(const patch of [{singleSeller:undefined},{competitorAt:stamp(-21601000)},{ownOfferRank:2},{buyboxWon:false}]){
  assert.match(changed({...solo,...patch}),/Veri alınamadı/);
 }
 assert.doesNotMatch(changed({singleSeller:true}),/Tek satıcı sizsiniz/);
});
test('Large price gaps flag fresh comparable offers in either direction only',()=>{
 for(const [priceCents,competitorCents] of [[30001,10000],[10000,30001]])
  assert.match(changed({priceCents,competitorCents}),/data-price-warning/);
 for(const patch of [{priceCents:30000,competitorCents:10000},{priceCents:0},{competitorCents:null},{competitorCents:1,competitorAt:stamp(-864000000)}])
  assert.doesNotMatch(changed(patch),/data-price-warning/);
});

test('One anonymous Buybox notice on a confirmed page refresh, no replay on filters or late reads',()=>{
 const b={...row,listingKey:'b'.repeat(64),buyboxWon:true};
 const before={...page,total:2,items:[row,b]};
 const after={...before,items:before.items.map(item=>({...item,competitorAt:stamp(-100),
  buyboxWon:!item.buyboxWon,buyboxChangedAt:stamp(-1000),buyboxChange:item.buyboxWon?'lost':'won'}))};
 for(const role of ['admin','client']){
  const user=state(role),changes=buyboxChanges(user);
  const refresh=(data,reset=false)=>changes('Trendyol',data,reset,now);
  assert.equal(refresh(before),'');
  assert.equal(refresh(after),'1 Buybox kazanıldı · 1 Buybox kaybedildi');
  for(const filter of ['won','lost','all'])competitorTable(user,'Trendyol',after,now,filter);
  assert.equal(refresh(after),'');
  assert.equal(refresh(before),'');
  assert.equal(refresh(after),'');
  assert.equal(refresh(before,true),'');
  assert.equal(refresh(after,true),'');
 }
});

test('Buybox notifications require the same page, workspace, grants and a fresh source event',()=>{
 const win={...row,buyboxWon:true,buyboxChange:'won',competitorAt:stamp(-1),buyboxChangedAt:stamp(-10)};
 for(const patch of [{buyboxChange:null},{buyboxChangedAt:stamp(-30001)},{buyboxChangedAt:stamp(5)},
  {status:'closed'},{companyId:8},{listingKey:'c'.repeat(64)},{buyboxWon:false}]){
  const refresh=buyboxChanges(state());
  refresh('Trendyol',page,false,now);
  assert.equal(refresh('Trendyol',{...page,items:[{...win,...patch}]},false,now),'');
 }
 for(const revoke of [u=>u.company++,u=>u.user.id++,u=>u.data.workspaceAccess.grants.inventory.viewSales=false]){
  const user=state(),refresh=buyboxChanges(user);
  refresh('Trendyol',page,false,now);
  revoke(user);
  assert.equal(refresh('Trendyol',{...page,items:[win]},false,now),'');
 }
});

test('Only connected supported channels with both inventory and price access, prioritizing Trendyol and Amazon',()=>{
 for(const role of ['admin','client']){
  assert.deepEqual(competitorChannels(state(role,{},false,['n11',...providers.toReversed(),'Trendyol'])),providers);
  assert.deepEqual(competitorChannels(state(role,{},false,['PTT AVM','Koçtaş','Amazon Türkiye'])),['Amazon Türkiye','Koçtaş','PTT AVM']);
 }
 assert.deepEqual(competitorChannels(state('admin',{},true)),providers);
 for(const user of [state('client',{},true),state('client',{viewSales:false}),state('client',{viewMarketplaceStocks:false}),
    state('client',{view:false}),{...state(),demo:true},{...state(),company:10},{...state(),user:{role:'client',companyId:10}},
    state('client',{},false,['Shopify']),state('guest')]){
  assert.deepEqual(competitorChannels(user),[]);
  assert.equal(render({},user),null);
 }
});

test('Additional marketplaces distinguish pending sources from verified prices without leaking offers',()=>{
 for(const provider of sourceChannels){
  const user=state('client',{},false,[provider]);
  const data={...page,provider,competitorSource:'waiting'};
  assert.deepEqual(competitorChannels(user),[provider]);
  const view=competitorTable(user,provider,data,now);
  assert.match(view,/Doğrulanmış veri kaynağı bekleniyor\. Otomatik fiyat değişikliği kapalı\./);
  assert.doesNotMatch(view,/ABC-02|<table|data-open-price|Buybox/);
  assert.equal(competitorTable(user,provider,{...data,total:0,items:[]},now,'priced'),view);
  for(const changes of [{showPrices:false},{companyId:3},{competitorSource:undefined},{competitorSource:'invalid'}]){
   assert.equal(competitorTable(user,provider,{...data,...changes},now),null);
  }
  const ready={...data,competitorSource:'ready'};
  for(const role of ['admin','client']){
   const markup=competitorTable(state(role),provider,ready,now);
   assert.match(markup,/En düşük rakip/);
   assert.ok(markup.includes(money(row.competitorCents)));
  }
  for(const denied of [state('client',{},true),state('client',{viewSales:false}),state('client',{},false,['Trendyol'])]){
   assert.equal(competitorTable(denied,provider,ready,now),null);
   assert.equal(competitorTable(denied,provider,data,now),null);
  }
  const refresh=buyboxChanges(user);
  refresh(provider,ready,false,now);
  const win={...row,buyboxWon:true,buyboxChange:'won',competitorAt:stamp(-1),buyboxChangedAt:stamp(-10)};
  assert.equal(refresh(provider,{...data,items:[win]},false,now),'');
  assert.equal(refresh(provider,{...ready,items:[win]},false,now),'');
 }
});

test('Wrong marketplace, company, catalogue or permission never renders a price',()=>{
 for(const patch of [{provider:'Amazon Türkiye'},{filter:'unknown'},{ready:false},{showPrices:false},{companyId:9},
   {pageSize:20},{page:-1},{items:null},{items:[null]},...[{status:'unknown'},{quantity:0},{companyId:9}].map(p=>({items:[{...row,...p}]}))]){
  assert.equal(render(patch),null);
 }
});

test('Fresh prices, comparisons, rank, explicit buybox loss and Istanbul time',()=>{
 const view=render({});
 assert.equal(view.match(/<th scope="col">/g).length,8);
 for(const value of [money(166600),money(155500),'+'+money(11100),'<td>2</td>','Sizde değil','06:59'])assert.ok(view.includes(value),value);
 assert.ok(changed({priceCents:144400}).includes('−'+money(11100)));
 assert.ok(changed({priceCents:155500}).includes(money(0)));
 const rankOnly=changed({competitorCents:null,ownOfferRank:1,buyboxWon:true});
 assert.match(rankOnly,/Veri alınamadı<\/small><\/td><td>—<\/td>\s*<td>1<\/td><td><span class="comparison-positive">Sizde<\/span><\/td>/);
 assert.match(changed({competitorAt:stamp(-21600000)}),/<time /);
});

test('Unverified offers, invalid identifiers, stale and future observations have no inferred amounts or status',()=>{
 const absent=changed({competitorAt:undefined});
 const invalid=changed({listingKey:'bad'});
 assert.doesNotMatch(invalid,/data-open-price|data-price-preview|Sizde|<time /);
 assert.ok(!invalid.includes(money(row.competitorCents)));
 for(const patch of [{competitorCents:'123',ownOfferRank:0,buyboxWon:'true'},
  ...[stamp(-21600001),stamp(1),'2026-02-29T03:30:00Z','2026-03-01T03:30:00',null].map(competitorAt=>({competitorAt}))]){
  assert.equal(changed(patch),absent);
 }
 assert.doesNotMatch(changed({sku:' '}),/<time |Sizde/);
 assert.ok(!absent.includes(money(row.competitorCents)));
 assert.ok(absent.includes(money(row.priceCents)));
});

test('Current observations first, escaping names and identifiers without changing the response',()=>{
 const first={...row,competitorAt:null,name:'Unknown'};
 const items=[first,{...row,name:'<img src=x>',sku:'"><script>'}];
 const view=render({items,total:2});
 assert.ok(view.includes('&lt;img')&&view.indexOf('&lt;img')<view.indexOf('Unknown'));
 assert.doesNotMatch(view,/<script>|<img src=x>/);
 assert.equal(items[0],first);
});

test('History is tied to the fresh minimum and one validated observation per Istanbul day',()=>{
 const latest={priceCents:row.competitorCents,at:row.competitorAt};
 const earlier={priceCents:110100,at:stamp(-29*86400000)};
 const patch={competitorSellerName:'Örnek & Eşya',competitorHistory:[earlier,latest]};
 const table=changed(patch);
 assert.match(table,/data-open-price="[a-f0-9]{64}"/);
 assert.doesNotMatch(table,/data-open-history|aria-haspopup="dialog"/);
 assert.match(table,/<template data-observations>/);
 assert.doesNotMatch(table,/<details data-price-history/);
 assert.doesNotMatch(changed({competitorCents:null}),/data-price-preview|data-open-history/);
 assert.match(table,/Örnek &amp; Eşya/);
 assert.ok(table.includes(money(earlier.priceCents)));
 assert.match(table,/Fiyat geçmişi \(2\)/);
 for(const competitorHistory of [[earlier],[earlier,earlier,latest],[{...earlier,at:stamp(-30*86400000)},latest],
  [{...earlier,priceCents:-1},latest],[{...latest,priceCents:1200}],Array(31).fill(latest)]){
  assert.doesNotMatch(changed({competitorHistory}),/data-price-history/);
 }
 for(const diff of [{competitorAt:stamp(-21601000)},{competitorCents:null},{sku:''}]){
  assert.doesNotMatch(changed({...patch,...diff}),/data-price-history|Örnek/);
 }
 assert.doesNotMatch(changed({competitorSellerName:'<script>'}),/competitor-seller|<script>/);
});

test('Page filters separate current Buybox status, verified changes and absent data',()=>{
 const lost={...row,buyboxChange:'lost',buyboxChangedAt:stamp(-45000)};
 const won={...lost,buyboxChange:'won',buyboxWon:true,ownOfferRank:1};
 const filter=(item,key)=>competitorTable(state(),'Trendyol',{...page,items:[item]},now,key);
 for(const [item,key] of [[lost,'lost'],[won,'won'],[row,'other'],[won,'mine'],[row,'priced'],[{...row,competitorCents:null},'missing']]){
  assert.match(filter(item,key),/<table>/);
 }
 assert.match(filter(lost,'lost'),/Buybox kaybedildi/);
 assert.match(filter(won,'won'),/Buybox kazanıldı/);
 for(const item of [won,row,{...lost,buyboxWon:true},{...lost,buyboxChangedAt:stamp(-1000)},
   {...lost,buyboxChangedAt:stamp(-21601000)},{...lost,buyboxChangedAt:stamp(5000)}]){
  assert.doesNotMatch(filter(item,'lost'),/<table>/);
 }
});

test('Own price, signed gap and buybox use independent comparison colors',()=>{
 for(const role of ['admin','client']){
  const tones=changes=>Array.from(render({items:[{...row,...changes}]},state(role)).matchAll(/class="comparison-(positive|negative)"/g),m=>m[1]);
  assert.deepEqual(tones({}),['negative','positive','negative']);
  assert.deepEqual(tones({priceCents:140000,buyboxWon:true,ownOfferRank:1}),['positive','negative','positive']);
  assert.deepEqual(tones({priceCents:row.competitorCents}),['negative']);
  assert.deepEqual(tones({competitorCents:null,buyboxWon:null,ownOfferRank:null}),[]);
 }
});
