import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {workspaceNavigation,clientPages} from '../public/workspace-navigation.js';
import {portalNavigation} from '../public/portal-navigation.js';
import {customerCan} from '../public/customer-access.js';
import {customerPageNames} from '../public/customer-modules.js';

const names={overview:'Genel Bakış',inbox:'Pazaryeri Soruları',orderMessages:'Sipariş Mesajları'};

test('Kaldırılan Sipariş Mesajları eski menü ve yetki tercihlerinden geri gelmez',()=>{
 for(const role of ['admin','client']){
  const state={user:{id:1,role},company:1,view:'overview',data:{workspaceAccess:{pages:{overview:'shown',orderMessages:'shown'},grants:{overview:{view:true},orderMessages:{view:true,create:true}}}}};
  const before=structuredClone(state);
  for(const action of ['view','create','edit','delete','export'])assert.equal(customerCan(state,'orderMessages',action),false);
  assert.ok(!Object.hasOwn(customerPageNames(names,state),'orderMessages'));
  assert.doesNotMatch(workspaceNavigation(names,state),/data-nav="orderMessages"/);
  assert.doesNotMatch(portalNavigation(names,state),/data-nav="orderMessages"/);
  assert.deepEqual(state,before,'Mağaza ve kullanıcı ayarları değiştirilmez');
  if(role==='admin')assert.match(workspaceNavigation(names,state),/data-nav="inbox"/,'Pazaryeri Soruları kalır');
 }
 assert.ok(!clientPages.includes('orderMessages'));
});

test('İki portal kabuğu kaldırılan sohbet sayfasını ve stilini yüklemez',async()=>{
 for(const file of ['app.js','demo/app.js']){
  const source=await fs.readFile(new URL('../public/'+file,import.meta.url),'utf8');
  assert.doesNotMatch(source,/orderMessagesPage|order-messages\.(?:js|css)|orderMessages:'Sipariş Mesajları'/);
 }
});
