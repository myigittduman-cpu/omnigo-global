'use strict';
// Isolated fixtures only. No browser profile, network, customer data or external email.
const assert=require('node:assert/strict');
const fs=require('node:fs/promises');
const JSZip=require('jszip');
const {chromium}=require('playwright');
async function run(){
 const zip=await JSZip.loadAsync(await fs.readFile(process.argv[2]),{checkCRC32:true});
 const worker=await zip.file('_worker.js').async('string');
 const admin=JSON.parse(worker.split('adminDocuments=')[1].split(';\n')[0]);
 const panelRoot=worker.match(/appRoot="([^"]+)"/)[1];
 const pageData=JSON.parse(await fs.readFile(process.argv[3],'utf8'));
 const base='https://www.fiestaankastre.com';
 const data={...pageData,company:4,domain:'www.fiestaankastre.com',version:1,publishedVersion:1,updated:new Date().toISOString()};
 const member={name:'Örnek Müşteri',email:'test@example.invalid',status:'active',id:1,revision:1,created:1760000000};
 const browser=await chromium.launch({channel:'msedge',headless:true,args:['--disable-background-networking','--disable-component-update','--disable-sync','--host-resolver-rules=MAP * ~NOTFOUND','--no-first-run']});
 try{
  for(const [width,height] of [[1440,960],[390,844],[844,390],[320,700],[320,568],[568,320],[360,640],[667,375],[1024,768],[1920,1080],[1101,760],[1001,760],[791,768],[375,667],[541,720],[1280,800],[1536,864],[360,671],[1024,740],[1366,768],[412,791],[375,600]]){
   const context=await browser.newContext({viewport:{width,height},serviceWorkers:'block'});
   const page=await context.newPage(), errors=[];
   let entered=false,remembered;
   page.setDefaultTimeout(9500);
   page.on('pageerror',err=>{errors.push(err.message);console.log('JS error',err.message.slice(0,110),err.stack?.split('\n')[1]?.slice(0,100));});
   await page.route('**/*',async route=>{
    try{
     const req=route.request(),url=new URL(req.url()),p=url.pathname,q=url.searchParams;
     if(url.origin!==base)return route.abort();
     const json=body=>route.fulfill({json:body});
     if(p==='/api/website-public')return json(pageData);
     if(p==='/api/shop-account'){
       const {action}=req.postDataJSON();
       if(action==='options')return json({words:[]});
       if(action==='code')return json({sent:true});
       if(action==='login')remembered=req.postDataJSON().remember;
       if(action==='login'||action==='register')entered=true;
       if(action==='logout')entered=false;
       return json({customer:entered?member:null});
     }
     if(p.startsWith('/admin/api/me'))return json({store:'fiesta',company:4,csrf:'1'.repeat(64)});
     if(p==='/admin/api/manage/orders')return json({statuses:{},rows:[],items:[],pages:1,total:0});
     if(p==='/admin/api/manage'){
       if(q.has('buyers'))return json({rows:[]});
       if(q.get('desk')==='shoppers')return json({items:[member],more:false});
       if(q.get('desk')==='shopMetrics')return json({members:{total:1,logins:1,registrations:1},sales:{net:100,gross:100,valid:1},pending:{requests:1,restock:1,reviews:0}});
       if(q.get('desk')==='memberLog')return json({items:[]});
       if(q.has('desk'))return json({version:0,rows:[]});
       // Exercise a full-size editor on desktop. Keep repeated responsive checks light.
       const model=width!==1440&&page.url().endsWith('/admin/urunler')?{...data,site:{...data.site,catalog:data.site.catalog.slice(0,6)}}:data;
       return json(q.has('site')?model:{items:[model]});
     }
     if(p.startsWith('/admin')&&req.isNavigationRequest()&&req.frame()!==page.mainFrame())return route.fulfill({contentType:'text/html; charset=utf-8',body:admin['website-frame.html']});
     if(p.startsWith('/admin')&&!p.startsWith('/admin/ui/'))return route.fulfill({contentType:'text/html; charset=utf-8',body:admin[p==='/admin/siparisler'?'website-orders.html':p==='/admin/urunler'?'website-builder.html':'website-management.html']});
     const name=p==='/'?'index.html':p.slice(1),file=zip.file(name);
     if(!file)return route.abort();
     return route.fulfill({contentType:({js:'text/javascript',css:'text/css',html:'text/html',png:'image/png',woff2:'font/woff2',webp:'image/webp',svg:'image/svg+xml'})[name.split('.').pop()]||'application/octet-stream',body:await file.async('nodebuffer')});
    }catch{await route.abort().catch(()=>{});}
   });
   async function check(label) {
     const delta=await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth);
     assert(delta<=2,label+' overflow '+delta+' at '+width);
     assert.equal(errors.length,0,errors.join('\n'));
     if(process.env.OG_FIXTURE_VISUALS&&[390,1440].includes(width))await page.screenshot({path:label+width+'.png',animations:'disabled'});
   }
   async function drawer(mode){
     const dialog=page.locator('#fa-account[open][data-mode='+mode+']');
     await dialog.waitFor();
     const dims=await dialog.evaluate(el=>{
       const r=el.getBoundingClientRect();
       return [el.scrollHeight-el.clientHeight,el.scrollWidth-el.clientWidth,Math.abs(r.right-document.querySelector('.web-header').getBoundingClientRect().right),Math.abs(r.top),Math.abs(r.height-innerHeight)];
     });
     assert(dims.every(v=>v<=1),mode+' geometry '+dims);
     assert.equal(await dialog.locator('form').getAttribute('autocomplete'),'off');
     assert.equal(await dialog.locator('input:not([type=password]):not([autocomplete=off])').count(),0);
     assert.equal(await dialog.locator('input[type=password]:not([autocomplete=new-password])').count(),0);
   }
   try{
    await page.goto(base+'/');
    await page.locator('.fa-member [data-account=login]').waitFor();
    const geometry=await page.locator('.web-header').evaluate(el=>{
      const tools=[...el.querySelectorAll('.tool')].filter(x=>x.clientWidth);
      return [el.offsetHeight,el.querySelector('.search').clientWidth,
        tools.every(x=>x.scrollWidth<=x.clientWidth+1 && x.getBoundingClientRect().right<=innerWidth && x.clientHeight>=34),
        new Set([...el.querySelectorAll('.nav a')].map(x=>x.offsetTop)).size];
    });
    assert(geometry[0]<=134 && geometry[1]>=130 && geometry[2] && geometry[3]<=1,'Header '+width+' '+geometry);
    await check('header');
    await page.locator('.fa-member [data-account=login]').click();
    await page.locator('dialog [data-account=register]').click();
    await check('store');
    const form=page.locator('#fa-account');
    await drawer('register');
    await form.locator('[name=name]').fill(member.name);
    await form.locator('[name=email]').fill(member.email);
    await form.locator('[data-account=code]').click();
    await form.locator('.fa-member-notice').filter({hasText:'10 dakika'}).waitFor();
    await drawer('register');
    await form.locator('[name=code]').fill('123456');
    await form.locator('[name=password]').fill('test-only-1234');
    await form.locator('[name=accepted]').check();
    await form.locator('[type=submit]').click();
    await page.locator('.fa-member [data-account=profile]').click();
    await form.locator('[data-account=logout]').click();
    await page.locator('.fa-member [data-account=login]').waitFor();
    for(const persist of [true,false]){
      await page.locator('.fa-member [data-account=login]').click();
      await drawer('login');
      assert.equal(await form.locator('[name=email]').inputValue(),'');
      assert.equal(await form.locator('[name=password]').inputValue(),'');
      assert.equal(await form.locator('[name=remember]').isChecked(),false);
      await form.locator('[data-account=reset]').click();await drawer('reset');
      await form.locator('[data-account=login]').click();
      await form.locator('[name=email]').fill(member.email);
      await page.keyboard.press('Escape');
      await page.locator('.fa-member [data-account=login]').click();
      assert.equal(await form.locator('[name=email]').inputValue(),'');
      await form.locator('[name=email]').fill(member.email);
      await form.locator('[name=password]').fill('fixture-only-1234');
      await form.locator('[name=remember]').setChecked(persist);
      await form.locator('[type=submit]').click();
      await page.locator('.fa-member [data-account=profile]').click();
      assert.equal(remembered,persist);await drawer('profile');
      await form.locator('[data-account=logout]').click();
      await page.locator('.fa-member [data-account=login]').waitFor();
      assert.equal(entered,false);
    }
    if(![1440,390,844,1024,1920].includes(width)&&height!==700){console.log(width,height,'PASS storefront');continue;}
    await page.goto(base+'/admin/urunler/katalog-kontrolu');
    await page.locator('#catalog-audit').waitFor();
    await page.locator('[aria-label="Taslak ürünler"] tbody tr').first().waitFor();
    for(const position of [0.5,1]){
      const rects=await page.evaluate(async fraction=>{
        const root=document.scrollingElement;
        window.scrollTo({top:(root.scrollHeight-innerHeight)*fraction,behavior:'instant'});
        await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
        const head=document.querySelector('header.og-head').getBoundingClientRect();
        const side=document.querySelector('.shop-workspace aside').getBoundingClientRect();
        return [scrollY,head.top,head.bottom,side.top,side.bottom,innerHeight];
      },position);
      const [scrolled,top,bottom,sideTop,sideBottom,vh]=rects;
      assert(scrolled>0&&Math.abs(top)<1&&bottom>0,'Header '+JSON.stringify(rects));
      if(width>880)assert(Math.abs(bottom-sideTop)<=1&&Math.abs(sideBottom-vh)<=1,'Side menu '+JSON.stringify(rects));
    }
    if(width<=880){
      await page.getByRole('button',{name:'Panel menüsü'}).click();
      const top=await page.locator('.shop-workspace aside').evaluate(el=>el.getBoundingClientRect().top-document.querySelector('header.og-head').getBoundingClientRect().bottom);
      assert(Math.abs(top)<=1,'Mobile menu gap '+top);
      await page.getByRole('button',{name:'Panel menüsü'}).click();
    }
    await page.locator('.og-utilities [data-pop=bell]').click();
    await page.locator('.og-fly [data-pop=read]').waitFor();
    await page.locator('.og-fly [data-pop=hide]').click();
    await check('pinned');
    const users='/admin/satislar/musteri-ve-bayiler/musteriler';
    await page.goto(base+users);
    await page.locator('.og-customers tbody [data-do=edit]').waitFor();
    await check('customers');
    await page.locator('.og-customers [data-do=new]').click();
    await page.locator('.og-member-edit [data-do=close]').click();
    await page.locator('.og-utilities [data-pop=bell]').click();
    await page.locator('.og-fly [data-pop=read]').waitFor();
    await page.locator('.og-fly [data-pop=hide]').click();
    await page.locator('.og-search input').fill('Örnek Müşteri');
    await page.locator('.og-results a').filter({hasText:'Üye ·'}).waitFor();
    await page.keyboard.press('Escape');
    await page.goto(base+'/admin/interaktif/entegrasyon-ve-otomasyon/omnigo-yonetimi');
    await page.locator('.og-connection article').first().waitFor();
    const sw=page.locator('.og-media-options [role=switch]').first();
    await sw.waitFor();
    await sw.click();
    assert(await sw.isChecked());
    await check('integration');
    await page.locator('.og-media-options button').click();
    await page.locator('.og-media-options [role=status]').filter({hasText:'güncellendi'}).waitFor();
    await page.locator('.og-switch button').last().click();
    await page.locator('.og-activity p').waitFor();
    const links=await page.evaluate(async ({root,site})=>{
      const {siteDirectory}=await import(root+'website-directory.js');
      const {siteLink}=await import(root+'panel-navigation.js');
      return siteDirectory(4,site,false).flatMap(group=>group.sections.flatMap(s=>s.items.map(item=>[item.title,item.href&&siteLink(item.href)])));
    },{root:panelRoot,site:data.key});
    assert(!links.some(l=>!l[1]),JSON.stringify(links.filter(l=>!l[1])));
    for(const path of ['/admin/interaktif/kargo-bolge-ve-dil/dil-kelime-yonetimi','/admin/raporlar/satis']){
      await page.goto(base+path);
      await page.locator(path.endsWith('satis')?'.og-numbers':'[data-lines]').waitFor();
      await check(path.endsWith('satis')?'report':'words');
    }
    for(const path of ['/admin/siparisler','/admin/urunler']){
      await page.goto(base+path);
      await page.locator('[data-palette]').click({timeout:30000});
      await page.locator('.og-quick a').first().waitFor();
      await check(path.endsWith('urunler')?'builder':'quick');
      await page.keyboard.press('Escape');
      await page.keyboard.press('Control+k');
      await page.locator('.og-quick input').fill('Örnek Müşteri');
      await page.locator('.og-quick a[href$="#customer-1"]').waitFor();
    }
    console.log(width,height,'PASS',links.length,'menu actions');
   }catch(e){
    console.error('At',width,page.url(),(await page.locator('body').innerText({timeout:500}).catch(()=>'' )).slice(0,240));throw e;
   }finally{await context.close();}
  }
 }finally{await browser.close();}
}
run().catch(e=>{console.error(e.message.slice(0,750));process.exitCode=1;});
