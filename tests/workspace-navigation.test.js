import test from 'node:test';
import assert from 'node:assert/strict';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {portalNavigation} from '../public/portal-navigation.js';

const names={overview:'Genel bakış',customers:'Müşteriler',channels:'Panel satışları',orders:'Siparişler',analytics:'Analiz ve raporlar',connections:'Bağlantı kontrolü',deliveries:'Teslimat Evrakları',shipments:'Şehir Dışı Sevkiyat',payments:'Aktif hakedişler',tasks:'Aktif çalışmalar',reports:'Raporlarım',support:'Destek taleplerim',inbox:'Sorular ve mesajlar',unexpected:'Yetkisiz bölüm'};
const ids=html=>[...html.matchAll(/data-nav="([^"]+)"/g)].map(m=>m[1]);

test('Müşteri menüsü kendi teslimat listesine ve sevkiyatına erişir; yönetici araçları kapalıdır',()=>{
 const html=workspaceNavigation(names,{user:{id:2,role:'client'},view:'shipments'});
 assert.deepEqual(ids(html),['deliveries','shipments','analytics','payments','support']);
 assert.doesNotMatch(html,/data-edit-navigation|<details|data-nav="(?:overview|customers|orders|connections|inbox|unexpected)"/);
 assert.match(html,/data-nav="shipments"[^>]*aria-current="page"/);
 const clientNames=Object.fromEntries(Object.entries(names).filter(([id])=>ids(html).includes(id)||id==='channels'));
 const mobile=portalNavigation(clientNames,{user:{id:2,role:'client'},view:'shipments'},{mobile:true});
 assert.deepEqual(ids(mobile),['channels','analytics','payments']);assert.match(mobile,/data-more-menu[^>]*aria-controls="workspace-directory"/);
 assert.match(portalNavigation(clientNames,{user:{id:2,role:'client'},view:'shipments'}),/data-nav="deliveries"/);
});
test('Yönetici menüsü ortak sırayı kullanır; eski düzenleme düğmesi gösterilmez',()=>{
 const html=workspaceNavigation(names,{user:{id:1,role:'admin'},view:'analytics'});
 assert.equal(ids(html).length,13);assert.equal(new Set(ids(html)).size,13);
 assert.ok(ids(html).includes('overview'));assert.ok(!ids(html).includes('channels'));
 for(const id of ['orders','deliveries','connections','analytics'])assert.ok(ids(html).includes(id));
 assert.doesNotMatch(html,/data-edit-navigation/);assert.match(html,/workspace-directory-grid/);assert.doesNotMatch(html,/workspace-secondary-links|workspace-primary-links|<details|<summary|data-workspace-focus-tab/);assert.match(html,/data-nav="analytics"[^>]*aria-current="page"/);
 assert.deepEqual(ids(html),['overview','fileCenter','orders','inbox','returns','stockCards','deliveries','shipments','financeProfitability','analytics','payments','support','connections']);
 assert.doesNotMatch(html,/data-nav="(?:unexpected|customers|reports|tasks)"/);
});
test('Kişisel Operasyon menülerinde posta ve bağlı satıcı paneli seçimleri ayrı açılır',()=>{
 const data={operationShortcuts:{mailboxes:['admin@example.test','muhasebe@example.test'],marketplaces:[{name:'n11',url:'https://so.n11.com/selleroffice/'}]}};
 const markup=workspaceNavigation(names,{user:{id:1,role:'admin'},view:'stockCards',data});
 const operations=markup.match(/<section[^>]*data-menu-group="operations"[\s\S]*?<\/section>/)?.[0]??'';
 assert.match(operations,/data-workspace-shortcut-toggle aria-expanded="false" aria-controls="workspace-shortcuts-mailboxes"/);
 assert.match(operations,/data-workspace-shortcut-toggle aria-expanded="false" aria-controls="workspace-shortcuts-marketplaces"/);
 assert.match(markup,/href="https:\/\/www1\.mailmatik\.com\/Mondo\/lang\/sys\/login\.aspx"[^>]*data-shortcut-mailbox="muhasebe@example.test"/);
 assert.match(markup,/href="https:\/\/so\.n11\.com\/selleroffice\/" target="_blank" rel="noopener noreferrer"/);
 assert.match(workspaceNavigation(names,{user:{role:'client'},view:'inventory',data}),/aria-controls="workspace-shortcuts-mailboxes"/);
 assert.doesNotMatch(workspaceNavigation(names,{user:{role:'client'},view:'inventory',data:{}}),/data-workspace-shortcut-toggle/);
 assert.doesNotMatch(workspaceNavigation(names,{user:{role:'admin'},view:'orders',data,demo:true}),/admin@example\.test/);
});

test('Bilinmeyen rol için gezinme üretilmez; başlık metni HTML olarak çalışmaz',()=>{
 assert.equal(workspaceNavigation(names,{user:{role:'guest'},view:'channels'}),'');
 const html=workspaceNavigation({support:'<img src=x onerror=alert(1)>'},{company:2,user:{role:'client'},view:'support',workspaceMenuLabels:{company:2,context:0,labels:{support:'<img src=x onerror=alert(1)>'}}});
 assert.match(html,/&lt;img/);assert.doesNotMatch(html,/<img src=x/);
});

