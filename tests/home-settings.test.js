import test from 'node:test';
import assert from 'node:assert/strict';
import {settingsContent} from '../public/settings-view.js';
import {roleDefaultsView} from '../public/application-role-defaults.js';
import {permissionGroups,permissionMatrix,permissionSections} from '../public/customer-permissions-view.js';

test('Tema seçimi ana ekranı önizler, ortak görünüm yetkisi olmayan hesap değişiklik yapamaz',()=>{
 const values={theme:'burgundy',menuStyle:'prestige'};
 const owner=settingsContent('theme',{},values,null,undefined,true);
 assert.match(owner,/data-theme-preference/);
 assert.match(owner,/Ana ekran kartları/);
 assert.match(owner,/data-home-preview hidden/);
 assert.match(owner,/value="prestige" selected/);
 assert.match(owner,/value="burgundy" selected/);
 assert.doesNotMatch(owner,/Üst menü/);
 const readonly=settingsContent('theme',{},values,null);
 assert.equal((readonly.match(/<select[^>]*disabled/g)||[]).length,2);
 assert.doesNotMatch(readonly,/data-theme-preference|type="submit"/);
});

test('Yetki bölümleri ana ekran düzenini izler, eksik gruplar gizlenir ve diğer izinler korunur',()=>{
 const keys=['custom','support','inventory','payments','fileCenter','orders','overview','analytics','inventory'];
 assert.deepEqual(permissionGroups(keys).map(({id,pages})=>[id,pages]),[
  ['management',['overview','fileCenter','orders']],['operations',['inventory']],
  ['finance',['analytics','payments']],['system',['support']],['',['custom']]
 ]);
 assert.deepEqual(permissionGroups(['inventory']).map(group=>group.label),['Operasyon']);
});

test('Rol ve kişi ayarları aynı adları kullanır, sabit ve kişisel yetkileri değiştirmez',()=>{
 const catalog={
  inventory:{label:'Stok Kartları',actions:['view','viewSales','viewMarketplaceStocks','viewMovements']},
  orders:{label:'Siparişler',actions:['view']},
  fileCenter:{label:'Dosya Merkezi',adminOnly:true,fixedAudience:true}
 };
 const state={company:1,workspaceMenuLabels:{company:1,context:0,labels:{'group.operations':'Lojistik <A>'}}};
 const grants={inventory:{view:true,viewMarketplaceStocks:true,viewSales:false},orders:{view:false}};
 const configuration={pages:{orders:'shown',inventory:'shown'},users:{7:grants},roles:{7:'store_manager'}};
 const initial=structuredClone(configuration);
 const sections=permissionSections(catalog,configuration,{includeInventoryMode:false,state});
 assert.match(sections,/Yönetim[\s\S]+Dosya Merkezi[\s\S]+select disabled[\s\S]+Siparişler[\s\S]+Lojistik &lt;A&gt;/);
 assert.doesNotMatch(sections,/data-section="fileCenter"/);
 const actions={viewSales:'Satışlar',viewMarketplaceStocks:'Pazaryeri stokları',viewMovements:'Stok hareketleri'};
 const matrix=permissionMatrix(catalog,actions,configuration,'7',{state});
 const defaults=roleDefaultsView({permissionsCatalog:catalog,roles:{store_manager:{label:'Yetkili',grants}}},{state});
 for(const view of [matrix,defaults]){
  assert.match(view,/Siparişler[\s\S]+Lojistik &lt;A&gt;[\s\S]+Stok Yönetimi/);
  assert.doesNotMatch(view,/Dosya Merkezi/);
 }
 assert.match(matrix,/pazaryeri logolarından satışa açık ürünleri/);
 assert.match(matrix,/data-permission="viewMarketplaceStocks" checked/);
 assert.doesNotMatch(matrix,/data-permission="viewSales" checked/);
 assert.deepEqual(configuration,initial);
});

test('Notification rules have one management entry under user permissions',async()=>{
 const {customerManagementCards}=await import('../public/customer-page.js');
 const {readFileSync}=await import('node:fs');
 const source=file=>readFileSync(new URL('../public/'+file,import.meta.url),'utf8');
 assert.match(customerManagementCards(),/id="customerPermissions"[^]*bildirim kurallarını/);
 assert.doesNotMatch(source('settings.js'),/notificationRules|Bildirim Kuralları/);
 assert.match(source('customer-permission-tabs.js'),/\['notifications','Bildirimler'/);
 assert.match(source('customer-permission-tabs.js'),/data-notification-settings/);
});
