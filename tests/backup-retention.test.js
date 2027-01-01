import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import os from 'node:os';
import {validateManifest,assemble,sha,partName} from '../tools/backup/replica.mjs';
import {plan,readPlan,pruneOne,validateReceipt,checkMembers} from '../tools/backup/retention-policy.mjs';
import {fetchWeb} from '../tools/backup/web-companion.mjs';

const makeName=i=>'portal-202612'+String(i).padStart(2,'0')+'-000000-abcdef01.ogbackup';
const rows=Array.from({length:9},(_,i)=>({name:makeName(9-i),bytes:3}));
const status={state:'verified',file:rows[0].name,transport:rows[0].name+'.transport.json',
  lastSuccess:new Date().toISOString(),sha256:sha('abc'),bytes:3};
function manifest(name){
  return {...status,file:name,format:2,createdAt:status.lastSuccess,rows:{test:2},documents:1,documentBytes:2,
    recovery:{algorithm:'RSA-OAEP-SHA1'},parts:[{file:partName(name,0),bytes:3,sha256:sha('abc')}]};
}

function mock(){
  const dir='/home/test/portal/storage/backups';
  const store=new Map();
  for(const {name,bytes} of rows){
    store.set(name,bytes);store.set(name+'.transport.json',300);store.set(partName(name,0),12);
  }
  const calls=[];
  const client={
    async readPortalFile(){return {content:JSON.stringify(status)};},
    async request(endpoint,p){
      const data=[...store].filter(([key])=>p['api.filter_type']==='ends'?key.endsWith(p['api.filter_term']):key.startsWith(p['api.filter_term']))
        .map(([file,size])=>({type:'file',file,size,fullpath:dir+'/'+file}));
      return {status:1,metadata:{paginate:{total_results:data.length,start_result:1}},data};
    },
    async api2(module,method,p){
      assert.equal(module,'Fileman');assert.equal(method,'fileop');assert.equal(p.op,'unlink');
      for(const key of p.sourcefiles.split(',')){
        assert.equal(path.posix.dirname(key),dir);
        calls.push(path.posix.basename(key));
        assert.ok(store.delete(path.posix.basename(key)));
      }
    }
  };
  return {dir,client,store,calls};
}
const ok={verify:async()=>{},persist:async()=>{}};

test('Only the exact authenticated web sibling can accompany a complete set',async()=>{
  const file=rows[0].name;
  const m={file,bytes:3,parts:[{file:partName(file,0),bytes:3}]};
  const web={bytes:4,sha256:sha('test')};
  const entries=new Map([[file,3],[file+'.transport.json',100],[partName(file,0),18],[file+'.web',4]]);
  assert.throws(()=>checkMembers(entries,m),/unverified-web/);
  assert.throws(()=>checkMembers(entries,m,false,{...web,bytes:2}),/unverified-web/);
  assert.ok(checkMembers(entries,m,false,web).hasWeb);
  entries.set(file+'.web.tmp',4);
  assert.throws(()=>checkMembers(entries,m,false,web),/extra-member/);
  entries.delete(file+'.web.tmp');
  entries.delete(file+'.web');
  assert.throws(()=>checkMembers(entries,m,true,web),/missing-web/);
  const source={dir:'demo',client:{uapi:async()=>({content:'\x00\x80\xff\n'})}};
  assert.deepEqual(await fetchWeb(source,file,4),Buffer.from([0,128,255,10]));
  source.client.uapi=async()=>({content:'\uFFFD'});
  await assert.rejects(fetchWeb(source,file,1),/web-transfer/);
});

test('Son yedi kayıt korunur, sekizinci ve daha eskiler en eskiden başlayarak ayrılır',()=>{
  assert.deepEqual(plan(rows,status).retained,rows.slice(0,7));
  assert.deepEqual(plan(rows,status).expired,[rows[8],rows[7]]);
  assert.equal(plan(rows.slice(0,6),status).expired.length,0);
  assert.throws(()=>plan([...rows,rows[8]],status));
  assert.throws(()=>plan(rows,{...status,state:'failed'}));
  assert.throws(()=>plan(rows.slice(1),status));
  assert.throws(()=>plan(rows,{...status,lastSuccess:'2000-01-01'}));
});

