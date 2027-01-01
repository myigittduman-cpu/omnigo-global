const fs=require('node:fs/promises'),crypto=require('node:crypto'),path=require('node:path');
const assert=require('node:assert/strict'),JSZip=require('jszip'),{createBLAKE3}=require('hash-wasm');
async function build(){
 const [, , template, output]=process.argv;
 const zip=await JSZip.loadAsync(await fs.readFile(template,'utf8'),{base64:true,checkCRC32:true});
 const files={},hasher=await createBLAKE3();
 // Cloudflare Pages' content keys are calculated once for immutable files.
 for(const file of Object.values(zip.files)){
  const name=file.name;
  if(file.dir||['_routes.json','_worker.js','index.html'].includes(name)||name.endsWith('/panel-navigation.js'))continue;
  const ext=path.extname(name).slice(1);
  assert(['js','css','png'].includes(ext));
  const bytes=await file.async('nodebuffer');
  const key=hasher.init().update(bytes.toString('base64')).update(ext).digest('hex').slice(0,32);
  files[name]=[crypto.createHash('sha256').update(bytes).digest('hex'),key];
 }
 const data=JSON.stringify(files);
 await fs.writeFile(output,data);
 console.log(Object.keys(files).length,crypto.createHash('sha256').update(data).digest('hex'));
}
build().catch(error=>{console.error(error.message);process.exitCode=1});
