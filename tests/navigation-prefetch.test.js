import test from 'node:test';
import assert from 'node:assert/strict';
import {bindNavigationPrefetch,createNavigationPrefetch,navigationRead,takeNavigationRead} from '../public/navigation-prefetch.js';
import {clearPageSnapshots,pageSnapshot,stagePagePosition} from '../public/workspace-page-cache.js';
import {paginationNumbers,paginationButtons} from '../public/pagination-controls.js';
import {fileCenterListPath} from '../public/file-center.js';
const state=()=>({user:{id:1,role:'admin'},company:1,contextRevision:0,view:'overview',month:'2026-11',data:{workspaceAccess:{version:1}}});
test('Kart içindeki geçişler ilk okuma süresini uzatmaz, ayrılınca yükleme başlamaz',t=>{
 clearPageSnapshots();
 t.mock.timers.enable({apis:['setTimeout']});
 const events={},calls=[];
 const button={isConnected:true,dataset:{nav:'orders'},closest(){return this;}};
 const icon={closest:()=>button},caption={closest:()=>button};
 bindNavigationPrefetch({addEventListener:(type,fn)=>{events[type]=fn;}},{
  state:state(),canOpen:()=>true,request:path=>{calls.push(path);return new Promise(()=>{});}
 });
 events.pointerover({target:icon});
 events.pointerout({target:icon,relatedTarget:null});
 t.mock.timers.tick(100);
 assert.equal(calls.length,0);
 events.pointerover({target:icon});
 t.mock.timers.tick(40);
 events.pointerout({target:icon,relatedTarget:caption});
 events.pointerover({target:caption,relatedTarget:icon});
 t.mock.timers.tick(20);
 assert.equal(calls.length,1);
 events.pointerdown({target:caption,isPrimary:true,button:0});
 events.focusin({target:caption});
 assert.equal(calls.length,1);
});
test('Şehir dışı ürünlerde ilk açılış aynı sayfa ve mağazanın isteğini devralır',async()=>{
 clearPageSnapshots();
 const s=state(),calls=[];
 let finish;
 const pending=new Promise(resolve=>{finish=resolve;});
 const warm=createNavigationPrefetch({state:s,canOpen:()=>true,request:path=>{calls.push(path);return pending;}});
 const work=warm('cityProducts');
 const path='/city-products?company=1&page=0&pageSize=10&sort=newest&group=order&city=all';
 assert.deepEqual(calls,[path]);
 s.view='cityProducts';
 assert.equal(takeNavigationRead(s,s.view,path.replace('city=all','city=Ankara')),null);
 assert.equal(takeNavigationRead(s,s.view,path),pending);
 assert.equal(takeNavigationRead(s,s.view,path),null);
 finish({items:[]});
 assert.equal(await work,false);
});
test('Ön yükleme bir salt okuma isteğiyle sınırlıdır, şirket değişince eski yanıt saklanmaz',async()=>{
 clearPageSnapshots();const s=state(),paths=[];let complete;
 const warm=createNavigationPrefetch({state:s,canOpen:()=>true,request:path=>{paths.push(path);return new Promise(resolve=>complete=resolve);}});
 const first=warm('orders');assert.equal(await warm('inventory'),false);s.company=2;s.contextRevision++;complete({items:[{id:1}]});assert.equal(await first,false);assert.equal(paths.length,1);assert.match(paths[0],/^\/admin\/orders\?company=1/);
 assert.equal(pageSnapshot(s,'managementOrders',['data']).available(),false);
});
test('Yetkisiz sayfa okunmaz; güncellemeden dönüşteki filtre ön yükleme tarafından tüketilmez',async()=>{
 clearPageSnapshots();const s=state();let reads=0;
 const warm=createNavigationPrefetch({state:s,canOpen:v=>v!=='returns',request:async()=>{reads++;return {items:[]};}});
 assert.equal(await warm('returns'),false);s.view='orders';stagePagePosition({...s,view:'managementOrders'},{query:'Korunan arama',page:2});s.view='overview';assert.equal(await warm('orders'),false);
 const restored={};assert.equal(pageSnapshot(s,'managementOrders',['data']).restore(restored),true);assert.equal(restored.query,'Korunan arama');assert.equal(restored.page,2);assert.equal(reads,0);
});
test('Dosya Merkezi açılırken doğru mağazanın stoklu sayfası için aynı istek bir kez kullanılır',async()=>{
 clearPageSnapshots();
 const s=state(),plan=navigationRead(s,'fileCenter');
 const path=fileCenterListPath(s.company,plan.model);
 assert.equal(plan.model.filter,'stocked');
 assert.equal(plan.path,path);
 let complete;
 const pending=new Promise(resolve=>{complete=resolve;});
 const warm=createNavigationPrefetch({state:s,canOpen:()=>true,request:()=>pending});
 const first=warm('fileCenter');
 s.view='fileCenter';
 assert.equal(takeNavigationRead(s,s.view,path.replace('stocked','all')),null);
 s.data.workspaceAccess.version++;
 assert.equal(takeNavigationRead(s,s.view,path),null);
 s.data.workspaceAccess.version--;
 s.company=2;
 assert.equal(takeNavigationRead(s,s.view,path),null);
 s.company=1;
 assert.equal(takeNavigationRead(s,s.view,path),pending);
 assert.equal(takeNavigationRead(s,s.view,path),null);
 complete({items:[]});
 assert.equal(await first,false);
 s.data.workspaceAccess.setupOptions={live:[]};
 const archive=navigationRead(s,'fileCenter');
 assert.equal(archive.path,fileCenterListPath(s.company,archive.model));
});
test('Stok Kartları ön yüklemesi iki portalda stoklu ve satışa açık ürünleri A–Z okur',()=>{
 for(const role of ['admin','client']){
  const s=state();s.user.role=role;
  const plan=navigationRead(s,'stockCards'),params=new URL(plan.path,'https://portal.example').searchParams;
  assert.equal(plan.model.filter,'stocked');assert.equal(params.get('filter'),'stocked');
  assert.equal(params.get('sort'),'name_asc');assert.equal(params.get('page'),'0');
 }
});
test('Sayfa numarası etkin konumu ve baş/son sayfayı korur, uzun listede sınırlı kalır',()=>{
 assert.deepEqual(paginationNumbers(0,1),[0]);assert.deepEqual(paginationNumbers(50,100),[0,48,49,50,51,52,99]);
 const markup=paginationButtons({page:2,count:4,attribute:'data-orders-page'});assert.match(markup,/data-orders-page="2"[^>]*aria-current="page"/);assert.equal((markup.match(/aria-current="page"/g)||[]).length,1);assert.throws(()=>paginationButtons({attribute:'onclick'}));
});
test('Intent and first page share one exact read across order, return and inventory views',async()=>{
 for(const role of ['admin','client'])for(const view of ['inventory','stockCards','orders','returns']){
  clearPageSnapshots();
  const s=state();s.user.role=role;
  const plan=navigationRead(s,view);if(!plan){assert.equal(view,'returns');continue;}
  let finish;
  const request=new Promise(resolve=>{finish=resolve;});
  const warm=createNavigationPrefetch({state:s,canOpen:()=>true,request:()=>request});
  const work=warm(view);s.view=view;
  assert.equal(takeNavigationRead(s,view,plan.path+'&other=1'),null);
  assert.equal(takeNavigationRead(s,view,plan.path),request);
  assert.equal(takeNavigationRead(s,view,plan.path),null);
  finish({items:[]});await work;
 }
});
