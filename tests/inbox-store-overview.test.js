import test from 'node:test';
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';
import {inboxQuestionList} from '../public/inbox-question-list.js';

test('Phone filters share three columns and grow equally on incomplete rows',()=>{
 const mobile=readFileSync(new URL('../public/inbox.css',import.meta.url),'utf8').split('/* Share the refresh and channel rows')[1];
 assert.match(mobile,/\.inbox-controls-head,\.inbox-status-filters,\.inbox-provider-filters\):not\(\[hidden\]\)\{\s*display:contents!important/);
 assert.match(mobile,/gap:6px/);
 assert.match(mobile,/flex:1 1 calc\(\(100% - 12px\) \/ 3\)/);
 assert.match(mobile,/min-block-size:44px!important/);
 assert.match(mobile,/overflow-wrap:normal/);
});

test('Eligible store questions permit an inline answer without opening administrative details',()=>{
 const row={id:12,threadId:4,provider:'Koçtaş',status:'waiting',title:'Evye',question:'Ölçü < 80?',storeQuestion:true,canMarkRead:false,canInspect:false,canReply:true};
 const view=inboxQuestionList({available:true,items:[row]},{user:{role:'client'}});
 assert.match(view,/Ölçü &lt; 80/);
 assert.match(view,/data-inbox-row-reply="12"/);
 assert.doesNotMatch(view,/data-inbox-thread|data-inbox-read/);
});

test('Store summaries show questions and replies without composing, opening or marking them',()=>{
 const row={provider:'Koçtaş',title:'Evye',question:'Ölçü < 80?',readOnly:true,canMarkRead:false,canInspect:false,canReply:false};
 const view=inboxQuestionList({available:true,items:[
  {...row,status:'waiting'},{...row,status:'answered',replyBody:'Evet, 70 cm.'},
 ]},{user:{role:'client'}});
 assert.match(view,/Ölçü &lt; 80/);
 assert.match(view,/Yanıt bekliyor/);
 assert.match(view,/Evet, 70 cm/);
 assert.doesNotMatch(view,/data-inbox-thread|data-inbox-read|data-inbox-row-reply|textarea|data-selected="true"/);
});
