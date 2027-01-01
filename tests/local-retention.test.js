import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import os from 'node:os';
import {retainLocal} from '../tools/backup/local-retention.mjs';
import {syncExternalArchive} from '../tools/backup/external-archive.mjs';
import {sha,archiveName,partName} from '../tools/backup/replica.mjs';

const write=(dir,name,obj)=>fs.writeFile(path.join(dir,name),JSON.stringify(obj));
const list=async folder=>(await fs.readdir(folder)).filter(f=>archiveName.test(f)).sort().reverse();
const connected=()=>{};
async function fixture(){
  const dir=await fs.mkdtemp(path.join(os.tmpdir(),'og-usb-check-'));
  const local=path.join(dir,'pc'),external=path.join(dir,'disk');
  await fs.mkdir(local);
  await fs.mkdir(external);
  await fs.writeFile(path.join(local,'public.pem'),'demo');
  for(let i=1;i<=9;i++){
    const file='portal-2026120'+i+'-010000-1234abcd.ogbackup',raw='data-'+i;
    const m={file,state:'verified',format:2,createdAt:new Date().toISOString(),documents:0,documentBytes:0,
      rows:{orders:2},bytes:raw.length,sha256:sha(raw),recovery:{algorithm:'RSA-OAEP-SHA1',keyId:sha('demo'),envelope:'sample'},
      parts:[{file:partName(file,0),sha256:sha(raw),bytes:raw.length}]};
    await fs.writeFile(path.join(local,file),raw);
    await write(local,file+'.transport.json',m);
    await write(local,file+'.checked.json',{...m,verification:m});
  }
  const names=await list(local);
  await write(local,'retention-status.json',{state:'verified',mode:'--apply',remaining:0,retained:names.slice(0,7)});
  return {local,external,names,run:(disk=connected)=>retainLocal(local,external,disk)};
}

async function attachWeb(local,name){
  const data=Buffer.from([0,255,1,99,10,0]);
  const receipt=JSON.parse(await fs.readFile(path.join(local,name+'.checked.json'),'utf8'));
  await fs.writeFile(path.join(local,name+'.web'),data);
  await write(local,name+'.checked.json',{...receipt,web:{bytes:data.length,sha256:sha(data)}});
  return data;
}

test('Copy protected and retiring registry files with their own archive to the same disk',async()=>{
  const {local,external,names,run}=await fixture();
  for(const name of [names[0],names[8]])await attachWeb(local,name);
  const data=await fs.readFile(path.join(local,names[0]+'.web'));
  await run();
  for(const name of [names[0],names[8]])assert.deepEqual(await fs.readFile(path.join(external,name+'.web')),data);
  assert.deepEqual(await fs.readFile(path.join(local,names[0]+'.web')),data);
  await assert.rejects(fs.stat(path.join(local,names[8]+'.web')),{code:'ENOENT'});
});

test('Missing or conflicting companion blocks retirement even with cached main receipt',async()=>{
  for(const mode of ['missing','conflict','untracked']){
    const {local,external,names,run}=await fixture();
    if(mode!=='untracked')await attachWeb(local,names[8]);
    await syncExternalArchive(local,external);
    if(mode==='missing')await fs.unlink(path.join(local,names[8]+'.web'));
    else await fs.writeFile(path.join(external,names[8]+'.web'),'unsafe');
    await assert.rejects(run(),/USB_NOT_VERIFIED/);
    assert.deepEqual(await list(local),names);
  }
});

test('PC retains exactly the newest seven after USB readback, preserves unrelated files and never deletes on USB',async()=>{
  const {local,external,names,run}=await fixture();
  await fs.writeFile(path.join(local,'private-key.dpapi'),'untouched');
  await fs.writeFile(path.join(local,names[8]+'.notes'),'untouched');
  await fs.writeFile(path.join(external,'unrelated'),'untouched');
  assert.equal((await run()).removed,2);
  assert.deepEqual(await list(local),names.slice(0,7));
  assert.deepEqual(await list(external),names);
  assert.ok((await fs.readdir(external)).includes(names[7]+'.checked.json'));
  assert.equal((await fs.readFile(path.join(local,'private-key.dpapi'),'utf8')),'untouched');
  assert.equal((await fs.readFile(path.join(local,names[8]+'.notes'),'utf8')),'untouched');
  assert.equal((await fs.readFile(path.join(external,'unrelated'),'utf8')),'untouched');
  assert.equal((await run()).removed,0);
});

test('Wrong volume or an interrupted server run cannot authorize a local deletion',async()=>{
  const {local,names,run}=await fixture();
  await assert.rejects(run(()=>{throw Error('wrong disk');}),/wrong disk/);
  await write(local,'retention-status.json',{state:'copying',retained:names.slice(0,7)});
  await assert.rejects(run(),/SERVER_RETENTION_PENDING/);
  assert.deepEqual(await list(local),names);
});

test('Changed external bytes and missing recovery files keep every PC archive',async()=>{
  const {local,external,names,run}=await fixture();
  await syncExternalArchive(local,external);
  await fs.writeFile(path.join(external,names.at(-1)),'data-X');
  await assert.rejects(run(),/USB_NOT_VERIFIED/);
  assert.deepEqual(await list(local),names);
  await fs.writeFile(path.join(external,names.at(-1)),'data-1');
  await fs.unlink(path.join(local,names.at(-1)+'.transport.json'));
  await assert.rejects(run(),/USB_NOT_VERIFIED/);
  assert.deepEqual(await list(local),names);
});

test('Disconnect before unlink stops removal and the next verified run resumes',async()=>{
  const {local,external,names,run}=await fixture();
  let count=0;
  await assert.rejects(run(()=>{if(++count===3)throw Error('disconnected');}),/disconnected/);
  assert.deepEqual(await list(local),names);
  await run();
  assert.deepEqual(await list(local),names.slice(0,7));
  assert.deepEqual(await list(external),names);
});

test('A replaced disk file between hash check and unlink cannot pass',async()=>{
  const {local,external,names,run}=await fixture();
  let count=0;
  await assert.rejects(run(async()=>{if(++count===3)await fs.writeFile(path.join(external,names.at(-1)),'data-0');}),/CHANGED_DURING_VERIFICATION/);
  assert.deepEqual(await list(local),names);
});
