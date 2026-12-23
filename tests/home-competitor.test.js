import test from 'node:test';
import assert from 'node:assert/strict';
import {productTable,homeMarketplacePrices} from '../public/home-marketplace-products.js';
import {money} from '../public/ui.js';

const now=Date.parse('2026-03-01T03:00:00Z');
const row={name:'Test',brand:'Test',listingKey:'sku',quantity:2,status:'active',priceCents:1649000,
 competitorCents:1549988,competitorAt:'2026-03-01T04:51:00+03:00'};
const page={ready:true,showPrices:true,filter:'active',items:[row]};
const state=(role,vizyonaClient=false,viewSales=true)=>({
 company:1,user:{role,companyId:1},
 data:{company:{id:1},workspaceAccess:{vizyonaClient,pages:{inventory:'shown'},grants:{inventory:{view:true,viewSales}}}}
});
const table=(data,user)=>productTable(data,false,homeMarketplacePrices(user,data));

test('Current competitor offer is shown under the existing sale price in Istanbul time',ctx=>{
 ctx.mock.timers.enable({apis:['Date'],now});
 for(const user of [state('admin'),state('client'),state('admin',true)]){
  const markup=table(page,user);
  const price=markup.match(/data-price-cents="1649000">(.+?)<\/td>/)?.[1];
  assert.ok(price.startsWith(money(row.priceCents)));
  assert.ok(price.includes('En düşük rakip')&&price.includes(money(row.competitorCents)));
  assert.match(price,/04:51<\/time> · Kargo hariç/);
  assert.equal(markup.match(/<th /g).length,7);
 }
});

test('Both price permissions are required and Vizyona customer prices stay hidden',ctx=>{
 ctx.mock.timers.enable({apis:['Date'],now});
 for(const user of [state('client',true),state('client',false,false)]){
  assert.doesNotMatch(table(page,user),/data-price-cents|En düşük rakip|Kargo hariç|datetime/);
 }
 for(const showPrices of [false,null,undefined,1]){
  assert.doesNotMatch(productTable({...page,showPrices},false,true),/En düşük rakip|Kargo hariç|datetime/);
 }
 assert.doesNotMatch(productTable({...page,filter:'unknown'},false,true),/En düşük rakip/);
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