test('Masaüstü düzeni yalnız gerçekten görünen bağlantıları sayar',()=>{
 const pages=['inventory','deliveries','shipments','orders'];
 const operationNames={orders:'Siparişler',inventory:'Stok Yönetimi',shipments:'Şehir Dışı Sevkiyat',deliveries:'Teslimat Evrakları'};
 for(let mask=0;mask<2**pages.length;mask++){
  const visible=pages.filter((_,index)=>mask&(1<<index));
  const access={pages:Object.fromEntries(pages.map(page=>[page,'shown'])),grants:Object.fromEntries(pages.map(page=>[page,{view:visible.includes(page)}]))};
  const html=workspaceNavigation(operationNames,{user:{role:'client'},view:'inventory',data:{workspaceAccess:access}});
  assert.deepEqual(ids(html),[...visible.filter(page=>page==='orders'),...visible.filter(page=>page!=='orders')]);
  const management=html.match(/<section[^>]*data-menu-group="management"[\s\S]*?<\/section>/)?.[0]??'';
  const operations=html.match(/<section[^>]*data-menu-group="operations"[\s\S]*?<\/section>/)?.[0]??'';
  assert.deepEqual(ids(management),visible.filter(page=>page==='orders'));
  assert.deepEqual(ids(operations),visible.filter(page=>page!=='orders'));
  for(const group of [management,operations].filter(Boolean))assert.ok(group.includes('data-menu-count="'+ids(group).length+'"'));
 }
});

test('Yönetici stok kartları Operasyon grubunda kalır',()=>{
 const html=workspaceNavigation({overview:'Genel bakış',stockCards:'Stok Kartları'},{user:{role:'admin'},view:'stockCards'});
 const operations=html.match(/<section[^>]*data-menu-group="operations"[\s\S]*?<\/section>/)?.[0]??'';
 assert.deepEqual(ids(operations),['returns','stockCards','deliveries','shipments']);
 assert.match(operations,/data-nav="stockCards"[^>]*aria-current="page"/);
});

test('Mağaza ve yönetici değiştiğinde yalnız sabit düğmelerin erişim durumu değişir',()=>{
 const render=(company,user,data,overrides)=>workspaceNavigation(names,{company,user:{id:user,role:'admin'},view:'shipments',data,workspaceMenuLabels:{company,context:0,labels:overrides}});
 const open=render(1,9,{company:{id:1},workspaceAccess:{cityProductsAvailable:true,pages:{cityProducts:'shown'},grants:{cityProducts:{view:true}}}},{shipments:'Siparişler','group.operations':'Özel'});
 const closed=render(2,14,{modules:{shipments:false},workspaceAccess:{pages:{cityProducts:'removed',orders:'hidden'},grants:{inventory:{view:false},orders:{view:false}}}},{shipments:'Sevkiyat'});
 const button=(html,id)=>html.match(new RegExp('<button[^>]*data-nav="'+id+'"[^>]*>'))?.[0];
 assert.deepEqual(ids(open).filter(id=>id!=='cityProducts'),ids(closed));
 assert.ok(button(open,'cityProducts'));assert.doesNotMatch(button(open,'cityProducts'),/\bdisabled\b/);
 for(const id of ['shipments','stockCards']){
  assert.doesNotMatch(button(open,id),/\bdisabled\b/);
  assert.match(button(closed,id),/\bdisabled\b/);
  assert.doesNotMatch(button(closed,id),/aria-current/);
 }
 assert.match(open,/>Sevkiyatlar</);
 assert.match(closed,/>Sevkiyatlar</);
 assert.doesNotMatch(open,/>Özel</);
 assert.doesNotMatch(button(closed,'orders'),/\bdisabled\b/);
 const mobile=portalNavigation(names,{company:2,user:{role:'admin'},data:{workspaceAccess:{pages:{orders:'hidden'}}}},{mobile:true});
 assert.doesNotMatch(button(mobile,'orders'),/\bdisabled\b/);
});

test('Aynı sırada mağazaya uygun sevkiyat adı gösterilir ve erişim korunur',()=>{
 const companyNames=['VİZYONA','FIESTA ANKASTRE','TERZİOĞLU SHOP'];
 const companies=companyNames.map((name,index)=>({name,id:index+1}));
 for(const company of companies){
  for(const role of ['admin','client']){
   const closed=company.id===3;
   const workspace={company:company.id,companies,view:'shipments',user:{id:11,role},
    data:{company:companies[0],modules:{shipments:!closed},workspaceAccess:{
     pages:{overview:'shown',orders:'shown',deliveries:'shown',shipments:closed?'hidden':'shown'},
     grants:{overview:{view:true},orders:{view:false},deliveries:{view:true},shipments:{view:!closed,edit:false}}
    }}};
   const before=structuredClone(workspace);
   const html=workspaceNavigation(names,workspace);
   assert.match(html,/data-fixed-workspace-layout/);
   const deliveryPages=company.name==='FIESTA ANKASTRE'?[]:['deliveries'];
   if(role==='client')assert.deepEqual(ids(html),['overview',...deliveryPages,...closed?[]:['shipments']]);
   const shipment=html.match(/<button[^>]*data-nav="shipments"[\s\S]*?<\/button>/)?.[0];
   if(closed&&role==='client')assert.equal(shipment,undefined);
   else {
    assert.match(shipment,company.id===1?/>Sevkiyatlar</:/>Kargo Fişleri</);
    assert.equal(/\bdisabled\b/.test(shipment),closed);
   }
   assert.deepEqual(workspace,before);
  }
 }
});
