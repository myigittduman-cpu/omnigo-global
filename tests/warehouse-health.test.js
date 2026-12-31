import test from 'node:test';
import assert from 'node:assert/strict';
import {healthResult} from '../public/connection-health.js';
import {warehouseChannel} from '../public/warehouse-health.js';

const now=1798730523;
const item={companyId:4,channel:'Hepsiburada',provider:'hepsiburada',status:'ready',active:true,services:{
 catalog:{status:'error',message:'ARCHIVE'},requests:{status:'error'},payouts:{status:'no_records'}},
 catalogRead:{error:'ARCHIVE',attempts:10},transfers:{catalog:{status:'error'}},updateOperations:{price:'succeeded'},priceOperationAt:now};
const channel={linked:10,verified:2,pending:0,failed:0,blocked:0,permitted:true,checkedAt:now};
const mainWarehouse={state:'ready',active:20,linked:15,review:2,differences:0,missing:1,reservations:0,checkedAt:now,watch:{state:'ready',checkedAt:now},
 dispatchEnabled:true,channels:{hepsiburada:channel}};
const report={company:{id:4,name:'Fiesta Ankastre'},items:[item],checkedAt:new Date(now*1000).toISOString(),mainWarehouse};
test('only an authorized warehouse report replaces the archived inbound feed',()=>{
 const html=healthResult(report,'',{admin:true});
 assert.match(html,/Eşleşen \/ etkin kart/);
 assert.match(html,/15 \/ 20/);
 assert.match(html,/2 \/ 10/);
 assert.match(html,/data-warehouse-card="Hepsiburada"/);
 assert.match(html,/data-health-matrix-cell="Hepsiburada:price"/);
 assert.match(html,/İptal ve iade/);
 assert.doesNotMatch(html,/ARCHIVE|Ürün ve katalog|Ürün ve stok okuması|data-health-transfer="catalog"/);
 for(const opts of [{admin:false},{admin:true,shopify:true}])assert.doesNotMatch(healthResult(report,'',opts),/warehouse-stats/);
 for(const data of [{...report,readOnly:true},{...report,mainWarehouse:undefined}])assert.doesNotMatch(healthResult(data,'',{admin:true}),/warehouse-stats/);
 assert.equal(item.services.catalog.status,'error');
});
test('permissions, missing evidence and a disabled sender never imply verified inventory',()=>{
 const check=(changes,meta={})=>warehouseChannel({...mainWarehouse,...meta,channels:{hepsiburada:{...channel,...changes}}},item);
 assert.equal(check({verified:null}).updates.tone,'waiting');
 assert.equal(check({verified:0}).updates.tone,'neutral');
 assert.equal(check({verified:10}).updates.tone,'ready');
 assert.equal(check({verified:10,permitted:false}).updates.tone,'waiting');
 assert.equal(check({verified:10},{dispatchEnabled:false}).updates.tone,'inactive');
 assert.equal(check({verified:10},{state:'stale'}).updates.tone,'waiting');
 assert.equal(check({failed:1}).updates.tone,'error');
 assert.equal(check({blocked:1}).updates.tone,'error');
 assert.equal(check({pending:3}).updates.tone,'waiting');
 assert.equal(check({linked:null}).catalog.tone,'waiting');
 assert.equal(check({failed:1}).price.tone,'ready');
});
