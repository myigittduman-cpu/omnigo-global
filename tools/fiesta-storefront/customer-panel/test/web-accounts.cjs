'use strict';
// Run the portal UI with synthetic accounts only, without real credentials or outbound requests.
const fs=require('node:fs/promises');
const path=require('node:path');
const assert=require('node:assert/strict');
const {chromium}=require('playwright');
const root=path.resolve(__dirname,'../../../../public');
const companies=[{id:'4',name:'Örnek Ankastre'},{id:5,name:'Deneme Mağazası'},{id:7,name:'Yeni Mağaza'}];
const sample=(company,name)=>({
 company,name,enabled:true,revision:'1',workspace:{count:1,published:company===7?0:1},loginUrl:company===7?null:'https://shop'+company+'.example.test/admin/login',
 primary:company===7?null:{id:company*10,username:'shop'+company,name:'Test Kullanıcısı',email:'test'+company+'@example.test',active:true,revision:'one'},
 issues:company===7?['Mağaza için ana web hesabı oluşturun.']:[],members:[],events:[],levels:{manager:'Tam site yönetimi'},canCreate:company===7
});
async function fixture(role){
 const index=await fs.readFile(path.join(root,'index.html'),'utf8');
 const styles=[...(index.match(/<link [^>]*href="[^"]*\.css[^"]*"[^>]*>/gi)||[]),
  ...['account-directory','customer-permissions','customer-permission-layout','account-directory-layout','role-permission-dialog','transition-policy','management-screen'].map(name=>'<link rel="stylesheet" href="'+name+'.css">')];
 return '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'+styles.join('')+
  '<body><dialog id="dialog" class="customer-settings-dialog customer-permissions-dialog management-fullscreen"><div class="dialog-head"><h2 id="dialogTitle">Kullanıcı Yetkileri</h2></div><div class="dialog-body">'+
  '<div class="permission-store"><span>İşlem yapmak istediğiniz mağaza</span><select data-permission-store><option>Örnek Ankastre</option></select></div>'+
  '<div class="permission-tabs"><button type="button" role="tab" class="permission-tab" aria-selected="true">Kullanıcı hesapları</button></div>'+
  '<section id="permission-panel-accounts" data-permission-external></section></div></dialog>'+
  '<script type="module">import {mountPermissionAccountDirectory} from "./permission-account-directory.js";import {createSettingsDraftGuard} from "./settings-drafts.js";'+
  'const dialog=document.querySelector("#dialog"),drafts=createSettingsDraftGuard();dialog.showModal();drafts.attach(dialog);'+
  'mountPermissionAccountDirectory(document.querySelector("[data-permission-external]"),{user:{role:"'+role+'"},companies:'+JSON.stringify(companies)+'},{companyId:4,drafts,current:()=>dialog.open});document.body.dataset.ready="yes";</script></body></html>';
}
async function run(browser,width,height,role){
 const page=await browser.newPage({viewport:{width,height},reducedMotion:width===844?'reduce':'no-preference'});
 page.setDefaultTimeout(7000);
 const files=await fixture(role==='client'?'client':'admin');
 const stores=new Map(companies.map(({id,name})=>[Number(id),sample(Number(id),name)]));
 const posts=[],reads=[],errors=[];
 let wrongStore=false;
 page.on('pageerror',err=>errors.push(err.message));page.on('requestfailed',req=>{if(req.resourceType()==='script')errors.push('script '+req.url())});
 await page.route('**/*',async route=>{
  try{
   const req=route.request(),u=new URL(req.url());
   if(u.origin!=='https://owner.example.test')return route.abort();
   if(u.pathname==='/')return route.fulfill({contentType:'text/html',body:files});
   if(u.pathname==='/api/admin/users'){
    const canManage=role==='owner'||role==='admin';
    if(!u.searchParams.has('webAccess'))return route.fulfill({json:{webAccess:canManage,companies,items:[],total:0,pageCount:1,page:1,pageSize:8}});
    const id=Number(u.searchParams.get('company'));
    if(!stores.has(id)||!canManage)return route.fulfill({status:403,json:{error:'Forbidden'}});
    if(req.method()==='GET'){
     reads.push(id);
     return route.fulfill({json:{...stores.get(wrongStore?4:id),ownerTools:role==='owner'}});
    }
    const values=req.postDataJSON();posts.push(values);
    const store=stores.get(id);
    if(values.company!==id||values.owner!==store.primary?.id||values.revision!==store.primary?.revision)return route.fulfill({status:409,json:{error:'Kayıt değişti.'}});
    store.primary={...store.primary,username:values.username,email:values.email,revision:'two'};
    return route.fulfill({json:{saved:true}});
   }
   if(!/^\/(?:[\w-]+\/)*[\w.-]+\.(css|js)$/.test(u.pathname))return route.abort();
   return await route.fulfill({path:path.join(root,u.pathname.slice(1))});
  }catch(err){errors.push(err.message);await route.abort().catch(()=>{});}
 });
 try{
  await page.goto('https://owner.example.test/');
  const q=s=>page.locator(s);
  await q('[data-ready=yes]').waitFor({state:'attached'});
  if(role!=='client')await q('[data-directory-status]').filter({hasText:'Güncel hesaplar'}).waitFor();
  const open=q('[data-directory-web-access]');
  if(role==='client'||role==='restricted'){
   assert.equal(await open.count(),0);assert.equal(reads.length,0);return;
  }
  await open.click();
  const pick=q('[data-web-company]'),edit=q('[data-web-action=editPrimary]');
  await edit.waitFor();
  assert.equal(await q('[data-workspace-state]').textContent(),'Yayında');
  assert.equal(await q('[data-wo-tab=backups]').isVisible(),role==='owner');
  assert.equal(await q('[data-wo-tab=domain]').isVisible(),role==='owner');
  assert.equal(await pick.locator('option').count(),3);
  assert.equal(await q('[data-web-action=add]').count(),0);
  await page.waitForFunction(()=>[...document.styleSheets].some(s=>s.href?.endsWith('website-owner-access.css')));
  const checkSize=async()=>{
   const overflow=await page.evaluate(()=>[...document.querySelectorAll('#dialog,.dialog-body,[data-web-directory],.wa-box,.wa-fields')].filter(el=>el.scrollWidth>el.clientWidth+2).map(el=>[el.className,el.clientWidth,el.scrollWidth]));
   assert.deepEqual(overflow,[]);
  };
  await checkSize();
  if(process.env.OG_WEB_PREVIEW)await page.screenshot({path:path.join(process.env.OG_WEB_PREVIEW,'web-'+width+'.png')});
  await pick.selectOption('5');
  await q('[data-web-page]').getByText('shop5',{exact:true}).waitFor();
  await edit.click();
  await checkSize();
  if(process.env.OG_WEB_PREVIEW)await page.screenshot({path:path.join(process.env.OG_WEB_PREVIEW,'edit-'+width+'.png')});
  await q('input[name=username]').fill('updated.shop5');
  await q('input[name=email]').fill('office@example.test');
  await pick.selectOption('4');
  await q('[data-pending-cancel]').click();
  await page.waitForFunction(()=>!document.querySelector('[data-web-company]').disabled);
  assert.equal(await pick.inputValue(),'5');
  assert.equal(await q('input[name=username]').inputValue(),'updated.shop5');
  assert.equal(posts.length,0);
  await q('.wa-panel button[type=submit]').click();
  const confirm=q('.action-confirm-dialog');
  assert.match(await confirm.innerText(),/Deneme Mağazası/);
  await confirm.locator('.primary').click();
  await q('[data-web-page]').getByText('updated.shop5',{exact:true}).waitFor();
  assert.equal(posts.length,1);
  assert.deepEqual([posts[0].company,posts[0].owner,posts[0].email,posts[0].action],[5,50,'office@example.test','editPrimary']);
  assert.equal(stores.get(4).primary.username,'shop4');
  await pick.selectOption('7');
  await q('[data-web-action=primary]').waitFor();
  assert.equal(await q('[data-workspace-state]').textContent(),'Taslak hazır');
  assert.equal(await edit.count(),0);
  wrongStore=true;
  await pick.selectOption('5');
  await q('[data-web-notice]').filter({hasText:'Mağaza eşleşmedi'}).waitFor();
  assert.equal(await edit.count(),0);
  wrongStore=false;
  await q('[data-web-action=refresh]').click();
  await edit.waitFor();
  await q('[data-directory-return]').click();
  await open.waitFor();
  assert.equal(await open.evaluate(el=>el===document.activeElement),true);
 }catch(err){
  console.error({width,role,errors:errors.slice(0,3),display:await page.locator('body').innerText().then(s=>s.slice(-420))});
  throw err;
 }finally{
  await page.close();
  assert.deepEqual(errors,[]);
 }
}
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true,args:['--disable-background-networking','--disable-sync','--no-first-run','--host-resolver-rules=MAP * ~NOTFOUND']});
 try{
  for(const [width,height] of [[1440,960],[390,844],[844,390]]){
   for(const role of ['owner','admin','restricted','client'])await run(browser,width,height,role);
   console.log('PASS web directory, owner/admin/restricted/client',width,height);
  }
 }finally{await browser.close();}
})().catch(error=>{console.error(error.message);process.exitCode=1;});
