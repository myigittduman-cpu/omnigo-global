import {test} from 'node:test';
import assert from 'node:assert/strict';
import {caseDetail,caseAttachmentBadge} from '../public/marketplace-cases.js';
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

test('store mailbox preview requires an exact ticket and matching sender domain',async()=>{
 const {matchingCaseMail}=await import('../public/marketplace-cases.js');
 const item={kind:'support',ticket:'ABC-1234',provider:'n11'};
 const mail={from:'n11 <reply@destek.n11.com>',subject:'Re: [ABC-1234]'};
 assert.ok(matchingCaseMail(item,mail));
 for(const invalid of [{subject:'ABC-12345'},{from:'reply@badn11.com'},{from:'reply@n11.com.example.org'},{labels:['SENT']},{labels:['SPAM']}])
  assert.equal(matchingCaseMail(item,{...mail,...invalid}),false);
 for(const invalid of [{kind:'return'},{ticket:'001" OR is:unread'},{provider:'unknown'}])
  assert.equal(matchingCaseMail({...item,...invalid},mail),false);
});

test('Tracking editors can close or reopen their store cases and preserve earlier waiting states',()=>{
 const editor={...data,reply:true,status:true,allowWaiting:false};
 for(const status of ['open','closed','waiting']){
  const markup=caseDetail(editor,{...row,status});
  assert.doesNotMatch(markup,/name="status" disabled/);
  assert.match(markup,/value="open"/);
  assert.match(markup,/value="closed"/);
  assert.equal(markup.includes('value="waiting"'),status==='waiting');
 }
 assert.match(caseDetail({...editor,allowWaiting:true},{...row,status:'open'}),/value="waiting"/);
});

test('Attachments use scoped links for readers and upload controls for editors',()=>{
 const item={...row,ref:'a'.repeat(36),attachments:[
  {id:'b'.repeat(32),type:'application/pdf',name:'<script>.pdf',size:1024},
  {id:'c'.repeat(32),type:'image/png',name:'photo.png',size:50}
 ]};
 const reader=caseDetail(data,item,4);
 assert.match(reader,/market-cases\/file\?company=4&amp;kind=return&amp;ref=a{36}&amp;id=b{32}/);
 assert.match(reader,/target="_blank" rel="noopener noreferrer"/);
 assert.match(reader,/data-preview="1"/);
 assert.equal(reader.match(/download=1/g).length,2);
 assert.doesNotMatch(reader,/data-picker|data-delete-file|<script>/);
 assert.equal(caseDetail({...data,reply:true},item,4).match(/data-delete-file=/g).length,2);
 assert.match(caseDetail({...data,reply:true},item,4),/data-picker/);
 assert.match(caseDetail(data,null,4),/data-choose/);
});

test('Case list counts current attachments only, not deleted files in history',()=>{
 assert.equal(caseAttachmentBadge(row),'');
 assert.equal(caseAttachmentBadge({attachments:[],history:[{attachmentIds:['old']}]}),'');
 for(const n of [1,2,30]){
  const badge=caseAttachmentBadge({attachments:Array(n).fill({})});
  assert.ok(badge.includes('aria-label="'+n+' ekli dosya"'));
  assert.match(badge,/type="button" data-files-row="0".*aria-haspopup="dialog"/);
  assert.ok(badge.includes('</svg>'+n+'</button>'));
 }
});
