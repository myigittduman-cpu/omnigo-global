import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createHash,randomUUID} from 'node:crypto';
import {createReadStream} from 'node:fs';
import path from 'node:path';
import {pathToFileURL} from 'node:url';
import {spawnSync} from 'node:child_process';
import {setTimeout as delay} from 'node:timers/promises';
import {root,recovery,unwrapKey} from './recovery-key.mjs';

export const archiveName=/^portal-\d{8}-\d{6}-[a-f0-9]{8}\.ogbackup$/;
export const sha=value=>createHash('sha256').update(value).digest('hex');
export const partName=(name,i)=>name+'.part-'+String(i).padStart(6,'0')+'.json';
export const local=filename=>path.join(recovery,filename);
export async function atomicJson(dest,value) {
  const tmp=dest+'.'+randomUUID()+'.tmp';
  await fs.writeFile(tmp,JSON.stringify(value),{flag:'wx',mode:0o600,flush:true});
  await fs.rename(tmp,dest);
}
export async function statFile(file) {
  try {
    const st=await fs.lstat(file);
    assert.ok(st.isFile()&&!st.isSymbolicLink(),'regular-file-required');
    return st;
  } catch(error){if(error.code!=='ENOENT')throw error;}
}
export async function fileDigest(file) {
  const hash=createHash('sha256');
  for await(const chunk of createReadStream(file))hash.update(chunk);
  return hash.digest('hex');
}
export async function openSource() {
  const config=JSON.parse(await fs.readFile(path.join(root,'data/deployment-access/external-archive.json'),'utf8'));
  const {origin,user,remoteRoot}=config;
  assert.ok(new URL(origin).origin===origin && origin.startsWith('https://'),'invalid-source');
  assert.ok(/^[a-z0-9_]+$/i.test(user) && remoteRoot==='/home/'+user+'/portal','invalid-root');
  Object.assign(process.env,{OMNIGO_CPANEL_ORIGIN:origin,OMNIGO_CPANEL_USER:user,OMNIGO_CPANEL_REMOTE_ROOT:remoteRoot});
  const api=await import(pathToFileURL(path.join(root,'tools/operations/CpanelClient.mjs')));
  assert.ok(api.remoteRoot===remoteRoot,'unexpected-remote-root');
  const client=await api.CpanelClient.connect();
  return {client,dir:remoteRoot+'/storage/backups'};
}
export async function retryRead(fn) {
  for(let n=0;;n++){
    try{return await fn();}
    catch(error){if(n>=4||error.code==='ERR_ASSERTION')throw error;await delay(1000*2**n);}
  }
}
export async function snapshots({client,dir}) {
  const result=await retryRead(()=>client.request('/execute/Fileman/list_files',{
    dir,'api.filter_column':'file','api.filter_type':'ends','api.filter_term':'.ogbackup',
    'api.paginate':1,'api.paginate_size':1000
  }));
  const rows=result.data;
  assert.ok(+result.status===1&&Array.isArray(rows)&&rows.length>0&&rows.length===+result.metadata.paginate.total_results,'incomplete-directory');
  const items=rows.map(x=>{
    assert.ok(x.type==='file'&&archiveName.test(x.file)&&Number.isSafeInteger(+x.size)&&+x.size>0,'unexpected-backup-entry');
    return {name:x.file,bytes:+x.size};
  });
  assert.ok(new Set(items.map(x=>x.name)).size===items.length,'duplicate-backup');
  return items.sort((a,b)=>b.name.localeCompare(a.name,'en'));
}
export function validateManifest(m,{name,bytes}) {
  assert.ok(archiveName.test(name)&&m.file===name&&m.bytes===bytes&&m.state==='verified'&&m.format===2,'invalid-manifest');
  assert.ok(/^[a-f0-9]{64}$/.test(m.sha256)&&m.recovery.algorithm==='RSA-OAEP-SHA1','invalid-integrity-data');
  assert.ok(m.parts.length===Math.ceil(bytes/524288),'part-count');
  for (const [i,p] of m.parts.entries()){
    assert.ok(p.file===partName(name,i)&&p.bytes===Math.min(524288,bytes-i*524288)&&/^[a-f0-9]{64}$/.test(p.sha256),'invalid-part-metadata');
  }
  return m;
}
export async function readManifest({client},item) {
  assert.ok(archiveName.test(item.name),'invalid-archive-name');
  const raw=await retryRead(async()=>(await client.readPortalFile('storage/backups/'+item.name+'.transport.json')).content);
  const m=validateManifest(JSON.parse(raw),item);
  const pub=await fs.readFile(local('public.pem'),'utf8');
  assert.ok(sha(pub.replace(/\r\n/g,'\n'))===m.recovery.keyId,'recovery-key-mismatch');
  return {m,raw};
}
async function writeAt(fh,piece,position) {
  let used=0;
  while(used<piece.length){
    const {bytesWritten}=await fh.write(piece,used,piece.length-used,position+used);
    assert.ok(bytesWritten>0,'write-stalled');used+=bytesWritten;
  }
}
export async function assemble(source,m,file,progress=()=>{}) {
  const prev=await statFile(file);
  assert.ok(!prev||prev.size<=m.bytes,'oversized-partial');
  const fh=await fs.open(file,prev?'r+':'wx+',0o600);
  try{
    let stop=false,next=0,done=0;
    async function worker(){
      while(!stop&&next<m.parts.length) {
        const i=next++,p=m.parts[i],pos=i*524288;
        try{
          let valid=false;
          if(prev&&prev.size>=pos+p.bytes){
            const buffer=Buffer.alloc(p.bytes);
            const {bytesRead}=await fh.read(buffer,0,p.bytes,pos);
            valid=bytesRead===p.bytes&&sha(buffer)===p.sha256;
          }
          if(!valid){
            const bytes=await retryRead(async()=>{
              const rec=await source.client.readPortalFile('storage/backups/'+p.file);
              const data=Buffer.from(JSON.parse(rec.content).data,'base64');
              if(data.length!==p.bytes||sha(data)!==p.sha256)throw Error('part-integrity');
              return data;
            });
            await writeAt(fh,bytes,pos);
          }
          if(++done%200===0)progress(done,m.parts.length);
        }catch(e){stop=true;throw e;}
      }
    }
    const results=await Promise.allSettled(Array.from({length:source.parallelism??8},worker));
    const problem=results.find(x=>x.status==='rejected');
    if(problem)throw problem.reason;
    await fh.sync();
  }finally{await fh.close();}
}
export async function inspectArchive(file,m) {
  assert.ok((await statFile(file))?.size===m.bytes&&await fileDigest(file)===m.sha256,'archive-integrity');
  const key=await unwrapKey(m.recovery.envelope);
  try{
    const php=process.env.PHP_BINARY||path.resolve(root,'../work/php-runtime/php.exe');
    // A scheduled task can run in a checkout older than the deployed schema.
    // Only a separately installed, reviewed code snapshot can serve as fallback.
    const installed=path.join(root,'tools/backup/data/verifier/php/bin/verify-backup.php');
    const checks=[root+'/php/bin/verify-backup.php'];
    if(await statFile(installed))checks.unshift(installed);
    let result;
    for(const verifier of checks){
      result=spawnSync(php,['-d','memory_limit=768M',verifier,file],{
        input:key.toString('base64'),encoding:'utf8',windowsHide:true,timeout:600000,maxBuffer:1e6});
      if(result.status===0)break;
    }
    assert.ok(result.status===0,'archive-inspection');
    const check=JSON.parse(result.stdout);
    assert.ok(check.createdAt===m.createdAt&&check.format===m.format&&check.documents===m.documents&&check.documentBytes===m.documentBytes,'content-counts');
    assert.deepEqual(check.rows,m.rows,'table-counts');
    return check;
  } finally {key.fill(0);}
}
export async function replicate(source,item,progress) {
  const {m,raw}=await readManifest(source,item);
  const folder=local('incoming');await fs.mkdir(folder,{recursive:true});
  const target=local(item.name),tmp=path.join(folder,item.name+'.partial');
  const present=await statFile(target);
  if(!present)await assemble(source,m,tmp,progress);
  const verification=await inspectArchive(present?target:tmp,m);
  if(!present){
    assert.ok(!await statFile(target),'target-exists');
    await fs.rename(tmp,target);
  }
  const dest=target+'.transport.json';
  if(await statFile(dest)){
    assert.deepEqual(JSON.parse(await fs.readFile(dest,'utf8')),m,'local-manifest-mismatch');
  }else{
    const tmpMeta=path.join(folder,randomUUID()+'.tmp');
    await fs.writeFile(tmpMeta,raw,{flag:'wx',mode:0o600,flush:true});
    await fs.rename(tmpMeta,dest);
  }
  const receipt={state:'verified',checkedAt:new Date().toISOString(),sourceCreatedAt:m.lastSuccess,
    file:m.file,bytes:m.bytes,sha256:m.sha256,verification};
  await atomicJson(target+'.checked.json',receipt);
  return receipt;
}
