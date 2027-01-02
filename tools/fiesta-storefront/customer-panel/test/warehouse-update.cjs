'use strict';
const assert=require('node:assert/strict');
const path=require('node:path');
const {check}=require('../panel/warehouse-update.cjs');
const {chromium}=require('playwright');
async function exercise(){
const {result:zip,docs,summary}=await check(false);
const candidateRoot=summary.nextPath;

const key='911adc486e89d8de30d32593c3d41066', origin='https://dashboard.invalid';
const rows=Array.from({length:22},(_,i)=>({ref:String(i+1),sku:'TEST-'+i,name:'Sample '+i,barcode:'8691234567890',quantity:9,depot:'ANA DEPO',depotId:'7',group:'Grup',unit:'Adet',vat:20,purchase:1250,purchaseUnit:'TRL',sale:3450,saleUnit:'TRL',webPriceCents:453012,webOverride:true,editable:true,archived:false,review:false,revision:'x'}));
const response={key,company:4,version:12,publishedVersion:11,site:{brand:'Offline shop',shop:{categories:[{id:1,label:'Sample'}]},catalog:[{key:'a'.repeat(64),sku:'SITE-1',title:'Catalog item',categoryId:1}]},mainWarehouse:{rows,current:true,multi:true,checkedAt:'2027-01-01T01:00:00Z'}};
const dashboard={totals:Object.fromEntries(['today','month','total','pending'].map(k=>[k,{count:1,totalCents:1000}])),recent:[]};
const browser=await chromium.launch({channel:'chrome',headless:true,args:['--disable-background-networking']});
try{
 for(const owner of [true,false])for(const [width,height] of [[1440,900],[390,844],[844,390],[320,568]]){
  const data=structuredClone(response);
  for(const row of data.mainWarehouse.rows){
   row.editable=owner;
   if(!owner){delete row.purchase;delete row.purchaseUnit;}
  }
  data.mainWarehouse.rows[1].quantity=null;
  data.mainWarehouse.rows[1].webPriceCents=null;
  data.mainWarehouse.rows[1].webOverride=false;
  const page=await browser.newPage({viewport:{width,height},isMobile:width<=1024,hasTouch:width<=1024,offline:true,reducedMotion:'reduce',locale:'tr-TR',serviceWorkers:'block'});
  page.setDefaultTimeout(4000);
  const errors=[],requests=[];
  page.on('pageerror',error=>errors.push(error.message));
  page.on('console',msg=>{if(msg.type()==='error'&&/content.security.policy/i.test(msg.text()))errors.push(msg.text());});
  await page.route('**/*',async route=>{
   try{
    const req=route.request(),url=new URL(req.url()),p=url.pathname,q=url.searchParams;
    assert.equal(req.method(),'GET');assert.equal(url.origin,origin);
    if(p==='/admin')return await route.fulfill({body:docs['website-management.html'],contentType:'text/html; charset=utf-8',headers:{'Content-Security-Policy':"default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:"}});
    if(p.startsWith('/admin/ui/')){
      const file=zip.file(p.slice(1));assert(file,p);
      const contentType={'.png':'image/png','.css':'text/css; charset=utf-8','.js':'text/javascript; charset=utf-8'}[path.extname(p)];
      assert(contentType,p);
      const data=await file.async('nodebuffer');
      return await route.fulfill({body:data,contentType});
    }
    requests.push(p+(q.has('site')?'?site':''));
    if(p==='/admin/api/me')return await route.fulfill({json:{company:4,store:'fiesta'}});
    assert.equal(q.get('company'),'4');
    if(p==='/admin/api/manage'&&!q.has('site'))return await route.fulfill({json:{items:[{key,domain:'dashboard.invalid',publishedVersion:11}]}});
    assert.equal(q.get('site'),key);
    if(p==='/admin/api/manage/orders')return await route.fulfill({json:dashboard});
    assert.equal(p,'/admin/api/manage');
    return await route.fulfill({json:data});
   }catch(e){errors.push(e.message);await route.abort();}
  });
  try{
   await page.goto(origin+'/admin');
   const box=page.locator('[data-main-warehouse]');
   await box.locator('summary').click();
   await box.locator('.depot-price').first().waitFor();
   const dimensions=await box.evaluate(node=>{
    const scroll=node.querySelector('.shop-scroll');
    return {width:scroll.clientWidth,scrollWidth:scroll.scrollWidth,pageWidth:document.documentElement.scrollWidth,viewport:innerWidth,columns:[...node.querySelectorAll('thead th')].map(th=>th.innerText),depotRows:(node.querySelector('tbody').innerText.match(/ANA DEPO/g)||[]).length};
   });
   assert.equal(dimensions.width,dimensions.scrollWidth);
   assert.ok(dimensions.pageWidth<=dimensions.viewport);
   assert.equal(dimensions.columns.at(-1),'Fiesta Web');
   assert.equal(dimensions.depotRows,20);
   assert.equal(await box.locator('[data-tools] select').count(),1);
   assert.match(await box.locator('.depot-price').nth(2).innerText(),/4\.530,12.*\n.*Özel/);
   assert.equal(await box.locator('tbody .depot-price :is(input,button,select,a)').count(),0);
   assert.equal(await page.locator('#catalog-audit').count(),1);
   await box.locator('[data-next]').click();
   assert.equal(await box.locator('.depot-price').count(),6);
   await box.locator('[data-prev]').click();
   if(owner){
    await box.locator('[data-row="0"]').click();
   assert.equal(await box.locator('dialog[open] option').count(),11);
   assert.equal(await box.locator('dialog[open] option[value="webPriceCents"]').count(),0);
   await page.keyboard.press('Escape');
   }else{
    assert.equal(await box.locator('button[data-row]').count(),0);
    assert.equal(await box.locator('.depot-price').first().innerText(),'—');
   }
   assert.equal(await box.locator('.depot-price').nth(5).innerText(),'—');
   assert.match(await box.locator('.depot-price').nth(1).innerText(),/3\.450,00/);
   const input=box.locator('[data-tools] input');
   await input.fill('TEST-20');
   assert.equal(await box.locator('.depot-price').count(),3);
   await input.fill('');
   data.mainWarehouse.rows[0].webPriceCents=79132;
   await box.locator('[data-reload]').click();
   await box.locator('td.depot-price').filter({hasText:'791,32'}).first().waitFor();
   data.company=900;
   await box.locator('[data-reload]').click();
   await box.waitFor({state:'detached'});
   assert.equal(await page.locator('[data-main-warehouse]').count(),0);
   assert.ok(requests.filter(s=>s==='/admin/api/manage?site').length>=4);
   assert.deepEqual(errors,[]);
   console.log(owner?'manager':'member',width+'x'+height,'table',dimensions.width,'scroll',dimensions.scrollWidth,'read-only web price; no writes');
  }catch(e){console.log({errors,requests});throw e;}
  finally{await page.close();}
 }
}finally{await browser.close();}

}
exercise().catch(error=>{console.error(error.name,error.message.slice(0,220));process.exitCode=1;});
