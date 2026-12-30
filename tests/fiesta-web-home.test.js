import test from 'node:test';
import assert from 'node:assert/strict';
import {healthResult} from '../public/connection-health.js';
import {homeDirectory} from '../public/workspace-home.js';
import {calendarToday} from '../public/calendar-date.js';
import {homeSalesSection,dailyOrderFigures} from '../public/home-daily-orders.js';
import {webChannel,marketplaceBrand} from '../public/marketplace-branding.js';

const company={id:4,name:'FIESTA ANKASTRE'};
const other={id:2,name:'Terzioğlu Shop'};
const day=calendarToday();
const logo=/fiesta-web\.png/g;
const channels=[{channel:'n11',orders:2,turnoverCents:11000},{channel:'Fiesta Web',orders:1,turnoverCents:12000}];
const workspaceAccess={pages:{orders:'shown',inventory:'shown'},grants:{orders:{view:true},inventory:{view:true,viewMarketplaceStocks:true}}};
function fixture(role){
 return {company:4,user:{role,companyId:4},data:{company,workspaceAccess,
  inventoryLayout:{marketplaceChannels:['Pazarama','n11']},
  homeDay:{date:day,channels,showAmounts:true},homeMonth:{month:day.slice(0,7),channels,showAmounts:true}}};
}

test('Fiesta uses its one existing website provider and the original wide logo',()=>{
 assert.equal(webChannel(company).id,'website');
 assert.equal(webChannel({id:'4',name:'FİESTA ANKASTRE'}).ordersPath,'/fiesta-web/orders');
 for(const c of [null,other,{id:4,name:'Vizyona'},{id:1,name:company.name}])assert.equal(webChannel(c),null);
 assert.equal(marketplaceBrand('Fiesta Web').shape,'wide');
 for(const role of ['admin','client']){
  const state=fixture(role);
  const render=s=>homeDirectory(s,[],{},()=> '');
  const home=render(state);
  assert.equal(home.match(logo)?.length,1);
  assert.match(home,/data-home-market="Fiesta Web"/);
  assert.doesNotMatch(home,/vizyona-web|Vizyona Web/);
  assert.doesNotMatch(render({...state,company:1}),logo);
  assert.doesNotMatch(render({...state,demo:true}),logo);
 }
});

test('website figures are separate and cannot be double counted',()=>{
 for(const role of ['admin','client'])for(const limited of [true,false]){
  const state=fixture(role);
  const view=homeSalesSection(state,true,limited);
  assert.equal(view.match(/data-web-today/g)?.length,1);
  assert.equal(view.match(/data-web-month/g)?.length,1);
  const [daily,monthly]=view.split('data-web-month');
  assert.doesNotMatch(daily,logo);
  assert.match(daily,/data-web-today[^>]*>Fiestaankastre Web <b>—<\/b>/);
  assert.equal(monthly.match(logo)?.length,1);
  assert.doesNotMatch(view,/Vizyona Web|120,00|230,00/);
  assert.doesNotMatch(homeSalesSection(state,false,limited),/data-web-today|data-web-month/);
 }
 const figures=dailyOrderFigures({showAmounts:true,channels:channels.map(x=>({...x,grossCents:x.turnoverCents}))},['Fiesta Web','n11']);
 assert.match(figures,/110,00/);
 assert.doesNotMatch(figures,/Fiesta Web|230,00/);
});

test('only the selected Fiesta administrator can see the local connection card',()=>{
 const report={company,items:[],fiestaWeb:{sourceState:'ready',attemptedAt:1798634000}};
 const render=(r=report,opts={},query='')=>healthResult(r,query,{admin:true,...opts});
 assert.match(render(),/Sipariş kaynağı bağlı/);
 assert.match(render(report,{},'Fiesta Web'),/Sipariş kaynağı bağlı/);
 assert.match(render(report,{},'Fiestaankastre Web'),/Sipariş kaynağı bağlı/);
 assert.match(render(),/data-health-transfer="orders"[\s\S]*Doğrudan okuma/);
 assert.match(render(),/data-health-transfer="catalog"[\s\S]*Raporlanmıyor/);
 assert.match(render(),/is-success[\s\S]*data-health-notice/);
 assert.match(render(),/data-health-refresh/);
 assert.equal(render().match(/<li data-service=/g)?.length,4);
 assert.doesNotMatch(render(),/data-health-manual|value="100"|Tamamlandı|data-flow-active/);
 const failed=render({...report,fiestaWeb:{sourceState:'ready',attemptedAt:null}});
 assert.match(failed,/is-warning/);
 assert.doesNotMatch(failed,/Sipariş kaynağı bağlı|is-success|Doğrudan okuma/);
 const duplicate=render({...report,items:[{companyId:4,channel:'Fiesta Web',storeName:'Fiesta',active:false}]});
 assert.equal(duplicate.match(/<article class="health-card">/g)?.length,1);
 assert.doesNotMatch(render(),/XML|Entegra|7 gün|vizyona-web|data-health-order-channel/);
 assert.match(render({...report,fiestaWeb:{sourceState:'unavailable'}}),/Kontrol gerekli/);
 for(const v of [render(report,{admin:false}),render(report,{shopify:true}),render({...report,company:other}),
   render({...report,readOnly:true}),render(report,{},'amazon'),render({...report,fiestaWeb:null})])assert.doesNotMatch(v,logo);
});

test('Fiesta orders shortcut is independent of catalogue access',()=>{
 const state=fixture('client');
 state.data.inventoryLayout.marketplaceChannels=[];
 const render=()=>homeDirectory(state,[],{},()=> '');
 assert.match(render(),/data-home-market="Fiesta Web"/);
 state.data.workspaceAccess.grants.orders.view=false;
 assert.doesNotMatch(render(),logo);
});
