import fs from 'node:fs/promises';
import assert from 'node:assert/strict';
import {acquireBackupLock} from './process-lock.mjs';
import {root,recovery} from './recovery-key.mjs';
import {openSource,replicate,readManifest,validateManifest,local,atomicJson,statFile,fileDigest,sha} from './replica.mjs';
import {checkMembers,members,pruneOne,readPlan,validateReceipt,keepCount} from './retention-policy.mjs';
import {ensureWeb,webFiles,verifyWebCopy} from './web-companion.mjs';

const journal=local('retention-pending.json');
const report=local('retention-status.json');
const now=()=>new Date().toISOString();
const log=record=>console.log(JSON.stringify({at:now(),...record}));
async function writeSummary(run) {
  const at=new Date().toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'});
  const lines=['Omnigo Global | Portal yedekleri',at+' (Türkiye saati)',''];
  if(run.state==='verified'){
    lines.push('Son kontrol başarılı.',
      'Bilgisayarda kontrol edilen yedek sayısı  '+run.checked,
      'Sunucuda kalan yedek sayısı  '+(run.retained.length+run.remaining),
      'Bu çalışmada kaldırılan eski yedek sayısı  '+run.removed.length,
      'Bu çalışmada boşaltılan alan  '+(run.removedBytes/1073741824).toLocaleString('tr-TR',{maximumFractionDigits:2})+' GB');
  }else{
    lines.push('Yedek denetimi tamamlanamadı. İşlem durdu.','Son aşama  '+run.stage,'Hata kodu  '+run.code);
  }
  lines.push('','Son 7 sunucu ve bilgisayar yedeği korunur.',
    'Bilgisayardaki eski kopyalar harici diskte doğrulandıktan sonra kaldırılır.',
    'Harici disk durumu için external-archive-task.log dosyasına bakın.');
  const dest=local('Yedek-durumu.txt'),temp=dest+'.tmp';
  await fs.writeFile(temp,'\uFEFF'+lines.join('\r\n')+'\r\n',{flush:true});
  await fs.rename(temp,dest);
}
const readJson=async file=>JSON.parse(await fs.readFile(file,'utf8'));
async function optional(file) {
  if(await statFile(file))return readJson(file);
}
async function validateLocal(item,m) {
  const target=local(item.name);
  assert.deepEqual(await readJson(target+'.transport.json'),m,'local-manifest-differs');
  const receipt=await readJson(target+'.checked.json');
  assert.ok(validateReceipt(receipt,m),'invalid-verification-receipt');
  assert.ok((await statFile(target))?.size===m.bytes&&await fileDigest(target)===m.sha256,'stored-file-failed');
  return receipt;
}

// The cached inspection is tied to the exact archive and manifest. A candidate
// for removal always gets a fresh read-back of the entire local file.
async function ensureReplica(source,item) {
  const target=local(item.name);
  const receipt=await optional(target+'.checked.json');
  const st=await statFile(target);
  const age=Date.now()-Date.parse(receipt?.checkedAt);
  if(receipt&&st&&st.size===item.bytes&&age>=0&&age<24*3600000&&
      st.mtimeMs<=Date.parse(receipt.checkedAt)&&await statFile(target+'.transport.json')) {
    const m=validateManifest(await readJson(target+'.transport.json'),item);
    if(validateReceipt(receipt,m))return receipt;
  }
  log({stage:'verify',date:item.name.slice(7,22),bytes:item.bytes});
  return replicate(source,item);
}

async function verifyKeep(source,plan,companions) {
  assert.ok(plan.retained.length===keepCount,'protected-set-count');
  for(const item of plan.retained) {
    const {m}=await readManifest(source,item);
    const receipt=await readJson(local(item.name+'.checked.json'));
    assert.ok(validateReceipt(receipt,m),'protected-backup-mismatch');
    if(item.name===plan.status.file)assert.ok(m.sha256===plan.status.sha256,'head-changed');
    const web=companions.get(item.name);
    assert.deepEqual(receipt.web??null,web,'protected-web-mismatch');
    if(web)await verifyWebCopy(local(item.name+'.web'),web);
    checkMembers(await members(source,item.name),m,false,web);
  }
}

