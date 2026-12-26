import test from 'node:test';
import assert from 'node:assert/strict';
import {deliveryLogos} from '../public/delivery-logos.js';
import {bindDocumentShare} from '../public/document-share.js';
import {documentOutputActions} from '../public/document-output-actions.js';
import {bindDocumentDownloadMenu} from '../public/document-download-menu.js';

test('Automatic PDF share starts before XLSX and stops preparing when the dialog closes',async()=>{
 for(const closed of [true,false]){
  const buttons=['pdf','xlsx'].map(prepareShare=>({dataset:{prepareShare}}));
  const container={querySelectorAll:()=>buttons,querySelector:()=>({})};
  const events=[];
  let active=true,finish;
  const sharing=new Promise(resolve=>{finish=resolve;});
  const createFile=async type=>{events.push(type);return {filename:'Raporum.'+type,blob:new Blob([type])};};
  const env={File,navigator:{canShare:()=>true,userActivation:{isActive:true},share:async()=>{events.push('share');await sharing;}}};
  const job=bindDocumentShare(container,{current:()=>active,createFile,sharePdfOnOpen:true},env);
  await new Promise(resolve=>setImmediate(resolve));
  assert.deepEqual(events,['pdf','share']);
  assert.ok(buttons[1].disabled);await buttons[1].onclick();
  active=!closed;finish();await job.ready;
  assert.deepEqual(events,closed?['pdf','share']:['pdf','share','xlsx']);
  if(active)assert.equal(buttons[1].disabled,false);
 }
});

test('Delivery and carrier branding requests are parallel and scoped to the selected company',async()=>{
 const images=[];
 const before={Image:globalThis.Image,document:globalThis.document,location:globalThis.location};
 try{
  globalThis.Image=class{naturalWidth=200;naturalHeight=90;set src(url){images.push({url,complete:()=>this.onload()});}};
  globalThis.location={origin:'https://example.test'};
  globalThis.document={createElement:()=>({getContext:()=>({drawImage(){}}),toDataURL:()=>'data:image/png;base64,AAA'})};
  const job=deliveryLogos({companyId:8,sender:{hasLogo:true,brandingVersion:6},
   orders:['idefix','n11','n11','Hepsiburada'].map(provider=>({provider}))});
  const count=images.length;
  for(const image of images){image.complete();await new Promise(resolve=>setImmediate(resolve));}
  const result=await job;
  assert.equal(count,4);assert.equal(images.length,4);
  assert.ok(images.some(({url})=>url.endsWith('company=8&v=6')));
  assert.deepEqual(Object.keys(result).sort(),['Hepsiburada','carriers','idefix','n11','sender']);
 }finally{Object.assign(globalThis,before);}
});

test('Output hints load only static resources on intent, deduplicate and respect Save-Data',()=>{
 const html=documentOutputActions({print:{attr:'data-print'},share:{attr:'data-share'},pdf:{attr:'data-pdf'},excel:{attr:'data-excel'}});
 for(const kind of ['print','share','pdf','excel'])assert.ok(html.includes('data-output-kind="'+kind+'"'));
 for(const saveData of [false,true]){
  const requested=[],events={};
  const root={head:{append:link=>requested.push(link.href)},createElement:()=>({}),
   defaultView:{navigator:{connection:{saveData}},addEventListener(){}},
   addEventListener(type,fn){(events[type]??=[]).push(fn);}};
  bindDocumentDownloadMenu(root);
  assert.equal(requested.length,0);
  const target={closest:()=>({dataset:{outputKind:'share'},matches:()=>false,hasAttribute:()=>true})};
  for(const type of ['pointerover','pointerdown','focusin'])for(const fn of events[type]??[])fn({target});
  assert.equal(requested.length,saveData?0:3);
  assert.ok(requested.every(path=>path.endsWith('.js')&&!path.includes('/api/')));
 }
});
