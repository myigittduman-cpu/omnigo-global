import test from 'node:test';
import assert from 'node:assert/strict';
import {readReport,verifyBranch,validateReport} from './cicek-worker.mjs';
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

test('seller errors are detected before waiting for report markup',async()=>{
 const page={
  url:()=> 'https://seller.ciceksepeti.com/finansal-bilgiler/hakedis-raporlari',
  goto:async()=>({status:()=>200}),
  waitForResponse:async()=>({status:()=>200,json:async()=>({branch:{id:999,isActive:true,isBlocked:false}})})
 };
 await assert.rejects(readReport(page,'123'),{message:'wrong-seller'});
 for(const [status,code] of [[401,'401'],[403,'403'],[429,'429'],[503,'5xx']]){
  const waitForResponse=async predicate=>{
   const response={url:()=> 'https://seller-web.ciceksepeti.com/order/api/v1/accounts',status:()=>status};
   assert.equal(predicate({...response,request:()=>({method:()=> 'OPTIONS'})}),false);
   assert.equal(predicate({...response,request:()=>({method:()=> 'GET'})}),true);
   return response;
  };
  await assert.rejects(readReport({...page,waitForResponse},'123'),{message:'seller-'+code});
 }
 const waitForResponse=()=>new Promise(()=>{});
 await assert.rejects(readReport({...page,waitForResponse,url:()=> 'https://seller.ciceksepeti.com/login'},'123'),{message:'seller-login'});
 const timeout=Object.assign(Error('hidden data'),{name:'TimeoutError'});
 await assert.rejects(readReport({...page,waitForResponse:async()=>{throw timeout;}},'123'),{message:'seller-timeout'});
});

test('Interactive seller login shares the verified reader tab and closes only the viewer',async()=>{
 const {readFile}=await import('node:fs/promises');
 const source=name=>readFile(new URL(name,import.meta.url),'utf8');
 const manager=await source('manage-vault.sh');
 const browser=await source('panel-vault.sh');
 const worker=await source('cicek-worker.mjs');
 const viewer=browser.slice(browser.indexOf('if [[ $mode == viewer'),browser.indexOf('export DBUS_SESSION_BUS_ADDRESS'));
 assert.ok(viewer.includes('[[ $provider == cicek ]]'));
 assert.ok(viewer.includes('reader-display'));
 assert.ok(viewer.includes('show_viewer'));
 assert.doesNotMatch(viewer,/kill |CREDENTIALS_DIRECTORY|gnome-keyring|google-chrome/);
 assert.ok(manager.includes('JoinsNamespaceOf="$session.service"'));
 assert.ok(manager.includes('if [[ $provider != cicek ]]; then start_reader; fi'));
 assert.ok(manager.includes('[[ $confirmed == 1 ]]'));
 assert.ok(manager.indexOf('systemctl start "$task.service"')<manager.indexOf('committed=1'));
 assert.ok(manager.includes('if [[ $committed != 1 ]]; then systemctl stop "$session.service"'));
 const vault=worker.slice(worker.indexOf("if(process.env.OMNIGO_VAULT"),worker.indexOf("const file=HOME"));
 assert.match(vault,/await page[.]goto[(]report[\s\S]*await readReport[(]page,identity[)]/);
});
