import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {EventEmitter} from 'node:events';
import {sessionReader} from './fiesta-ptt.mjs';

test('Private session forwards only the seller read and handles split frames',async()=>{
  for(const reply of ['{"ok":true,"rows":[]}', '{"ok":false,"message":"seller-login"}','bad']){
    const socket=new EventEmitter();
    socket.setTimeout=socket.setEncoding=()=>{};
    socket.destroy=()=>socket.emit('close');
    socket.write=data=>{
      assert.deepEqual(JSON.parse(data),{kind:'pttavm',identity:'Vizyona'});
      socket.emit('data',reply.slice(0,3));
      socket.emit('data',reply.slice(3)+'\n');
    };
    const read=sessionReader('/test',path=>{
      assert.ok(path.endsWith('reader.sock'));
      queueMicrotask(()=>socket.emit('connect'));
      return socket;
    });
    const result=read('pttavm','Vizyona');
    if(reply.includes('true'))assert.deepEqual((await result).rows,[]);
    else await assert.rejects(result,reply==='bad'?/session-unavailable/:/seller-login/);
  }
});
import {checkServerProfile,syncFiesta,taskRuntime,readSellerPage,sellerReader,workerApi} from './fiesta-ptt.mjs';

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
    return {ok:true,json:async()=>({identity:'Fiesta Ankastre',connection:'test'})};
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
  assert.deepEqual(taskRuntime('win32','C:\\LocalAppData',undefined,'vizyona'),windows);
  for (const store of ['','../fiesta','unknown','constructor','__proto__','Fiesta',null]) {
    assert.throws(()=>taskRuntime('linux',undefined,1001,store),/worker-store/);
  }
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

function isolatedReads(faults=[],platform='win32') {
  const log=[],pauses=[];
  const context={newPage:async()=>{
    const fault=faults[log.length];
    const step={closed:false};
    log.push(step);
    const xhr={resourceType:()=>'xhr',url:()=>'https://merchant.pttavm.com/api'};
    const page=new EventEmitter();
    page.goto=async url=>{
      assert.equal(step.url,undefined);
      step.url=url;
      page.emit('request',xhr);
      if (fault==='reset') throw new Error('page.goto: net::ERR_CONNECTION_RESET');
      if (fault==='http503' || fault==='http403') return {ok:()=>false,status:()=>Number(fault.slice(4))};
      return {ok:()=>true};
    };
    page.url=()=>step.url;
    page.evaluate=async (_,args)=>{
      if (!args) return;
      step.kind=args[0];
      step.identity=args[1];
      step.scans=(step.scans??0)+1;
      if (step.waited && fault==='late-payments') {
        return {ok:true,rows:[{date:'2030-01-01',amountCents:9876}],observedAt:Math.floor(Date.now()/1000)};
      }
      if (step.waited && fault==='late-invalid') return {ok:false};
      if (step.waited && fault==='late-login') step.url='https://merchant.pttavm.com/login';
      return {ok:true,rows:[],observedAt:Math.floor(Date.now()/1000)};
    };
    page.waitForLoadState=async (state,options)=>{
      assert.equal(state,'networkidle');
      assert.equal(options.timeout,5000);
      step.waited=true;
      if (fault==='timeout') throw Object.assign(new Error('idle timeout'),{name:'TimeoutError'});
      if (fault==='redirect') step.url='https://merchant.pttavm.com/login';
      if (fault==='failed') page.emit('requestfailed',xhr);
      if (typeof fault==='number') page.emit('response',{request:()=>xhr,status:()=>fault});
      if (fault!=='pending') page.emit('requestfinished',xhr);
    };
    page.close=async ()=>{
      if (!['reset','http503','http403'].includes(fault)) assert.equal(step.waited,true);
      step.closed=true;
      page.emit('requestfailed',xhr);
    };
    return page;
  }};
  const wait=async ms=>{
    assert.ok(log.every(step=>step.closed));
    pauses.push(ms);
  };
  return {read:sellerReader(context,[],platform,wait),log,pauses};
}

