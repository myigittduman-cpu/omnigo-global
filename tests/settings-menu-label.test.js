import test from 'node:test';import assert from 'node:assert/strict';
import {settingsContent,settingsSections} from '../public/settings-view.js';
import {applyWorkspaceMenuLabels,workspaceMenuDefaultLabel,workspaceMenuLabelMarkup,workspaceMenuLabelText,workspaceMenuLabelFields} from '../public/workspace-menu-labels.js';

test('Tablo ayarı seçili mağazanın gerçek menü adını kullanır; kayıtlı düzeni değiştirmez',()=>{
 for(const [company,name,expected] of [[1,'VİZYONA','Sevkiyatlar'],[2,'FIESTA ANKASTRE','Kargo Fişleri'],[4,'TERZİOĞLU SHOP','Kargo Fişleri']]){
  const state={company,companies:[{id:company,name}],contextRevision:0,user:{role:'client'},workspaceMenuLabels:{company,context:0,labels:{shipments:'Eski ad'}}};
  const preferences={shipmentLayouts:{[company]:'grouped'}},before=JSON.stringify(preferences);
  const label=workspaceMenuLabelText(state,'shipments'),markup=settingsContent('tables',state.user,preferences,{id:company,name},label);
  assert(markup.includes('<h3>'+label.replaceAll('<','&lt;').replaceAll('>','&gt;')+'</h3>'));
  assert.match(markup,/value="grouped" selected/);assert.equal(JSON.stringify(preferences),before);
  assert.equal(label,expected);
  assert(markup.includes('<strong>'+name+'</strong>'));
  const field=workspaceMenuLabelFields({}, {name}).flatMap(group=>group.fields).find(item=>item.key==='shipments');
  assert.deepEqual([field.label,field.value,field.fixed],[expected,expected,true]);
 }
 assert.doesNotMatch(settingsSections.tables[1],/Şehir Dışı Sevkiyat/);
});

test('Sevkiyatlar ve Teslimatlar eski kayıtlı adların yerine ortak adları gösterir',()=>{
 const state={company:7,user:{role:'admin'}};
 const shipments={dataset:{workspaceMenuLabel:'shipments',workspaceMenuDefault:'Şehir Dışı Sevkiyatlar'},toggleAttribute(){}};
 const deliveries={dataset:{workspaceMenuLabel:'deliveries',workspaceMenuDefault:'Şehir Dışı Teslimatlar'},toggleAttribute(){}};
 const orders={dataset:{workspaceMenuLabel:'orders',workspaceMenuDefault:'Siparişler'},toggleAttribute(){}};
 const root={querySelectorAll:()=>[shipments,deliveries,orders]};
 const company={id:7,menuLabels:{version:1,labels:{shipments:'Siparişler',deliveries:'Şehir Dışı Teslimatlar'}}};
 assert.equal(applyWorkspaceMenuLabels(state,root,company),true);
 assert.equal(shipments.textContent,'Sevkiyatlar');
 assert.equal(shipments.title,'Sevkiyatlar');
 assert.equal(orders.textContent,'Siparişler');
 assert.equal(deliveries.textContent,'Teslimatlar');
 assert.match(workspaceMenuLabelMarkup(state,'deliveries','Şehir Dışı Teslimatlar'),/>Teslimatlar<\//);
 assert.equal(workspaceMenuLabelText({...state,user:{role:'client'}},'deliveries'),'Teslimatlar');
 const field=workspaceMenuLabelFields(company.menuLabels.labels).flatMap(group=>group.fields).find(item=>item.key==='deliveries');
 assert.deepEqual([field.label,field.value,field.fixed],['Teslimatlar','Teslimatlar',true]);
 assert.equal(company.menuLabels.labels.deliveries,'Şehir Dışı Teslimatlar');
 assert.equal(workspaceMenuDefaultLabel('shipments','Şehir Dışı Sevkiyatlar'),'Sevkiyatlar');
 assert.match(workspaceMenuLabelMarkup(state,'shipments','Şehir Dışı Sevkiyatlar'),/>Sevkiyatlar<\//);
 assert.equal(workspaceMenuLabelText({...state,user:{role:'client'}},'shipments'),'Sevkiyatlar');
 assert.equal(company.menuLabels.labels.shipments,'Siparişler');
});
