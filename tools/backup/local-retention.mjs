import fs from 'node:fs/promises';
import path from 'node:path';
import {spawnSync} from 'node:child_process';
import {isDeepStrictEqual} from 'node:util';
import {acquireBackupLock} from './process-lock.mjs';
import {archiveName, atomicJson, fileDigest, inspectArchive, sha, statFile, validateManifest} from './replica.mjs';
import {keepCount, validateReceipt} from './retention-policy.mjs';
import {syncExternalArchive, fingerprint, publish} from './external-archive.mjs';
import {root,recovery} from './recovery-key.mjs';
import {verifyWebCopy} from './web-companion.mjs';

const now=()=>new Date().toISOString();
const read=async file=>JSON.parse(await fs.readFile(file,'utf8'));
const files=async dir=>(await fs.readdir(dir)).filter(name=>archiveName.test(name)).sort().reverse();
const suffixes=['','.transport.json','.checked.json','.web'];

function requireValid(condition,code){
  if(!condition)throw Object.assign(new Error(code),{code});
}

async function validateDirectory(dir){
  const st=await fs.lstat(dir);
  requireValid(st.isDirectory()&&!st.isSymbolicLink(),'INVALID_DIRECTORY');
  requireValid(path.resolve(await fs.realpath(dir)).toLowerCase()===path.resolve(dir).toLowerCase(),'REDIRECTED_DIRECTORY');
}

export async function checkProtected(local){
  const list=await files(local);
  const latest=list.slice(0,keepCount);
  const server=await read(path.join(local,'retention-status.json'));
  requireValid(server.state==='verified'&&server.mode==='--apply'&&server.remaining===0&&
    latest.length===keepCount&&isDeepStrictEqual(latest,server.retained),'SERVER_RETENTION_PENDING');
  for(const name of latest){
    const file=path.join(local,name);
    const manifest=validateManifest(await read(file+suffixes[1]),{name,bytes:(await statFile(file))?.size});
    const record=await read(file+suffixes[2]);
    requireValid(validateReceipt(record,manifest),'PROTECTED_COPY_INCOMPLETE');
    if(record.web||await statFile(file+'.web'))await verifyWebCopy(file+'.web',record.web);
  }
  return {latest,older:list.slice(keepCount)};
}

async function prepare(local,external,name,receipt){
  const source=path.join(local,name);
  const target=path.join(external,name);
  const size=(await statFile(source))?.size;
  const manifest=validateManifest(await read(source+suffixes[1]),{name,bytes:size});
  const meta=await read(target+suffixes[1]);
  const pub=await fs.readFile(path.join(local,'public.pem'),'utf8');
  requireValid(isDeepStrictEqual(manifest,meta)&&manifest.recovery.keyId===sha(pub.replace(/\r\n/g,'\n'))&&
    manifest.recovery.envelope&&receipt?.sha256===manifest.sha256&&receipt.bytes===size,'RECOVERY_METADATA_MISMATCH');
  const stamps=await Promise.all([source,source+suffixes[1],target,target+suffixes[1]].map(fingerprint));
  requireValid(stamps.every(Boolean)&&isDeepStrictEqual(stamps,receipt.stamps),'COPY_CHANGED');
  const members=[{suffix:'',hash:manifest.sha256,bytes:size}];
  const metadata=await fs.readFile(source+suffixes[1]);
  members.push({suffix:suffixes[1],hash:sha(metadata),bytes:metadata.length});
  const check=source+suffixes[2];
  if(await statFile(check)){
    const bytes=await fs.readFile(check);
    const record=JSON.parse(bytes.toString('utf8'));
    requireValid(validateReceipt(record,manifest)&&isDeepStrictEqual(record.web,receipt.web),'INVALID_RECEIPT');
    const out=target+suffixes[2],hash=sha(bytes);
    if(!await statFile(out))await publish(check,out,bytes.length,hash);
    requireValid(await fileDigest(out)===hash,'CHECK_RECORD_CONFLICT');
    members.push({suffix:suffixes[2],hash,bytes:bytes.length});
    if(record.web){
      await verifyWebCopy(source+'.web',record.web);
      await verifyWebCopy(target+'.web',record.web);
      members.push({suffix:'.web',hash:record.web.sha256,bytes:record.web.bytes});
    }
  }else{
    // Legacy archives have no prior content receipt. Check recoverability
    // directly from the external drive before retiring their PC copy.
    await inspectArchive(target,manifest);
  }
  return {name,members,startedAt:now(),state:'pending'};
}

