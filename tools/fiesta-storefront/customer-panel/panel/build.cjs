const fs=require('node:fs/promises'),path=require('node:path'),assert=require('node:assert/strict'),JSZip=require('jszip'),crypto=require('node:crypto'),adapt=require('./adapt.cjs');
const read=f=>fs.readFile(path.resolve(__dirname,f),'utf8');
async function main(){
 const [base,output,host,store,label,company,source]=process.argv.slice(2);
 assert(source&&path.resolve(base)!==path.resolve(output));
 const {routes}=await import('./map.mjs'),pages=await routes(source);
 assert(/^[a-z0-9.-]+$/.test(host)&&/^[a-z][a-z0-9-]+$/.test(store)&&/^[\p{L}\p{M}\d .()&'’-]{1,90}$/u.test(label)&&/^[1-9][0-9]*$/.test(company));
 const site={host,store,label:label.replaceAll('&','&amp;'),company:Number(company)};
 const archive=await JSZip.loadAsync(await fs.readFile(base),{checkCRC32:true});
 const previous=archive.file('_worker.js')?await archive.file('_worker.js').async('string'):await read('shell.js');
 const config=archive.file('_routes.json');
 if(config){const rules=JSON.parse(await config.async('string'));assert(rules.include.includes('/admin/*')&&rules.include.includes('/admin'));}
 else archive.file('_routes.json',JSON.stringify({version:1,include:['/admin','/admin/*'],exclude:[]}));
 const offset=previous.indexOf('// Mount only the public sign-in assets.');
 assert(offset>=0);
 const previousRoot=previous.match(/appRoot="(\/admin\/ui\/panel-[a-f0-9]{10}\/)"/)?.[1];
 if(previousRoot)archive.remove(previousRoot.slice(1));
 const shell=previous.slice(previous.lastIndexOf('export default {')).replace('return customerLogin(request,env,loginSite);','return adminSite(request,env).catch(()=>adminError(503));');
 assert(shell.includes('return adminSite('));
 const resources=await require('../login.cjs')(source);
 for(const [name,data] of Object.entries(resources))archive.file('admin/ui/'+name,data,{createFolders:false});
 const loginRoute=await read('../store/login-route.js');
 const html={},assets={};
 for(const name of JSON.parse(await read('assets.json'))){
  const file=name.replaceAll('\\','/');
  if(site.company!==4&&/^(?:fa261230-|fiesta-)/.test(file))continue;
  if(file.endsWith('.html'))html[file]=adapt(file,await fs.readFile(path.resolve(source,file),'utf8'));
  if(/\.(js|css)$/.test(file)&&file!=='api.js')assets[file]=adapt(file,await fs.readFile(path.resolve(source,file),'utf8'));
 }
 if(site.company!==4)assets['website-preview.js']=assets['website-preview.js'].replace(/^import .*fiesta-shell.*$/m,'const fiestaKey=null;').split('function mountFiestaFrame(')[0];
 assets['panel-navigation.js']='const adminPages='+JSON.stringify(pages)+',companyId='+site.company+';\n'+await read('navigation.js');
 const version=crypto.createHash('sha256').update(JSON.stringify(assets)).digest('hex').slice(0,10);
 const root='/admin/ui/panel-'+version+'/';
 for(const [name,src] of Object.entries(assets)){
  let content=src.replaceAll("'/transition-policy.css'","'"+root+"transition-policy.css'");
  if(name==='fiesta-shell.js')content=content.replaceAll('href="./','href="'+root).replaceAll('src="./','src="'+root);
  if(name==='fiesta-store-view.js')content=content.replace("const assets='./fa261230-'","const assets='"+root+"fa261230-'");
  archive.file(root.slice(1)+name,content,{createFolders:false});
 }
 for(const [name,src] of Object.entries(html)){
  html[name]=src.replaceAll('/website-management.html','/admin').replaceAll('/website-frame.html','/admin/onizleme')
   .replace(/(src|href)="\.?\/([\w-]+\.(?:js|css))[^"]*"/g,(all,attr,key)=>{
    assert(assets[key],key);return attr+'="'+root+key+'"';
   });
 }
 const worker=previous.slice(0,offset)+loginRoute+'\nconst loginSite='+JSON.stringify(site)+',adminPages='+JSON.stringify(pages)+',appRoot='+JSON.stringify(root)+',adminFiles=new Set('+JSON.stringify(Object.keys(assets))+'),adminDocuments='+JSON.stringify(html)+';\n'+await read('edge.js')+'\n'+shell;
 archive.file('_worker.js',worker);

 assert(worker.startsWith(previous.slice(0,offset)));
 const prior=await JSZip.loadAsync(await fs.readFile(base));
 for(const [name,file] of Object.entries(prior.files))if(!file.dir&&!name.startsWith('admin/ui/')&&!(previousRoot&&name.startsWith(previousRoot.slice(1)))&&!['_worker.js','admin/ui/login.js','admin/ui/sign-in.js'].includes(name))assert.deepEqual(await archive.file(name).async('nodebuffer'),await file.async('nodebuffer'));
 await fs.writeFile(output,await archive.generateAsync({type:'nodebuffer',compression:'DEFLATE'}),{flag:'wx'});
 console.log('Build',version,'routes',Object.keys(pages).length,'files',Object.values(archive.files).filter(f=>!f.dir).length,'worker',worker.length);
}
main().catch(e=>{console.error(e.name,e.message.slice(0,132),e.stack?.split('\n').filter(l=>l.includes('build.cjs')).slice(0,2));process.exitCode=1});
