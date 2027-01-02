'use strict';
const fs=require('node:fs/promises');
const path=require('node:path');
const crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {spawnSync}=require('node:child_process');
const JSZip=require('jszip');
// Run against the verified production backup and a separate output directory.
const source=process.argv[3];
const outputFolder=process.argv[4];
const sourceHash='2008c2d55f187f3346d83807f1a07c32648ed594f71952bbf44fc6cddd0c0d09';
const oldPath='/admin/ui/panel-691fb42bf8/';
const originalScriptHash='39193f755197f9b69eab93b59522696990209bca0764271c6eb292ee72e720c8';
const updatedScriptHash='736526fa99b4f7b16b467402167eff907cfd8ef8a4ba05cb5813930db10b1301';
const name='website-management.js',marker='function mountMainWarehouse(home,project){';
const oldFile=oldPath.slice(1)+name;
const references=new Map([
 ['_worker.js',26],[oldPath.slice(1)+'fiesta-shell.js',7],[oldPath.slice(1)+'fiesta-store-view.js',1],[oldPath.slice(1)+'ui.js',1]
]);
const sha=bytes=>crypto.createHash('sha256').update(bytes).digest('hex');
const decode=bytes=>new TextDecoder('utf-8',{fatal:true,ignoreBOM:true}).decode(bytes);
const occurrences=(s,key)=>s.split(key).length-1;
const syntax=(source,label)=>{
 const out=spawnSync(process.execPath,['--check','--input-type=module'],{input:source,windowsHide:true,maxBuffer:4*1024*1024});
 assert.equal(out.status,0,'Invalid module syntax: '+label);
};
async function archive(bytes){
 const zip=await JSZip.loadAsync(bytes,{checkCRC32:true,createFolders:false});
 const files=Object.entries(zip.files);
 assert.equal(files.length,128);
 assert.equal(files.filter(([,e])=>!e.dir).length,122);
 for(const [key,e] of files){
  assert(!key.startsWith('/')&&!key.includes('..')&&!key.includes('\\'),'Invalid archive path');
  if(!e.dir)assert.equal(e.unsafeOriginalName,key,'Rewritten entry name');
 }
 return zip;
}
function splitDashboard(text){
 assert.equal(occurrences(text,marker),1,'Expected one warehouse mount');
 const start=text.indexOf(marker);
 return [text.slice(0,start),text.slice(start)];
}
async function createPlan(){
 assert.equal(JSZip.version,'3.10.1');
 const bytes=await fs.readFile(source);
 assert.equal(sha(bytes),sourceHash,'Unexpected source archive');
 const zip=await archive(bytes);
 const prior=decode(await zip.file(oldFile).async('nodebuffer'));
 assert.equal(sha(prior),originalScriptHash,'Unexpected packaged dashboard');
 const candidate=decode(await fs.readFile(path.resolve(__dirname,'../../../../public',name)));
 const [head,previous]=splitDashboard(prior);
 const [,warehouse]=splitDashboard(candidate);
 const norm=s=>s.replaceAll('\r\n','\n');
 const script=head+warehouse;
 assert.equal(sha(script),updatedScriptHash,'Unexpected warehouse candidate');
 assert(head.includes('desk-servicestudioDraft')&&head.includes('desk-serviceaiRules'),'Packaged menu labels missing');
 assert(warehouse.includes('ANA DEPO')&&warehouse.includes('webPriceCents')&&warehouse.includes('webOverride'));
 assert(!warehouse.includes('min-width:110rem')&&!warehouse.includes('Depo seçimi'));
 const submit=s=>s.split('form.onsubmit=async e=>{')[1].split('editor.oncancel=')[0];
 assert(norm(submit(previous))===norm(submit(warehouse)),'The form submission changed');
 const version=sha(script+sourceHash).slice(0,10);
 const nextPath='/admin/ui/panel-'+version+'/';
 const output=path.join(outputFolder,'Fiesta-ETBIS-Ana-Depo-'+version+'.zip');
 assert.notEqual(oldPath,nextPath);
 return {zip,script,nextPath,output};
}
function nextName(name,nextPath){
 return name.startsWith(oldPath.slice(1))?nextPath.slice(1)+name.slice(oldPath.length-1):name;
}
async function render({zip,script,nextPath}){
 const output=new JSZip();
 for(const [key,entry] of Object.entries(zip.files)){
  const target=nextName(key,nextPath);
  let data=await entry.async('nodebuffer');
  if(key===oldFile)data=Buffer.from(script);
  else if(references.has(key)){
   const text=decode(data);
   assert.equal(occurrences(text,oldPath),references.get(key),'Unexpected path count: '+key);
   data=Buffer.from(text.replaceAll(oldPath,nextPath));
  }
  assert(!data.includes(oldPath.slice(1)),'Unmatched old panel path');
  assert(!Object.hasOwn(output.files,target),'Duplicate entry');
  output.file(target,data,{dir:entry.dir,createFolders:false,date:entry.date,comment:entry.comment,
   dosPermissions:entry.dosPermissions,unixPermissions:entry.unixPermissions});
 }
 return output.generateAsync({type:'nodebuffer',compression:'DEFLATE',comment:zip.comment});
}
async function verify({zip,script,nextPath},bytes){
 const result=await archive(bytes);
 assert.deepEqual(Object.keys(result.files),Object.keys(zip.files).map(key=>nextName(key,nextPath)));
 assert.equal(result.comment,zip.comment);
 let identical=0,moved=0,movedDirs=0,pathsOnly=0,changed=0;
 for(const [key,before] of Object.entries(zip.files)){
  const target=nextName(key,nextPath),after=result.files[target];
  for(const attr of ['dir','comment','dosPermissions','unixPermissions'])assert.equal(after[attr],before[attr],attr+' changed: '+target);
  assert.equal(+after.date,+before.date,'Date changed: '+target);
  if(before.dir){if(key!==target)movedDirs++;continue;}
  if(key!==target)moved++;
  const [initial,actual]=await Promise.all([before.async('nodebuffer'),after.async('nodebuffer')]);
  assert(!actual.includes(oldPath.slice(1)),'Old path remains: '+target);
  if(key===oldFile){
   assert(actual.equals(Buffer.from(script)),'Wrong warehouse code');
   assert(splitDashboard(decode(actual))[0]===splitDashboard(decode(initial))[0],'Changed packaged menu or shell');
   syntax(actual,target);
   changed++;
  }else if(references.has(key)){
   const text=decode(actual);
   assert.equal(occurrences(text,nextPath),references.get(key),'Wrong updated path count: '+target);
   assert(Buffer.from(text.replaceAll(nextPath,oldPath)).equals(initial),'Unexpected change: '+target);
   syntax(actual,target);
   pathsOnly++;
  }else{
   assert(initial.equals(actual),'Unrelated file changed: '+target);
   identical++;
  }
 }
 assert.deepEqual([identical,pathsOnly,changed,moved,movedDirs],[117,4,1,69,3]);
 const worker=await result.file('_worker.js').async('string');
 assert(worker.includes('appRoot="'+nextPath+'"'),'Worker points to a different root');
 const manifest=JSON.parse(worker.match(/adminFiles=new Set\((\[[^\]]+\])\)/)?.[1]||'null');
 const docs=JSON.parse(worker.match(/adminDocuments=(\{.+\});\n/)?.[1]||'null');
 assert.equal(manifest?.length,69);
 const panelFiles=Object.entries(result.files).filter(([k,f])=>!f.dir&&k.startsWith(nextPath.slice(1)));
 assert.deepEqual(panelFiles.map(([k])=>k.slice(nextPath.length-1)).sort(),[...manifest].sort());
 assert(docs['website-management.html'].includes('src="'+nextPath+name+'"'),'Dashboard script reference missing');
 for(const doc of Object.values(docs)){
  for(const [,link] of doc.matchAll(/(?:src|href)="(\/admin\/ui\/[^"]+)"/g)){
   assert(result.file(link.split('?')[0].slice(1)),'Unresolved HTML reference');
  }
 }
 assert.equal(sha(await fs.readFile(source)),sourceHash,'Source changed during validation');
 return {result,docs,summary:{files:122,identical,pathsOnly,changed,moved,movedDirs,crc32:true,digest:sha(bytes),nextPath,bytes:bytes.length}};
}
async function check(build=false){
 const plan=await createPlan();
 if(build){
  const bytes=await render(plan);
  await verify(plan,bytes);
  try{await fs.writeFile(plan.output,bytes,{flag:'wx'});}
  catch(error){if(error.code!=='EEXIST'||!(await fs.readFile(plan.output)).equals(bytes))throw error;}
 }
 const checked=await verify(plan,await fs.readFile(plan.output));
 return {...checked,output:plan.output};
}
module.exports={check};
if(require.main===module){
 const option=process.argv[2];
 if(!['--build','--verify'].includes(option)||!source||!outputFolder)throw Error('Usage: --build|--verify source.zip output-directory');
 check(option==='--build').then(({summary,output})=>console.log({output,...summary})).catch(error=>{
  console.error('Package check failed',error.name,error.message.slice(0,185));process.exitCode=1;
 });
}
