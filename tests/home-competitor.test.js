import test from 'node:test';
import assert from 'node:assert/strict';
import {productTable,homeMarketplacePrices} from '../public/home-marketplace-products.js';
import {money} from '../public/ui.js';

const now=Date.parse('2026-03-01T03:00:00Z');
const row={name:'Test',brand:'Test',listingKey:'sku',quantity:2,status:'active',priceCents:1649000,
 competitorCents:1549988,competitorAt:'2026-03-01T04:51:00+03:00'};
const page={provider:'Trendyol',ready:true,showPrices:true,filter:'active',items:[row]};
const state=(role,vizyonaClient=false,viewSales=true)=>({
 company:1,user:{role,companyId:1},
 data:{company:{id:1},workspaceAccess:{vizyonaClient,pages:{inventory:'shown'},grants:{inventory:{view:true,viewSales}}}}
});
const table=(data,user)=>productTable(data,false,homeMarketplacePrices(user,data));

test('The current competitor offer occupies the next column in Istanbul time',ctx=>{
 ctx.mock.timers.enable({apis:['Date'],now});
 for(const user of [state('admin'),state('client'),state('admin',true)]){
  const markup=table(page,user);
  const price=markup.match(/data-price-cents="1649000">(.+?)<\/td>/)?.[1];
  assert.equal(price,money(row.priceCents));
  assert.match(markup,/Satış fiyatı<\/th><th [^>]*>En düşük rakip<\/th>/);
  assert.match(markup,/data-price-cents="1649000">[^<]+<\/td>\s*<td [^>]*data-competitor-price>/);
  const competitor=markup.match(/data-competitor-price>(.+?)<\/td>/)?.[1];
  assert.ok(competitor.includes(money(row.competitorCents)));
  assert.match(competitor,/<details><summary>.*Rakip Fiyat Analizi.*<\/summary>.*04:51<\/time><br>Kargo hariç/);
  assert.equal(markup.match(/<th /g).length,8);
  assert.doesNotMatch(table({...page,provider:'n11'},user),/data-competitor-price|En düşük rakip/);
 }
});

test('Additional channels expose a separate price column only with an explicitly ready source',ctx=>{
 ctx.mock.timers.enable({apis:['Date'],now});
 for(const provider of ['n11','idefix','PTT AVM','Pazarama','Çiçeksepeti']){
  const data={...page,provider,competitorSource:'ready'};
  for(const role of ['admin','client']){
   const user=state(role);
   assert.match(table(data,user),/Satış fiyatı<\/th><th [^>]*>En düşük rakip<\/th>/);
   assert.ok(table(data,user).includes(money(row.competitorCents)));
   for(const competitorSource of [undefined,null,'waiting','invalid',true]){
    assert.doesNotMatch(table({...data,competitorSource},user),/data-competitor-price|En düşük rakip|Buybox/);
   }
  }
  for(const denied of [state('client',true),state('client',false,false)]){
   assert.doesNotMatch(table(data,denied),/data-competitor-price|En düşük rakip|data-price-cents/);
  }
 }
 assert.doesNotMatch(table({...page,provider:'Shopify',competitorSource:'ready'},state('admin')),/En düşük rakip/);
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

const renderOffer=fields=>productTable({...page,items:[{...row,...fields}]},false,true);
test('Buybox changes and price movements are independently verified',ctx=>{
 ctx.mock.timers.enable({apis:['Date'],now});
 const changed={ownOfferRank:2,buyboxWon:false,buyboxChange:'lost',buyboxChangedAt:'2026-03-01T01:11:00Z',competitorDeltaCents:-500};
 const note=renderOffer(changed);
 assert.match(note,/<summary>.*Buybox kaybedildi.*<\/summary>/);
 assert.match(note,/Sıranız · 2.*Buybox sizde değil.*04:11<\/time>.*04:51<\/time>/);
 assert.ok(note.includes(money(99012)+' daha yüksek'));
 assert.ok(note.includes(money(500)+' düştü'));
 const lower=renderOffer({...changed,priceCents:row.competitorCents-1,competitorDeltaCents:700});
 assert.ok(lower.includes(money(1)+' daha düşük'));
 assert.ok(lower.includes(money(700)+' arttı'));
 assert.match(renderOffer({priceCents:row.competitorCents,competitorDeltaCents:0}),/Fiyatınız eşit.*Rakip fiyatı sabit/);
 for(const buyboxChangedAt of ['2026-03-01T02:00:00Z','2026-02-28T19:00:00Z','invalid',null]){
  assert.doesNotMatch(renderOffer({...changed,buyboxChangedAt}),/kaybedildi|Değişim/);
 }
 assert.doesNotMatch(renderOffer({...changed,buyboxChange:'won'}),/kaybedildi|kazanıldı|Değişim/);
 assert.doesNotMatch(renderOffer({...changed,competitorDeltaCents:row.competitorCents}),/arttı/);
});

test('Verified rank and buybox without a competing price do not imply an amount',ctx=>{
 ctx.mock.timers.enable({apis:['Date'],now});
 const solo={competitorCents:null,ownOfferRank:1,buyboxWon:true,buyboxChange:'won',buyboxChangedAt:row.competitorAt,competitorDeltaCents:10};
 const note=renderOffer(solo);
 assert.match(note,/Veri alınamadı/);
 assert.match(renderOffer({...solo,singleSeller:true}),/Tek satıcı sizsiniz/);
 assert.doesNotMatch(renderOffer({...solo,singleSeller:true,competitorAt:undefined}),/Tek satıcı sizsiniz/);
 assert.match(note,/<summary>.*Sıranız · 1.*Buybox sizde.*Buybox kazanıldı.*<\/summary>/);
 assert.doesNotMatch(note,/Kargo hariç|arttı|düştü|Fiyatınız/);
 assert.doesNotMatch(renderOffer({...solo,buyboxWon:undefined}),/Buybox/);
 assert.doesNotMatch(renderOffer({...solo,ownOfferRank:null}),/Sıranız/);
 for(const change of [{ownOfferRank:0,buyboxWon:'true'},{quantity:0},{status:'unknown'},{competitorAt:'2026-02-28T19:00:00Z'}]){
  assert.equal(renderOffer({...solo,...change}),renderOffer({...solo,...change,competitorAt:undefined}));
 }
});

test('Inactive, missing, invalid, stale and future quotes render exactly as before',ctx=>{
 ctx.mock.timers.enable({apis:['Date'],now});
 const at=offset=>new Date(now+offset).toISOString();
 const render=changes=>productTable({...page,items:[{...row,...changes}]},false,true);
 assert.match(render({competitorAt:at(-21600000)}),/En düşük rakip/);
 for(const changes of [
  {status:'unknown'},{quantity:0},{quantity:'1'},
  ...[null,0,-1,1.5,'1000',Number.MAX_SAFE_INTEGER+1].map(competitorCents=>({competitorCents})),
  ...[null,now,at(1),at(-21600001),'2026-02-29T13:00:00Z','2026-03-01T03:00:00','invalid','"><img src=x>'].map(competitorAt=>({competitorAt}))
 ]){
  assert.equal(render(changes),render({...changes,competitorAt:undefined,competitorCents:undefined}));
 }
});
