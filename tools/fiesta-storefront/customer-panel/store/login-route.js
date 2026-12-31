// Mount only the public sign-in assets. Credentials are posted only to the same store origin.
function customerLogin(request,env,site){
 const url=new URL(request.url);
 const headers={'Cache-Control':'private, no-store','X-Robots-Tag':'noindex, nofollow','Referrer-Policy':'strict-origin',
  'X-Content-Type-Options':'nosniff','X-Frame-Options':'DENY',
  'Permissions-Policy':'geolocation=(), microphone=(), camera=()',
  'Content-Security-Policy':"default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'"};
 if(url.protocol!=='https:'||url.host!==site.host)return new Response(null,{status:404,headers});
 if(!['GET','HEAD'].includes(request.method))return new Response(null,{status:405,headers});
 if(['/admin','/admin/','/admin/login/'].includes(url.pathname))return new Response(null,{status:302,headers:{...headers,Location:'/admin/login'}});
 if(url.pathname==='/admin/login'){
  const text='<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'+
   '<title>Site yönetimine giriş · Omnigo Global</title><link rel="icon" href="/admin/ui/icon.png">'+
   '<link rel="stylesheet" href="/admin/ui/panel.css"></head><body><main data-management-main data-shop="'+site.label+'"></main>'+
   '<script type="module" src="/admin/ui/sign-in.js"></script><script type="module" src="/admin/ui/globe.js"></script></body></html>';
  return new Response(request.method==='HEAD'?null:text,{headers:{...headers,'Content-Type':'text/html; charset=utf-8'}});
 }
 if(/^\/admin\/ui\/(?:icon\.png|omnigo-logo\.png|panel\.css|(?:sign-in|login|globe|workspace-globe)\.js)$/.test(url.pathname)){
  return env.ASSETS.fetch(new Request(url.origin+url.pathname,{method:request.method})).catch(()=>new Response(null,{status:503,headers}));
 }
 return new Response(null,{status:404,headers});
}
