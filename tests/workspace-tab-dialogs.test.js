import test from 'node:test';
import assert from 'node:assert/strict';
import {createTabDialogs} from '../public/workspace-tab-dialogs.js';
import {activeDesktopDialog,openWorkspacePages,showWorkspacePage} from '../public/desktop-dialog.js';

function setup(context){
 const prior={document:globalThis.document,MutationObserver:globalThis.MutationObserver};
 const main={contains:()=>false,isConnected:true,inert:false};
 const workspace={isConnected:true,querySelector:()=>main};
 const app={scrollTop:0,querySelector:()=>workspace};
 const win={CustomEvent,scrollY:0,scrollTo(){}};
 const doc=Object.assign(new EventTarget(),{
  defaultView:win,body:{append(){}},querySelector:()=>workspace,
  getElementById:id=>id==='app'?app:doc.shared,
  createElement:()=>({
   attachShadow:()=>({append(){}}),remove(){},setAttribute(){},
   replaceWith(dialog){doc.shared=dialog;}
  })
 });
 globalThis.document=doc;
 globalThis.MutationObserver=class {
  constructor(callback){this.callback=callback;}
  observe(){}
  disconnect(){}
 };
 const events=[];
 const tabs=createTabDialogs({doc,onOpen:page=>events.push(page.title),onClose:key=>events.push('close '+key)});
 context.after(()=>{tabs.reset();Object.assign(globalThis,prior);});
 function open(title,selector='.settings-dialog',shared=true){
  const dialog=Object.assign(new EventTarget(),{
   ownerDocument:doc,dataset:{},id:shared?'dialog':'',scrollTop:42,contains:()=>false,
   matches:s=>s.split(',').some(item=>selector.split(' ').includes(item)),
   querySelector:s=>s.includes('#dialogTitle')?{textContent:title}:null,
   style:{setProperty(){},removeProperty(){}},before(spare){doc.shared=spare;},
   replaceWith(other){doc.shared=other;},
   show(){this.open=true;},close(){this.open=false;this.dispatchEvent(new Event('close'));}
  });
  if(shared)doc.shared=dialog;
  return {dialog,mounted:showWorkspacePage(dialog)};
 }
 return {open,main,doc,tabs,events};
}

test('Parked dialog retains its draft, original handlers and scroll without occupying the shared id',async context=>{
 const {open,main,doc,tabs,events}=setup(context);
 const {dialog}=open('Ayarlar');
 dialog.draft='test';
 const key=tabs.active().key,saved=tabs.park();
 assert.equal(main.inert,false);
 assert.equal(tabs.active(),null);
 assert.equal(dialog.open,true);
 assert.equal(doc.shared.id,'dialog');
 assert.notEqual(doc.shared,dialog);
 assert.deepEqual(openWorkspacePages(),[]);
 const gmail=open('E-posta','.gmail-workspace-dialog').dialog;
 const second=tabs.park();
 assert.notEqual(key,second.page.key);
 dialog.scrollTop=0;
 assert.equal(tabs.resume(saved),true);
 assert.equal(doc.shared,dialog);
 assert.equal(dialog.scrollTop,42);
 assert.equal(dialog.draft,'test');
 assert.equal(activeDesktopDialog(),dialog);
 assert.equal(main.inert,true);
 assert.equal(tabs.resume(second),false);
 dialog.canLeaveWorkspace=async()=>false;
 assert.equal(await tabs.close(),false);
 assert.equal(dialog.open,true);
 assert.deepEqual(events,['Ayarlar','E-posta']);
 dialog.canLeaveWorkspace=async()=>true;
 assert.equal(await tabs.close(),true);
 assert.equal(tabs.resume(second),true);
 assert.equal(doc.shared,gmail);
 gmail.close();
 assert.deepEqual(events,['Ayarlar','E-posta','close '+key,'close '+second.page.key]);
 assert.equal(tabs.active(),null);
});

test('Each history tab restores both scroll axes of its own table',context=>{
 const {open,tabs}=setup(context);
 const first=open('Sales','.fiesta-history-dialog').dialog;
 const table={scrollLeft:81,scrollTop:174};
 first.querySelectorAll=selector=>selector==='[data-workspace-tab-scroll]'?[table]:[];
 const sales=tabs.park();
 const second=open('Purchases','.fiesta-history-dialog').dialog;
 const other={scrollLeft:129,scrollTop:33};
 second.querySelectorAll=()=>[other];
 const purchases=tabs.park();
 for(const item of [table,other])item.scrollLeft=item.scrollTop=0;
 assert.equal(tabs.resume(sales),true);
 assert.deepEqual(table,{scrollLeft:81,scrollTop:174});
 assert.deepEqual(other,{scrollLeft:0,scrollTop:0});
 first.close();
 assert.equal(tabs.resume(purchases),true);
 assert.deepEqual(other,{scrollLeft:129,scrollTop:33});
 second.close();
});

test('Home suspends the entire editor stack and restores child drafts before returning to the parent',context=>{
 const {open,main,tabs}=setup(context);
 const parent=open('Settings').dialog;
 parent.isConnected=true;
 const child=open('Editor','.marketplace-editor-dialog',false).dialog;
 child.draft='sample';
 assert.equal(parent.inert,true);
 const saved=tabs.park();
 assert.deepEqual(openWorkspacePages(),[]);
 assert.equal(main.inert,false);
 assert.equal(child.open,true);
 child.scrollTop=0;
 assert.equal(tabs.resume(saved),true);
 assert.deepEqual(openWorkspacePages(),[child,parent]);
 assert.equal(child.scrollTop,42);
 assert.equal(child.draft,'sample');
 assert.equal(parent.inert,true);
 child.close();
 assert.equal(parent.inert,undefined);
 assert.equal(activeDesktopDialog(),parent);
 parent.close();
 assert.equal(main.inert,false);
});

test('Cargo labels stay modal even when sharing a wide notification class',context=>{
 const {open,main,tabs}=setup(context);
 const {dialog,mounted}=open('Kargo etiketi','.event-notification-dialog .cargo-label-dialog',false);
 assert.equal(mounted,false);
 assert.equal(showWorkspacePage(dialog,{resuming:true}),false);
 assert.equal(tabs.active(),null);
 assert.equal(main.inert,false);
 assert.equal(open('Bildirim','.event-notification-dialog',false).mounted,true);
});

test('Compact dialogs remain independent and a scope reset drops marketplace tabs',context=>{
 const {open,tabs,events}=setup(context);
 assert.equal(open('Onay','.action-confirm-dialog',false).mounted,false);
 assert.equal(tabs.active(),null);
 const {dialog}=open('Hepsiburada','.inventory-dialog',false);
 const parked=tabs.park();
 assert.equal(dialog.open,true);
 tabs.reset();
 assert.equal(tabs.resume(parked),false);
 assert.equal(dialog.open,false);
 assert.deepEqual(events,['Hepsiburada']);
 assert.deepEqual(openWorkspacePages(),[]);
});
