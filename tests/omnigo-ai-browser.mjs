import {createRequire} from 'node:module';
import {resolve,sep} from 'node:path';
import {readFile} from 'node:fs/promises';
import assert from 'node:assert/strict';
const require=createRequire(import.meta.url);
let chromium;
try{({chromium}=require('playwright'));}
catch(error){
 if(!process.env.USERPROFILE)throw error;
 ({chromium}=require(resolve(process.env.USERPROFILE,'.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright')));
}
const root=resolve('public');
const browser=await chromium.launch({headless:true,executablePath:process.env.CHROME_PATH||(process.platform==='win32'?'C:/Program Files/Google/Chrome/Application/chrome.exe':undefined)});
const failures=[];
const tested=[];
function bootstrap(role,store){
 return '(async()=>{await portalStylesReady; const {company,user}=await import("/demo/data.js");state.user={...user,role:"'+role+'",companyId:company.id};company.name='+JSON.stringify(store)+';state.companies=[company];state.portalRole=state.user.role;selectWorkspace(state,company.id);state.view="overview"; await load(true);window.__state=state;document.querySelector("#omnigoWelcome")?.remove();})().catch(error=>console.error(error.stack));';
}
function api(scope){
 return 'const scope='+JSON.stringify(scope)+';\n'+String.raw`
export * from './demo/api.js';
import {api as demo} from './demo/api.js';
window.__reads=[];
export async function api(url,method='GET',...rest){
 const {pathname,searchParams}=new URL(url,'https://tabs.invalid/');
 if(pathname==='/omnigo-ai'){
  window.__reads.push([method,rest[0]]);
  if(rest[0].question==='draft')await new Promise(resolve=>{window.__answer=resolve;});
  return {answer:'<img src=x>'+rest[0].question+' abc'.repeat(600),model:'test',bars:[{label:'Trendyol',cents:4520000},{label:'<img src=x>',cents:3100000}],suggestions:['Sales','Bu ay kaç sipariş aldık?']};
 }
 try{
  const result=await demo(url.replace(/^\/admin\//,'/'),method,...rest);
  if(pathname.endsWith('/dashboard')){
   result.publicDemo=false;
  }
  return result;
 }catch(e){if(pathname.endsWith('/dashboard'))throw e;return {items:[],total:0,rows:[],summary:{},counts:{}};}
}`;
}
const types={js:'text/javascript',css:'text/css',html:'text/html',svg:'image/svg+xml',woff2:'font/woff2',png:'image/png',webp:'image/webp',json:'application/json'};
async function run(scope,width,height,store){
 const role=scope==='admin'?'admin':'client';
 const page=await browser.newPage({viewport:{width,height},serviceWorkers:'block',hasTouch:width<900,isMobile:width<900});
 const tag=store+'-'+scope+'-'+width;
 const errors=[];
 page.setDefaultTimeout(4000);page.setDefaultNavigationTimeout(16000);
 page.on('pageerror',error=>errors.push(error.message));
 page.on('console',m=>{if(m.type()==='error'&&!m.text().startsWith('Failed to load resource'))errors.push(m.text().slice(0,200))});
 await page.route('**/*',async route=>{
  const url=new URL(route.request().url());
  if(url.host!=='tabs.invalid')return route.abort();
  const name=url.pathname.slice(1)||(role==='admin'?'admin-index.html':'index.html');
  const file=resolve(root,name);
  if(!file.startsWith(root+sep)||!Object.hasOwn(types,name.split('.').pop()))return route.abort();
  try{
   let body=name==='api.js'?api(scope):await readFile(file);
   if(name==='app.js')body=body.toString().replace(/\nresetPasswordFromLink\(\);/,()=>bootstrap(role,store));
   await route.fulfill({body,contentType:types[name.split('.').pop()]+'; charset=utf-8'});
  }catch{if(name.endsWith('.js'))errors.push('Module missing '+name);await route.fulfill({status:404,body:''});}
 });
 try{
  await page.goto('https://tabs.invalid/');
  await page.waitForFunction(()=>window.__state?.data);
  await page.evaluate(()=>{document.querySelector('#app').inert=false;document.documentElement.classList.remove('omnigo-welcome-open');});
  const open=page.locator('[data-omnigo-ai]');
  const tabs=page.locator('[data-tab-select]');
  const count=await tabs.count();
  await open.click();
  const dialog=page.locator('aside.omnigo-ai');
  const close=dialog.locator('[data-ai-close]');
  await dialog.locator('article').waitFor();
  await dialog.getByText('Sales',{exact:true}).waitFor();
  assert.equal(await dialog.locator('article img').count(),0);
  const input=dialog.locator('input');
  assert.equal(await dialog.locator('header strong').textContent(),store);
  assert.equal(await dialog.locator('.ai-bar').count(),2);
  const box=await dialog.boundingBox();
  assert.ok(box.y>=0&&box.height<height*.91&&box.width<=width);
  if(width>1200)assert.ok(box.width>=500&&box.height>=600);
  await input.fill('draft');
  await dialog.locator('[data-ai-minimize]').click();
  await page.locator('button.ai-restore').click();
  assert.equal(await input.inputValue(),'draft');
  const dims=await page.evaluate(()=>Array.from(document.querySelectorAll('.topbar,.ai-panel,.ai-log,.ai-options,.ai-panel header,.ai-panel form,aside.omnigo-ai,.omnigo-ai input')).map(x=>[x.className,x.clientWidth,x.scrollWidth,x.getBoundingClientRect().top,x.getBoundingClientRect().bottom]));
  for(const [name,width,scroll,,bottom] of dims){
   assert.ok(name==='ai-options'||scroll<=width+1,name+' overflow');
   assert.ok(bottom<=height+1,name+' extends beyond viewport');
  }
  await close.click();
  assert.equal(await dialog.isVisible(),false);
  await open.click();
  assert.equal(await input.inputValue(),'draft');
  await input.press('Enter');
  await dialog.locator('article').nth(1).waitFor();
  const thinking=dialog.locator('.ai-thinking');
  await thinking.waitFor();
  assert.ok(await thinking.evaluate(el=>el.getAnimations({subtree:true}).length>0));
  await page.emulateMedia({reducedMotion:'reduce'});
  assert.ok(await thinking.evaluate(el=>el.getAnimations({subtree:true}).every(a=>a.effect.getTiming().duration<=1)));
  await page.emulateMedia({reducedMotion:'no-preference'});
  await input.fill('new draft');
  await close.click();
  await page.evaluate(()=>window.__answer());
  await open.click();
  assert.equal(await input.inputValue(),'new draft');
  assert.equal(await tabs.count(),count);
  assert.ok((await dialog.locator('article .ai-text').nth(1).textContent()).includes('draft'));
  await page.evaluate(()=>{
   const chat=document.createElement('div');
   chat.className='portal-chat';chat.dataset.open='true';
   chat.innerHTML='<button data-chat-close>Close</button>';
   chat.firstChild.onclick=()=>chat.dataset.open='false';
   document.body.append(chat);
   chat.dataset.open='true';
  });
  await dialog.waitFor({state:'hidden'});
  await open.click();
  assert.equal(await page.locator('.portal-chat[data-open=true]').count(),0);
  assert.equal(await input.inputValue(),'new draft');
  await close.click();
  await page.locator('[data-home-item="overview"]').click();
  await page.locator('[data-tab-select="overview"]').waitFor();
  await open.click();
  assert.equal(await input.inputValue(),'new draft');
  await page.locator('[data-tab-select="home"]').click();
  assert.equal(await input.inputValue(),'new draft');
  await page.evaluate(()=>document.querySelector('#app').dispatchEvent(new Event('omnigo-workspace-reset')));
  assert.equal(await dialog.count(),0);
  assert.deepEqual(await page.evaluate(()=>window.__reads),[['POST',{company:900001,question:'Günlük özet'}],['POST',{company:900001,question:'draft',previousQuestion:'Günlük özet'}]]);
  assert.deepEqual(errors,[]);
  tested.push(tag);
 }catch(error){
  failures.push([tag,error.message.slice(0,420),errors]);
 }finally{await page.close();}
}
try{
 for(const store of (process.argv.includes('--one')?['FIESTA ANKASTRE']:['FIESTA ANKASTRE','TERZİOĞLU SHOP','VİZYONA']))for(const [width,height] of [[1536,864],[390,844],[844,390],[320,620]]){
  await Promise.all((process.argv.includes('--one')?['admin']:['admin','client']).map(scope=>run(scope,width,height,store)));
  if(process.argv.includes('--one'))break;
 }
}finally{await browser.close();}
console.log(JSON.stringify({tested,failures}));
if(failures.length)process.exitCode=1;
