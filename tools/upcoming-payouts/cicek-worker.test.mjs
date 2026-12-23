import test from 'node:test';
import assert from 'node:assert/strict';
import {verifyBranch,validateReport} from './cicek-worker.mjs';
const table={headers:['Sipariş No','Alt Sipariş No','Tip','Bayi Toplam Hak Ediş','Planlanan Ödeme Tarihi'],rows:[],empty:true};
const data={totalOrderCount:0,allowance:[],totalAllowance:'0',hasNextPage:false};
test('Fiesta seller must match and be active',()=>{
 const branch={isActive:true,isBlocked:false,id:123};
 verifyBranch(branch,'123');
 for(const bad of [{id:124},{isActive:false},{isBlocked:true}])assert.throws(()=>verifyBranch({...branch,...bad},'123'));
});
test('An empty panel must match the report, incomplete data is never accepted',()=>{
 assert.deepEqual(validateReport(table,data,'2026-12-23'),[]);
 for(const bad of [{hasNextPage:true},{allowance:[{}]},{totalAllowance:'20'},{totalOrderCount:1}])assert.throws(()=>validateReport(table,{...data,...bad},'2026-12-23'));
 assert.throws(()=>validateReport({...table,empty:false},data,'2026-12-23'));
});
test('Dated net receipt only',()=>{
 assert.deepEqual(validateReport({...table,empty:false,rows:[['123','456','Satış','25,10 TL','24/12/2026']]},{...data,totalOrderCount:1,totalAllowance:'25,10',allowance:[{}]},'2026-12-23'),[{date:'2026-12-24',amountCents:2510}]);
});