test('Linux closes each page before backing off across the three seller reads',async()=>{
  const {read,log,pauses}=isolatedReads(['pending',null,503,null,'timeout'],'linux');
  const {writes,api}=fixture();
  await syncFiesta(api,read);
  assert.deepEqual(pauses,[2000,6000,12000]);
  assert.equal(log.length,6);
  assert.equal(writes.length,1);
});

test('Linux exhausts a single session budget even for navigation errors',async()=>{
  const {read,log,pauses}=isolatedReads(['reset','http503',null,'failed','pending'],'linux');
  const {writes,api}=fixture();
  await assert.rejects(syncFiesta(api,read),/seller-request/);
  assert.deepEqual(pauses,[2000,6000,12000]);
  assert.equal(log.length,5);
  assert.equal(writes.length,0);
});

for (const fault of [403,429,'http403','redirect']) {
  test('Linux refuses retry on '+fault,async()=>{
    const {read,log,pauses}=isolatedReads([fault],'linux');
    const {writes,api}=fixture();
    await assert.rejects(syncFiesta(api,read),/seller-(request|login)/);
    assert.deepEqual(pauses,[]);
    assert.equal(log.length,1);
    assert.equal(writes.length,0);
  });
}

test('Linux never retries an ambiguous write even with remaining read budget',async()=>{
  const {read,pauses}=isolatedReads(['failed'],'linux');
  const {writes,api}=fixture();
  await assert.rejects(syncFiesta(async(path,data)=>{
    const result=await api(path,data);
    if (data) throw new Error('portal timeout');
    return result;
  },read),/portal timeout/);
  assert.equal(writes.length,1);
  assert.deepEqual(pauses,[2000]);
});

test('A slow payout response supersedes the provisional empty list before publication',async()=>{
  const {read,log}=isolatedReads([null,'late-payments']);
  const {writes,api}=fixture();
  await syncFiesta(api,read);
  assert.deepEqual(log.map(step=>step.scans),[1,2,1]);
  assert.deepEqual(writes.map(data=>data.rows),[[{date:'2030-01-01',amountCents:9876}]]);
});

for (const [failure,error] of [['late-invalid',/payments/],['late-login',/seller-login/]]) {
  test('An unconfirmed empty schedule never replaces previous payments: '+failure,async()=>{
    const {read,log}=isolatedReads([null,failure]);
    const {writes,api}=fixture();
    await assert.rejects(syncFiesta(api,read),error);
    assert.deepEqual(log.map(step=>step.scans),[1,2]);
    assert.equal(writes.length,0);
  });
}

for (const [store,identity] of Object.entries({
  fiesta:'Fiesta Ankastre',vizyona:'Vizyona',terzioglu:'Terzioğlu Shop'
})) {
  test('Server scopes the profile, config, seller checks and write to '+store,async()=>{
    const runtime=taskRuntime('linux',undefined,1001,store);
    assert.equal(runtime.store,store);
    assert.equal(runtime.directory,'/var/lib/omnigo-'+store+'-ptt');
    const {read,log}=isolatedReads();
    const calls=[];
    const api=workerApi('b'.repeat(64),async(url,options)=>{
      assert.equal(url,'https://yonetim.omnigoglobal.com/api/workers/fiesta-ptt');
      calls.push(JSON.parse(options.body));
      return {ok:true,json:async()=>calls.length===1 ? {identity,connection:'fixture'} : {accepted:true,count:0}};
    },store);
    assert.equal((await syncFiesta(api,read,false,store)).status,'updated');
    assert.deepEqual(log.map(step=>step.identity),[identity,identity,identity]);
    assert.equal(calls.length,2);
    assert.deepEqual(calls[0],{mode:'config'});
    assert.deepEqual(calls[1],{provider:'pttavm',store,identity,connection:'fixture',rows:[],observedAt:calls[1].observedAt});
    const other=store==='fiesta'?'vizyona':'fiesta';
    await assert.rejects(api('/api/payments/upcoming-panel',{...calls[1],store:other}),/worker-scope/);
    assert.equal(calls.length,2);
    for (const invalid of [{identity:'Other'},{identity,store:other}]) {
      const wrong=workerApi('c'.repeat(64),async()=>({ok:true,json:async()=>({...invalid,connection:'fixture'})}),store);
      await assert.rejects(syncFiesta(wrong,read,false,store),/connection/);
      assert.equal(log.length,3);
    }
  });
}

