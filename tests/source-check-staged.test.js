import test from 'node:test';import assert from 'node:assert/strict';import fs from 'node:fs/promises';import os from 'node:os';import path from 'node:path';import {execFileSync,spawnSync} from 'node:child_process';import {fileURLToPath} from 'node:url';
test('Kaynak güvenlik kontrolü staged blobları toplu okur, çalışma dosyasını okumaz ve anahtarı reddeder',async()=>{
 const dir=await fs.mkdtemp(path.join(os.tmpdir(),'omnigo-source-gate-'));const root=path.resolve(fileURLToPath(new URL('..',import.meta.url)));
 try{
  const git=args=>execFileSync('git',args,{cwd:dir,windowsHide:true});git(['init','--quiet']);await fs.writeFile(path.join(dir,'normal.js'),'export const safe=true;');git(['add','--','normal.js']);
  const env={...process.env,GIT_DIR:path.join(dir,'.git'),GIT_WORK_TREE:dir};const check=()=>spawnSync(process.execPath,[path.join(root,'tools/operations/check-source.mjs')],{env,encoding:'utf8',windowsHide:true});
  assert.equal(check().status,0);const token='ghp_'+'x'.repeat(36);await fs.writeFile(path.join(dir,'normal.js'),token);assert.equal(check().status,0,'Kaydedilmemiş içerik kaynak kontrolüne karışmaz');
  git(['add','--','normal.js']);const denied=check();assert.equal(denied.status,1);assert.match(denied.stderr,/Olası erişim anahtarı/);
  await fs.writeFile(path.join(dir,'normal.js'),'safe');git(['add','--','normal.js']);await fs.writeFile(path.join(dir,'.env'),'ordinary');git(['add','-f','--','.env']);assert.equal(check().status,1,'Özel yol reddedilir');
 }finally{const resolved=await fs.realpath(dir);assert(resolved.startsWith(await fs.realpath(os.tmpdir()))&&path.basename(resolved).startsWith('omnigo-source-gate-'));await fs.rm(resolved,{recursive:true,force:true});}
});