// Re-read both archives before unlinking. A previously cached external receipt
// is never sufficient for removing a PC file. Resume only the exact sidecars.
async function finish(local,external,pending,verifyDisk){
  const {name,members}=pending;
  requireValid(archiveName.test(name)&&[2,3,4].includes(members.length)&&members.every((m,i)=>
    m.suffix===suffixes[i]&&Number.isSafeInteger(m.bytes)&&m.bytes>0&&/^[0-9a-f]{64}$/.test(m.hash)),'BAD_JOURNAL');
  const source=path.join(local,name),target=path.join(external,name);
  const paths=members.flatMap(m=>[source+m.suffix,target+m.suffix]);
  const stamps=()=>Promise.all(paths.map(fingerprint));
  const before=await stamps();
  if(members.length<4){
    requireValid(!(await fingerprint(source+'.web'))&&!(await fingerprint(target+'.web')),'UNTRACKED_WEB');
  }else{
    const receipt=await read(target+'.checked.json');
    requireValid(receipt.file===name&&receipt.web?.sha256===members[3].hash&&receipt.web.bytes===members[3].bytes,'WEB_JOURNAL_MISMATCH');
  }
  const meta=validateManifest(await read(target+suffixes[1]),{name,bytes:members[0].bytes});
  requireValid(meta.sha256===members[0].hash&&meta.recovery.envelope,'TARGET_CONFLICT');
  for(const m of members){
    const src=source+m.suffix,out=target+m.suffix;
    const exists=await statFile(src);
    requireValid(await statFile(out),'MISSING_EXTERNAL_FILE');
    if(exists)requireValid(exists.size===m.bytes&&await fileDigest(src)===m.hash,'LOCAL_HASH_MISMATCH');
    if(m.suffix===suffixes[1]){
      if(exists)requireValid(isDeepStrictEqual(await read(src),meta),'EXTERNAL_MANIFEST_CHANGED');
      requireValid(sha(JSON.stringify(meta))===pending.metaDigest,'RECOVERY_METADATA_CHANGED');
    }else requireValid(await fileDigest(out)===m.hash,'EXTERNAL_HASH_MISMATCH');
  }
  const {older}=await checkProtected(local);
  requireValid(!before[0]||older.includes(name),'PROTECTED_FILE');
  await verifyDisk();
  await validateDirectory(local);
  await validateDirectory(external);
  requireValid(isDeepStrictEqual(before,await stamps()),'CHANGED_DURING_VERIFICATION');
  for(const [i,m] of members.entries()){
    if(!before[2*i])continue;
    const file=source+m.suffix;
    requireValid(path.dirname(file)===local&&await fingerprint(file)===before[2*i]&&
      await fingerprint(target+m.suffix)===before[2*i+1],'FILE_CHANGED');
    await fs.unlink(file);
  }
}

export async function retainLocal(local,external,verifyDisk){
  requireValid(path.isAbsolute(local)&&path.isAbsolute(external)&&
    local.toLowerCase()!==external.toLowerCase(),'INVALID_PATH');
  await verifyDisk();
  await validateDirectory(local);
  await validateDirectory(external);
  const journal=path.join(local,'local-retention-pending.json');
  const history=path.join(local,'local-retention-history.jsonl');
  const status=path.join(local,'local-retention.json');
  const complete=async pending=>{
    await finish(local,external,pending,verifyDisk);
    const checked={...pending,state:'complete',finishedAt:now()};
    await atomicJson(journal,checked);
    await fs.appendFile(history,JSON.stringify(checked)+'\n');
  };
  if(await statFile(journal)){
    const pending=await read(journal);
    if(pending.state==='pending')await complete(pending);
  }
  const result=await syncExternalArchive(local,external);
  requireValid(result.state==='verified'&&result.verified===result.archives,'USB_NOT_VERIFIED');
  const {latest,older}=await checkProtected(local);
  const run={state:'checking',startedAt:now(),retained:latest,removed:[],bytes:0};
  for(const name of older.reverse()){
    await verifyDisk();
    const record=await prepare(local,external,name,result.receipts[name]);
    record.metaDigest=sha(JSON.stringify(await read(path.join(local,name+suffixes[1]))));
    await atomicJson(journal,record);
    await complete(record);
    run.removed.push(name);
    run.bytes+=record.members.reduce((s,v)=>s+v.bytes,0);
    await atomicJson(status,run);
  }
  await verifyDisk();
  requireValid(isDeepStrictEqual(await files(local),latest),'RECHECK_REQUIRED');
  run.state='verified';
  run.checkedAt=now();
  if(run.removed.length||!await statFile(status)||(await read(status)).state!=='verified')await atomicJson(status,run);
  return {state:run.state,verified:result.verified,reused:result.reused,removed:run.removed.length,
    freed:run.bytes,retained:latest.length,external:(await files(external)).length};
}

async function main(drive){
  requireValid(process.platform==='win32'&&/^[A-Z]:\\$/i.test(drive)&&
    path.parse(recovery).root.toLowerCase()!==drive.toLowerCase(),'INVALID_DRIVE');
  const config=await read(path.join(root,'data/deployment-access/external-archive.json'));
  const verifyDisk=()=>{
    const vol=spawnSync(path.join(process.env.SystemRoot,'System32','mountvol.exe'),[drive,'/L'],
      {encoding:'utf8',windowsHide:true,timeout:10000});
    requireValid(vol.status===0&&config.volumeId&&vol.stdout.trim().toLowerCase()===config.volumeId.toLowerCase(),'VOLUME_MISMATCH');
  };
  const release=await acquireBackupLock(root);
  try{
    const result=await retainLocal(recovery,path.join(drive,'Omnigo-Yedekleri'),verifyDisk);
    console.log(JSON.stringify(result));
  }finally{await release();}
}

if(import.meta.main){
  main(process.argv[2]).catch(error=>{
    console.log(JSON.stringify({state:'failed',code:error.code||'CHECK_FAILED'}));
    process.exitCode=1;
  });
}