test('Late cancellation on closing an isolated page never invalidates the next read',async()=>{
  const {read,log}=isolatedReads();
  const {writes,api}=fixture();
  await syncFiesta(api,read);
  assert.deepEqual(log.map(step=>step.kind),['pttavmIdentity','pttavm','pttavmIdentity']);
  assert.ok(log.every(step=>step.closed));
  assert.equal(writes.length,1);
});

for (const fault of ['failed','pending','timeout',503]) {
  test('A transient read failure retries only that step once: '+fault,async()=>{
    const {read,log}=isolatedReads([null,fault]);
    const {writes,api}=fixture();
    await syncFiesta(api,read);
    assert.deepEqual(log.map(step=>step.kind),['pttavmIdentity','pttavm','pttavm','pttavmIdentity']);
    assert.ok(log.every(step=>step.closed));
    assert.equal(writes.length,1);
  });
}

for (const faults of [[403],['redirect'],['failed',null,503],['pending','pending']]) {
  test('Invalid or repeatedly failing reads never write: '+faults.join(','),async()=>{
    const {read,log}=isolatedReads(faults);
    const {writes,api}=fixture();
    await assert.rejects(syncFiesta(api,read),/seller-(login|request)/);
    assert.equal(log.length,faults.length);
    assert.ok(log.every(step=>step.closed));
    assert.equal(writes.length,0);
  });
}

test('An ambiguous portal write is never retried',async()=>{
  const {read,log}=isolatedReads();
  const {writes,api}=fixture();
  await assert.rejects(syncFiesta(async (path,data)=>{
    const result=await api(path,data);
    if (data) throw new Error('portal timeout');
    return result;
  },read),/portal timeout/);
  assert.equal(log.length,3);
  assert.equal(writes.length,1);
});

for(const fault of ['network','server','json','mismatch','denied']){
  test('Ambiguous worker response never replays the write: '+fault,async()=>{
    const calls=[];
    const data={store:'fiesta',identity:'Fiesta Ankastre',provider:'pttavm',connection:'123:1',observedAt:321,rows:[]};
    const api=workerApi('c'.repeat(64),async(url,options)=>{
      const body=JSON.parse(options.body);
      calls.push(body);
      if(body.mode==='receipt'){
        assert.deepEqual(body,{mode:'receipt',connection:'123:1',observedAt:321,rows:[]});
        return {ok:true,json:async()=>({accepted:fault!=='mismatch',count:0})};
      }
      if(fault==='json')return {ok:true,json:async()=>{throw Error('truncated')}};
      if(fault==='server'||fault==='denied')return {ok:false,status:fault==='server'?503:403};
      throw Error('timeout');
    },'fiesta',async()=>{});
    const result=api('/api/payments/upcoming-panel',data);
    if(fault==='denied')await assert.rejects(result,/worker-portal/);
    else if(fault==='mismatch')await assert.rejects(result,/write-unconfirmed/);
    else assert.equal((await result).accepted,true);
    assert.equal(calls.filter(body=>!body.mode).length,1);
    assert.equal(calls.length,fault==='denied'?1:fault==='mismatch'?5:2);
  });
}

