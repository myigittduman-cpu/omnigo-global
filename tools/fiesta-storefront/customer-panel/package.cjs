const fs=require('node:fs/promises'),path=require('node:path'),os=require('node:os'),{execFileSync}=require('node:child_process'),assert=require('node:assert/strict'),JSZip=require('jszip');
async function build(){
 const [kit,source,out]=process.argv.slice(2);
 const folder=await fs.mkdtemp(path.join(os.tmpdir(),'og-pages-'));
 try{
  const base=path.join(folder,'base.zip'),panel=path.join(folder,'panel.zip');
  await fs.writeFile(base,await new JSZip().generateAsync({type:'nodebuffer'}));
  execFileSync(process.execPath,[path.resolve(kit,'panel/build.cjs'),base,panel,'template.example.org','template','Omnigo', '987654321',path.resolve(source)],{windowsHide:true});
  const zip=await JSZip.loadAsync(await fs.readFile(panel));
  const worker=await zip.file('_worker.js').async('string');
  const point=worker.lastIndexOf('export default {');
  assert(point>0);
  const script=worker.slice(0,point).replace(/const loginSite=\{[^;\n]+?\},adminPages=/,'const loginSite=__OG_SITE__,adminPages=')+await fs.readFile(path.join(__dirname,'edge-public.js'),'utf8');
  assert(script.includes('const loginSite=__OG_SITE__'));
  zip.file('_worker.js',script);
  zip.file('_routes.json',JSON.stringify({version:1,include:['/*'],exclude:[]}));
  const shared=async name=>{
   if(zip.file(name))return;
   assert(/^[a-z0-9/.-]+\.(?:js|css)$/.test(name)&&!name.includes('..'));
   let text=await fs.readFile(path.resolve(source,name),'utf8');
   if(name==='website-live.js')text=text.replace("const project=new URL(location.href).searchParams.get('site');","const project=document.body.dataset.project;");
   zip.file(name,text);
   for(const match of text.matchAll(/(?:from\s*|import\s*\(?\s*|@import\s+(?:url\()?)['"]\.\/([^'"]+\.(?:js|css))['"]/g))await shared(path.posix.join(path.posix.dirname(name),match[1]));
  };
  await shared('website-live.js');await shared('website-site.css');
  zip.file('index.html',(await fs.readFile(path.resolve(source,'website.html'),'utf8')).replace('<body>','<body data-project="__OG_PROJECT__">').replace('./website-entry.js','./website-live.js'));
  assert(zip.file(/panel-navigation\.js$/).length===1);
  const blob=await zip.generateAsync({type:'base64',compression:'DEFLATE',compressionOptions:{level:9}});
  await fs.writeFile(out,blob);
  console.log('Package',blob.length,'bytes',Object.keys(zip.files).length,'entries');
 }finally{
  for(const name of ['base.zip','panel.zip'])await fs.rm(path.join(folder,name),{force:true});
  await fs.rmdir(folder);
 }
}
build().catch(e=>{console.error(e.message.slice(0,220));process.exitCode=1});
