import test from 'node:test';
import assert from 'node:assert/strict';
import {conversationMarkup} from '../public/inbox-conversation.js';
import {inboxQuestionProviderButtons,inboxQuestionList,selectedQuestionProvider} from '../public/inbox-question-list.js';
import {activeReplyState,replyDeliveryFeedback,watchReplyDelivery} from '../public/inbox-reply-delivery.js';
import {inboxStatusFilters} from '../public/inbox-status.js';

const job={id:'job',kind:'reply',state:'source_answered',provider:'Hepsiburada',created:'2026-11-20T10:20:00Z',error:'Önceki hata metni'};
const row={id:10,threadId:4,provider:job.provider,created:job.created,title:'Ürün',question:'Örnek soru',status:'answered',replyState:job.state,replyError:job.error};
const data={available:true,items:[row],jobs:[job],total:1};
const state={user:{id:10},company:1,inboxProvider:'hepsiburada',inboxData:data,data:{channels:[{name:job.provider}]}};
const record={id:row.threadId,provider:job.provider,status:'answered',canReply:false,replySupported:true,
 data:{questionStatus:1,recipients:[]},messages:[],jobs:[job]};
const oldError=/Önceki hata metni|Gönderilemedi|Yeniden dene|Yanıtınız gönderildi/;

