import test from 'node:test';
import assert from 'node:assert/strict';
import {createMailDraftGuard} from '../public/gmail-workspace.js';

const workspace=()=>({user:{id:1},company:1,contextRevision:1});
function editor(state,{account='test@example.invalid',box='shared',message=null}={}){
 const fields=(message?['body']:['to','subject','body']).map(name=>({name,value:''}));
 const form={isConnected:true,querySelectorAll:()=>fields,submit:()=>assert.fail('Navigation must never submit mail')};
 const scope=[form,account,box,message];
 let choice='save',prompts=0;
 const guard=createMailDraftGuard(state,()=>true,async options=>{
  prompts++;
  assert.match(options.changes[0],/taslak/);
  assert.ok(options.current());
  return choice==='stay'?false:options[choice]();
 });
 const restored=guard.restore(...scope);
 return {guard,scope,restored,inputs:Object.fromEntries(fields.map(field=>[field.name,field])),
  prompts:()=>prompts,choose:value=>choice=value};
}

test('A new message is retained only in the current mail account, mailbox and workspace',async()=>{
 const state=workspace(),first=editor(state);
 first.inputs.to.value='incomplete@';
 first.inputs.subject.value='Private draft';
 first.inputs.body.value='Line 1\nLine 2';
 assert.equal(await first.guard.canLeave(),true);
 assert.equal(await first.guard.canLeave(),true);assert.equal(first.prompts(),1);
 assert.equal(editor(state,{account:'other@example.invalid'}).restored,false);
 assert.equal(editor(state,{box:'personal'}).restored,false);
 assert.equal(editor(state,{message:'1'}).restored,false);
 assert.equal(editor(workspace()).restored,false);
 const reopened=editor(state);
 assert.equal(reopened.inputs.to.value,'incomplete@');
 assert.equal(reopened.inputs.subject.value,'Private draft');
 assert.equal(reopened.inputs.body.value,'Line 1\nLine 2');
 assert.ok(!JSON.stringify(state).includes('Private draft'));
 state.contextRevision++;
 assert.equal(await reopened.guard.canLeave(),false);
 assert.equal(editor(state).restored,false);
});

test('Cancel stays on the draft, discard preserves a prior draft and clearing removes it',async()=>{
 const state=workspace(),first=editor(state,{message:'one'});
 first.inputs.body.value='Saved';
 assert.equal(await first.guard.canLeave(),true);
 assert.equal(editor(state,{message:'two'}).restored,false);
 const next=editor(state,{message:'one'});
 next.inputs.body.value='Another edit';
 next.choose('stay');
 assert.equal(await next.guard.canLeave(),false);
 assert.equal(next.inputs.body.value,'Another edit');
 next.choose('discard');assert.equal(await next.guard.canLeave(),true);
 assert.equal(next.inputs.body.value,'Saved');
 next.choose('save');next.inputs.body.value='';
 assert.equal(await next.guard.canLeave(),true);
 assert.equal(editor(state,{message:'one'}).restored,false);
});

test('Sending blocks navigation, failure preserves the draft and success clears only that reply',async()=>{
 const state=workspace(),first=editor(state,{message:'first'}),second=editor(state,{message:'second'});
 first.inputs.body.value='First';second.inputs.body.value='Second';
 await first.guard.canLeave();await second.guard.canLeave();
 assert.equal(first.guard.beginSend(...second.scope),false);
 assert.equal(first.guard.beginSend(...first.scope),true);
 assert.equal(await first.guard.canLeave(),false);
 first.guard.finishSend(false);
 assert.equal(editor(state,{message:'first'}).inputs.body.value,'First');
 assert.equal(first.guard.beginSend(...first.scope),true);
 first.guard.finishSend(true);
 assert.equal(editor(state,{message:'first'}).restored,false);
 assert.equal(editor(state,{message:'second'}).inputs.body.value,'Second');
});