export async function runRetention(mode) {
  assert.ok(['--apply','--copy','--audit'].includes(mode),'invalid-mode');
  await fs.mkdir(recovery,{recursive:true});
  const release=await acquireBackupLock(root);
  let stage='source';
  try{
    const source=await openSource();
    let plan=await readPlan(source);
    if(mode==='--audit'){
      log({stage:'audit',retained:plan.retained.length,older:plan.expired.length});
      return;
    }
    const remoteWeb=await webFiles(source);
    const companions=new Map();
    const firstWeb=[...remoteWeb.keys()].sort()[0];
    const startedAt=now();
    const run={state:'copying',startedAt,mode,checked:0,removed:[],removedBytes:0};
    let pending=await optional(journal);
    if(pending?.state==='retiring'&&!plan.expired.some(x=>x.name===pending.name)){
      assert.ok(!plan.retained.some(x=>x.name===pending.name)&&(await members(source,pending.name)).size===0,'unfinished-retirement');
      await atomicJson(journal,{...pending,state:'complete',finishedAt:now()});
      pending=null;
    }
    await atomicJson(report,run);
    // Copy the most recent snapshot first. An error at any point blocks cleanup.
    for(const item of [...plan.retained,...plan.expired]){
      stage='copy-'+item.name.slice(7,22);
      if(pending?.state==='retiring'&&item.name===pending.name){
        const m=validateManifest(await readJson(local(item.name+'.transport.json')),item);
        assert.ok(m.sha256===pending.sha256&&sha(JSON.stringify(m))===pending.metaDigest,'resume-conflict');
        await validateLocal(item,m);
      }else{
        const receipt=await ensureReplica(source,item);
        if(item.name===plan.status.file){
          assert.ok(receipt.sha256===plan.status.sha256,'latest-digest-mismatch');
        }
      }
      const resuming=pending?.state==='retiring'&&item.name===pending.name;
      const checked=await readJson(local(item.name+'.checked.json'));
      const web=await ensureWeb(source,item,checked,remoteWeb.get(item.name),resuming);
      if(firstWeb&&item.name>=firstWeb)assert.ok(web,'web-gap');
      if(resuming)assert.deepEqual(pending.web??null,web,'resume-web-conflict');
      companions.set(item.name,web);
      if(item.name===plan.status.file){
        await atomicJson(local('status.json'),{...checked,...(web?{web}:{}),checkedAt:now()});
      }
      run.checked++;
      await atomicJson(report,run);
    }
    if(plan.retained.length===keepCount){
      stage='check-retained';
      await verifyKeep(source,plan,companions);
    }
    if(mode==='--apply'&&plan.expired.length){
      run.state='retiring';
      while(plan.expired.length){
        const item=plan.expired[0];
        const resuming=pending?.state==='retiring';
        assert.ok(!resuming||pending.name===item.name,'resume-order');
        stage='retire-'+item.name.slice(7,22);
        const m=validateManifest(await readJson(local(item.name+'.transport.json')),item);
        const metaDigest=sha(JSON.stringify(m));
        assert.ok(!resuming||metaDigest===pending.metaDigest,'resume-manifest-conflict');
        const web=companions.get(item.name);
        const record={state:'retiring',name:item.name,sha256:m.sha256,metaDigest,web,startedAt:now()};
        const result=await pruneOne(source,plan,m,{
          resuming,web,
          async verify(){
            const hasManifest=!resuming||(await members(source,item.name)).has(item.name+'.transport.json');
            if(hasManifest)assert.deepEqual((await readManifest(source,item)).m,m,'source-changed');
            await validateLocal(item,m);
          },
          async persist(){await atomicJson(journal,record);}
        });
        pending=null;
        plan=result.after;
        run.removed.push({name:item.name,bytes:result.bytes,files:result.files});
        run.removedBytes+=result.bytes;
        await atomicJson(journal,{...record,state:'complete',finishedAt:now()});
        await atomicJson(report,run);
        await fs.appendFile(local('retention-history.jsonl'),JSON.stringify({at:now(),...run.removed.at(-1)})+'\n');
        log({stage:'retired',date:item.name.slice(7,22),files:result.files,bytes:result.bytes});
      }
      stage='final-retained-check';
      await verifyKeep(source,plan,companions);
    }
    run.retained=plan.retained.map(x=>x.name);
    run.remaining=plan.expired.length;
    run.state='verified';
    run.finishedAt=now();
    await atomicJson(report,run);
    await writeSummary(run);
    await fs.rm(local('last-error.json'),{force:true});
    log({state:run.state,checked:run.checked,retained:run.retained.length,removed:run.removed.length,remaining:run.remaining});
  }catch(error){
    if(mode!=='--audit'){
      const failure={state:'failed',checkedAt:now(),stage,code:error.code||'CHECK_FAILED',
        message:'Yedek denetimi tamamlanamadı. Başarısız olan kayıtta işlem durdu.'};
      await atomicJson(local('last-error.json'),failure);
      await writeSummary(failure);
      log(failure);
    }
    throw error;
  }finally{await release();}
}

if(import.meta.main){
  runRetention(process.argv[2]||'--audit').catch(error=>{
    log({state:'failed',code:error.code||'CHECK_FAILED'});
    process.exitCode=1;
  });
}
