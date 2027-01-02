// The only data source is the same published catalog used by the storefront.
async function fiestaProductPage(request,env) {
 const url=new URL(request.url);
 const xml=url.pathname==='/sitemap.xml';
 const fail=status=>new Response(null,{status,headers:{'Cache-Control':'no-store','X-Robots-Tag':'noindex',...(status===503?{'Retry-After':'60'}:{})}});
 if(!['GET','HEAD'].includes(request.method))return fail(405);
 const match=/^\/urun\/([0-9a-f]{64})$/.exec(url.pathname);
 if(!xml&&!match)return fail(404);
 if(url.origin!==domain){
   if(url.hostname==='fiestaankastre.com'||url.hostname==='www.fiestaankastre.com')return Response.redirect(domain+url.pathname+url.search,308);
   return fail(404);
 }
 try{
   const source=await publicFiestaCatalog(new Request(domain+'/api/website-public?site='+festSite));
   if(!source.ok)return fail(503);
   const {site,media}=await source.json();
   if(site.modules?.maintenance?.length)return fail(503);
   const products=new Map();
   for(const row of site.catalog){
     if(!/^[a-f0-9]{64}$/.test(row.key)||products.has(row.key)||!row.title)return fail(503);
     products.set(row.key,row);
   }
   const address=key=>domain+'/urun/'+key;
   if(xml){
     const links=[domain+'/',...Array.from(products.keys(),address)];
     const body='<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n'+
       links.map(link=>'<url><loc>'+link+'</loc></url>').join('\n')+'\n</urlset>';
     return new Response(request.method==='HEAD'?null:body,{headers:{'Content-Type':'application/xml; charset=utf-8','X-Content-Type-Options':'nosniff','Cache-Control':'no-store'}});
   }
   const p=products.get(match[1]);
   if(!p)return fail(404);
   const shell=await env.ASSETS.fetch(new Request(domain+'/'));
   if(!shell.ok)return fail(503);
   const headers=new Headers(shell.headers);
   for(const k of ['Content-Length','Content-Encoding','ETag','Last-Modified','Content-Range','Accept-Ranges','Content-MD5'])headers.delete(k);
   headers.set('Cache-Control','no-store');
   headers.set('Content-Type','text/html; charset=utf-8');
   if(request.method==='HEAD')return new Response(null,{headers});
   const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
   let html=await shell.text();
   const insert=(pattern,value)=>{
     if(!pattern.test(html))throw Error('Changed storefront template');
     html=html.replace(pattern,()=>value);
   };
   const seo=site.modules?.productSeo?.find(row=>row.product===p.key);
   const canonical=address(p.key),title=seo?.title?esc(seo.title):esc(p.title)+' | Fiesta Ankastre';
   const description=esc(String(seo?.description||p.description||p.specifications||p.title).replace(/\s+/g,' ').trim().slice(0,180));
   const raw=media[p.imageKey];
   const photo=typeof raw==='string'&&/^(?:https:\/\/portal\.omnigoglobal\.com)?\/api\/website-public\/media\?/.test(raw)
     ?esc(new URL(raw,'https://portal.omnigoglobal.com').href):'';
   insert(/<title>[^<]*<\/title>/,'<title>'+title+'</title>');
   insert(/<link rel="canonical"[^>]*>/,'<link rel="canonical" href="'+canonical+'">');
   insert(/<meta name="description"[^>]*>/,'<meta name="description" content="'+description+'">');
   insert(/<meta property="og:title"[^>]*>/,'<meta property="og:title" content="'+title+'">');
   insert(/<meta property="og:url"[^>]*>/,'<meta property="og:url" content="'+canonical+'">');
   insert(/<meta property="og:image"[^>]*>/,photo?'<meta property="og:image" content="'+photo+'">':'');
   const specs=esc(p.specifications).replaceAll('\n','<br>');
   insert(/<main tabindex="-1">[\s\S]*?<\/main>/,'<main tabindex="-1"><article class="wrap"><h1>'+esc(p.title)+'</h1>'+
     (p.sku?'<p>'+esc(p.sku)+'</p>':'')+(photo?'<img width="260" src="'+photo+'" alt="'+esc(p.title)+'">':'')+
     '<p>'+esc(p.description)+'</p><p>'+specs+'</p></article></main>');
   return new Response(html,{headers});
 }catch{return fail(503);}
}
