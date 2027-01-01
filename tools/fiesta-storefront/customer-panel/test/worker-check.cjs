const fs=require('node:fs/promises'),assert=require('node:assert/strict'),path=require('node:path');
const {pathToFileURL}=require('node:url'),JSZip=require('jszip'),{createBLAKE3}=require('hash-wasm');
(async()=>{
 const [, , fixture,template]=process.argv;
 const {domain,manifest}=JSON.parse(await fs.readFile(fixture+'.json','utf8'));
 const zip=await JSZip.loadAsync(await fs.readFile(template,'utf8'),{base64:true,checkCRC32:true});
 const hash=await createBLAKE3();
 for(const [file,key] of Object.entries(manifest)){
  const bytes=await zip.file(file.slice(1)).async('nodebuffer');
  assert.equal(hash.init().update(bytes.toString('base64')).update(path.extname(file).slice(1)).digest('hex').slice(0,32),key);
 }
 const mod=await import(pathToFileURL(path.resolve(fixture+'.mjs')));
 const origin='https://'+domain.host;
 const fetch=(url,method='GET')=>mod.default.fetch(new Request(new URL(url,origin),{method}),{ASSETS:{async fetch(input){
  const p=new URL(input.url).pathname;
  if(!manifest[p])return new Response('not found',{status:404});
  return new Response(await zip.file(p.slice(1)).async('nodebuffer'));
 }}});
 assert.equal((await fetch('https://'+domain.target+'/')).status,404);
 assert.equal((await fetch('https://www.fiestaankastre.com/')).status,404);
 assert.equal((await fetch('/api/website-public?site=another-company')).status,403);
 assert.equal((await fetch('/admin/login')).status,200);
 assert.equal((await fetch('/admin')).status,303);
 assert.equal((await fetch('/.well-known/omnigo-site')).status,200);
 assert.equal((await fetch('/website-live.js')).status,200);
 assert.equal(await (await fetch('/','HEAD')).text(),'');
 assert((await (await fetch('/')).text()).includes(domain.project));
 const nav=zip.file(/panel-navigation\.js$/)[0].name;
 const result=await fetch('/'+nav);
 assert.equal(result.status,200);
 assert((await result.text()).includes('companyId=5'));
 console.log('PASS Cloudflare manifest, index, navigation, login, tenant and domain gates');
})().catch(error=>{console.error(error.stack.slice(0,300));process.exitCode=1})
