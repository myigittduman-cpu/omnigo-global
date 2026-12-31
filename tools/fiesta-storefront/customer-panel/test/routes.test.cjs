const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs/promises');
const path=require('node:path');
const {pathToFileURL}=require('node:url');
const adapt=require('../panel/adapt.cjs');

test('only the private panel navigation opts out of cross-document snapshots',()=>{
 const rule='@view-transition{navigation:auto}';
 assert.equal(adapt('website-passage-v1.css',rule),'@view-transition{navigation:none}');
 assert.equal(adapt('base.css',rule),rule);
});

test('every published menu destination resolves to the matching path',async t=>{
 const source=process.env.OMNIGO_PANEL_PUBLIC;
 if(!source){t.skip('Provide OMNIGO_PANEL_PUBLIC to test the store menu');return;}
 const {routes}=await import('../panel/map.mjs');
 const {siteDirectory}=await import(pathToFileURL(path.resolve(source,'website-directory.js')));
 const adminPages=await routes(source);
 const program=await fs.readFile(path.join(__dirname,'../panel/navigation.js'),'utf8');
 const location=new URL('https://www.magaza.example/admin');
 const moduleText='const location=new URL('+JSON.stringify(location.href)+');const adminPages='+JSON.stringify(adminPages)+';\n'+program.split('function localAnchors(')[0];
 const {siteLink}=await import('data:text/javascript;base64,'+Buffer.from(moduleText).toString('base64'));
 for(const [key,href] of Object.entries(adminPages)){
  assert.match(key,/^\/admin(?:\/[a-z0-9-]+)*$/);
  assert.equal(siteLink(href),key);
 }
 for(const group of siteDirectory(17,'0'.repeat(32),false))for(const section of group.sections){
  for(const item of [section.url,...section.items.map(x=>x.href).filter(Boolean)]){
   const href=siteLink(item);
   assert(Object.hasOwn(adminPages,href));
   assert(!href.includes('?')&&!href.includes('website-'));
  }
 }
 assert.equal(siteLink('/website-management.html?company=17&panel=1'),'/admin');
 assert.equal(siteLink('/website-orders.html?order='+'b'.repeat(24)),'/admin/siparisler/'+'b'.repeat(24));
 assert.equal(siteLink('/website-builder.html?area=products#item-'+'a'.repeat(64)),'/admin/urunler#item-'+'a'.repeat(64));
});

test('requests to other hosts, stores, open proxies and cross-origin writes fail closed',async()=>{
 const src=await fs.readFile(path.join(__dirname,'../panel/edge.js'),'utf8');
 const entry="const loginSite={host:'www.magaza.example',company:17,store:'magaza'};const adminPages={'/admin':'/website-management.html'};\n";
 const {adminSite}=await import('data:text/javascript;base64,'+Buffer.from(entry+src+'\nexport {adminSite};').toString('base64'));
 const base='https://www.magaza.example';
 const headers={Cookie:'__Secure-OmnigoWeb=1.'+'a'.repeat(64)};
 for(const [url,init,code] of [
  ['https://other.example/admin',{},404],[base+'/admin/api/me',{},401],
  [base+'/admin/api/manage?company=1',{headers},403],[base+'/admin/api/manage?store=other',{headers},403],
  [base+'/admin/api/account',{headers},404],[base+'/admin/login',{method:'POST',headers:{Origin:'https://other.example'}},403],
  [base+'/admin/api/logout',{method:'POST',headers:{...headers,Origin:base}},403]
 ])assert.equal((await adminSite(new Request(url,init),{})).status,code);
});
