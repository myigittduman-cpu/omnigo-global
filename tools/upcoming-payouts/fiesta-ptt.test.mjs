import test from 'node:test';
import assert from 'node:assert/strict';
import {syncFiesta} from './fiesta-ptt.mjs';

function fixture() {
  const config={storeSources:{fiesta:{pttavm:{identity:'Fiesta Ankastre',connection:'fixture'}}}};
  const writes=[];
  const api=async (path,data)=>{
    assert.equal(path,'/api/payments/upcoming-panel');
    if (!data) return config;
    writes.push(data);
    return {accepted:true,count:1};
  };
  const rows=[{date:'2030-01-01',amountCents:-125,ignored:'test'}];
  const responses=[{ok:true},{ok:true,rows,observedAt:Math.floor(Date.now()/1000)},{ok:true}];
  const read=async kind=>{
    assert.equal(kind,responses.length===2?'pttavm':'pttavmIdentity');
    return responses.shift();
  };
  return {config,writes,api,read,responses};
}

test('Fiesta PTT only publishes dated amounts after both identity checks',async()=>{
  const {writes,api,read}=fixture();
  assert.equal((await syncFiesta(api,read)).status,'updated');
  assert.equal(writes.length,1);
  assert.equal(writes[0].store,'fiesta');
  assert.equal(writes[0].provider,'pttavm');
  assert.deepEqual(writes[0].rows,[{date:'2030-01-01',amountCents:-125}]);
});
for(const step of [0,1,2]){
  test('Reject failed panel step '+step,async()=>{
    const {writes,api,read,responses}=fixture();
    responses[step].ok=false;
    await assert.rejects(syncFiesta(api,read));
    assert.equal(writes.length,0);
  });
}
test('Reject another store and outdated data',async()=>{
  const {writes,api,read,config,responses}=fixture();
  config.storeSources.fiesta.pttavm.identity='Other';
  await assert.rejects(syncFiesta(api,read));
  config.storeSources.fiesta.pttavm.identity='Fiesta Ankastre';
  responses[1].observedAt-=3600;
  await assert.rejects(syncFiesta(api,read));
  assert.equal(writes.length,0);
});
test('Check mode never posts to Omnigo',async()=>{
  const {writes,api,read}=fixture();
  assert.equal((await syncFiesta(api,read,true)).status,'checked');
  assert.equal(writes.length,0);
});
