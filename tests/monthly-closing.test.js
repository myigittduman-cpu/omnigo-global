import test from 'node:test';import assert from 'node:assert/strict';
import {closingResult,bindMonthlyClosing} from '../public/monthly-closing.js';
import {overviewSectionOptions,overviewSections} from '../public/overview-sections.js';
import {api as demoApi} from '../public/demo/api.js';

test('Ay Kapanışı yalnız tanıtım demosundan kaldırılır; gerçek mağazalarda kalır',async()=>{
 const data=await demoApi('/dashboard');assert.equal(data.publicDemo,true);
 for(const role of ['admin','client']){
  const state={user:{role},company:900001,data,overviewSections:{company:900001,tab:'closing'}};
  assert.ok(!Object.hasOwn(overviewSectionOptions(state),'closing'));
  const markup=overviewSections(state,{summary:'Özet içeriği',sales:''});
  assert.doesNotMatch(markup,/overview-tab-closing|data-closing-form/);
  assert.match(markup,/id="overview-tab-summary"[^>]*aria-selected="true"/);
  const live={...state,data:{...data,publicDemo:false}};
  assert.ok(Object.hasOwn(overviewSectionOptions(live),'closing'));
 }
});
test('Ay kapanışı mevcut genel bakış yetkisinin içinde kalır',()=>{
 const state={user:{role:'admin'},data:{workspaceAccess:{overviewSections:['summary','top']}}};
 assert.deepEqual(Object.keys(overviewSectionOptions(state)),['summary','closing','top']);state.data.workspaceAccess.overviewSections=['top'];assert(!Object.hasOwn(overviewSectionOptions(state),'closing'));
});
test('Tablo yalnız sunucunun izin verdiği sütunları yazar; eksik kayıt sıfır sayılmaz',()=>{
 const data={fields:['salesOrders'],from:'2026-11-01',to:'2026-11-30',partial:true,rows:[{channel:'<script>',state:'unavailable',message:'Bekleniyor',salesOrders:null,turnoverCents:12345}],totals:{salesOrders:null,turnoverCents:12345}};
 const html=closingResult(data);assert.match(html,/&lt;script&gt;/);assert.doesNotMatch(html,/12345|Toplam ciro|₺/);assert.match(html,/Aktarılmış toplam/);assert.match(html,/—/);
});
test('Form yazarken aramaz; yalnız gönderim ve ilk sekme açılışı yükler',()=>{let input={value:'',max:''};let form={querySelector:()=>input,isConnected:true};let result={};let root={querySelector:q=>q.includes('form')?form:result};const load=bindMonthlyClosing(root,{company:1,view:'overview'});assert.equal(typeof form.onsubmit,'function');assert.equal(input.oninput,undefined);assert.equal(input.onchange,undefined);assert.equal(typeof load,'function');});
