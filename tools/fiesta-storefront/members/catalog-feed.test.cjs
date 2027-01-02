'use strict';
// Synthetic records only. Exercise the built panel in an isolated, offline browser context.
const assert=require('node:assert/strict');
const fs=require('node:fs/promises');
const JSZip=require('jszip');
const {chromium}=require('playwright');
const {build}=require('./build.cjs');
const origin='https://catalog-test.invalid';
const key='a'.repeat(32),fiesta='911adc486e89d8de30d32593c3d41066';
const item=(n,title='Product '+n)=>({key:String(n).padStart(64,'0'),sku:'TEST-'+n,title,priceCents:10000,categoryId:'c'});
const seed=()=>({key,domain:new URL(origin).hostname,company:4,version:1,publishedVersion:1,media:{},stockFlags:{},
 site:{brand:'Sample',catalog:[item(1),item(2)],shop:{categories:[{id:'c',label:'Category'}],brands:[],products:[]}},
 sharedCatalog:{current:true,checkedAt:'2026-01-02T00:00:00Z',rows:[
  {...item(1),sku:'test-1',archived:false,quantity:7,review:false},
  {...item(3,'Shared'),priceCents:null,archived:false,quantity:11,review:false}]}});
async function packageInMemory(source){
 const write=fs.writeFile;
 let bytes;
 try{
  fs.writeFile=async(target,content)=>{assert.equal(target,'fixture:memory');bytes=content;};
  await build(source,'fixture:memory');
 }finally{fs.writeFile=write;}
 return JSZip.loadAsync(bytes,{checkCRC32:true});
}
async function run(source){
 const zip=await packageInMemory(source);
 const worker=await zip.file('_worker.js').async('string');
 const docs=JSON.parse(worker.split('adminDocuments=')[1].split(';\n')[0]);
 const prefix='/'+worker.match(/appRoot="([^"]+)"/)[1].replace(/^\//,'');
 const browser=await chromium.launch({channel:'msedge',headless:true,args:['--disable-background-networking','--disable-component-update','--disable-sync','--host-resolver-rules=MAP * ~NOTFOUND','--no-first-run']});
 try{
  const page=await browser.newPage({serviceWorkers:'block',viewport:{width:1366,height:900}});
  let data=seed();
  const errors=[];
  page.setDefaultTimeout(5000);
  page.on('pageerror',error=>errors.push(error.stack));
  await page.route('**/*',async route=>{
   const req=route.request(),url=new URL(req.url()),p=url.pathname,q=url.searchParams;
   if(url.origin!==origin||req.method()!=='GET')return route.abort();
   const json=value=>route.fulfill({json:value});
   if(p==='/admin/api/me')return json({store:'fiesta',company:4,csrf:'0'.repeat(64)});
   if(p==='/admin/api/manage/orders')return json({items:[],statuses:{},rows:[],pages:1,total:0});
   if(p==='/admin/api/manage'){
    if(q.has('desk'))return json({members:{},sales:{},pending:{},items:[],more:false});
    return json(q.has('site')?data:{items:[data]});
   }
   if(p==='/admin'||p==='/admin/urunler')return route.fulfill({contentType:'text/html; charset=utf-8',body:docs['website-management.html']});
   const file=zip.file(p.slice(1));
   if(!file)return route.abort();
   return route.fulfill({contentType:p.endsWith('.js')?'text/javascript':p.endsWith('.css')?'text/css':'image/png',body:await file.async('nodebuffer')});
  });
  try{
   await page.goto(origin+'/admin/urunler');
   const grid=page.locator('.fp-products');
   await grid.locator('tbody .fp-item').first().waitFor();
   const reload=async()=>{
    const button=grid.locator('[data-refresh]');
    await button.evaluate(b=>b.click());
    await page.waitForFunction(()=>!document.querySelector('[data-refresh]').disabled);
   };
   await page.waitForFunction(()=>!document.querySelector('[data-refresh]').disabled);
   assert.equal(await grid.locator('tbody tr').count(),3);
   assert.match(await grid.locator('tbody tr').first().innerText(),/7 adet/);
   const shared=grid.locator('tbody tr').last();
   assert.equal(await shared.locator('a').count(),0);
   assert.match(await shared.innerText(),/Taslakta yok/);
   assert.equal(await shared.locator('[data-col=price]').textContent(),'—');
   await grid.locator('[data-pick]').first().check();
   data.version++;
   data.site.catalog=[item(5,'Other'),item(1,'Renamed'),item(8,'New')];
   data.site.shop.categories.unshift({id:'d',label:'New category'});
   data.site.catalog[0].categoryId='d';
   data.sharedCatalog.rows[0].quantity=2;
   await reload();
   assert.equal(await grid.locator('tbody tr').count(),4);
   assert.match(await grid.locator('tbody tr:has(input:checked)').innerText(),/Renamed/);
   assert.match(await grid.locator('tbody tr:has(input:checked)').innerText(),/2 adet/);
   assert.match(await grid.locator('[data-filter=category]').textContent(),/New category/);
   const search=page.locator('input[placeholder^="Ürün, sipariş"]');
   await search.fill('Renamed');
   assert.match(await page.locator('.og-results').innerText(),/Renamed/);
   await search.fill('Shared');
   const result=page.locator('.og-results a').first();
   assert.equal(await result.getAttribute('href'),'/admin/urunler#stock-TEST-3');
   await result.click();
   await page.waitForFunction(()=>document.querySelector('.fp-search input')?.value==='TEST-3');
   assert.equal(await grid.locator('tbody tr').count(),1);
   await grid.locator('.fp-search input[type=search]').fill('');
   data={...seed(),company:99,version:900};
   await reload();
   assert.match(await grid.innerText(),/Renamed/);
   assert.equal(await grid.locator('[data-col=stock]').last().textContent(),'—Belirsiz');
   data=seed();
   await reload();
   assert.match(await grid.innerText(),/Renamed/);
   data.version=3;
   data.site.catalog=[item(4)];
   data.sharedCatalog.rows=[];
   await reload();
   assert.equal(await grid.locator('tbody tr').count(),1);
   assert.equal(await grid.locator('[data-pick]:checked').count(),0);
   await page.goto(origin+'/admin');
   await page.locator('#catalog-audit').waitFor();
   await page.locator('.shop-filters input[type=search]').fill('Product');
   data.version=4;
   data.site.catalog=[item(4),item(5)];
   await page.evaluate(()=>{
    const old=Date.now();
    Date.now=()=>old+56000;
    document.dispatchEvent(new Event('visibilitychange'));
   });
   await page.waitForFunction(()=>document.querySelector('[data-version]')?.textContent.includes('Taslak 4'));
   assert.equal(await page.locator('.shop-filters input[type=search]').inputValue(),'Product');
   assert.equal(await page.locator('.shop-body > .management-grid strong').first().textContent(),'2');
   assert.equal(await page.locator('.shop-body tbody tr').count(),2);
   data={...seed(),key:fiesta,mainWarehouse:{
    current:true,multi:true,checkedAt:'2026-01-02T00:00:00Z',
    rows:[{name:'Editable',sku:'TEST-1',ref:'1',quantity:7,archived:false,editable:true,unit:'Adet'}]
   }};
   await page.goto(origin+'/admin');
   const warehouse=page.locator('[data-main-warehouse]');
   await warehouse.locator('summary').click();
   await warehouse.locator('button[data-row]').first().click();
   const edit=warehouse.locator('dialog input');
   await edit.fill('Unsaved value');
   data.version=5;
   data.site.catalog=[item(1,'After refresh')];
   data.mainWarehouse.rows[0].quantity=26;
   await page.evaluate(()=>{
    const old=Date.now();
    Date.now=()=>old+56000;
    document.dispatchEvent(new Event('visibilitychange'));
   });
   assert.equal(await edit.inputValue(),'Unsaved value');
   assert.equal(await warehouse.locator('dialog[open]').count(),1);
   await warehouse.locator('dialog button[type=button]').click();
   await warehouse.locator('[data-reload]').click();
   await page.waitForFunction(()=>document.querySelector('[data-version]')?.textContent.includes('Taslak 5'));
   assert.match(await warehouse.locator('tbody').innerText(),/26/);
   assert.match(await page.locator('[aria-label="Taslak ürünler"]').innerText(),/After refresh/);
   const checks=await page.evaluate(async({prefix,data,fiesta})=>{
    const {catalogFeed,catalogView}=await import(prefix+'catalog-feed.js');
    const {inventory,products,displayRows}=await import(prefix+'products.js');
    const query='company=4&site='+data.key+'&panel=1';
    const rejects=fn=>{try{fn();return false;}catch{return true;}};
    const queue=[];
    const session={request:()=>new Promise(resolve=>queue.push(resolve))};
    const seed=structuredClone(data);
    const feed=catalogFeed(session,query,data);
    const first=feed.read().catch(()=>null),same=feed.read().catch(()=>null),next=feed.read(true);
    const count=queue.length;
    queue[1]({...data,version:8});
    await next;
    queue[0]({...data,version:7});
    await Promise.all([first,same]);
    const wrong=rejects(()=>catalogView({...data,key:'b'.repeat(32)},query));
    const dup=rejects(()=>catalogView(data,query+'&site='+data.key));
    const merchant={...data,key:fiesta,mainWarehouse:{current:true,checkedAt:'2026-01-03T00:00:00Z',rows:[{sku:'TEST-1',quantity:16,archived:false}]}};
    const scope='company=4&site='+fiesta+'&panel=1';
    const stock=inventory(merchant,scope);
    const view=catalogView(merchant,scope);
    const rows=displayRows(view);
    return [count,feed.current.project.version,wrong,dup,JSON.stringify(seed)===JSON.stringify(data),
     rows[0].quantity,rows.length,products(merchant,stock).length,inventory(data,query)===null];
   },{prefix,data:seed(),fiesta});
   assert.deepEqual(checks,[2,8,true,true,true,16,2,2,true]);
   assert.deepEqual(errors,[]);
   console.log('Catalog fixture passed: scope, stale responses, source isolation, stock, search, selection, filters, dashboard, warehouse editor.');
  }catch(error){
   console.error(error.stack,errors,(await page.locator('body').innerText()).slice(-500));throw error;
  }
 }finally{await browser.close();}
}
if(require.main===module)run(process.argv[2]).catch(error=>{console.error(error);process.exitCode=1;});
