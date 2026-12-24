import test from 'node:test';
import assert from 'node:assert/strict';
import {aiQuestions,aiSession,resolveAiCompany} from '../public/omnigo-ai.js';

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
