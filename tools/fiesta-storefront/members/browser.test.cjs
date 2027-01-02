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
 const defs=process.argv[4]?JSON.parse((await fs.readFile(process.argv[4],'utf8')).split("<<<'JSON'")[1].split('\nJSON,')[0]):null;
 const {sample}=require('./services.test.cjs');
 const data={...pageData,company:4,domain:'www.fiestaankastre.com',version:1,publishedVersion:1,updated:new Date().toISOString()};
 data.mainWarehouse={current:true,multi:true,checkedAt:new Date().toISOString(),rows:data.site.catalog.map(({sku},i)=>({sku,quantity:i%16,archived:false,depot:'ANA DEPO'}))};
 const member={name:'Örnek Müşteri',email:'test@example.invalid',status:'active',id:1,revision:1,created:1760000000};
 const browser=await chromium.launch({channel:'msedge',headless:true,args:['--disable-background-networking','--disable-component-update','--disable-sync','--host-resolver-rules=MAP * ~NOTFOUND','--no-first-run']});
 try{
  for(const [width,height] of [[1440,960],[390,844],[844,390],[320,700],[320,568],[568,320],[360,640],[667,375],[1024,768],[1920,1080],[1101,760],[1001,760],[791,768],[375,667],[541,720],[1280,800],[1536,864],[360,671],[1024,740],[1366,768],[412,791],[375,600]]){
   if(process.env.OG_FORMS_ONLY&&![390,1440].includes(width))continue;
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
     if(p==='/api/website-public/orders'&&q.has('quote')){
       const amount=req.postDataJSON().city==='Kayseri'?7000:8000;
       return json({unitPrices:{example:amount},subtotalCents:amount,totalCents:amount,shippingCents:0,discountCents:0,stockReady:true,regionalCity:amount===7000?'Kayseri':null});
     }
     if(p==='/api/shop-account'){
       const {action}=req.postDataJSON();
       if(action==='options')return json({words:[{label:'register',value:'Üye ol'},{label:'verify',value:'Güvenlik kodu'}]});
       if(action==='code')return json({sent:true});
       if(action==='login')remembered=req.postDataJSON().remember;
       if(action==='login'||action==='register')entered=true;
       if(action==='logout')entered=false;
       return json({customer:entered?member:null});
     }
     if(p.startsWith('/admin/api/me'))return json({store:'fiesta',company:4,csrf:'1'.repeat(64)});
     if(p==='/admin/api/manage/orders')return json({statuses:{},rows:[],items:[{reference:'OG-0001',created:'2027-01-01T09:10:00Z',key:'a'.repeat(24),status:'paid',method:'transfer',stage:'new',totalCents:145050}],pages:1,total:1});
     if(p==='/admin/api/manage'){
       if(q.has('buyers'))return json({rows:[]});
       if(q.get('desk')==='shoppers')return json({items:[member],more:false});
       if(q.get('desk')==='shopMetrics')return json({members:{total:1,logins:1,registrations:1},sales:{net:100,gross:100,valid:1},pending:{requests:1,restock:1,reviews:0}});
       if(q.get('desk')==='memberLog')return json({items:[]});
       const tool=q.get('desk')??'';
       if(tool.startsWith('service')&&defs){
         const spec=defs[tool.slice(7)];
         if(req.method()==='PATCH')return json(req.postDataJSON().validateOnly?{validation:'Fixture'}:{});
         return json({spec,draft:{revision:1,values:sample(spec).map(v=>v==='sample'?data.site.catalog[0].key:v)}});
       }
       if(tool==='history')return json({head:['İşlem','Durum'],rows:[['Taslak','Tamamlandı'],['Giriş','Başarılı']]});
       if(tool==='cache')return json({spec:[1,{minutes:'minutes'}],library:[]});
       if(tool==='mediaEpoch')return json({version:req.method()==='PATCH'?1:0});
       if(q.has('desk'))return json({version:0,rows:[]});
       // Exercise a full-size editor on desktop. Keep repeated responsive checks light.
       const model=width!==1440&&page.url().endsWith('/admin/urunler/duzenle')?{...data,site:{...data.site,catalog:data.site.catalog.slice(0,6)}}:data;
       return json(q.has('site')?model:{items:[model]});
     }
     if(p.startsWith('/admin')&&req.isNavigationRequest()&&req.frame()!==page.mainFrame())return route.fulfill({contentType:'text/html; charset=utf-8',body:admin['website-frame.html']});
     if(p.startsWith('/admin')&&!p.startsWith('/admin/ui/'))return route.fulfill({contentType:'text/html; charset=utf-8',body:admin[p.startsWith('/admin/siparisler')?'website-orders.html':p==='/admin/iadeler'?'website-returns.html':p==='/admin/urunler/duzenle'?'website-builder.html':'website-management.html']});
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
    await form.locator('h2').filter({hasText:'Üye ol'}).waitFor();
    await form.locator('label').filter({hasText:'Güvenlik kodu'}).waitFor();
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
    if(width===1440||width===390){
      await page.evaluate(async root=>{
        const {checkoutView,orderController}=await import(root+'fiesta-checkout.js');
        const items=new Map([['example',{key:'example',priceCents:8000,title:'Demo'}]]);
        const cart=new Map([['example',1]]),store={items,data:{version:1},s:{checkout:{terms:'Test'}}};
        document.getElementById('app').innerHTML=checkoutView(store,cart,()=>'');
        orderController({preview:false,cart,credential:()=>'',save:()=>{}}).connect(document.querySelector('[data-web-order-form]'),store);
      },panelRoot);
      await page.locator('[data-total="8000"]').waitFor();
      const city=page.locator('[name=city]');
      assert.equal(await city.locator('option').count(),82);
      await city.selectOption({label:'Kayseri'});
      await page.locator('[data-total="7000"] .fa-region').waitFor();
      assert.match(await page.locator('[data-quoted-line]').innerText(),/70/);
      assert.equal(await page.locator('[data-quoted-line]').innerText(),await page.locator('[data-subtotal]').innerText());
      await city.selectOption({label:'Sivas'});
      await page.locator('[data-total="8000"]').waitFor();
      await check('price');
    }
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
    const frame=()=>page.evaluate(()=>{
      const style=(selector,...fields)=>{
        const el=document.querySelector(selector);
        if(!el)throw Error('Missing panel element '+selector);
        const css=getComputedStyle(el);
        return fields.map(key=>css[key]);
      };
      const font=['fontFamily','fontSize','lineHeight','fontWeight'];
      return {
        header:style('.og-head','backgroundColor','height','position'),
        search:style('.og-search input',...font),
        tools:style('.og-utilities button',...font),
        rail:style('.og-pins','height','backgroundColor'),
        sidebar:style('.shop-workspace > aside','width','top','backgroundImage'),
        menu:style('aside summary',...font),
        item:style('aside .og-row a',...font),
        main:style('.shop-body','padding','fontFamily','backgroundColor')
      };
    });
    const expectedFrame=await frame();
    assert.match(expectedFrame.sidebar[2],/rgb\(11, 28, 51\)/);
    assert.equal(expectedFrame.header[2],'sticky');
    assert.equal(await page.locator('aside [aria-current=page]').count(),1);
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
    assert.equal(new Set(links.map(l=>l[1])).size,170);
    if(width===1440||width===390){
      const visit=async title=>page.goto(base+links.find(l=>l[0]===title)[1]);
      const sections=await page.evaluate(async ({root,site})=>{
        const {siteDirectory}=await import(root+'website-directory.js');
        const {siteLink}=await import(root+'panel-navigation.js');
        const {sectionCards}=await import(root+'sections.js');
        const list=limited=>siteDirectory(4,site,limited).flatMap(g=>g.sections.filter(s=>!s.key.startsWith('1-')));
        for(const x of list(true)){
          const box=document.createElement('section');
          box.innerHTML=sectionCards(x,()=>'');
          const permit=new Set(x.items.filter(i=>i.href).map(i=>siteLink(i.href)));
          if([...box.querySelectorAll('a')].some(a=>!permit.has(a.getAttribute('href'))))throw Error('Restricted route');
        }
        return list(false).map(s=>[siteLink(s.url),s.items.map(i=>siteLink(i.href)).sort()]);
      },{root:panelRoot,site:data.key});
      assert.equal(sections.length,20);
      assert.equal(sections.flatMap(row=>row[1]).length,143);
      for(const [i,[url,targets]] of sections.entries()){
        await page.goto(base+url);
        await page.locator('.fa-actions a').first().waitFor();
        const actual=await page.locator('.fa-actions a').evaluateAll(nodes=>nodes.map(n=>n.getAttribute('href')).sort());
        assert.deepEqual(actual,targets,url);
        assert.equal(await page.locator('.fa-actions a small').count(),targets.length);
        assert.equal(await page.locator('aside [aria-current=page]').count(),1);
        assert.equal(await page.getByText('Diğer işlemler',{exact:true}).count(),0,url);
        if(i===0){
          await page.locator('.fa-actions button[data-pin]').first().click();
          await page.locator('.og-pins a').first().waitFor();
          await page.reload();
          await page.locator('.fa-actions button[aria-pressed=true]').click();
          await page.locator('.og-pins a').waitFor({state:'detached'});
        }
        await check('group'+i);
      }
      for(const title of ['Siparişler (Modern)','Siparişler (Klasik)','İadeler']){
        await visit(title);
        await page.locator('.sale-heading').waitFor();
        if(title.includes('Modern')){
          await page.locator('[data-sale-state=paid]').click();
          if(width===1440){
            await page.locator('[data-sale-view=list]').click();
            await page.locator('[data-sale-view=cards]').click();
          }
        }
        await page.locator('.corporate-table [data-order]').waitFor();
        await page.locator('.corporate-table thead input').check();
        assert(await page.locator('[data-picked-export]').isEnabled());
        await page.locator('[data-columns]').click();
        await check('sale'+title.slice(-3));
      }
      await visit('Geçmiş Yönetici İşlemleri');
      await page.locator('.og-report input[type=search]').fill('Giriş');
      assert.equal(await page.locator('.or-body tbody tr').count(),1);
      await check('history');
      await visit('Tema Yönetimi');
      await page.locator('.og-theme-choice input[value=graphite]').check();
      await page.getByRole('button',{name:'Mağazaya uygula'}).click();
      await page.locator('.desk [role=status]').filter({hasText:'Antrasit'}).waitFor();
      await check('theme');
      await visit('Bölgesel Fiyat Yönetimi');
      await page.locator('[data-lines] input[name=enabled]').check();
      await check('regional');
      await visit('Önbellek Yönetimi');
      await page.getByRole('button',{name:'Görselleri yenile'}).click();
      await page.locator('.desk [role=status]').filter({hasText:'güncellendi'}).waitFor();
      await check('media');
      if(defs){
        for(const spec of Object.values(defs)){
          await visit(spec[0]);
          await page.getByRole('button',{name:'Ayarları test et'}).click();
          await page.locator('.og-diagnostic').filter({hasText:'Fixture'}).waitFor();
          await check('provider-'+spec[0].slice(0,4));
        }
      }
    }
    for(const path of ['/admin/interaktif/kargo-bolge-ve-dil/dil-kelime-yonetimi','/admin/raporlar/satis']){
      await page.goto(base+path);
      await page.locator(path.endsWith('satis')?'.og-numbers':'[data-lines]').waitFor();
      await check(path.endsWith('satis')?'report':'words');
    }
    for(const path of ['/admin/siparisler','/admin/urunler/duzenle']){
      await page.goto(base+path);
      await page.locator('.og-head .og-utilities').waitFor({timeout:30000});
      assert.deepEqual(await frame(),expectedFrame,path+' panel frame');
      assert.equal(await page.locator('aside [aria-current=page]').count(),1);
      await page.locator('.og-head .og-search input').focus();
      await check(path.endsWith('duzenle')?'builder':'quick');
      await page.keyboard.press('Escape');
      await page.keyboard.press('Control+k');
      assert(await page.locator('.og-head .og-search input').evaluate(el=>el===document.activeElement));
      await page.locator('.og-head .og-search input').fill('Örnek Müşteri');
      const memberResult=page.locator('.og-results a').filter({hasText:'Üye · Örnek Müşteri'});
      await memberResult.waitFor();
      assert.equal(await memberResult.getAttribute('href'),users);
    }
    const groups=['urun-yonetimi','kategori-ve-katalog','toplu-islemler','sayfalar-ve-blog'];
    const counts=[10,5,7,5];
    for(const [i,slug] of groups.entries()){
      await page.goto(base+'/admin/icerik/'+slug);
      await page.locator('.fa-content-link').first().waitFor();
      assert.equal(await page.locator('.fa-content-link').count(),counts[i]);
      assert.equal(await page.locator('.fa-content-link small').count(),counts[i]);
      assert.equal(await page.locator('aside [aria-current=page]').count(),1);
      await check('content'+i);
    }
    await page.goto(base+'/admin/icerik/urun-yonetimi');
    await page.locator('.fa-content-link[href="/admin/urunler"]').click();
    const grid=page.locator('.fp-products');
    await grid.locator('tbody .fp-item').first().waitFor();
    assert.equal(await grid.locator('tbody .fp-item').count(),20);
    assert.equal(await grid.locator('tbody .fp-item').first().getAttribute('href'),'/admin/urunler/duzenle#item-'+data.site.catalog[0].key);
    await check('products');
    const delta=await grid.locator('.fp-sheet').evaluate(el=>el.scrollWidth-el.clientWidth);
    assert(delta<=2,'Product table overflow '+delta+' at '+width);
    const search=grid.locator('input[type=search]');
    await search.fill(data.site.catalog[0].sku);
    assert(await grid.locator('.fp-item').count()>=1);
    await search.fill('');
    await grid.locator('[data-all]').check();
    assert.equal(await grid.locator('[data-pick]:checked').count(),20);
    await grid.locator('[data-next]').click();
    assert.equal(await grid.locator('[data-pick]:checked').count(),0);
    await grid.locator('[data-prev]').click();
    assert.equal(await grid.locator('[data-pick]:checked').count(),20);
    for(const summary of await grid.locator('summary').all()){
     await summary.click();
     const pop=await grid.locator('details[open] .fp-pop').boundingBox();
     assert(pop&&pop.x>=-1&&pop.x+pop.width<=width+1,'Popup clipped at '+width);
     await page.keyboard.press('Escape');
    }
    await grid.locator('.fp-back').click();
    await page.locator('.fa-content-link').first().waitFor();
    await page.goto(base+'/admin/urunler');
    await grid.locator('.fp-item').first().waitFor();
    await check('direct-products');
    if(width===1440||width===390){
      assert.match(await grid.locator('td[data-col=stock]').first().textContent(),/0 adet/);
      await grid.locator('[data-sort]').selectOption('-quantity');
      assert.match(await grid.locator('td[data-col=stock]').first().textContent(),/15 adet/);
      await grid.locator('summary').filter({hasText:'Filtreler'}).click();
      await grid.locator('[data-filter=state]').selectOption('low');
      await grid.locator('[data-apply]').click();
      assert.equal(await grid.locator('.fp-low').count(),20);
      await grid.locator('summary').filter({hasText:'Sütunlar'}).click();
      await grid.locator('[data-column=price]').uncheck();
      assert.equal(await grid.locator('td[data-col=price]').count(),0);
      await page.keyboard.press('Escape');
      await grid.locator('[data-pick]').first().check();
      for(const mode of ['table','all','selected']){
        await grid.locator('summary').filter({hasText:'Dışa Aktar'}).click();
        const [download]=await Promise.all([page.waitForEvent('download'),grid.locator('[data-download='+mode+']').click()]);
        const xlsx=await JSZip.loadAsync(await fs.readFile(await download.path()));
        const sheet=await xlsx.file('xl/worksheets/sheet1.xml').async('string');
        const n=(sheet.match(/<row /g)||[]).length;
        assert(mode==='selected'?n===2:n>20);
      }
      const sku=await grid.locator('.fp-item small').first().textContent();
      await grid.locator('.fp-edit').first().click();
      const field=page.locator('[data-web-field^="catalog."][data-web-field$=".sku"]');
      await field.first().waitFor({state:'attached'});
      assert.equal(await field.count(),1);
      assert.equal(await field.inputValue(),sku.split(' • ')[0]);
      await check('one-product');
    }


    console.log(width,height,'PASS',links.length,'menu actions');
   }catch(e){
    console.error('At',width,page.url(),(await page.locator('body').innerText({timeout:500}).catch(()=>'' )).slice(-400));throw e;
   }finally{await context.close();}
  }
 }finally{await browser.close();}
}
run().catch(e=>{console.error(e.message.slice(0,750));process.exitCode=1;});
