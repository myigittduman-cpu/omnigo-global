import test from 'node:test';
import assert from 'node:assert/strict';
import {bindClosingRefresh,visibleClosing} from '../public/month-closing-refresh.js';
import {api} from '../public/api.js';
import {clearPageSnapshots,invalidateTransferPages} from '../public/workspace-page-cache.js';

test('Both closing routes reread a response overtaken by an edit or a remote deletion',async t=>{
 let reads=0;
 t.mock.method(globalThis,'fetch',async url=>{
  reads++;
  if(reads===1){
   if(url.includes('/admin/'))clearPageSnapshots('/admin/month-closing/entries',{companyId:1});
   else invalidateTransferPages(1);
  }
  return Response.json({revenue:reads===1?12500:10000});
 });
 for(const route of ['/admin/month-closing','/overview/monthly-closing']){
  reads=0;
  const result=await api(route+'?company=1&month=2027-01');
  assert.equal(result.revenue,10000);
  assert.equal(reads,2);
 }
});

function fixture(){
 const input={value:'2026-12'},tab={hidden:false};
 const state={valid:true,editing:false,dialog:false,writes:0,enabled:false,html:'',warning:null};
 const requests=[];
 const doc={
  querySelector:selector=>state.dialog&&selector==='dialog[open]'?{}:null,
  createElement:()=>({dataset:{},setAttribute(){},remove(){state.warning=null;}})
 };
 const panel={ownerDocument:doc,closest:()=>tab};
 const form={querySelector:()=>state.editing?input:null,reportValidity:()=>true};
 const result={
  ownerDocument:doc,style:{},childElementCount:0,getBoundingClientRect:()=>({height:0}),
  setAttribute(){},removeAttribute(){},append(node){state.warning=node;},
  querySelector:s=>s==='[data-closing-warning]'?state.warning:null,
  set innerHTML(html){state.html=html;state.writes++;state.warning=null;}
 };
 const {load,reload}=bindClosingRefresh({
  panel,form,input,result,valid:()=>state.valid,select(){},disable(){state.enabled=false;},
  read:(month,signal)=>new Promise((resolve,reject)=>requests.push({month,signal,resolve,reject})),
  render:markup=>({markup,commit(){state.enabled=true;}})
 });
 return {panel,tab,input,requests,state,load,reload,refresh:panel.closingRefresh};
}

test('a saved manual entry supersedes a pending read of the same month',async()=>{
 const {load,reload,requests,state}=fixture();
 const before=load(),after=reload();
 assert.equal(requests[0].signal.aborted,true);
 requests[1].resolve('Saved total');
 assert.equal(await after,true);
 requests[0].resolve('Old total');
 assert.equal(await before,false);
 assert.equal(state.html,'Saved total');
});

test('only a visible bound report owns dashboard updates',()=>{
 const {panel,tab}=fixture(),root={querySelector:()=>panel};
 assert.equal(visibleClosing(root),panel);
 tab.hidden=true;
 assert.equal(visibleClosing(root),null);
 assert.equal(visibleClosing({querySelector:()=>null}),null);
});

test('polling joins neither overlapping requests nor unsubmitted month edits and never redraws identical results',async()=>{
 const {load,refresh,requests,state,input}=fixture();
 const first=load();
 assert.equal(await refresh(),false);
 requests[0].resolve('December');
 assert.equal(await first,true);
 const writes=state.writes;
 const next=refresh();
 assert.equal(state.html,'December');
 assert.equal(await load(),false);
 assert.equal(requests.length,2);
 requests[1].resolve('December');
 assert.equal(await next,true);
 assert.equal(state.writes,writes);
 state.editing=true;
 assert.equal(await refresh(),false);
 state.editing=false;
 input.value='2026-11';
 assert.equal(await refresh(),false);
 assert.equal(requests.length,2);
});

test('late results cannot replace the chosen month or cross workspaces',async()=>{
 const {load,refresh,requests,state,input}=fixture();
 const old=load();
 input.value='2026-11';
 const current=load();
 assert.equal(requests[0].signal.aborted,true);
 requests[1].resolve('November');
 assert.equal(await current,true);
 requests[0].resolve('December');
 assert.equal(await old,false);
 assert.equal(state.html,'November');
 const pending=refresh();
 state.valid=false;
 requests[2].resolve('Another store');
 assert.equal(await pending,false);
 assert.equal(state.html,'November');
});

test('a preview opened mid-refresh retains the exact snapshot',async()=>{
 const {load,refresh,requests,state}=fixture();
 const first=load();
 requests[0].resolve('Original');
 await first;
 const pending=refresh();
 state.dialog=true;
 requests[1].resolve('Changed');
 assert.equal(await pending,false);
 assert.equal(await refresh(),false);
 assert.equal(state.html,'Original');
 assert.equal(requests.length,2);
});

test('network errors keep the table and block stale sharing, while access errors clear it',async()=>{
 const {load,refresh,requests,state}=fixture();
 const first=load();
 requests[0].resolve('Report');
 await first;
 const pending=refresh();
 requests[1].reject(new Error('Offline'));
 assert.equal(await pending,false);
 assert.equal(state.html,'Report');
 assert.ok(state.warning);
 assert.equal(state.enabled,false);
 const retry=refresh();
 requests[2].resolve('Report');
 assert.equal(await retry,true);
 assert.equal(state.warning,null);
 assert.equal(state.enabled,true);
 const denied=refresh();
 requests[3].reject(Object.assign(new Error('Denied'),{status:403}));
 assert.equal(await denied,false);
 assert.doesNotMatch(state.html,/Report/);
 assert.equal(state.enabled,false);
});
