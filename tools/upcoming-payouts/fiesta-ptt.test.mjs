import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {checkServerProfile,syncFiesta,taskRuntime,readSellerPage,workerApi} from './fiesta-ptt.mjs';

test('Server worker only submits to the dedicated endpoint without session cookies',async()=>{
  assert.throws(()=>workerApi(''),/worker-credential/);
  let calls=0;
  const api=workerApi('a'.repeat(64),async(url,options)=>{
    calls++;
    assert.equal(url,'https://yonetim.omnigoglobal.com/api/workers/fiesta-ptt');
    assert.equal(options.credentials,'omit');
    assert.equal(options.redirect,'error');
    assert.equal(options.headers['X-Omnigo-Fiesta-Ptt'],'a'.repeat(64));
    assert.deepEqual(JSON.parse(options.body),{mode:'config'});
    return {ok:true,json:async()=>({connection:'test'})};
  });
  await assert.rejects(api('/api/me'),/worker-scope/);
  assert.equal((await api('/api/payments/upcoming-panel')).storeSources.fiesta.pttavm.connection,'test');
  assert.equal(calls,1);
});

test('A login redirect during a read never publishes an empty schedule',async()=>{
  let url;
  const page={
    goto:async target=>{url=target;return {ok:()=>true};},
    url:()=>url,
    evaluate:async()=>{url='https://merchant.pttavm.com/login';throw new Error('navigation');}
  };
  await assert.rejects(readSellerPage(page,[],'pttavm'),/seller-login/);
  page.evaluate=async()=>{throw new Error('transport');};
  await assert.rejects(readSellerPage(page,[],'pttavm'),/transport/);
});

test('Windows retains its dedicated Edge installation, Linux uses an isolated Chrome profile',()=>{
  const windows=taskRuntime('win32','C:\\LocalAppData');
  const linux=taskRuntime('linux','C:\\LocalAppData',1001);
  assert.equal(windows.directory,'C:\\LocalAppData\\Omnigo\\FiestaPtt');
  assert.equal(windows.options.channel,'msedge');
  assert.equal(linux.directory,'/var/lib/omnigo-fiesta-ptt');
  assert.equal(linux.options.channel,'chrome');
  for (const {options} of [linux,windows]) {
    assert.equal(options.chromiumSandbox,true);
    assert.equal(options.headless,true);
    assert.equal(options.acceptDownloads,false);
    assert.ok(!options.args.includes('--no-sandbox'));
  }
  assert.throws(()=>taskRuntime('linux',undefined,0),/runtime/);
  assert.throws(()=>taskRuntime('linux'),/runtime/);
  assert.throws(()=>taskRuntime('win32',''),/runtime/);
});

test('A Linux profile must be provisioned privately for the worker',async()=>{
  const entry={uid:1001,mode:0o40700,isDirectory:()=>true};
  const directory=taskRuntime('linux',undefined,1001).directory;
  let reads=0;
  await checkServerProfile(directory,1001,async()=>{reads++;return entry;});
  assert.equal(reads,3);
  for (const bad of [{uid:1002},{mode:0o40750},{isDirectory:()=>false}]) {
    await assert.rejects(checkServerProfile(directory,1001,async()=>({...entry,...bad})),/profile/);
  }
  await assert.rejects(checkServerProfile(directory,1001,async path=>{
    if (path.endsWith('Default')) throw new Error('private path');
    return entry;
  }),{message:'profile'});
});

test('The timer schedules one non-root, time-limited worker every quarter hour',async()=>{
  const unit=type=>readFile(new URL('./omnigo-fiesta-ptt.'+type,import.meta.url),'utf8');
  const [service,timer]=await Promise.all([unit('service'),unit('timer')]);
  for (const setting of ['User=omnigo-ptt','Group=omnigo-ptt','Type=oneshot','UMask=0077',
    'TimeoutStartSec=4min','StateDirectoryMode=0700','StateDirectory=omnigo-fiesta-ptt',
    'Environment=HOME='+taskRuntime('linux',undefined,1001).directory,
    'ExecStart=/opt/omnigo/node24/bin/node /opt/omnigo/fiesta-ptt/fiesta-ptt.mjs']) {
    assert.ok(service.split(/\r?\n/).includes(setting),setting);
  }
  for (const setting of ['OnCalendar=*-*-* *:00,15,30,45:00','Persistent=true',
    'Unit=omnigo-fiesta-ptt.service','WantedBy=timers.target']) {
    assert.ok(timer.split(/\r?\n/).includes(setting),setting);
  }
});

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
