import {createRequire} from 'node:module';
import {resolve} from 'node:path';
import assert from 'node:assert/strict';
const require=createRequire(import.meta.url);
let chromium;
try{({chromium}=require('playwright'));}
catch(error){
 if(!process.env.USERPROFILE)throw error;
 ({chromium}=require(resolve(process.env.USERPROFILE,'.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright')));
}
const browser=await chromium.launch({headless:true,executablePath:process.env.CHROME_PATH||(process.platform==='win32'?'C:/Program Files/Google/Chrome/Application/chrome.exe':undefined)});
try{
 for(const [width,height] of [[1366,768],[390,844],[844,390]]){
  const page=await browser.newPage({viewport:{width,height}});
  page.setDefaultTimeout(4000);
  const failures=[];
  let products=0,offers=0,prices=0;
  page.on('pageerror',error=>failures.push(error.message));
  await page.route('**/*',async route=>{
   const request=route.request(),url=new URL(request.url()),path=url.pathname;
   if(request.method()!=='GET'||url.hostname!=='stock.invalid')return route.abort();
   if(path==='/')return route.fulfill({contentType:'text/html',body:'<main></main>'});
   if(/^\/(?:[\w-]+\/)*[\w.-]+\.js$/.test(path))return route.fulfill({contentType:'text/javascript',path:resolve('public',path.slice(1))});
   if(/^\/(?:assets\/)?[\w.-]+\.(?:css|webp)$/.test(path))return route.fulfill({path:resolve('public',path.slice(1))});
   if(url.searchParams.get('company')!=='7')return route.abort();
   if(path==='/api/file-center/shopify'){
    const sku=url.searchParams.get('cursor')||'first';
    return route.fulfill({json:{currency:'TRY',items:[{name:'Shopify '+(++products),sku,quantity:products}],next:'second'}});
   }
   if(path==='/api/inventory/marketplace-products')return route.fulfill({json:{
    provider:'Trendyol',filter:'active',ready:true,showPrices:true,pageSize:100,page:0,total:1,
    items:[{name:'Item '+(++offers),sku:'ABC',listingKey:'a'.repeat(64),quantity:2,status:'active',priceCents:1200}]
   }});
   if(path==='/api/smart-prices')return route.fulfill({json:{company:7,provider:'Trendyol',simulationOnly:true,revision:++prices,items:[]}});
   return route.abort();
  });
  await page.goto('https://stock.invalid/');
  await page.evaluate(async()=>{
   const {shopifyProducts,bindShopifyProducts}=await import('/shopify-products.js');
   const {invalidateStockPages}=await import('/workspace-page-cache.js');
   window.change=invalidateStockPages;
   window.workspace={company:7,user:{id:3,role:'admin'},data:{company:{id:7},inventoryLayout:{marketplaceChannels:['Trendyol']}}};
   const host=document.querySelector('main');
   host.innerHTML=shopifyProducts();bindShopifyProducts(host,workspace,()=>host.isConnected);
  });
  await page.click('[data-step="1"]');
  await page.getByText('second',{exact:true}).waitFor();
  await page.fill('main input','draft');
  await page.evaluate(()=>change(8));
  await page.waitForTimeout(150);
  assert.equal(products,2);
  await page.evaluate(()=>change(7));
  await page.getByText('Shopify 3',{exact:true}).waitFor();
  assert.equal(await page.inputValue('main input:focus'),'draft');
  assert.equal(await page.locator('main tbody').innerText().then(text=>text.includes('second')),true);
  await page.evaluate(async()=>{
   document.querySelector('main').remove();
   const {openCompetitorAnalysis}=await import('/competitor-analysis.js');
   openCompetitorAnalysis(workspace,{provider:'Trendyol'});
  });
  await page.locator('[data-open-price]').waitFor();
  await page.click('[data-smart-prices]');
  await page.locator('[data-smart-new]').waitFor();
  await page.evaluate(()=>change(7));
  await page.waitForFunction(()=>document.querySelector('[data-smart-new]')?.textContent.includes('Item 2'));
  await page.selectOption('[data-smart-new]','a'.repeat(64));
  await page.fill('[name=costCents]','12,34');
  await page.evaluate(()=>change(7));
  await page.waitForFunction(()=>document.querySelector('[data-open-price]')?.textContent==='Item 3');
  assert.equal(await page.inputValue('[name=costCents]:focus'),'12,34');
  assert.equal(prices,2);
  assert.equal(products,3);
  assert.deepEqual(failures,[]);
  console.log(width,height,'OK');
  await page.close();
 }
}finally{await browser.close();}
