import {test} from 'node:test';
import assert from 'node:assert/strict';
import {caseDetail} from '../public/marketplace-cases.js';
import {returnsView} from '../public/returns-view.js';
const data={providers:{n11:'n11'},status:false,create:true,reply:false};
const row={version:1,provider:'n11',ticket:'003',orderNumber:'123',kind:'return',status:'waiting',subject:'<script>',history:[{author:'<img>',note:'<iframe>',status:'open',event:'response'}],damage:'<svg>'};
test('read-only case history is escaped and not editable',()=>{
 const markup=caseDetail(data,row);
 assert.doesNotMatch(markup,/<script|<img|<iframe|<svg|<form/);
 assert.match(markup,/&lt;iframe&gt;/);
 assert.match(markup,/Pazaryeri yanıtı/);
});
test('actions are scoped by case version and status permission',()=>{
 assert.match(caseDetail(data,null),/name="ticket"/);
 const markup=caseDetail({...data,reply:true},row);
 assert.match(markup,/name="status" disabled/);
 for(const field of ['damage','report','claim','outcome'])assert.ok(markup.includes(`name="${field}"`));
});
test('returns drilldown requires support access',()=>{
 const model={provider:'all',status:'all',search:'',page:0,data:{items:[{...row,provider:'n11',type:'return',statusLabel:'Yeni',group:'pending'}],total:1,sources:[]}};
 assert.doesNotMatch(returnsView(model),/data-return-case/);
 assert.match(returnsView({...model,marketCases:true}),/data-return-case="0"/);
});
