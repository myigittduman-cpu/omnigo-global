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
 return {company:4,user:{role,companyId:4},data:{company,workspaceAccess:structuredClone(workspaceAccess),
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

const checkedAt=1798634000;
const stock={state:'ready',active:495,archived:149,missing:11,checkedAt,held:true};
const fiestaWeb={sourceState:'ready',attemptedAt:checkedAt,orderCount:0,cancelled:0,returned:0,
 catalog:{state:'ready',products:95},stock,questions:{state:'disabled',count:0},
 payouts:{state:'no_records',checkedAt},shared:true};
const report={company,items:[],fiestaWeb};
const render=(changes={})=>healthResult({...report,fiestaWeb:{...fiestaWeb,...changes}},'',{admin:true});
function service(view,key){
 const match=view.match(new RegExp('<li data-service="'+key+'">([\\s\\S]*?)</li>'));
 assert.ok(match,'Missing '+key+' service');
 return match[1].replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim();
}

test('only selected Fiesta administrators see the website card and history action',()=>{
 for(const query of ['','Fiesta Web','Fiestaankastre Web','fiestaankastre.com']){
  const view=healthResult(report,query,{admin:true});
  assert.match(view,/Sipariş kaynağı bağlı/);
  assert.equal(view.match(/data-fiesta-history/g)?.length,1);
 }
 for(const changes of [{readOnly:true},{company:other},{company:{id:4,name:other.name}},
  {company:{id:1,name:company.name}},{company:null},{fiestaWeb:null}]){
  const view=healthResult({...report,...changes},'',{admin:true});
  assert.doesNotMatch(view,/fiesta-web\.png|data-fiesta-history|495 etkin|95 ürün/);
 }
 for(const view of [healthResult(report),healthResult(report,'',{admin:false}),
  healthResult(report,'',{admin:true,shopify:true}),healthResult(report,'amazon',{admin:true})]){
  assert.doesNotMatch(view,/fiesta-web\.png|data-fiesta-history|495 etkin|95 ürün/);
 }
 const sibling={companyId:2,channel:'Fiesta Web',storeName:'Other',active:false};
 const cards=items=>healthResult({...report,items},'',{admin:true});
 assert.match(cards([sibling]),/data-fiesta-history/);
 const duplicate=cards([{...sibling,companyId:4}]);
 assert.equal(duplicate.match(/<article class="health-card">/g)?.length,1);
 assert.doesNotMatch(duplicate,/data-fiesta-history/);
});

test('Fiesta displays source-specific evidence without implying a completed stock transfer',()=>{
 const view=render();
 assert.match(view,/data-health-transfer="orders"[\s\S]*Doğrudan okuma/);
 assert.match(view,/data-health-transfer="catalog"[\s\S]*95 ürün · Yayımlandı/);
 assert.match(view,/0 web siparişi · Ortak sipariş listesine bağlı/);
 assert.match(view,/is-success[\s\S]*data-health-notice/);
 assert.match(view,/data-health-refresh/);
 assert.equal(view.match(/<li data-service=/g)?.length,4);
 assert.match(service(view,'catalog'),/Paraşüt · Ana depo Okundu 495 etkin · 149 arşivli · \d\d\.\d\d\.\d{4} \d\d:\d\d 11 etkin kartta miktar eksik Web satışı kapalı/);
 assert.match(service(view,'questions'),/Ürün soruları Form kapalı 0 kayıt/);
 assert.match(service(view,'payouts'),/PayTR · Hakedişler Planlı ödeme yok Döküm · \d\d\.\d\d\.\d{4} \d\d:\d\d/);
 assert.match(service(view,'requests'),/0 iptal · 0 iade/);
 assert.doesNotMatch(view,/data-health-manual|value="100"|Tamamlandı|data-flow-active|XML|Entegra|7 gün|vizyona-web|data-health-order-channel/);
});

test('independent service states stay distinct from orders and published catalogue size',()=>{
 const view=render({shared:false,orderCount:9,cancelled:2,returned:1,catalog:{state:'ready',products:0},
  stock:{...stock,state:'mismatch',held:false,missing:0},questions:{state:'ready',count:3},
  payouts:{state:'ready',checkedAt}});
 assert.match(view,/9 web siparişi · Liste bağlantısı doğrulanamadı/);
 assert.match(view,/0 ürün · Yayımlandı/);
 assert.match(service(view,'catalog'),/Kart farkı var/);
 assert.doesNotMatch(service(view,'catalog'),/Okundu|Web satışı kapalı|miktar eksik/);
 assert.match(service(view,'questions'),/Form açık 3 kayıt/);
 assert.match(service(view,'payouts'),/Planlı ödeme var/);
 assert.match(service(view,'requests'),/2 iptal · 1 iade/);
 const stale=render({stock:{...stock,state:'stale'},payouts:{state:'stale',checkedAt}});
 for(const key of ['catalog','payouts'])assert.match(service(stale,key),/Güncel değil/);
 for(const changes of [{attemptedAt:null},{sourceState:'unavailable'}]){
  const failed=render(changes);
  assert.match(failed,/is-warning/);
  assert.match(failed,/Kontrol gerekli/);
  assert.doesNotMatch(failed,/Sipariş kaynağı bağlı|is-success|Doğrudan okuma|0 iptal/);
  assert.match(service(failed,'requests'),/Doğrulanamadı/);
  assert.match(service(failed,'catalog'),/495 etkin/);
  assert.match(failed,/data-fiesta-history/);
 }
});

test('missing or malformed evidence never becomes a zero count or a positive status',()=>{
 const legacy=healthResult({...report,fiestaWeb:{sourceState:'ready',attemptedAt:checkedAt}},'',{admin:true});
 assert.match(legacy,/data-health-transfer="catalog"[\s\S]*Raporlanmıyor/);
 const incomplete=render({stock:{...stock,checkedAt:null},catalog:{state:'ready',products:-1},
  questions:{state:'disabled',count:null},payouts:{state:'ready',checkedAt:0},cancelled:-1});
 for(const view of [legacy,incomplete]){
  for(const key of ['catalog','questions','payouts','requests'])assert.match(service(view,key),/Doğrulanamadı/);
  assert.doesNotMatch(view,/Yayımlandı|Okundu|Form kapalı|Planlı ödeme|0 iptal|0 iade|0 kayıt|value="100"|Tamamlandı/);
 }
});

test('Fiesta orders shortcut is independent of catalogue access',()=>{
 const state=fixture('client');
 state.data.inventoryLayout.marketplaceChannels=[];
 const render=()=>homeDirectory(state,[],{},()=> '');
 assert.match(render(),/data-home-market="Fiesta Web"/);
 state.data.workspaceAccess.grants.orders.view=false;
 assert.doesNotMatch(render(),logo);
});
