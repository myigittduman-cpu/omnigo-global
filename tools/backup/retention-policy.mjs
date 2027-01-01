import assert from 'node:assert/strict';
import {isDeepStrictEqual} from 'node:util';
import {archiveName,partName,retryRead,snapshots,local,sha} from './replica.mjs';
import {validateSourceStatus} from './backup-state.mjs';
import {fetchWeb,verifyWebCopy} from './web-companion.mjs';

export const keepCount=7;
export function plan(items,status) {
  validateSourceStatus(status);
  assert.ok(items.length>0&&items[0].name===status.file&&items[0].bytes===status.bytes,'head-mismatch');
  for(const [index,item] of items.entries()){
    assert.ok(archiveName.test(item.name)&&Number.isSafeInteger(item.bytes)&&item.bytes>0,'invalid-entry');
    if(index)assert.ok(items[index-1].name>item.name,'ambiguous-order');
  }
  return {retained:items.slice(0,keepCount),expired:items.slice(keepCount).reverse()};
}

export async function readPlan(source) {
  const list=await snapshots(source);
  const status=await retryRead(async()=>JSON.parse((await source.client.readPortalFile('storage/backup-status.json')).content));
  return {...plan(list,status),status};
}

export function sameSnapshot(actual,expected) {
  assert.ok(actual.status.sha256===expected.status.sha256&&
    isDeepStrictEqual(actual.retained,expected.retained)&&
    isDeepStrictEqual(actual.expired,expected.expired),'inventory-changed');
}

// Fetch the exact prefix, including hidden names. A missing page or an
// unrecognized sibling blocks removal. Never pass server-supplied paths to unlink.
export async function members({dir,client},name) {
  assert.ok(archiveName.test(name),'bad-prefix');
  const entries=new Map();
  const pageSize=4000;
  let total;
  for(let start=1;;start+=pageSize){
    const result=await retryRead(()=>client.request('/execute/Fileman/list_files',{
      dir,showdotfiles:1,'api.filter_column':'file','api.filter_type':'begins','api.filter_term':name,
      'api.paginate':1,'api.paginate_start':start,'api.paginate_size':pageSize,'api.sort_column':'file'
    }));
    const page=result.metadata?.paginate;
    assert.ok(+result.status===1&&Array.isArray(result.data)&&+page?.start_result===start,'invalid-page');
    total??=+page.total_results;
    assert.ok(Number.isSafeInteger(total)&&total>=0&&total===+page.total_results&&
      result.data.length===Math.min(pageSize,total-start+1),'incomplete-page');
    for(const entry of result.data){
      assert.ok(entry.type==='file'&&entry.file.startsWith(name)&&!entries.has(entry.file)&&
        entry.fullpath===dir+'/'+entry.file&&Number.isSafeInteger(+entry.size)&&+entry.size>0,'unexpected-member');
      entries.set(entry.file,+entry.size);
    }
    if(entries.size>=total)break;
  }
  assert.ok(entries.size===total,'incomplete-set');
  return entries;
}

export function checkMembers(entries,m,resuming=false,web=null) {
  assert.ok(entries.get(m.file)===m.bytes,'missing-archive');
  const parts=[];
  const transport=m.file+'.transport.json';
  for(const [i,p] of m.parts.entries()){
    const name=partName(m.file,i);
    assert.ok(p.file===name,'invalid-member-name');
    if(!entries.has(name)){assert.ok(resuming,'missing-part');continue;}
    assert.ok(entries.get(name)>=Math.ceil(p.bytes/3)*4,'short-part');
    parts.push(name);
  }
  const hasMeta=entries.has(transport);
  assert.ok(hasMeta||(resuming&&parts.length===0),'missing-transport');
  const hasWeb=entries.has(m.file+'.web');
  if(hasWeb)assert.ok(web&&entries.get(m.file+'.web')===web.bytes,'unverified-web');
  else assert.ok(!web||(resuming&&!hasMeta&&!parts.length),'missing-web');
  assert.ok(entries.size===1+parts.length+Number(hasMeta)+Number(hasWeb),'extra-member');
  return {parts,hasMeta,hasWeb};
}

export function validateReceipt(receipt,m) {
  const v=receipt?.verification;
  return receipt?.state==='verified'&&receipt.file===m.file&&receipt.bytes===m.bytes&&
    receipt.sha256===m.sha256&&v?.format===m.format&&v?.createdAt===m.createdAt&&
    v?.documents===m.documents&&v?.documentBytes===m.documentBytes&&isDeepStrictEqual(v?.rows,m.rows);
}

// This is the only destructive operation. It can address one approved set,
// with exact names and no recursive delete, wildcard or trash operation.
async function unlinkBatch(source,m,names) {
  const {dir,client}=source;
  assert.ok(/^\/home\/[a-z0-9_]+\/portal\/storage\/backups$/i.test(dir)&&archiveName.test(m.file),'invalid-directory');
  assert.ok(names.length>=1&&names.length<=30,'batch-size');
  for(const name of names){
    if(name===m.file||name===m.file+'.transport.json'||name===m.file+'.web')continue;
    const i=Number(name.slice(-11,-5));
    assert.ok(Number.isInteger(i)&&i>=0&&i<m.parts.length&&name===partName(m.file,i),'invalid-target');
  }
  await client.api2('Fileman','fileop',{op:'unlink',sourcefiles:names.map(x=>dir+'/'+x).join(','),doubledecode:0});
}

export async function pruneOne(source,expected,m,{verify,persist,resuming=false,web=null}) {
  const item=expected.expired[0];
  assert.ok(expected.retained.length===keepCount&&expected.retained.every(x=>x.name>m.file)&&
    item?.name===m.file&&item.bytes===m.bytes,'protected-archive');
  await verify();
  const before=await members(source,m.file);
  const {parts,hasMeta,hasWeb}=checkMembers(before,m,resuming,web);
  const checkWeb=async()=>{
    if(!web)return;
    await verifyWebCopy(local(m.file+'.web'),web);
    if(hasWeb)assert.equal(sha(await fetchWeb(source,m.file,web.bytes)),web.sha256,'web-changed');
  };
  await checkWeb();
  sameSnapshot(await readPlan(source),expected);
  await persist();
  // Leave the original encrypted archive in place until every transfer part
  // has gone. Re-list after each phase so interrupted runs can resume safely.
  for(let i=0;i<parts.length;i+=30){
    await unlinkBatch(source,m,parts.slice(i,i+30));
  }
  const rest=await members(source,m.file);
  const checked=checkMembers(rest,m,true,web);
  assert.ok(checked.parts.length===0&&checked.hasWeb===hasWeb&&checked.hasMeta===hasMeta,'parts-remain');
  sameSnapshot(await readPlan(source),expected);
  // Re-read local bytes after the transfer-file batches. A disconnected or
  // modified local copy must leave the remote original intact.
  await verify();
  await checkWeb();
  if(hasMeta)await unlinkBatch(source,m,[m.file+'.transport.json']);
  if(hasWeb)await unlinkBatch(source,m,[m.file+'.web']);
  await unlinkBatch(source,m,[m.file]);
  assert.ok((await members(source,m.file)).size===0,'archive-remains');
  const after=await readPlan(source);
  sameSnapshot(after,{...expected,expired:expected.expired.slice(1)});
  return {after,bytes:[...before.values()].reduce((sum,n)=>sum+n,0),files:before.size};
}
