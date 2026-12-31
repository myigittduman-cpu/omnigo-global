// Mount only the public sign-in assets.
export default {
 async fetch(request,env){
  const {pathname}=new URL(request.url);
  if(pathname==='/admin'||pathname.startsWith('/admin/'))return adminSite(request,env).catch(()=>adminError(503));
  return env.ASSETS.fetch(request);
 }
};
