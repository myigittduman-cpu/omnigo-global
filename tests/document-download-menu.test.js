import test from 'node:test';
import assert from 'node:assert/strict';
import {bindDocumentDownloadMenu} from '../public/document-download-menu.js';

function menu(id,top){
 const events={};
 const listen=(type,handler)=>{events[type]=handler;};
 const panel={
  id,style:{},hidden:true,offsetWidth:320,scrollHeight:330,
  get offsetHeight(){return Math.min(this.scrollHeight,parseFloat(this.style.maxBlockSize));},
  querySelector:()=>null,contains:target=>target===panel
 };
 const trigger={
  isConnected:true,style:{scrollMarginTop:'4px'},nextElementSibling:panel,closest:()=>trigger,querySelector:()=>null,
  hasAttribute:key=>key==='data-workspace-shortcut-toggle'&&Boolean(id),
  getAttribute:()=>id,setAttribute:(_,value)=>{trigger.expanded=value;},
  getBoundingClientRect:()=>({left:550,top,bottom:top+44}),
  scrollIntoView:({block})=>{assert.equal(block,'nearest');top=Math.max(top,parseFloat(trigger.style.scrollMarginTop));}
 };
 bindDocumentDownloadMenu({
  addEventListener:listen,documentElement:{clientWidth:640,clientHeight:600},
  defaultView:{addEventListener:listen,getComputedStyle:()=>({})},getElementById:()=>panel
 });
 return {panel,trigger,click:()=>events.click({target:trigger}),move:y=>{top=y;events.scroll({target:trigger});}};
}

test('Seller links stay above the button even with more space below and follow page scroll',()=>{
 const {panel,trigger,click,move}=menu('workspace-shortcuts-marketplaces',180);
 click();
 assert.equal(trigger.expanded,'true');
 assert.equal(panel.style.top,'8px');
 assert.equal(panel.style.maxBlockSize,'166px');
 assert.equal(panel.style.left,'312px');
 move(470);
 assert.equal(panel.style.top,'134px');
 panel.scrollTop=80;
 click();
 assert.equal(panel.hidden,true);
 click();
 assert.equal(panel.scrollTop,0);
 move(605);
 assert.equal(trigger.expanded,'false');
 assert.equal(panel.hidden,true);
});

test('Seller links make room before opening near the top edge',()=>{
 const {panel,click,trigger}=menu('workspace-shortcuts-marketplaces',40);
 click();
 assert.equal(panel.style.top,'8px');
 assert.equal(panel.style.maxBlockSize,'88px');
 assert.equal(trigger.style.scrollMarginTop,'4px');
 assert.equal(panel.hidden,false);
});

test('Mailbox and download menus still choose placement from available space',()=>{
 for(const id of ['workspace-shortcuts-mailboxes','']){
  const {panel,click,move}=menu(id,40);
  click();
  assert.equal(panel.style.top,'90px');
  move(510);
  assert.equal(panel.style.top,'174px');
 }
});