test('Yanıtlanan sorunun satırı pazaryeri sonucunu ve inceleme eylemini gösterir',()=>{
 const list=inboxQuestionList(data,state);
 assert.match(list,/inbox-reply-badge--confirmed">Onaylandı/);
 assert.match(list,/>İncele</);
 assert.doesNotMatch(list,oldError);
 assert.doesNotMatch(list,/badge--problem|>Yanıtla</);
});

test('Konuşma eski hata veya onay formu göstermeden bu denemeden gönderim yapılmadığını açıklar',()=>{
 const markup=conversationMarkup({record});
 assert.match(markup,/Pazaryerinde yanıtlandı/);
 assert.match(markup,/Bu denemeden yeni yanıt gönderilmedi\./);
 assert.match(markup,/<textarea[^>]*disabled/);
 assert.doesNotMatch(markup,oldError);
 assert.doesNotMatch(markup,/data-resolve-inbox-job/);
});

test('Son mesaj işlemleri hiçbir soru sekmesinde gösterilmez',async()=>{
 globalThis.document={createElement:()=>({}),head:{append(){}}};
 let inboxContent;
 try { ({inboxContent}=await import('../public/inbox.js')); }
 finally { delete globalThis.document; }
 for(const inboxStatus of ['waiting','answered','approval_pending','rejected']){
  const markup=inboxContent({...state,inboxStatus});
  assert.doesNotMatch(markup,/inbox-jobs|Son mesaj işlemleri|Bu denemeden yeni yanıt gönderilmedi/);
 }
});

test('Gönderim takibi salt okunur sorgudan sonra doğru durumu bir kez bildirip durur',async t=>{
 let queued,completed=0;
 t.mock.method(globalThis,'setTimeout',fn=>{assert.equal(queued,undefined);queued=fn;return 1;});
 const requests=t.mock.method(globalThis,'fetch',async(path,opts)=>{
  assert.equal(path,'/api/inbox/threads/4?company=1');
  assert.equal(opts.method,'GET');
  return {ok:true,json:async()=>record};
 });
 assert.equal(activeReplyState('source_answered'),false);
 assert.deepEqual(replyDeliveryFeedback('source_answered'),{kind:'info',message:'Pazaryerinde yanıtlandı. Bu denemeden yeni yanıt gönderilmedi.'});
 watchReplyDelivery(state,row.threadId,job.id,{onUpdate(actual){assert.deepEqual(actual,record);completed++;},onTimeout:()=>assert.fail('unexpected timeout')});
 const first=queued;queued=undefined;await first();
 assert.equal(completed,1);assert.equal(requests.mock.callCount(),1);assert.equal(queued,undefined);
});

test('Gerçek başarısız, bekleyen ve onaylanan gönderimler eski anlamlarını korur',()=>{
 assert.match(replyDeliveryFeedback('failed').message,/gönderilemedi/);
 assert.equal(activeReplyState('verifying'),true);
 assert.equal(replyDeliveryFeedback('confirmed_sent').kind,'success');
 const failedJob={...job,state:'failed'};
 assert.match(conversationMarkup({record:{...record,jobs:[failedJob]}}),/Önceki hata metni/);
 const open=conversationMarkup({record:{...record,status:'waiting',canReply:true,data:{questionStatus:0,recipients:[]}}});
 assert.doesNotMatch(open,/<textarea[^>]*disabled/);
});

test('Pazaryeri sorusu satırdan yanıtlanır ve kuyrukta metin düzenlemeye kapanır',()=>{
 const waiting={...row,canReply:true,status:'waiting',replyState:undefined,question:'Satır 1\n<satır 2>',title:'Ürün <Model>',expiresAt:'2026-11-24T14:28:00+03:00'};
 const list=items=>inboxQuestionList({...data,items},state);
 const form=list([waiting]);
 assert.match(form,/<th scope="col">Yanıtlar<\/th>/);
 assert.match(form,/<form[^>]*data-inbox-row-reply="10"[\s\S]*<textarea[^>]*maxlength="2000"[\s\S]*type="submit">Yanıtla/);
 assert.match(form,/Satır 1\n&lt;satır 2&gt;<\/span><button[^>]*class="table-copy-button[^"]*"[^>]*data-inbox-message-copy=/);
 assert.match(form,/Ürün &lt;Model&gt;<\/span><button[^>]*class="table-copy-button inbox-message-copy"[^>]*data-inbox-product-copy="&quot;Ürün &lt;Model&gt;&quot;"/);
 assert.match(form,/class="inbox-row-reply-footer"[\s\S]*Son yanıt tarihi[\s\S]*class="inbox-row-action-line"[\s\S]*Yanıtla[\s\S]*İncele/);
 assert.doesNotMatch(list([{...waiting,title:'Ürün adı bekleniyor'}]),/data-inbox-product-copy/);
 assert.doesNotMatch(form,/data-copyable-table/);
 const queued={...waiting,status:'approval_pending',canReply:false,replyState:'running',replyError:'',replyBody:'İlk satır\n<ikinci satır>'};
 const pending=list([queued]);
 assert.doesNotMatch(pending,/<textarea/);
 assert.match(pending,/class="inbox-locked-reply"[^>]*>İlk satır\n&lt;ikinci satır&gt;<\/div>/);
 assert.match(pending,/role="status" data-reply-state="running" title="Gönderiliyor"[\s\S]*Gönderim sırada/);
 assert.doesNotMatch(pending,/type="submit"/);
 const detail=conversationMarkup({record:{...record,canReply:false,replyBody:queued.replyBody,jobs:[{...job,state:'running'}]}});
 assert.match(detail,/<textarea[^>]*disabled hidden/);
 assert.match(detail,/class="inbox-locked-reply"[^>]*>İlk satır\n&lt;ikinci satır&gt;<\/div>/);
 const rejected=list([{...waiting,canInspect:false,canReply:false,status:'rejected'}]);
 assert.doesNotMatch(rejected,/data-inbox-(?:message|product)-copy|data-inbox-row-reply|satır 2/);
 assert.match(rejected,/inbox-reply-badge--problem">Reddedildi/);
 const retry=conversationMarkup({record:{...record,status:'rejected',canReply:true,jobs:[{...job,state:'cancelled'}]}});
 assert.match(retry,/Yeni yanıtınızı aşağıya yazabilirsiniz/);
 assert.doesNotMatch(retry,/<textarea[^>]*disabled/);
});

test('Üç durumdaki yanıt kutuları pasif kalır ve rozetler sağ alt işlem satırına gider',()=>{
 for(const [status,label] of [['answered','Onaylandı'],['approval_pending','Gönderim sırada'],['rejected','Reddedildi']]){
  const markup=inboxQuestionList({...data,items:[{...row,status,replyState:undefined,replyBody:'Örnek <yanıt>'}]},state);
  assert.match(markup,/inbox-locked-reply[^>]*>Örnek &lt;yanıt&gt;<\/div>/);
  assert.doesNotMatch(markup,/<textarea/);
  assert.ok(markup.indexOf('inbox-locked-reply')<markup.indexOf('inbox-row-reply-footer'));
  assert.match(markup,new RegExp('inbox-row-action-line[\\s\\S]*'+label+'[\\s\\S]*İncele'));
 }
 assert.match(inboxQuestionList({...data,items:[{...row,replyBody:undefined}]},state),/Yanıt metni alınamadı\./);
});

test('Pazaryeri düğmeleri açık sekme yerine mağazadaki yanıtsız soruları gösterir',()=>{
 const base={...state,data:{channels:[{name:'n11'},{name:'Hepsiburada'}]},inboxProvider:'n11',
  inboxData:{items:[],providerCounts:{n11:134,hepsiburada:78},waitingProviderCounts:{n11:2,hepsiburada:0}}};
 const buttons=inboxQuestionProviderButtons({...base,inboxStatus:'answered'});
 assert.equal(buttons,inboxQuestionProviderButtons({...base,inboxStatus:'rejected'}));
 assert.match(buttons,/n11<span class="inbox-provider-count">2<\/span>/);
 assert.doesNotMatch(buttons,/134|78|Hepsiburada<span class="inbox-provider-count"/);
});

test('Eklenen mağazalar çalışma alanından gelir ve hazır olmayan servis açıklanır',()=>{
 const workspace={...state,data:{channels:[{name:'n11'}],directQuestionSources:[
  {key:'ciceksepeti',name:'Çiçeksepeti',status:'available'},
  {key:'mediamarkt',name:'MediaMarkt Türkiye',status:'unsupported'},
  {key:'future',name:'Yeni Pazaryeri',status:'not_configured'},
 ]},inboxProvider:'mediamarkt',inboxData:{items:[]}};
 const options=inboxQuestionProviderButtons(workspace);
 assert.match(options,/data-inbox-provider-filter="ciceksepeti"[^>]*>Çiçeksepeti/);
 assert.match(options,/data-inbox-provider-filter="mediamarkt" aria-pressed="true">MediaMarkt Türkiye/);
 assert.match(options,/data-inbox-provider-filter="future"[^>]*>Yeni Pazaryeri/);
 assert.match(inboxQuestionList({...data,items:[]},workspace),/soru aktarımı henüz desteklenmiyor/);
 assert.match(inboxQuestionList({...data,items:[]},{...workspace,inboxProvider:'future'}),/API bilgileri bekleniyor/);
 assert.equal(selectedQuestionProvider({...workspace,data:{channels:[{name:'n11'}],directQuestionSources:[]}}),'n11');
});

test('Onaylanan solda başlar ve yalnız incelenmemiş ret varsa düğme uyarı alır',()=>{
 const withRejection=inboxStatusFilters({...state,inboxData:{rejectedCount:1}});
 assert.match(withRejection,/Onaylanan<\/button>[\s\S]*Onay bekleyen<\/button>[\s\S]*data-inbox-rejection-alert>Reddedildi<\/button>/);
 assert.doesNotMatch(withRejection,/data-inbox-status="waiting"/);
 assert.doesNotMatch(inboxStatusFilters({...state,inboxData:{rejectedCount:0}}),/data-inbox-rejection-alert/);
 const approved=inboxQuestionList({...data,items:[{...row,replyState:undefined,replyError:undefined}]},state);
 assert.match(approved,/inbox-reply-badge--confirmed">Onaylandı/);
});
