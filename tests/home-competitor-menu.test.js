import test from 'node:test';
import assert from 'node:assert/strict';
import {homeDirectory,homeGroup,homeCard} from '../public/workspace-home.js';
import {competitorChannels} from '../public/competitor-analysis.js';

function workspace(role,viewSales=true,vizyonaClient=false){
 return {company:2,user:{id:1,role,companyId:2},data:{
  company:{id:2,name:'Fiesta Ankastre'},
  inventoryLayout:{marketplaceChannels:['Hepsiburada','Trendyol']},
  workspaceAccess:{vizyonaClient,pages:{inventory:'shown'},grants:{inventory:{view:true,viewMarketplaceStocks:true,viewSales}}}
 }};
}
const finance=homeGroup('finance','Finans ve analiz',[homeCard('payments','data-nav="payments"','payments','Hakedişlerim')]);
const system=homeGroup('system','Destek ve sistem',[homeCard('support','data-nav="support"','support','Destek talepleri')]);
const render=(state,groups=[finance,system])=>homeDirectory(state,groups,{},()=>'');

test('The competitor card follows the estimator in Finance for administrators',()=>{
 const state=workspace('admin');
 const html=render(state);
 assert.equal(html.match(/data-competitor-analysis/g)?.length,1);
 assert.match(html,/data-menu-group="finance".*data-profit-estimate.*<\/button><button type="button" class="home-card" data-home-item="competitorAnalysis" data-competitor-analysis>.*Rakip Fiyat Analizi.*data-menu-group="system"/);
 assert.equal(render(state),html);
});

test('Authorized clients keep the analysis shortcut even when no other Finance page is visible',()=>{
 const state=workspace('client');
 assert.ok(competitorChannels(state).length);
 const groups=[null,system];
 for(const html of [render(state),render(state,groups)]){
  assert.match(html,/data-menu-group="finance".*data-competitor-analysis.*data-menu-group="system"/);
  assert.doesNotMatch(html,/data-profit-estimate/);
 }
 assert.deepEqual(groups,[null,system]);
});

test('Missing connections, revoked rights, a different store and Vizyona client yield no analysis entry',()=>{
 const state=workspace('client');
 for(const denied of [workspace('client',false),workspace('client',true,true),{...state,company:3},
  {...state,data:{...state.data,inventoryLayout:{marketplaceChannels:[]}}}]){
  assert.equal(competitorChannels(denied).length,0);
  assert.doesNotMatch(render(denied,[system]),/data-competitor-analysis|data-menu-group="finance"/);
 }
});
