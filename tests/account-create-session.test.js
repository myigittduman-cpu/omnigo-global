import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {workspaceToken,sameWorkspace} from '../public/workspace-context.js';

const source=readFileSync(new URL('../public/customer-account-form.js',import.meta.url),'utf8')
 .replace(/^import .*;\r?\n/gm,'').replace('export async function','async function');
const admin={id:7,role:'admin'};
const session={user:admin,csrf:'synthetic-proof'};

async function fixture({read=()=>session,confirm=()=>{},write=()=>{},user=admin,granted=true,renew=()=>false}={}){
 const state={user,company:4,companies:[{id:4,name:'Example'}]};
 const actions={append(){}},alert={textContent:''},events=[];
 const form={isConnected:true,elements:{password:{value:'draft'}},querySelector:key=>key==='[role=alert]'?alert:actions,reset(){events.push('reset');}};
 const host={querySelector:()=>form};
 const deps={workspaceToken,sameWorkspace,ensureMarketplaceAccess:async()=>true,
  managementGrant:()=>granted,renewMarketplaceAccess:async(id,valid)=>{assert.equal(id,4);assert.ok(valid());events.push('renew');return renew(state);},
  t:text=>text,esc:text=>text,html:parts=>parts.join(''),customerAccountRoleField:()=>'',toast(){},
  bindAccountPassword:(input,group)=>assert.equal(group,actions),document:{createElement:()=>({})},
  confirmMutation:async(path,method)=>{assert.equal(path,'/users');assert.equal(method,'POST');events.push('confirm');confirm(state);},
  api:async(path,method='GET',body,options)=>{
   events.push(method+' '+path);
   if(path==='/me')return read(state);
   assert.equal(method,'POST');assert.equal(path,'/users');assert.equal(options.confirmed,true);
   assert.equal(body.companyId,4);assert.equal(body.websiteOnly,'on');return write();
  },
  setCsrf:value=>{assert.equal(value,session.csrf);events.push('proof');}
 };
 const create=Function(...Object.keys(deps),source+';return createCustomerAccount;')(...Object.values(deps));
 let save;
 await create(state,null,{host,drafts:{track:(target,config)=>{save=config.save;}}});
 return {form,events,alert,submit:save&&(()=>save({companyId:999,websiteOnly:'on'}))};
}

test('Confirmed creation checks the current admin and sends one request for the selected store',async()=>{
 const f=await fixture();
 assert.equal(await f.submit(),true);
 assert.deepEqual(f.events,['confirm','GET /me','proof','POST /users','reset']);
 assert.equal(f.form.elements.password.value,'');
});

test('Client accounts cannot open the management form',async()=>{
 const f=await fixture({user:{...admin,role:'client'}});
 assert.equal(f.submit,undefined);assert.deepEqual(f.events,[]);
});

test('Changed identity, revoked role, renewal, invalid proof and stale store never post a draft',async()=>{
 for(const read of [()=>({...session,user:{...admin,id:8}}),()=>({...session,user:{...admin,role:'client'}}),
  ()=>({...session,user:{...admin,mustChangePassword:true}}),()=>({...session,csrf:''}),
  state=>{state.company=6;return session;},()=>{throw Error('Expired');}]){
  const f=await fixture({read});
  assert.equal(await f.submit(),false);
  assert.deepEqual(f.events,['confirm','GET /me']);assert.equal(f.form.elements.password.value,'draft');
 }
});

test('Cancelled confirmation or store change does not send anything',async()=>{
 for(const confirm of [()=>{throw Object.assign(Error('Cancel'),{cancelled:true});},state=>{state.company=8;}]){
  const f=await fixture({confirm});assert.equal(await f.submit(),false);
  assert.deepEqual(f.events,['confirm']);assert.equal(f.form.elements.password.value,'draft');
 }
});

test('Rejected creation keeps the draft and never retries the mutation',async()=>{
 const f=await fixture({write:()=>{throw Error('Rejected');}});
 assert.equal(await f.submit(),false);assert.equal(f.alert.textContent,'Rejected');
 assert.deepEqual(f.events,['confirm','GET /me','proof','POST /users']);
 assert.equal(f.form.elements.password.value,'draft');
});

test('Revoked management approval blocks creation until the same store is reauthorized',async()=>{
 for(const renew of [()=>false,state=>{state.company=5;return true;}]){
  const f=await fixture({granted:false,renew});
  assert.equal(await f.submit(),false);
  assert.deepEqual(f.events,['confirm','GET /me','proof','renew']);
 }
 const f=await fixture({granted:false,renew:()=>true});
 assert.equal(await f.submit(),true);
 assert.deepEqual(f.events,['confirm','GET /me','proof','renew','POST /users','reset']);
});