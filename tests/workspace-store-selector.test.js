import test from'node:test';import assert from'node:assert/strict';
import {workspaceStoreSelectorMarkup,storeSelectorPlacement}from'../public/workspace-store-selector.js';
test('Mağaza seçenekleri yalnız yönetici oturumunun mevcut mağaza listesinden gelir',()=>{
 const state={user:{role:'admin'},company:2,companies:[{id:1,name:'Vizyona'},{id:2,name:'Fiesta <Ankastre>'}]};
 const html=workspaceStoreSelectorMarkup(state);assert.match(html,/value="2" selected/);assert.match(html,/Fiesta &lt;Ankastre&gt;/);assert.match(html,/data-workspace-company/);
 assert.equal(workspaceStoreSelectorMarkup({...state,user:{role:'client'}}),'');assert.equal(workspaceStoreSelectorMarkup({...state,company:99}),'');
});
test('Seçim kutusu menü bağlantılarına ve çapraz sınıra girmeden boş alana yerleşir',()=>{
 const result=storeSelectorPlacement({width:1600,height:190,occupied:[{top:0,bottom:90,right:1300},{top:91,bottom:190,right:800}],diagonal:{topX:1500,topY:0,bottomX:1400,bottomY:190}});
 assert.ok(result);assert.ok(result.top>90);assert.ok(result.left>800);assert.ok(result.left+result.width<1400);assert.equal(result.height,64);
});
test('Yeterli alan yoksa bağlantıları sıkıştırmak yerine mevcut mağaza alanı korunur',()=>{
 assert.equal(storeSelectorPlacement({width:900,height:180,occupied:[{top:0,bottom:180,right:880}]}),null);
 assert.equal(storeSelectorPlacement({width:1000,height:60}),null);
});
