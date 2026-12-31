const fs=require('node:fs/promises'),path=require('node:path'),assert=require('node:assert/strict');
module.exports=async function loginAssets(source){
 const read=name=>fs.readFile(path.join(source,name),'utf8');
 const mgmt=await read('website-management.js');
 const begin=mgmt.indexOf(' const icon=path=>',mgmt.indexOf('function shopLogin()'));
 const end=mgmt.indexOf(" form.addEventListener('submit'",begin);
 assert(begin>0&&end>begin);
 const login="const root=document.querySelector('[data-management-main]'),shop=root.dataset.shop;\n"+
 "const esc=value=>value.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');\n"+
 mgmt.slice(begin,end).replace('/assets/omnigo-logo.png','/admin/ui/omnigo-logo.png')
 .replace('<form method="post">','<form method="post" action="/admin/login">')+
 await fs.readFile(path.join(__dirname,'store/submit.js'),'utf8');
 assert(login.includes('action="/admin/login"')&&!login.includes('panelRequest('));
 const globe=(await read('website-login-globe.js')).replace('/assets/omnigo-logo.png','/admin/ui/omnigo-logo.png');
 return {'login.js':login,'sign-in.js':login,'globe.js':globe,'panel.css':await read('website-management.css'),'workspace-globe.js':await read('workspace-globe.js'),'omnigo-logo.png':await fs.readFile(path.join(source,'assets/omnigo-logo.png')),'icon.png':await fs.readFile(path.join(source,'assets/site-favicon.png'))};
};
