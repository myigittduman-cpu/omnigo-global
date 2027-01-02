'use strict';
const test=require('node:test'),assert=require('node:assert/strict');
const vm=require('node:vm'),fs=require('node:fs/promises'),path=require('node:path');
const domain='https://www.fiestaankastre.com', key='1'.repeat(64), other='2'.repeat(64);
const html='<title>Store</title><link rel="canonical"><meta name="description"><meta property="og:title"><meta property="og:url"><meta property="og:image"><main tabindex="-1">Home</main>';
async function fixture(catalog=[{key,title:'<test> $&',sku:'X',specifications:'A: "1"',imageKey:'test'},{key:other,title:'Other'}],modules={}){
 const context={Request,Response,Headers,URL,domain,festSite:'demo',publicFiestaCatalog:async req=>{
   assert.equal(req.url,domain+'/api/website-public?site=demo');
   assert(!req.headers.has('cookie'));
   return Response.json({site:{catalog,modules},stockFlags:{[other]:false},media:{test:'javascript:void(0)'}});
 }};
 const route=vm.runInNewContext(await fs.readFile(path.join(__dirname,'product-pages.js'),'utf8')+';fiestaProductPage',context);
 return (p,method='GET')=>route(new Request(domain+p,{method,headers:{cookie:'example=yes'}}),
   {ASSETS:{fetch:async req=>new Response(html,{headers:{etag:'home'}})}});
}
test('Published products include out-of-stock items and one homepage',async()=>{
 const get=await fixture(),xml=await get('/sitemap.xml');
 assert.match(xml.headers.get('content-type'),/application\/xml/);
 assert.deepEqual([...((await xml.text()).matchAll(/<loc>([^<]+)<\/loc>/g))].map(m=>m[1]),[domain+'/',domain+'/urun/'+key,domain+'/urun/'+other]);
 assert.equal(await (await get('/sitemap.xml','HEAD')).text(),'');
});
test('Canonical path resolves only the requested public product and escapes markup',async()=>{
 const get=await fixture(),p='/urun/'+key, response=await get(p+'?q=test');
 assert.equal(response.status,200);
 assert(!response.headers.has('etag'));
 const body=await response.text();
 assert(body.includes('href="'+domain+p+'"')&&body.includes('&lt;test&gt; $&amp;')&&body.includes('A: &quot;1&quot;'));
 assert(!/javascript:|Other|<test>|Home/.test(body));
 assert.equal(await (await get(p,'HEAD')).text(),'');
 assert.equal((await get('/urun/'+'a'.repeat(64))).status,404);
 assert.equal((await get('/urun/missing')).status,404);
 assert.equal((await get(p,'POST')).status,405);
});
test('Invalid catalog never produces a partial sitemap',async()=>{
 for(const catalog of [null,[{key,title:'one'},{key,title:'two'}],[{key:'x',title:'test'}]]){
  const response=await (await fixture(catalog))('/sitemap.xml');
  assert.equal(response.status,503);
  assert.equal(response.headers.get('x-robots-tag'),'noindex');
 }
});

test('SEO overrides are published per product and cannot replace visible product information',async()=>{
 const get=await fixture(undefined,{productSeo:[{product:key,title:'Özel <ürün>',description:'Ölçü "A"'}]});
 const page=await (await get('/urun/'+key)).text();
 assert(page.includes('<title>Özel &lt;ürün&gt;</title>')&&page.includes('content="Ölçü &quot;A&quot;"'));
 assert(page.includes('<h1>&lt;test&gt; $&amp;</h1>'));
 assert(!(await (await get('/urun/'+other)).text()).includes('Özel'));
});
