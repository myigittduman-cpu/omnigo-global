import test from 'node:test';
import assert from 'node:assert/strict';
import {productTable,homeMarketplacePrices,canOpenMarketAnalysis} from '../public/home-marketplace-products.js';
import {competitorTable} from '../public/competitor-analysis.js';
import {money} from '../public/ui.js';

const now=Date.parse('2026-03-01T03:00:00Z');
const row={name:'Test',brand:'Test',sku:'SKU',listingKey:'a'.repeat(64),quantity:2,status:'active',priceCents:1649000,
 competitorCents:1549988,competitorAt:'2026-03-01T04:51:00+03:00'};
const page={provider:'Trendyol',ready:true,showPrices:true,filter:'active',items:[row]};
const state=(role,vizyonaClient=false,viewSales=true)=>({
 company:1,user:{role,companyId:1},
 data:{company:{id:1},inventoryLayout:{marketplaceChannels:['Trendyol','n11','idefix','PTT AVM','Pazarama','Çiçeksepeti']},workspaceAccess:{vizyonaClient,pages:{inventory:'shown'},grants:{inventory:{view:true,viewMarketplaceStocks:true,viewSales}}}}
});
const table=(data,user)=>productTable(data,false,homeMarketplacePrices(user,data));


test('The product catalogue only displays own prices and links authorized users to analysis',()=>{
 for(const user of [state('admin'),state('client'),state('admin',true)]){
  const markup=table(page,user);
  assert.ok(markup.includes(money(row.priceCents)));
  assert.equal(markup.match(/<th /g).length,7);
  assert.ok(!markup.includes(money(row.competitorCents)));
  assert.doesNotMatch(markup,/data-competitor-price|En düşük rakip|Buybox/);
  assert.equal(canOpenMarketAnalysis(user,page),true);
  for(const patch of [{provider:'Shopify'},{ready:false},{filter:'unknown'},{showPrices:false}]){
   assert.equal(canOpenMarketAnalysis(user,{...page,...patch}),false);
  }
  assert.equal(canOpenMarketAnalysis({...user,company:2},page),false);
 }
});

test('Additional channels link to analysis only with an explicitly ready price source',()=>{
 for(const provider of ['n11','idefix','PTT AVM','Pazarama','Çiçeksepeti']){
  const data={...page,provider,competitorSource:'ready'};
  for(const role of ['admin','client']){
   const user=state(role);
   assert.equal(canOpenMarketAnalysis(user,data),true);
   assert.doesNotMatch(table(data,user),/data-competitor-price|En düşük rakip|Buybox/);
   for(const competitorSource of [undefined,null,'waiting','invalid',true]){
    assert.equal(canOpenMarketAnalysis(user,{...data,competitorSource}),false);
   }
  }
  for(const denied of [state('client',true),state('client',false,false)]){
   assert.equal(canOpenMarketAnalysis(denied,data),false);
   assert.doesNotMatch(table(data,denied),/data-competitor-price|En düşük rakip|data-price-cents/);
  }
 }
});

test('Both price permissions are required and Vizyona customer prices stay hidden',ctx=>{
 ctx.mock.timers.enable({apis:['Date'],now});
 const ranked={...page,items:[{...row,ownOfferRank:1,buyboxWon:true,buyboxChange:'won',buyboxChangedAt:row.competitorAt}]};
 for(const user of [state('client',true),state('client',false,false)]){
  assert.doesNotMatch(table(ranked,user),/data-price-cents|En düşük rakip|Kargo hariç|datetime|details|Buybox|Sıranız/);
 }
 for(const showPrices of [false,null,undefined,1]){
  assert.doesNotMatch(productTable({...ranked,showPrices},false,true),/details|Buybox|Sıranız|datetime/);
 }
 assert.doesNotMatch(productTable({...ranked,filter:'unknown'},false,true),/details|Buybox|Sıranız|datetime/);
});

const renderOffer=fields=>competitorTable(state('admin'),page.provider,{...page,pageSize:100,page:0,total:1,items:[{...row,...fields}]},now);
test('Buybox changes and price movements remain available in analysis',()=>{
 const changed={ownOfferRank:2,buyboxWon:false,buyboxChange:'lost',buyboxChangedAt:'2026-03-01T01:11:00Z',competitorDeltaCents:-500};
 const note=renderOffer(changed);
 for(const text of ['Buybox kaybedildi','Sizde değil','04:11','04:51','+'+money(99012),money(500)+' düştü'])assert.ok(note.includes(text),text);
 const lower=renderOffer({...changed,priceCents:row.competitorCents-1,competitorDeltaCents:700});
 assert.ok(lower.includes('−'+money(1)));
 assert.ok(lower.includes(money(700)+' arttı'));
 assert.match(renderOffer({priceCents:row.competitorCents,competitorDeltaCents:0}),/Rakip fiyatı sabit/);
 for(const buyboxChangedAt of ['2026-03-01T02:00:00Z','2026-02-28T19:00:00Z','invalid',null]){
  assert.doesNotMatch(renderOffer({...changed,buyboxChangedAt}),/kaybedildi|Değişim/);
 }
 assert.doesNotMatch(renderOffer({...changed,buyboxChange:'won'}),/kaybedildi|kazanıldı|Değişim/);
 assert.doesNotMatch(renderOffer({...changed,competitorDeltaCents:row.competitorCents}),/arttı/);
});

test('Rank and buybox alone never imply a competing price',()=>{
 const solo={competitorCents:null,ownOfferRank:1,buyboxWon:true,buyboxChange:'won',buyboxChangedAt:row.competitorAt,competitorDeltaCents:10};
 const note=renderOffer(solo);
 assert.match(note,/Veri alınamadı/);
 assert.match(renderOffer({...solo,singleSeller:true}),/Tek satıcı sizsiniz/);
 assert.doesNotMatch(renderOffer({...solo,singleSeller:true,competitorAt:undefined}),/Tek satıcı sizsiniz/);
 assert.match(note,/Sizde.*Buybox kazanıldı/);
 assert.doesNotMatch(note,/arttı|düştü/);
 assert.doesNotMatch(renderOffer({...solo,buyboxWon:undefined}),/Sizde/);
 for(const change of [{ownOfferRank:0,buyboxWon:'true'},{quantity:0},{status:'unknown'},{competitorAt:'2026-02-28T19:00:00Z'}]){
  assert.equal(renderOffer({...solo,...change}),renderOffer({...solo,...change,competitorAt:undefined}));
 }
});

test('Inactive, missing, invalid, stale and future quotes do not contribute to analysis',()=>{
 const at=offset=>new Date(now+offset).toISOString();
 const render=renderOffer;
 assert.ok(render({competitorAt:at(-21600000)}).includes(money(row.competitorCents)));
 for(const changes of [
  {status:'unknown'},{quantity:0},{quantity:'1'},
  ...[null,0,-1,1.5,'1000',Number.MAX_SAFE_INTEGER+1].map(competitorCents=>({competitorCents})),
  ...[null,now,at(1),at(-21600001),'2026-02-29T13:00:00Z','2026-03-01T03:00:00','invalid','"><img src=x>'].map(competitorAt=>({competitorAt}))
 ]){
  assert.equal(render(changes),render({...changes,competitorAt:undefined,competitorCents:undefined}));
 }
});
