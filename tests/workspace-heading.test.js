import test from 'node:test';
import assert from 'node:assert/strict';
import {compactHeading,installWorkspaceHeadings} from '../public/workspace-heading.js';
import {confirmPageEdits,confirmReply,restoreReply,forgetReply,watchPageEdits} from '../public/workspace-page-edits.js';
import {createPageHistory} from '../public/workspace-page-cache.js';
import {bindListingPriceDrafts,listingPriceDraft} from '../public/listing-price-drafts.js';

const stateForTest=()=>({view:'inbox',company:3,user:{id:2,role:'admin'},contextRevision:7});

test('A channel draft is isolated by session, store and card, and never overrides a newer reading',()=>{
 const app={},state=stateForTest();
 bindListingPriceDrafts(app,state);
 const draft=listingPriceDraft(app,3,'sku');
 const price={name:'price',defaultValue:'100',value:'115'};
 const stock={name:'stock',defaultValue:'5',value:'6'};
 assert.equal(draft.save([price,stock]),true);
 price.value='100';stock.value=stock.defaultValue='4';
 assert.equal(listingPriceDraft(app,3,'other').restore([price]),false);
 assert.equal(listingPriceDraft(app,4,'sku').restore([price]),false);
 assert.equal(draft.restore([price,stock]),true);
 assert.equal(price.value,'115');assert.equal(stock.value,'4');
 draft.forget(['price']);price.value='100';
 assert.equal(draft.restore([price]),false);
 price.value='125';draft.save([price]);price.value='100';
 state.contextRevision++;bindListingPriceDrafts(app,state);
 assert.equal(draft.restore([price]),false);
 assert.equal(listingPriceDraft(app,3,'sku').restore([price]),false);
});

test('The compact bar resists bounce and only expands near the top',()=>{
 let compact=false;
 const readings=[0,19,21,20,17,4,3,12,0,-20];
 assert.deepEqual(readings.map(top=>compact=compactHeading(top,compact)),
  [false,false,true,true,true,true,false,false,false,false]);
});

test('Nested tables and the outer page share one heading. A child scroll does not cancel its parent.',()=>{
 const listeners={};
 const doc={defaultView:{addEventListener(){}},addEventListener(name,handler){listeners[name]=handler;}};
 const bar={contains:()=>false,toggleAttribute(name,on){this.compact=on;}};
 const app={ownerDocument:doc,querySelector:()=>bar,isConnected:true,closest:()=>null};
 const table={isConnected:true,closest:selector=>selector==='dialog'?null:app,matches:()=>false};
 let home=0;
 installWorkspaceHeadings(app,()=>home++);
 const scroll=(target,top)=>{target.scrollTop=top;listeners.scroll({target});return bar.compact;};
 assert.equal(scroll(app,100),true);
 assert.equal(scroll(table,45),true);
 assert.equal(scroll(app,0),true);
 assert.equal(scroll(table,2),false);
 const button={closest:()=>null};
 const click=()=>listeners.click({target:{closest:()=>button},preventDefault(){},stopImmediatePropagation(){}});
 click();button.disabled=true;click();
 assert.equal(home,1);
});

test('Returning home removes all previous steps, including a focused landing page',()=>{
 const state=stateForTest(),history=createPageHistory(state);
 const from=history.capture(100,20);
 state.view='orders';history.setFullPage(true);history.commit(from);
 assert.equal(history.previous(()=>true),from);
 history.reset();
 assert.equal(history.fullPage(),false);
 assert.equal(history.previous(()=>true),undefined);
});

function promptFixture(context){
 const previous=globalThis.document;
 context.after(()=>{if(previous)globalThis.document=previous;else delete globalThis.document;});
 const shown=[];
 globalThis.document={
  body:{append(){}},
  createElement(){
   const buttons=new Map(['save','discard','cancel','error'].map(name=>['[data-pending-'+name+']',{focus(){}}]));
   return Object.assign(new EventTarget(),{
    setAttribute(){},remove(){},querySelectorAll:()=>[...buttons.values()],querySelector:key=>buttons.get(key),
    showModal(){shown.push(this);},close(){this.dispatchEvent(new Event('close'));}
   });
  }
 };
 return {shown,click:action=>shown.at(-1).querySelector('[data-pending-'+action+']').onclick()};
}

test('A reply is kept for its own store and question without sending. Cancel and discard protect the prior draft.',async context=>{
 const f=promptFixture(context),state=stateForTest();
 const reply=state.inboxConversation={record:{id:17},draft:'First',files:[{id:6}],requestId:'draft'};
 let leave=confirmReply(state);
 f.click('cancel');assert.equal(await leave,false);assert.equal(reply.draft,'First');
 leave=confirmReply(state);await f.click('save');assert.equal(await leave,true);
 assert.equal(await confirmReply(state),true);assert.equal(f.shown.length,2);
 assert.equal(restoreReply(state,17).draft,'First');assert.equal(restoreReply(state,18),undefined);
 restoreReply(state,17).files.push({id:7});assert.equal(restoreReply(state,17).files.length,1);
 reply.draft='Second';leave=confirmReply(state);await f.click('discard');assert.equal(await leave,true);
 assert.equal(restoreReply(state,17).draft,'First');
 state.company=4;assert.equal(restoreReply(state,17),undefined);
 state.company=3;state.contextRevision++;assert.equal(restoreReply(state,17),undefined);
 state.contextRevision--;forgetReply(state,17);assert.equal(restoreReply(state,17),undefined);
});

test('Repeated back events open a single prompt and row drafts survive only a confirmed save',async context=>{
 const f=promptFixture(context),state=stateForTest();
 const app=Object.assign(new EventTarget(),{querySelectorAll:()=>[]});
 watchPageEdits(app,true,state);
 const row={body:'First reply'};
 state.inboxRowReplies=new Map([[4,row]]);
 const one=confirmPageEdits(app),two=confirmPageEdits(app);
 assert.equal(f.shown.length,1);await f.click('save');
 assert.deepEqual(await Promise.all([one,two]),[true,true]);
 assert.equal(await confirmPageEdits(app),true);assert.equal(f.shown.length,1);
 row.body='Changed reply';const three=confirmPageEdits(app);await f.click('discard');assert.equal(await three,true);
 assert.equal(row.body,'First reply');
 watchPageEdits(app,false,state);
});

test('Pointer focus stays quiet across modal navigation and keyboard focus returns on Tab',()=>{
 const listeners={},flags=new Set();
 const documentElement={setAttribute:key=>flags.add(key),removeAttribute:key=>flags.delete(key)};
 const ownerDocument={documentElement,defaultView:{addEventListener(){}},addEventListener(key,fn){listeners[key]=fn;}};
 installWorkspaceHeadings({ownerDocument},()=>{});
 listeners.pointerdown({pointerType:'touch'});
 assert.ok(flags.has('data-heading-pointer'));
 listeners.keydown({key:'Shift'});
 assert.ok(flags.has('data-heading-pointer'));
 listeners.keydown({key:'Tab'});
 assert.ok(!flags.has('data-heading-pointer'));
});