import {scheduledRead} from './fiesta-ptt.mjs';
for(const failure of ['seller-request','seller-login','always','write','late','renewal']){
  test('Scheduled recovery is bounded and never replays a submission: '+failure,async()=>{
    let failed=0,posts=0,delays=0;
    const api=async(path,data)=>{
      if(!data)return {storeSources:{fiesta:{pttavm:{identity:'Fiesta Ankastre',connection:'1:1'}}}};
      posts++;
      if(failure==='write')throw Error('seller-request');
      return {accepted:true,count:0};
    };
    const read=sessionReader('/tmp',()=>{
      const socket=new EventEmitter();
      socket.setTimeout=socket.setEncoding=()=>{};
      socket.destroy=()=>socket.emit('close');
      socket.write=()=>{
        const reject=failure==='always'||(failure!=='write'&&failed++<(failure==='renewal'?3:failure==='late'?2:1));
        const result=reject?{ok:false,message:failure==='seller-login'?failure:'seller-request'}:{ok:true,rows:[],observedAt:Math.floor(Date.now()/1000)};
        socket.emit('data',JSON.stringify(result)+'\n');
      };
      queueMicrotask(()=>socket.emit('connect'));
      return socket;
    });
    const run=scheduledRead(api,read,'fiesta',async ms=>{assert.equal(ms,[20000,40000,50000][delays++])});
    if(['seller-request','late','renewal'].includes(failure))assert.equal((await run).status,'updated');
    else await assert.rejects(run,/seller-/);
    assert.equal(posts,['write','seller-request','late','renewal'].includes(failure)?1:0);
    assert.equal(delays,['always','renewal'].includes(failure)?3:failure==='late'?2:failure==='seller-request'?1:0);
  });
}

test('A late Vizyona receipt confirms only the original observation',async()=>{
  const calls=[],waits=[];
  const data={store:'vizyona',identity:'Vizyona',provider:'pttavm',connection:'123:1',observedAt:321,rows:[]};
  const api=workerApi('d'.repeat(64),async(url,options)=>{
    const body=JSON.parse(options.body);
    calls.push(body);
    if(calls.length===1)throw Error('timeout');
    assert.deepEqual(body,{mode:'receipt',connection:'123:1',observedAt:321,rows:[]});
    return {ok:true,json:async()=>({accepted:calls.length===5,count:0})};
  },'vizyona',async ms=>waits.push(ms));
  assert.equal((await api('/api/payments/upcoming-panel',data)).accepted,true);
  assert.deepEqual(waits,[2000,6000,12000,20000]);
  assert.deepEqual(calls[0],data);
});

test('A tight deadline prevents receipt retries, even after a lost response',async()=>{
  let calls=0;
  const api=workerApi('d'.repeat(64),async()=>{calls++;throw Error('timeout')},'fiesta',async()=>assert.fail('late retry'));
  const data={store:'fiesta',identity:'Fiesta Ankastre',provider:'pttavm',connection:'123:1',observedAt:321,rows:[]};
  await assert.rejects(api('/api/payments/upcoming-panel',data,Date.now()+2500),/write-unconfirmed/);
  assert.equal(calls,1);
  const reader=sessionReader('/tmp',()=>assert.fail('late socket'));
  await assert.rejects(reader('pttavm','Fiesta Ankastre',Date.now()),/seller-budget/);
});

test('Scheduled reads and configuration share a deadline with a reserved submission window',async()=>{
  const limits=[];
  const api=async(path,data,deadline)=>{
    limits.push(deadline);
    if(!data)return {storeSources:{terzioglu:{pttavm:{identity:'Terzioğlu Shop',connection:'1:1'}}}};
    return {accepted:true,count:0};
  };
  const read=async(kind,identity,deadline)=>{
    limits.push(deadline);
    return {ok:true,rows:[],observedAt:Math.floor(Date.now()/1000)};
  };
  const started=Date.now();
  assert.equal((await scheduledRead(api,read,'terzioglu')).status,'updated');
  const write=limits.pop();
  assert.ok(write>=started+230000&&write<=Date.now()+230000);
  assert.deepEqual(limits,Array(4).fill(write-60000));
});
