import test from 'node:test';
import assert from 'node:assert/strict';
import {aiMarketplaceTarget,aiQuestions,aiSession,resolveAiCompany} from '../public/omnigo-ai.js';

test('listing coverage opens only the active authorized admin store on an explicit success flag',()=>{
 const state={company:3,user:{role:'admin',id:8},companies:[{id:3},{id:4}],
  data:{company:{id:3},workspaceAccess:{pages:{inventory:'shown'},grants:{inventory:{view:true,viewMarketplaceStocks:true}}}}};
 const result={intent:'listing_coverage',status:'ok',openMarketplaceAnalysis:true};
 const session=aiSession(state);
 const target=aiMarketplaceTarget(state,session,result);
 assert.equal(target.company,3);
 assert.equal(target.endpoint('/marketplace-status?page=1'),'/inventory/marketplace-status?page=1&company=3');
 for(const change of [{intent:'stock'},{status:'denied'},{openMarketplaceAnalysis:'true'},{openMarketplaceAnalysis:false}]){
  assert.equal(aiMarketplaceTarget(state,session,{...result,...change}),null);
 }
 session.select(4);
 assert.equal(target.current(),false);
 assert.equal(aiMarketplaceTarget(state,session,result),null);
 for(const change of [
  s=>s.user.role='client',s=>s.data.company.id++,s=>s.data.workspaceAccess.pages.inventory='hidden',
  s=>s.data.workspaceAccess.grants.inventory.viewMarketplaceStocks=false,s=>s.data.workspaceAccess.grants.inventory.view=false
 ]){
  const copy=structuredClone(state);
  const before=aiMarketplaceTarget(copy,aiSession(copy),result);
  change(copy);
  assert.equal(before.current(),false);
  assert.equal(aiMarketplaceTarget(copy,aiSession(copy),result),null);
 }
});

test('suggestions stay inside the supplied scope and input limit',()=>{
 assert.deepEqual(aiQuestions(null),['Günlük özet']);
 assert.deepEqual(aiQuestions(['Günlük özet','Stok','Stok',null,{},'  ','s'.repeat(401)]),['Günlük özet','Stok']);
 assert.equal(aiQuestions(['s'.repeat(400)]).length,2);
});

test('stale answers are rejected after a store, session, role or permission change',()=>{
 for(const role of ['client','admin']){
  const state={company:14,user:{id:2,role},data:{workspaceAccess:{view:true},modules:['orders']}};
  for(const change of [
   s=>s.company++,s=>s.contextRevision=1,s=>s.user.id++,s=>s.user.role='other',s=>s.user=null,
   s=>s.data.workspaceAccess.view=false,s=>s.data.modules=[]
  ]){
   const copy=structuredClone(state),session=aiSession(copy);
   assert.equal(session.company,14);
   copy.view='orders';
   assert.ok(session.current());
   change(copy);
   assert.ok(!session.current());
   assert.throws(()=>session.payload('Takip'));
  }
 }
});

test('a follow-up carries only the last successful question in this panel session',()=>{
 const state={company:8,user:{id:1,role:'admin'}};
 const tab=aiSession(state);
 assert.deepEqual(tab.payload('İlk'),{company:8,question:'İlk'});
 tab.answered('İlk');
 tab.payload('Yanıtsız');
 assert.deepEqual(tab.payload('Takip'),{company:8,question:'Takip',previousQuestion:'İlk'});
 tab.answered('Takip');
 assert.equal(tab.payload('Yeni').previousQuestion,'Takip');
 assert.equal(aiSession(state).payload('Yeni').previousQuestion,undefined);
});

test('resolve only visible companies and drop prior context on a switch',()=>{
 const companies=[{id:1,name:'VİZYONA'},{id:2,name:'FIESTA ANKASTRE'},{id:3,name:'TERZİOĞLU SHOP'}];
 assert.equal(resolveAiCompany('Peki Fiesta Ankastre için hakedişlerimi sırala',companies).question,'hakedişlerimi sırala');
 assert.equal(resolveAiCompany('Terzioglu için stok',companies).company.id,3);
 assert.equal(resolveAiCompany('Fiesta ve Vizyona',companies).ambiguous,true);
 assert.equal(resolveAiCompany('fiestalar',companies).company,undefined);
 const tab=aiSession({company:1,user:{id:1,role:'admin'},companies});
 tab.answered('ilk');tab.select(2);
 assert.deepEqual(tab.payload('rapor'),{company:2,question:'rapor'});
 assert.throws(()=>tab.select(4));
 assert.throws(()=>aiSession({company:1,user:{id:2,role:'client'},companies}).select(2));
});
