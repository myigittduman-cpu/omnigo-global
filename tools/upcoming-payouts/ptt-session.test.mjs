import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { clearStaleSocket, serveRequest, sessionReader, sessionRuntime } from './ptt-session.mjs';

const check={kind:'pttavmIdentity',identity:'Terzioğlu Shop'};
const schedule={...check,kind:'pttavm'};
const accepted={ok:true,rows:null,observedAt:123};
const invalid={ok:false,message:'invalid'};
const unavailable={ok:false,message:'seller-request'};

test('Only a matching unprivileged Linux store may own a headed session',()=>{
  const env={HOME:'/var/lib/omnigo-terzioglu-ptt',OMNIGO_PTT_STORE:'terzioglu',DISPLAY:':99'};
  const {options,directory}=sessionRuntime('linux',1001,env);
  assert.equal(directory,env.HOME);
  assert.equal(options.headless,false);
  assert.equal(options.chromiumSandbox,true);
  assert.deepEqual(options.viewport,{width:1280,height:820});
  assert.equal(options.locale,'tr-TR');
  assert.ok(!options.args.some(arg=>arg.includes('remote-debugging-port')));
  assert.throws(()=>sessionRuntime('win32',1001,env));
  assert.throws(()=>sessionRuntime('linux',0,env));
  for (const change of [{HOME:'/tmp'},{DISPLAY:'remote:0'},{OMNIGO_PTT_STORE:'vizyona'},{OMNIGO_PTT_STORE:''}]) {
    assert.throws(()=>sessionRuntime('linux',1001,{...env,...change}));
  }
});

test('One retry budget per three reads, no untrusted fields returned',async()=>{
  let sessions=0;
  const row={date:'2030-01-01',amountCents:-100};
  const read=sessionReader('terzioglu',()=>{
    sessions++;
    return async(kind,identity)=>{
      assert.equal(identity,check.identity);
      return kind===check.kind ? accepted : {...accepted,rows:[{...row,ignored:true}],other:1};
    };
  });
  for (const input of [null,{},schedule,{...check,extra:1},{...check,identity:'Vizyona'},{...check,kind:'other'}]) {
    assert.deepEqual(await read(input),invalid);
  }
  assert.equal(sessions,0);
  for (const number of [1,2]) {
    assert.deepEqual(await read(check),accepted);
    assert.deepEqual(await read(schedule),{...accepted,rows:[row]});
    assert.deepEqual(await read(check),accepted);
    assert.equal(sessions,number);
  }
});

test('Concurrent reads, invalid data and untrusted error messages fail closed',async()=>{
  let finish;
  const queue=[new Promise(done=>{finish=done;}),{...accepted,rows:[{}]}];
  const read=sessionReader('terzioglu',()=>async()=>queue.shift());
  const first=read(check);
  assert.deepEqual(await read(check),unavailable);
  finish(accepted);
  assert.deepEqual(await first,accepted);
  assert.deepEqual(await read(schedule),unavailable);
  assert.deepEqual(await read(schedule),invalid);
  for (const message of ['seller-login','untrusted']) {
    const failing=sessionReader('terzioglu',()=>async()=>{throw new Error(message);});
    assert.deepEqual(await failing(check),message==='seller-login'?{ok:false,message}:unavailable);
  }
});

test('Socket rejects non-socket paths without removing them',async()=>{
  await assert.rejects(clearStaleSocket(new URL(import.meta.url),process.getuid?.()),/unsafe socket/);
});

test('One bounded JSON line per peer including fragmented UTF-8 input',async()=>{
  const line=Buffer.from(JSON.stringify(check)+'\n');
  const split=line.indexOf('ğ')+1;
  for (const [chunks,expected] of [
    [[line.subarray(0,split),line.subarray(split)],accepted],
    [[Buffer.concat([line,line])],invalid],
    [[Buffer.alloc(513)],invalid],
    [[Buffer.from('not json\n')],invalid]
  ]) {
    const peer=new EventEmitter();
    peer.setTimeout=()=>{};
    const replies=[];
    peer.end=value=>replies.push(value);
    serveRequest(peer,async request=>{assert.deepEqual(request,check);return accepted;});
    for (const chunk of chunks) peer.emit('data',chunk);
    peer.emit('data',line);
    await new Promise(done=>setImmediate(done));
    assert.deepEqual(replies,[JSON.stringify(expected)+'\n']);
  }
});
