import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {managementHome,managementModules} from '../public/application-management.js';

test('uygulama yönetimindeki üç alanın hedefi tekil ve açıklayıcıdır',()=>{
 const supported=new Set(['design','customers','notifications']);
 assert.deepEqual(new Set(managementModules.map(item=>item[3])),supported);
 assert.equal(managementModules.length,supported.size);
 for(const [id,title,description,target,actionLabel] of managementModules){
  assert.ok(id&&title&&description&&actionLabel,`${id} alanı eksik`);
  assert.ok(supported.has(target),`${id} hedefi tanımsız`);
 }
 const markup=managementHome();
 for(const [id,,,target,actionLabel] of managementModules){
  assert.match(markup,new RegExp(`data-management-module="${id}"`));
  assert.match(markup,new RegExp(`data-management-action="${target}"`));
  assert.match(markup,new RegExp(actionLabel));
 }
});

test('kaldırılan ayarlar girişleri yoktur; diğer kategoriler korunur',async()=>{
 assert.doesNotMatch(managementHome(),/data-management-(?:action|panel)="(?:release|navigation|tables|transfers|history)"/);
 const settingsSource=await readFile(new URL('../public/settings.js',import.meta.url),'utf8');
 assert.doesNotMatch(settingsSource,/pageBuilder|openApplicationPageBuilder|data-open-page-builder/);
 assert.match(settingsSource,/management:\['Uygulama Yönetimi'/);
 assert.match(settingsSource,/history:\['Değişiklik geçmişi'/);
 assert.match(settingsSource,/transfers:\['Veri Aktarımı'/);
});
test('Aktif mağazada ortak tasarım ve iki ayrı kullanıcı grubu bulunur',()=>{
 const forms=markup=>[...markup.matchAll(/data-workspace-design-form="([^"]*)"/g)].map(match=>match[1]);
 assert.deepEqual(forms(managementHome()),['']);
 const markup=managementHome({id:15,name:'<Test>'});
 assert.deepEqual(forms(markup),['','client','admin']);
 assert.match(markup,/&lt;Test&gt;/);
 assert.doesNotMatch(markup,/<Test>/);
});

test('Tasarım taslakları mağaza, kullanıcı grubu ve sürüme bağlıdır',async()=>{
 const {bindWorkspaceDesignSettings}=await import('../public/workspace-design-settings.js');
 const {colorFields}=await import('../public/workspace-palette.js');
 for(const audience of ['admin','client']){
  let draft,active=true;
  const elements={mode:{}},feedback={};
  for(const key of Object.keys(colorFields)){elements[key]={addEventListener(){}};elements['use_'+key]={};}
  const form={isConnected:true,dataset:{workspaceDesignForm:audience},elements,querySelector:()=>feedback};
  const calls=[];
  const scope={company:15,audience,mode:'balanced',version:8};
  const options={current:()=>active,activeCompany:{id:15,name:'Test'},drafts:{track(_,value){draft=value;}},
   request:async(path,method,data)=>{
    calls.push({path,method,data});
    return {workspaceProfile:{...scope,version:method==='PUT'?9:8}};
   }};
  await bindWorkspaceDesignSettings(form,options);
  assert.equal(elements.mode.value,'balanced');
  assert.equal(await draft.save({mode:'classic',use_accent:'on',accent:'#d5b871'}),true);
  assert.equal(calls[0].path,'/account/workspace-design?company=15&audience='+audience);
  assert.deepEqual(calls[1],{path:calls[0].path,method:'PUT',data:{mode:'classic',version:8,palette:{accent:'#d5b871'}}});
  active=false;
  assert.equal(await draft.save({mode:'classic'}),false);
  assert.equal(calls.length,2);
  active=true;draft=null;scope.company=17;
  await bindWorkspaceDesignSettings(form,options);
  assert.equal(draft,null);
  assert.match(feedback.textContent,/doğrulanamadı/);
 }
});
