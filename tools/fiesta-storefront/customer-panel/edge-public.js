// The root page and the private console share a host, but never forward each other's cookies.
const shopConfig=__OG_CONFIG__;
async function publicShop(request,env,u){
 const path=u.pathname;
 if(path==='/api/website-public'||path==='/api/website-public/media'||path==='/api/website-public/orders'){
  if(!['GET','POST'].includes(request.method))return adminError(405);
  if(request.method==='POST'&&(request.headers.get('Origin')!==u.origin||!/^application\/json(?:;|$)/i.test(request.headers.get('Content-Type')||'')))return adminError(403);
  if(u.searchParams.get('site')!==shopConfig.project)return adminError(403);
  const dest=new URL('https://portal.omnigoglobal.com'+path);
  dest.searchParams.set('site',shopConfig.project);
  if(path.endsWith('/media'))dest.searchParams.set('key',u.searchParams.get('key')||'');
  if(path.endsWith('/orders')&&u.searchParams.get('quote')==='1')dest.searchParams.set('quote','1');
  const write=request.method==='POST';
  const response=await fetch(dest,{method:request.method,headers:write?{'Content-Type':'application/json'}:{},body:write?request.body:undefined,redirect:'error',signal:AbortSignal.timeout(30000)});
  const type=response.headers.get('Content-Type')||'';
  if(!/^(application\/json|image\/webp)(;|$)/i.test(type))return adminError(502);
  return new Response(response.body,{status:response.status,headers:{'Content-Type':type,'Cache-Control':'no-store','X-Content-Type-Options':'nosniff'}});
 }
 if(!['GET','HEAD'].includes(request.method)||path.startsWith('/api/'))return adminError(405);
 return env.ASSETS.fetch(request);
}
export default {
 async fetch(request,env){
  try{
   const u=new URL(request.url);
   if(u.protocol!=='https:'||u.hostname!==loginSite.host)return adminError(404);
   if(u.pathname==='/.well-known/omnigo-site'&&request.method==='GET')
    return new Response(shopConfig.proof,{headers:{'Content-Type':'text/plain','Cache-Control':'no-store'}});
   if(u.pathname==='/admin'||u.pathname.startsWith('/admin/'))return await adminSite(request,env);
   return await publicShop(request,env,u);
  }catch{return adminError(502);}
 }
};