test('Birincil arşiv ancak yerel doğrulama, kayıt ve parça temizliği sonrasında kaldırılır',async()=>{
  const src=mock(),p=await readPlan(src),m=manifest(makeName(1));
  const events=[];
  const result=await pruneOne(src,p,m,{verify:async()=>events.push('verify'),persist:async()=>{
    assert.equal(src.calls.length,0);events.push('persist');
  }});
  assert.deepEqual(events,['verify','persist','verify']);
  assert.deepEqual(src.calls,[partName(m.file,0),m.file+'.transport.json',m.file]);
  assert.deepEqual(result.after.retained,p.retained);
  assert.equal(result.after.expired.length,1);
  assert.equal(result.files,3);
  assert.ok(src.store.has(makeName(2)));
});

test('Bozuk kopya, kesik liste, yabancı dosya, değişen envanter ve kayıt hatası silmeyi engeller',async()=>{
  for(const reason of ['hash','partial','extra','changed','persist','protected','directory']){
    const src=mock(),p=await readPlan(src),m=manifest(makeName(reason==='protected'?9:1));
    if(reason==='partial')src.store.delete(partName(m.file,0));
    if(reason==='extra')src.store.set(m.file+'.notes',5);
    if(reason==='changed')src.store.delete(makeName(4));
    if(reason==='directory')src.dir+='/..';
    await assert.rejects(()=>pruneOne(src,p,m,{
      async verify(){if(reason==='hash')throw Error('hash');},
      async persist(){if(reason==='persist')throw Error('write failed');}
    }));
    assert.deepEqual(src.calls,[]);
  }
});

test('Aktarım parçaları kaldırılırken yerel doğrulama bozulursa asıl arşiv ve bildirim dosyası korunur',async()=>{
  const src=mock(),p=await readPlan(src),m=manifest(makeName(1));
  await assert.rejects(()=>pruneOne(src,p,m,{...ok,verify:async()=>{
    if(src.calls.length)throw Error('local-drive-unavailable');
  }}),/local-drive-unavailable/);
  assert.deepEqual(src.calls,[partName(m.file,0)]);
  assert.ok(src.store.has(m.file)&&src.store.has(m.file+'.transport.json'));
});

test('Yarım kalan temizleme doğrulamayı tekrar yapar ve yalnız mevcut üyeleri kaldırır',async()=>{
  const src=mock(),p=await readPlan(src),m=manifest(makeName(1));
  src.store.delete(partName(m.file,0));
  src.store.delete(m.file+'.transport.json');
  await assert.rejects(()=>pruneOne(src,p,m,ok));
  await pruneOne(src,p,m,{...ok,resuming:true});
  assert.deepEqual(src.calls,[m.file]);
});

test('Yedek parçalarının adı, sayısı ve belge ve tablo sayıları birebir eşleşmelidir',()=>{
  const item=rows[0],m=manifest(item.name);
  const receipt={state:'verified',file:m.file,bytes:m.bytes,sha256:m.sha256,verification:{...m}};
  assert.equal(validateReceipt(receipt,m),true);
  assert.equal(validateReceipt(receipt,{...m,documents:0}),false);
  assert.equal(validateReceipt(receipt,{...m,rows:{test:1}}),false);
  validateManifest(m,item);
  assert.throws(()=>validateManifest({...m,parts:[]},item));
  assert.throws(()=>validateManifest({...m,parts:[{...m.parts[0],file:'../wrong'}]},item));
});

test('Kesinti sonrası yalnız eksik veya bozuk parçalar okunur, özet hatasında işlem durur',async()=>{
  const dir=await fs.mkdtemp(path.join(os.tmpdir(),'omnigo-replica-'));
  const file=path.join(dir,'test.partial');
  try{
    const m=manifest(makeName(1));let calls=0;
    const source={client:{async readPortalFile(){calls++;return {content:'{"data":"YWJj"}'};}}};
    await fs.writeFile(file,'xyz');
    await assemble(source,m,file);
    await assemble(source,m,file);
    assert.equal(calls,1);
    assert.equal(await fs.readFile(file,'utf8'),'abc');
    source.client.readPortalFile=async()=>{assert.fail('rejected');};
    await fs.writeFile(file,'x');
    await assert.rejects(()=>assemble(source,m,file));
  }finally{await fs.unlink(file);await fs.rmdir(dir);}
});
