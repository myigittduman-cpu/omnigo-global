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
 return '(async()=>{await portalStylesReady; const {company,user}=await import("/demo/data.js");state.user={...user,role:"'+role+'",companyId:company.id};if(state.user.role==="admin"){state.user.companyId=null;state.user.company_id=null;}company.name='+JSON.stringify(store)+';state.companies=[company];state.portalRole=state.user.role;selectWorkspace(state,company.id);state.view="overview"; await load(true);window.__state=state;document.querySelector("#omnigoWelcome")?.remove();})().catch(error=>console.error(error.stack));';
}
function api(scope){
 return 'const scope='+JSON.stringify(scope)+';\n'+String.raw`
export * from './demo/api.js';
import {api as demo} from './demo/api.js';
window.__reads=[];
export async function api(url,method='GET',...rest){
 const {pathname,searchParams}=new URL(url,'https://tabs.invalid/');
 if(pathname.startsWith('/chat/'))return {threads:[],contacts:[],unread:0};
 if(pathname==='/omnigo-ai'){
  window.__reads.push([method,rest[0]]);
  if(rest[0].question==='draft')await new Promise(resolve=>{window.__answer=resolve;});
  if(rest[0].question==='draft')return {intent:'payouts',status:'ok',answer:'draft\nBeklenen ödeme tarihleri\nHepsiburada, 28/12/2026 · 125,00 TL\nKoçtaş, 28/12/2026 · 123,45 TL\nGün toplamı, 28/12/2026 · 248,45 TL'};
  return {status:'ok',intent:'sales',answer:'24/12/2026 · 7 sipariş, Toplam Ciro 195.344,96 TL. 23/12/2026 · 0 sipariş, Toplam Ciro 0,00 TL.\nSeçilen dönemde pazaryeri performansı\nHepsiburada · 7 sipariş, Toplam Ciro 195.344,96 TL\n<img src=x>'+rest[0].question+' abc'.repeat(600),model:'test',bars:[{label:'Trendyol',cents:4520000},{label:'<img src=x>',cents:3100000}],suggestions:['Bugün öncelikle hangi sorunlarla ilgilenmeliyim?','Bugün hangi pazaryerinde ne kadar satış yaptık?','Mağazaları karşılaştır','Hangi ürünlerin stoğu tükenmek üzere?','Bu hafta ne kadar hakediş bekliyoruz?','Rakip fiyatlarına göre hangi ürünleri incelemeliyim?','Kârlılığımız nasıl?','Hangi bağlantılarda aktarım sorunu var?','Olağandışı bir durum var mı?','Fiyat önerisi','Fiyat sapmaları']};
 }
 try{
  const result=await demo(url.replace(/^\/admin\//,'/'),method,...rest);
  if(pathname.endsWith('/dashboard')){
   result.publicDemo=false;
   result.inventoryLayout={...result.inventoryLayout,marketplaceChannels:['Trendyol','Hepsiburada']};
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
  const clock=await page.locator('.home-account .workspace-clock').boundingBox();
  const ai=await open.boundingBox();
  const storeBox=await page.locator('.home-account .workspace-company').boundingBox();
  assert.ok(storeBox.height===clock.height&&Math.abs(storeBox.width-clock.width)<1);
  await page.waitForFunction(()=>/^\d{2}\/\d{2}\/\d{4}$/.test(document.querySelector('.home-account [data-workspace-date]')?.textContent));
  assert.ok(await page.locator('.home-account .workspace-company strong').evaluate(el=>el.clientWidth>=el.scrollWidth),tag+' store clipped');
  assert.ok(ai.x>=clock.x+clock.width&&ai.y===clock.y&&Math.abs(ai.width-clock.width)<1&&ai.height===clock.height&&ai.width>65,JSON.stringify({clock,ai}));
  if(width===320)await page.emulateMedia({reducedMotion:'reduce'});
  await open.click();
  const dialog=page.locator('aside.omnigo-ai');
  const close=dialog.locator('[data-ai-close]');
  if(role==='admin'){
   await dialog.locator('[data-ai-company="900001"]').waitFor();
   assert.equal(await dialog.locator('.ai-company-back').count(),0);
   assert.deepEqual(await page.evaluate(()=>window.__reads),[]);
   await dialog.locator('[data-ai-company="900001"]').click();
  }else assert.equal(await dialog.locator('.ai-switch').count(),0);
  await dialog.locator('article').waitFor();
  await dialog.getByText('Öncelikler',{exact:true}).waitFor();
  const timings=await dialog.locator('.ai-text').evaluate(el=>el.getAnimations({subtree:true}).map(a=>a.effect.getComputedTiming().endTime));
  if(width===320){
   assert.equal(timings.length,0);
   await page.emulateMedia({reducedMotion:'no-preference'});
  }else assert.ok(timings.length>0&&Math.max(...timings)<1800);
  assert.equal(await dialog.locator('.ai-metric').count(),3);
  assert.equal(await dialog.locator('.ai-text h3').count(),2);
  const seen=new Set();
  for(let i=0;i<(width<=480?3:width<=650?2:1);i++){
   const buttons=await dialog.locator('.ai-question-grid button').evaluateAll(items=>items.map(b=>[b.title,b.offsetTop,b.clientWidth>=b.scrollWidth]));
   assert.equal(new Set(buttons.map(b=>b[1])).size,2);
   for(const [title,,fits] of buttons){assert.ok(fits,title);seen.add(title);}
   if(width<=650)await dialog.locator('.ai-next').click();
  }
  assert.equal(seen.size,12);
  assert.equal(await dialog.locator('article img').count(),0);
  const input=dialog.locator('input');
  if(role==='admin'){
   const reads=await page.evaluate(()=>window.__reads);
   const chat=await dialog.locator('.ai-log').textContent();
   await input.fill('Taslak');
   await dialog.locator('.ai-switch').click();
   await dialog.locator('.ai-company-back').click();
   assert.equal(await input.inputValue(),'Taslak');
   assert.equal(await dialog.locator('.ai-log').textContent(),chat);
   assert.deepEqual(await page.evaluate(()=>window.__reads),reads);
   await input.fill('');
  }
  assert.equal(await dialog.locator('header strong').textContent(),store);
  assert.equal(await dialog.locator('.ai-bar').count(),2);
  const box=await dialog.boundingBox();
  assert.ok(box.y>=0&&box.height<height*.91&&box.width<=width);
  if(width>1200)assert.ok(box.width===662&&box.height>=750);
  if(height>=1050)assert.equal(box.height,887);
  assert.ok(await dialog.locator('.ai-log').evaluate(el=>el.clientHeight>60));
  await input.fill('draft');
  await page.evaluate(()=>document.body.click());
  await dialog.waitFor({state:'hidden'});
  await page.locator('button.ai-restore').click();
  await dialog.waitFor({state:'visible'});
  assert.equal(await dialog.locator('.ai-text').first().evaluate(el=>el.getAnimations({subtree:true}).length),0);
  assert.equal(await input.inputValue(),'draft');
  await dialog.locator('[data-ai-minimize]').click();
  await page.locator('button.ai-restore').click();
  await dialog.waitFor({state:'visible'});
  assert.equal(await input.inputValue(),'draft');
  const dims=await page.evaluate(()=>Array.from(document.querySelectorAll('.topbar,.ai-panel,.ai-log,.ai-options,.ai-panel header,.ai-panel form,aside.omnigo-ai,.omnigo-ai input')).map(x=>[x.className,x.clientWidth,x.scrollWidth,x.getBoundingClientRect().top,x.getBoundingClientRect().bottom]));
  for(const [name,width,scroll,,bottom] of dims){
   assert.ok(scroll<=width+1,name+' overflow');
   assert.ok(bottom<=height+1,name+' extends beyond viewport');
  }
  await close.click();
  await dialog.waitFor({state:'hidden'});
  assert.equal(await page.locator('button.ai-restore').isVisible(),false);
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
  assert.equal(await dialog.locator('.ai-payout > span').first().textContent(),'Hepsiburada, 28/12/2026');
  assert.equal(await dialog.locator('.ai-day-total b').textContent(),'248,45 TL');
  assert.ok(await dialog.locator('.ai-payout').evaluateAll(rows=>rows.every(r=>r.scrollWidth<=r.clientWidth)));
  await page.evaluate(()=>{if(!document.querySelector('[data-chat-toggle]'))window.dispatchEvent(new Event('omnigo-session-ready'));});
  await page.locator('[data-chat-toggle]').evaluate(button=>button.click());
  await dialog.waitFor({state:'hidden'});
  const chatClose=page.locator('.portal-chat[data-open=true] [data-chat-close]');
  await chatClose.waitFor();
  assert.ok(await chatClose.evaluate(el=>{
   const box=el.getBoundingClientRect();
   return el.contains(document.elementFromPoint(box.x+box.width/2,box.y+box.height/2));
  }),'Chat close covered');
  await chatClose.click();
  await page.locator('button.ai-restore').click();
  await dialog.waitFor({state:'visible'});
  assert.equal(await page.locator('.portal-chat[data-open=true]').count(),0);
  assert.equal(await input.inputValue(),'new draft');
  await close.click();
  await page.locator('[data-home-item="overview"]').click();
  await page.locator('[data-tab-select="overview"]').waitFor();
  const layout=await page.locator('.workspace-tablist').evaluate(list=>{
   const measure=()=>{
    const rects=Array.from(list.children,item=>item.getBoundingClientRect());
    const widths=rects.map(rect=>rect.width);
    return {width:widths[0],aligned:Math.max(...widths)-Math.min(...widths)<1&&rects.every(r=>r.top===rects[0].top&&r.width>0)&&list.scrollWidth<=list.clientWidth+1&&list.parentElement.scrollWidth<=list.parentElement.clientWidth+1};
   };
   const initial=measure(),count=list.childElementCount;
   while(list.childElementCount<18){
    const copy=list.lastElementChild.cloneNode(true);
    copy.firstElementChild.textContent='Rakip Fiyat Analizi ve Raporlar';
    list.append(copy);
   }
   list.style.setProperty('--tab-count','18');
   const packed=measure();
   while(list.childElementCount>count)list.lastElementChild.remove();
   list.style.setProperty('--tab-count',String(count));
   return [initial,packed,measure()];
  });
  assert.ok(layout.every(v=>v.aligned)&&Math.abs(layout[0].width-148)<1&&layout[1].width<layout[0].width&&layout[2].width===layout[0].width,JSON.stringify(layout));
  await open.click();
  assert.equal(await input.inputValue(),'new draft');
  await page.locator('[data-tab-select="home"]').click();
  assert.equal(await input.inputValue(),'new draft');
  await close.click();
  if(role==='admin'&&width===1920){
   const launch=page.locator('button[data-competitor-analysis]');
   await launch.click();
   const query=page.locator('.competitor-analysis input[name=query]');
   await query.fill('keep');
   const active=await tabs.count();
   await page.locator('[data-tab-select="home"]').click();
   await launch.click();
   assert.equal(await query.inputValue(),'keep');
   assert.equal(await tabs.count(),active);
   await page.locator('[data-tab-select="home"]').click();
  }
  assert.deepEqual(await page.evaluate(()=>window.__reads),[['POST',{company:900001,question:'Günlük özet'}],['POST',{company:900001,question:'draft',previousQuestion:'Günlük özet'}]]);
  if(role==='admin'&&store==='VİZYONA'){
   await page.evaluate(()=>window.__state.companies.push({id:900002,name:'FIESTA ANKASTRE'}));
   await open.click();
   await input.fill('Peki Fiesta Ankastre için hakedişlerimi sırala');
   await input.press('Enter');
   await dialog.locator('article .ai-text').nth(2).waitFor();
   assert.equal(await dialog.locator('header strong').textContent(),'FIESTA ANKASTRE');
   assert.deepEqual(await page.evaluate(()=>window.__reads.at(-1)[1]),{company:900002,question:'hakedişlerimi sırala'});
   await input.fill('Peki yarın?');
   await input.press('Enter');
   await dialog.locator('article .ai-text').nth(3).waitFor();
   assert.equal(await page.evaluate(()=>window.__state.company),900001);
   assert.equal(await page.evaluate(()=>window.__reads.at(-1)[1].company),900002);
  }
  await page.evaluate(()=>document.querySelector('#app').dispatchEvent(new Event('omnigo-workspace-reset')));
  assert.equal(await dialog.count(),0);
  if(store==='FIESTA ANKASTRE'){
   await open.click();
   assert.equal(await dialog.locator('.ai-text').count(),2);
   assert.equal(await input.inputValue(),'new draft');
   await close.click();
   await dialog.waitFor({state:'hidden'});
  }
  if(store==='FIESTA ANKASTRE'){
   await page.evaluate(()=>{window.__state.user.preferences={version:1,preferences:{}};});
   await page.locator('[data-open-settings]').first().click();
   await page.locator('[data-settings-section="assistant"]').click();
   const cards=page.locator('.assistant-settings-card');
   await cards.first().waitFor();
   assert.equal(await cards.count(),4);
   assert.ok(await cards.evaluateAll(items=>items.every(card=>card.clientWidth+1>=card.scrollWidth&&card.getBoundingClientRect().right<=innerWidth+1)));
   const toggle=page.locator('[data-reply-enabled]');
   const initial=await toggle.isChecked();
   await toggle.click();
   assert.equal(await toggle.isChecked(),!initial);
   await toggle.click();
  }
  assert.deepEqual(errors,[]);
  tested.push(tag);
 }catch(error){
  failures.push([tag,error.message.slice(0,420),errors]);
 }finally{await page.close();}
}
try{
 for(const store of (process.argv.includes('--one')?['FIESTA ANKASTRE']:['FIESTA ANKASTRE','TERZİOĞLU SHOP','VİZYONA']))for(const [width,height] of [[1920,1080],[1536,864],[390,844],[844,390],[320,620]]){
  await Promise.all((process.argv.includes('--one')?['admin']:['admin','client']).map(scope=>run(scope,width,height,store)));
  if(process.argv.includes('--one'))break;
 }
}finally{await browser.close();}
console.log(JSON.stringify({tested,failures}));
if(failures.length)process.exitCode=1;
