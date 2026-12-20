import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {activeDesktopDialog} from '../public/desktop-dialog.js';
import {beginSaveFeedback,finishSaveFeedback} from '../public/save-feedback.js';

function fixture(){
 let decide=async()=>false;const prompts=[];
 const field={name:'name',type:'text',value:'İlk değer',labels:[]};
 const form={elements:[field],onsubmit:async()=>true,querySelector:()=>null,checkValidity:()=>true};
 const dialog={open:true,contains:item=>item===form,querySelectorAll:()=>[form],addEventListener(){},removeEventListener(){}};
 const document={getElementById:()=>dialog};
 const source=readFileSync(new URL('../public/dialog-drafts.js',import.meta.url),'utf8').replace(/^import .*;\r?\n/gm,'').replaceAll('export ','');
 const api=Function('beginSaveFeedback','finishSaveFeedback','i18nT','confirmPendingChanges','MutationObserver','queueMicrotask','document','activeDesktopDialog',source+';return {watchDialogDrafts,canLeaveDialogDrafts,acceptDialogFieldDefaults};')(
  beginSaveFeedback,finishSaveFeedback,x=>x,async options=>{prompts.push(options);return decide(options);},class{observe(){}disconnect(){}},fn=>fn(),document,activeDesktopDialog);
 form.closest=()=>dialog;api.watchDialogDrafts(dialog,'Firma');
 return {...api,dialog,form,field,prompts,decide:fn=>decide=fn};
}
test('Saving before navigation lets the caller choose the destination without reopening the saved card',async()=>{
 const f=fixture();
 let saves=0;
 f.field.value='New stock card';
 f.form.onsubmit=async event=>{
  assert.equal(event.type,'submit');
  assert.equal(event.detail.saveBeforeLeave,true);
  saves++;return true;
 };
 f.decide(options=>options.save());
 assert.equal(await f.canLeaveDialogDrafts(),true);
 assert.equal(await f.canLeaveDialogDrafts(),true);
 assert.equal(saves,1);
});
test('Ayar sekmesinde kaydetmeden devam değeri geri alır, sonraki değişikliği yine korur',async()=>{
 const f=fixture();f.field.value='Taslak';
 assert.equal(await f.canLeaveDialogDrafts({withinDialog:true}),false);assert.equal(f.field.value,'Taslak');
 f.decide(options=>options.discard());assert.equal(await f.canLeaveDialogDrafts({withinDialog:true}),true);assert.equal(f.field.value,'İlk değer');
 f.field.value='İkinci taslak';f.decide(async()=>false);assert.equal(await f.canLeaveDialogDrafts({withinDialog:true}),false);
});

test('Asenkron şifre önerisi diğer kullanıcı değişikliklerini kaydedilmiş saymaz',async()=>{
 const f=fixture();const password={name:'password',type:'password',value:'',labels:[]};f.form.elements.push(password);
 f.watchDialogDrafts(f.dialog,'Firma');f.field.value='Kullanıcının taslağı';password.value='Example.1*';
 f.acceptDialogFieldDefaults(f.form,['password']);
 assert.equal(await f.canLeaveDialogDrafts(),false);assert.equal(f.prompts.length,1);
 f.field.value='İlk değer';assert.equal(await f.canLeaveDialogDrafts(),true);
});
test('Yeni ilan kanallarının yüklenmesi kendiliğinden taslak oluşturmaz ve önceki girdiyi korur',async()=>{
 const f=fixture();
 f.field.value='Daha önce yazılan ürün adı';
 f.form.elements.unshift({name:'price-n11',type:'text',value:'',labels:[]},
  {name:'listingProvider',type:'checkbox',checked:false,labels:[]});
 f.acceptDialogFieldDefaults(f.form,['categoryId'],{reorder:true});
 assert.equal(await f.canLeaveDialogDrafts(),false);
 f.field.value='İlk değer';
 assert.equal(await f.canLeaveDialogDrafts(),true);
 f.form.elements[1].checked=true;
 assert.equal(await f.canLeaveDialogDrafts(),false);
});
test('Sekmeden önce Kaydet ve devam başarılı değeri korur, hata çıkışı durdurur',async()=>{
 const f=fixture();f.field.value='Kaydedilecek';let writes=0;
 f.form.onsubmit=async()=>{writes++;return false;};f.decide(options=>options.save());
 await assert.rejects(f.canLeaveDialogDrafts({withinDialog:true}),/Kayıt tamamlanamadı/);assert.equal(f.field.value,'Kaydedilecek');assert.equal(writes,1);
 f.form.onsubmit=async()=>{writes++;return true;};assert.equal(await f.canLeaveDialogDrafts({withinDialog:true}),true);assert.equal(f.field.value,'Kaydedilecek');
 assert.equal(await f.canLeaveDialogDrafts({withinDialog:true}),true);assert.equal(writes,2);
});

test('Leaving a listing saves the two related forms once and never invokes publish',async()=>{
 const f=fixture(),shipping={name:'days',type:'number',value:'1',labels:[]};
 let saves=0,published=0,locked=false,ok=false;
 const publish=async()=>{published++;return true;};
 const extra={elements:[shipping],closest:()=>f.dialog,onsubmit:publish};
 const group={busy:()=>locked,save:async()=>{
  saves++;
  if(!ok)return false;
  f.acceptDialogFieldDefaults(f.form,['name']);
  f.acceptDialogFieldDefaults(extra,['days']);
  return true;
 }};
 f.form.onsubmit=publish;
 f.form.listingDraftGuard=extra.listingDraftGuard=group;
 f.dialog.querySelectorAll=()=>[f.form,extra];f.dialog.contains=form=>form===f.form||form===extra;
 f.watchDialogDrafts(f.dialog,'Listing');
 locked=true;
 assert.equal(await f.canLeaveDialogDrafts(),false);
 locked=false;
 shipping.value='2';
 f.decide(options=>options.save());
 assert.equal(await f.canLeaveDialogDrafts(),false);
 assert.equal(shipping.value,'2');assert.equal(saves,1);
 f.field.value='New title';ok=true;
 assert.equal(await f.canLeaveDialogDrafts(),true);
 assert.equal(await f.canLeaveDialogDrafts(),true);
 assert.equal(saves,2);assert.equal(published,0);
});

test('Only the child listing asks before leaving and discard restores fields by name',async()=>{
 const f=fixture(),child={...f.dialog};
 f.form.closest=()=>child;
 f.form.listingDraftGuard={busy:()=>false,save:async()=>false};
 const listing=f.watchDialogDrafts(child,'Listing');
 f.field.value='Unsaved';
 f.form.elements.unshift({name:'brand',type:'text',value:'new',labels:[]});
 assert.equal(await f.canLeaveDialogDrafts(),true);assert.equal(f.prompts.length,0);
 assert.equal(await listing.canLeave({withinDialog:true}),false);assert.equal(f.field.value,'Unsaved');
 f.decide(options=>options.discard());
 assert.equal(await listing.canLeave({withinDialog:true}),true);
 assert.equal(f.field.value,'İlk değer');assert.equal(f.form.elements[0].value,'');
 assert.equal(await listing.canLeave({withinDialog:true}),true);assert.equal(f.prompts.length,2);
});
