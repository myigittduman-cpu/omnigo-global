const entryPath='/admin/login';
const adminApi='/admin/api/';
const sessionName='__Secure-OmnigoWeb';
const consoleRoute='https://portal.omnigoglobal.com/api/website-session/panel/';
const sessionPattern=/^[1-9]\d{0,9}\.[a-f0-9]{64}(?:\.[a-f0-9]{32})?$/;
const privateHeaders={'Cache-Control':'private, no-store','X-Robots-Tag':'noindex, nofollow','Referrer-Policy':'strict-origin',
 'X-Content-Type-Options':'nosniff','X-Frame-Options':'DENY','Cross-Origin-Resource-Policy':'same-origin',
 'Content-Security-Policy':"default-src 'self'; object-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https://portal.omnigoglobal.com; frame-ancestors 'none'; frame-src 'self'; base-uri 'none'; connect-src 'self'; form-action 'self'"};
function requestCookie(request,name){
 return (request.headers.get('Cookie')||'').split(';').map(x=>x.trim()).find(x=>x.startsWith(name+'='))?.slice(name.length+1)||'';
}
function adminCookie(value){
 return sessionName+'='+value+'; Secure; HttpOnly; Path=/admin; SameSite=Lax; Max-Age='+(value?14400:0);
}
function adminRedirect(path,cookie){
 const headers=new Headers(privateHeaders);
 headers.set('Location',path);
 if(cookie)headers.append('Set-Cookie',cookie);
 return new Response(null,{status:303,headers});
}
function adminError(status){
 return new Response(JSON.stringify({error:status===401?'Site oturumunuz sona erdi.':'Site işlemi tamamlanamadı.'}),{status,headers:{...privateHeaders,'Content-Type':'application/json; charset=utf-8'}});
}
async function storeSignIn(request){
 const retry=reason=>adminRedirect(entryPath+'?error='+reason);
 if(request.headers.get('Content-Type')!=='application/x-www-form-urlencoded'||Number(request.headers.get('Content-Length'))>4096)return adminError(400);
 try{
  const raw=await request.text();
  if(raw.length>4096)return adminError(400);
  const fields=new URLSearchParams(raw),identifier=fields.get('identifier')?.trim(),password=fields.get('password');
  if(!identifier||identifier.length>200||!password||password.length>128)return retry('invalid');
  const upstream=await fetch(consoleRoute+'login?store='+loginSite.store,{method:'POST',redirect:'error',
   headers:{'Content-Type':'application/json','Cache-Control':'no-store'},body:JSON.stringify({identifier,password}),signal:AbortSignal.timeout(15000)});
  if(!upstream.ok)return retry(({401:'invalid',400:'invalid',429:'limit',403:'verify'})[upstream.status]||'unavailable');
  const value=(upstream.headers.get('Set-Cookie')||'').match(/(?:^|,\s*)og_shop_console=([^;, ]+)/)?.[1];
  if(!sessionPattern.test(value||'')||(await upstream.json()).company!==loginSite.company)return retry('invalid');
  const from=requestCookie(request,'og_web_return');
  const result=adminRedirect(Object.hasOwn(adminPages,from)?from:'/admin',adminCookie(value));
  result.headers.append('Set-Cookie','og_web_return=; Path=/admin; Secure; HttpOnly; SameSite=Lax; Max-Age=0');
  return result;
 }catch{return retry('unavailable');}
}
async function storeOperation(request,url,session){
 const action=url.pathname.slice(adminApi.length);
 if(!sessionPattern.test(session))return adminError(401);
 if(!/^(?:me|logout|manage(?:\/[a-z-]+)?)$/.test(action))return adminError(404);
 if(!['GET','POST','PUT','DELETE','PATCH'].includes(request.method))return adminError(405);
 if(url.searchParams.getAll('company').some(x=>x!==String(loginSite.company))||
    url.searchParams.getAll('store').some(x=>x!==loginSite.store))return adminError(403);
 const headers=new Headers({'Cookie':'og_shop_console='+session,'Cache-Control':'no-store'});
 const write=request.method!=='GET';
 if(write){
  const token=request.headers.get('X-CSRF-Token')||'';
  if(!/^[a-f0-9]{64}$/.test(token)||!/^application\/json(?:;|$)/i.test(request.headers.get('Content-Type')||''))return adminError(403);
  headers.set('Content-Type','application/json');headers.set('X-CSRF-Token',token);
 }
 const dest=new URL(consoleRoute+action);
 dest.search=url.search;
 dest.searchParams.set('store',loginSite.store);
 dest.searchParams.set('company',String(loginSite.company));
 try{
  const res=await fetch(dest.href,{method:request.method,headers,redirect:'error',body:write?request.body:undefined,duplex:'half',signal:AbortSignal.timeout(60000)});
  const type=res.headers.get('Content-Type')||'';
  if(!/^(?:application\/json|image\/(?:png|jpeg|webp|gif|avif)|application\/octet-stream)(?:;|$)/i.test(type))return adminError(res.status>=400?res.status:502);
  const outgoing=new Headers(privateHeaders);
  outgoing.set('Content-Type',type);
  if(res.status===401||action==='logout'&&res.ok)outgoing.append('Set-Cookie',adminCookie(''));
  return new Response(res.body,{headers:outgoing,status:res.status});
 }catch{return adminError(502);}
}
async function adminSite(request,env){
 const u=new URL(request.url),path=u.pathname;
 if(u.protocol!=='https:'||u.host!==loginSite.host)return adminError(404);
 if(!['GET','HEAD'].includes(request.method)){
  if(request.headers.get('Origin')!==u.origin||!['same-origin','none'].includes(request.headers.get('Sec-Fetch-Site')||'same-origin'))return adminError(403);
  if(path===entryPath&&request.method==='POST')return storeSignIn(request);
 }
 const session=requestCookie(request,sessionName);
 if(path.startsWith(adminApi))return storeOperation(request,u,session);
 if(!['GET','HEAD'].includes(request.method))return adminError(405);
 if(path==='/admin/katalog-verisi'&&/^[a-f0-9]{32}$/.test(u.searchParams.get('site')||'')){
  const res=await fetch('https://portal.omnigoglobal.com/api/website-public?site='+u.searchParams.get('site'),{redirect:'error',signal:AbortSignal.timeout(15000)});
  return new Response(res.body,{status:res.status,headers:{...privateHeaders,'Content-Type':'application/json'}});
 }
 if(path.startsWith('/admin/ui/')||path===entryPath||path===entryPath+'/'){
  if(path.startsWith(appRoot)){
   const file=path.slice(appRoot.length);
   if(/^fa261230-[a-z0-9_.-]{1,90}\.(?:webp|avif|jpg|png|jpeg|svg|woff2|css|mp4)$/i.test(file)&&!file.includes('..')){
    const headers={};
    if(/^bytes=\d+-\d*$/.test(request.headers.get('Range')||''))headers.Range=request.headers.get('Range');
    const remote=await fetch('https://portal.omnigoglobal.com/'+file,{headers,redirect:'error',signal:AbortSignal.timeout(18000)});
    if(!remote.ok)return adminError(404);
    const out=new Headers(privateHeaders);
    for(const key of ['Content-Type','Accept-Ranges','Content-Range'])if(remote.headers.has(key))out.set(key,remote.headers.get(key));
    out.set('Cache-Control','public, max-age=86400');
    return new Response(remote.body,{status:remote.status,headers:out});
   }
   if(!adminFiles.has(file))return adminError(404);
   const res=await env.ASSETS.fetch(new Request(u.origin+path,{method:request.method}));
   if(!res.ok)return adminError(404);
   const headers=new Headers(privateHeaders);
   headers.set('Content-Type',file.endsWith('.js')?'text/javascript; charset=utf-8':file.endsWith('.css')?'text/css; charset=utf-8':'image/png');
   headers.set('Cache-Control','public, max-age=3600, immutable');
   return new Response(res.body,{headers,status:200});
  }
  return customerLogin(request,env,loginSite);
 }
 if(path.endsWith('/')&&Object.hasOwn(adminPages,path.slice(0,-1)))return adminRedirect(path.slice(0,-1));
 const frame=path==='/admin/onizleme';
 const route=path.replace(/^(\/admin\/(?:siparisler(?:\/klasik)?|iadeler))\/[a-f0-9]{24}$/,'$1');
 if(!frame&&!Object.hasOwn(adminPages,route))return adminError(404);
 if(!sessionPattern.test(session)){
  if(frame)return adminError(401);
  return adminRedirect(entryPath,'og_web_return='+path+'; Path=/admin; Secure; HttpOnly; SameSite=Lax; Max-Age=300');
 }
 const file=frame?'website-frame.html':adminPages[route].split(/[?#]/)[0].slice(1);
 const headers=new Headers(privateHeaders);
 if(frame){
  headers.set('X-Frame-Options','SAMEORIGIN');
  headers.set('Content-Security-Policy',privateHeaders['Content-Security-Policy'].replace("frame-ancestors 'none'","frame-ancestors 'self'").replace("form-action 'self'","form-action 'none'"));
 }
 headers.set('Content-Type','text/html; charset=utf-8');
 return new Response(request.method==='HEAD'?null:adminDocuments[file],{headers});
}
