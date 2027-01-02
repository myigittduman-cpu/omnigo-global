// Forward only explicitly allowed, consented storefront events. Never forward credentials or admin cookies.
async function shopEvent(body) {
 const fail=status=>new Response(JSON.stringify({received:false}),{status,headers:{'Content-Type':'application/json','Cache-Control':'no-store'}});
 const kinds=['subscribers','payments','dealers','reviews','requests','restock','dealerLogin','visits','views','likes','compared','searches','missing','postViews','shared','openCarts','notifications'];
 if(!body||body.consent!==true||!kinds.includes(body.kind)||Object.hasOwn(body,'channel'))return fail(422);
 try{
  const upstream=await fetch(festApi,{method:'POST',redirect:'error',headers:{'Content-Type':'application/json'},
   body:JSON.stringify(body),signal:AbortSignal.timeout(15000)});
  const result=await upstream.json();
  const status=upstream.ok?200:upstream.status<500?upstream.status:503;
  const output=upstream.ok?{received:result.received===true}:{error:status<500?result.error:'İşlem tamamlanamadı.'};
  if(upstream.ok&&body.kind==='dealerLogin')Object.assign(output,{tier:result.tier,home:result.home,menu:result.menu});
  return new Response(JSON.stringify(output),{status,headers:{'Content-Type':'application/json','Cache-Control':'no-store','X-Content-Type-Options':'nosniff'}});
 }catch{return fail(503);}
}

async function shopPublication(request,pathname){
 const textFile=pathname==='/robots.txt'||pathname==='/llms.txt';
 const allowed=path=>typeof path==='string'&&/^\/[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*\/?$/.test(path)&&
  !/^\/(?:admin|api|belgeler|vitrin-|parasut-oauth-live)/i.test(path);
 if(!textFile&&!allowed(pathname))return null;
 try{
  const upstream=await fetch(festApi+'&presentation=1',{redirect:'error',signal:AbortSignal.timeout(3500),cf:{cacheTtl:45,cacheEverything:true}});
  if(!upstream.ok)return null;
  const settings=await upstream.json();
  if(textFile){
   const text=pathname==='/robots.txt'?settings.robots:settings.llms;
   if(typeof text!=='string'||!text.trim()){
    if(pathname==='/robots.txt')return null;
    return new Response(null,{status:404});
   }
   return new Response(request.method==='HEAD'?null:text,{headers:{'Content-Type':'text/plain; charset=utf-8','X-Content-Type-Options':'nosniff','Cache-Control':'public,max-age=60'}});
  }
  const target=settings.redirects?.find(r=>r.path===pathname)?.to;
  if(target!==pathname&&allowed(target)){
   const to=new URL(request.url);
   to.pathname=target;to.search='';to.hash='';
   return new Response(null,{status:301,headers:{Location:to.href,'Cache-Control':'no-store'}});
  }
 }catch{ /* Keep static resources available during an upstream outage. */ }
 return null;
}
