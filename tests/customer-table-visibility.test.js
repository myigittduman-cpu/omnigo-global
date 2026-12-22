import {customerAccountRoleLabel,customerAccountRoleField} from '../public/customer-account-roles.js';
import {personalPermissionSettings} from '../public/customer-permission-accounts.js';
import test from 'node:test';
import assert from 'node:assert/strict';
import {roleDefaultsView,previewCancellationChoices} from '../public/application-role-defaults.js';
import {customerCan,customerPageVisible} from '../public/customer-access.js';
import {onboardingOptions} from '../public/customer-onboarding-options.js';
import {permissionMatrix,permissionPageEntries} from '../public/customer-permissions-view.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
import {returnsView} from '../public/returns-view.js';

const actions={view:'Görüntüleme',viewCancelledRecords:'İptal kayıtlarını görme',viewReturnedRecords:'İade kayıtlarını görme',
 viewAfterCancellationTurnover:'İptal sonrası ciroyu görme'};
const permissionsCatalog={
 analytics:{label:'Analiz ve raporlar',actions:Object.keys(actions)},
 returns:{label:'İptal & İade Talepleri',actions:['view','viewCancelledRecords','viewReturnedRecords']},
};
const grants={analytics:{view:true,viewCancelledRecords:false,viewReturnedRecords:false,viewAfterCancellationTurnover:false},
 returns:{view:false,viewCancelledRecords:false,viewReturnedRecords:false}};
const pages={analytics:'shown',returns:'shown'};

test('Rol varsayılanı ve kişisel izinler her zaman açıktır',()=>{
 const roles={store_manager:{label:'Mağaza Yetkilisi',version:0,grants}};
 const roleView=roleDefaultsView({roles,permissionsCatalog,actions});
 assert.match(roleView,/data-role-default-page="analytics" data-role-default-action="viewReturnedRecords"/);
 assert.match(roleView,/data-role-default-page="returns" data-role-default-action="viewCancelledRecords"\s+disabled/);
 assert.doesNotMatch(roleView,/data-role-permission-open|<details/);
 const view=permissionMatrix(permissionsCatalog,actions,{pages,defaults:grants,users:{},roles:{}},'7');
 assert.match(view,/data-page="analytics" data-permission="viewAfterCancellationTurnover"\s+>/);
 assert.match(view,/Yalnızca bu tablodaki iptal sonrası ciroyu gösterir/);
});

test('İptal & İade Talepleri için ekran ve belirli işlem izni gerekir',()=>{
 const scoped=structuredClone(grants);
 scoped.returns.view=true;
 const state={user:{role:'client'},data:{workspaceAccess:{pages:{...pages},grants:scoped}}};
 assert.equal(customerPageVisible(state,'returns'),false);
 const menu=()=>workspaceNavigation({returns:'İptal & İade Talepleri'},state);
 assert.doesNotMatch(menu(),/data-nav="returns"/);
 scoped.returns.viewReturnedRecords=true;
 assert.equal(customerPageVisible(state,'returns'),true);
 assert.match(menu(),/data-nav="returns"/);
 assert.equal(customerCan(state,'returns','viewReturnedRecords'),true);
 assert.equal(customerCan(state,'returns','viewCancelledRecords'),false);
 assert.equal(customerCan(state,'analytics','viewReturnedRecords'),false);
 state.data.workspaceAccess.pages.returns='hidden';
 assert.equal(customerPageVisible(state,'returns'),false);
});

test('Talep filtresi yalnızca yetkili türü gösterir',()=>{
 const view=returnsView({type:'cancellation',types:['cancellation'],page:0,data:{items:[],sources:[]}});
 assert.match(view,/option value="cancellation" selected/);
 assert.doesNotMatch(view,/option value="return"|Tüm talepler|Aktarım kapsamı/);
});

test('Cancellation preview is isolated from saved role and unrelated permissions',()=>{
 const user={returns:{view:true,viewCancelledRecords:true,viewReturnedRecords:false},analytics:{view:true,viewCancelledRecords:true,viewReturnedRecords:true}};
 const next=previewCancellationChoices(grants,user,permissionsCatalog);
 assert.deepEqual(next.returns,user.returns);
 assert.equal(next.analytics.viewCancelledRecords,true);
 assert.equal(next.analytics.viewReturnedRecords,false);
 assert.equal(grants.returns.view,false);
 assert.deepEqual(previewCancellationChoices(next,grants,permissionsCatalog),grants);
});

test('Only active and applicable pages are editable',()=>{
 const catalog=Object.fromEntries(['overview','tasks','reports','overviewWork','channels','deliveries','cityProducts','shipmentInvoices','inventory'].map(page=>[page,{label:page,actions:['view']}]));
 const pages=permissionPageEntries(catalog,{cityProductsAvailable:false},{company:1,companies:[{id:1,name:'Fiesta Ankastre'}]});
 assert.deepEqual(pages.map(([page])=>page),['overview','shipmentInvoices','inventory']);
 const scope=onboardingOptions({pages:{}},{hideDeliveries:true});
 assert.doesNotMatch(scope,/workNotes|manualReports|value="deliveries"/);
 assert.match(scope,/value="shipmentInvoices"/);
});

test('Yeni hesaplar tek mağaza rolünü kullanır, önceki izin profilleri değişmez',()=>{
 const field=customerAccountRoleField();
 assert.match(field,/name="storeRole" type="hidden" value="store_manager"/);
 assert.doesNotMatch(field,/<select/);
 const roles={accounting_logistics:{label:'Eski profil',grants},store_manager:{label:'Mağaza Yetkilisi',grants}};
 assert.doesNotMatch(roleDefaultsView({roles,permissionsCatalog,actions}),/Eski profil|data-role-defaults-role/);
 for(const storeRole of ['accounting_logistics','store_admin','store_manager']){
  const account={id:7,role:'client',storeRole,name:'Test'};
  const configuration={roles:{7:storeRole}};
  assert.equal(customerAccountRoleLabel(account),'Mağaza Yetkilisi');
  const settings=personalPermissionSettings(account,configuration);
  assert.doesNotMatch(settings,/data-user-store-role/);
  assert.match(settings,/data-load-role-defaults/);
  assert.equal(configuration.roles[7],storeRole);
 }
 assert.equal(customerAccountRoleLabel({role:'admin'}),'Omnigo');
});
