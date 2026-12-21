import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {transferStartFeedback} from '../public/customer-transfer-plan.js';
import {saveFeedbackFor} from '../public/save-feedback-policy.js';
import {sourceAnsweredLabel} from '../public/inbox-reply-delivery.js';
import {transferContents,transferTable} from '../public/transfer-status.js';
import {loadingState,contentError} from '../public/content-state.js';
import {tableSizeControl} from '../public/table-size.js';
import {paginationButtons} from '../public/pagination-controls.js';
import {esc,platform} from '../public/ui.js';

import {pageSnapshot} from '../public/workspace-page-cache.js';

const source=name=>readFileSync(new URL(`../public/${name}.js`,import.meta.url),'utf8').replace(/^import .*;\r?\n/gm,'').replaceAll('export ','');
const fixture=(name,bindings,fn)=>Function(...Object.keys(bindings),source(name)+`;return ${fn};`)(...Object.values(bindings));
const t=value=>value;

function reportFixture(context,card){
 const calls=[];
 const element=(parentElement=null)=>({
  scrollTop:0,scrollLeft:0,parentElement,innerHTML:'',textContent:'',
  setAttribute(key,value){this[key]=value;},removeAttribute(key){delete this[key];},
 });
 const background=element(),dialog=element(background),panel=element(dialog),table=element(panel);
 dialog.matches=()=>false;
 table.closest=selector=>selector==='dialog'?dialog:null;
 const tabs=['completed','incomplete'].map(transferGroup=>({...element(),dataset:{transferGroup}}));
 const badge=element(),pages=element(),note=element(),error=element();
 const controls={'[data-transfer-table]':table,'[data-transfer-pages]':pages,'[data-transfer-note]':note,'[data-transfer-error]':error};
 const content={...element(),querySelector:selector=>controls[selector],querySelectorAll:()=>tabs,addEventListener(){}};
 const mount=fixture('transfer-status',{
  document:{hidden:false,querySelector:()=>true},loadingState,contentError,paginationButtons,tableSizeControl,esc,platform,
  confirmAction:async()=>true,setTimeout:()=>0,clearTimeout:()=>{},
  api(path,method,body,options){
   const pending=Promise.withResolvers();
   calls.push({...pending,path,method,body,signal:options?.signal});
   return pending.promise;
  },
 },'mountTransferStatus');
 const report=mount({classList:{add(){}},querySelector:()=>badge},{company:5,card,content,current:()=>true,visible:()=>true});
 context.after(report.dispose);
 const click=(attr,value)=>content.onclick({target:{closest:selector=>selector==='[data-transfer-'+attr+']'
  ?{dataset:{['transfer'+attr[0].toUpperCase()+attr.slice(1)]:String(value)}}:null}});
 return {calls,report,click,background,dialog,panel,table,tabs,badge,pages,note,error};
}
const reportPage=(page,sku='A',state='succeeded')=>({page,pages:5,pending:2,items:[{
 requestId:'req',created:1700000000000,sku,lines:[{provider:'n11',state,retryable:state==='failed'}],
}]});

test('Aktarım sayfa boyutu grubu korur, ilk sayfaya döner ve sonraki isteğe taşınır',async context=>{
 const f=reportFixture(context);
 f.report.open();
 f.calls[1].resolve(reportPage(0));await Promise.resolve();
 await f.click('group','incomplete');f.calls[2].resolve(reportPage(0));await Promise.resolve();
 await f.click('page',2);f.calls[3].resolve(reportPage(2));await Promise.resolve();
 assert.match(f.pages.innerHTML,/data-table-size/);
 f.pages.onchange({target:{matches:()=>true,value:'100'}});
 assert.match(f.calls[4].path,/page=0&group=incomplete&pageSize=100$/);
 f.calls[4].resolve(reportPage(0));await Promise.resolve();
 await f.click('page',1);
 assert.match(f.calls[5].path,/page=1&group=incomplete&pageSize=100$/);
});

test('Aktarım sekmeleri tamamlananlarla açılır, yalnız ayrıntı sorgusu grupludur',async context=>{
 assert.match(transferContents,/data-transfer-group="completed" aria-pressed="true">Aktarım Tamamlananlar/);
 assert.match(transferContents,/data-transfer-group="incomplete" aria-pressed="false">Aktarım Tamamlanamayanlar/);
 const f=reportFixture(context,'a'.repeat(64));
 const base='/inventory/transfer-status?company=5&card='+'a'.repeat(64);
 assert.equal(f.calls[0].path,base);
 f.report.open();
 assert.ok(f.calls[0].signal.aborted);
 assert.equal(f.calls[1].path,base+'&page=0&group=completed');
 f.calls[1].resolve(reportPage(0));
 await Promise.resolve();
 assert.equal(f.badge.textContent,'2');
 assert.doesNotMatch(f.table.innerHTML,/Ürün\/SKU/);
 await f.click('group','incomplete');
 assert.equal(f.calls[2].path,base+'&page=0&group=incomplete');
 assert.deepEqual(f.tabs.map(tab=>tab['aria-pressed']),['false','true']);
 const data=reportPage(0,'A','failed');
 data.items[0].lines.push({provider:'idefix',state:'queued'});
 f.calls[2].resolve(data);
 await Promise.resolve();
 assert.match(f.table.innerHTML,/Sırada[\s\S]+Aktarılamadı/);
 assert.match(f.table.innerHTML,/data-transfer-reason="req\|n11"/);
 assert.match(f.table.innerHTML,/data-transfer-retry="req\|n11"/);
 f.report.close();
 const poll=f.report.refresh();
 assert.equal(f.calls[3].path,base);
 f.calls[3].resolve({pending:0});
 await poll;
 assert.equal(f.badge.hidden,true);
});

test('Aktarım sayfası son tıklamayı gösterir, gezinme liste başına döner, otomatik okuma konumu korur',async context=>{
 const f=reportFixture(context);
 f.report.open();
 f.calls[1].resolve(reportPage(0));
 await Promise.resolve();
 for(const node of [f.table,f.panel,f.dialog,f.background]){node.scrollTop=270;node.scrollLeft=51;}
 await f.click('page',1);
 await f.click('page',2);
 assert.ok(f.calls[2].signal.aborted);
 f.calls[3].resolve(reportPage(2,'SON SAYFA'));
 f.calls[2].resolve(reportPage(1,'GEÇ GELEN'));
 await Promise.resolve();
 assert.match(f.table.innerHTML,/SON SAYFA/);
 assert.doesNotMatch(f.table.innerHTML,/GEÇ GELEN/);
 assert.equal(f.table.inert,false);
 assert.deepEqual([f.table,f.panel,f.dialog,f.background].map(node=>node.scrollTop),[0,0,0,270]);
 assert.equal(f.background.scrollLeft,51);
 for(const node of [f.table,f.panel,f.dialog]){node.scrollTop=165;node.scrollLeft=43;}
 const refresh=f.report.refresh();
 f.calls[4].resolve(reportPage(2,'GÜNCEL'));
 await refresh;
 assert.match(f.table.innerHTML,/GÜNCEL/);
 for(const node of [f.table,f.panel,f.dialog])assert.deepEqual([node.scrollTop,node.scrollLeft],[165,43]);
 await f.click('group','incomplete');
 f.calls[5].resolve(reportPage(0,'KAYIT','checking'));
 await Promise.resolve();
 assert.equal(f.dialog.scrollTop,0);
 assert.equal(f.background.scrollTop,270);
 assert.match(f.table.innerHTML,/Doğrulanıyor/);
});

test('Dar yatay ekranda ilk satır için yer yoksa yalnız aktarım penceresi tablo başına kayar',async context=>{
 const f=reportFixture(context);
 f.dialog.matches=selector=>selector==='.transfer-status-dialog[data-workspace-page]';
 f.dialog.getBoundingClientRect=()=>({top:211});
 f.dialog.clientTop=0;
 f.dialog.clientHeight=179;
 f.table.getBoundingClientRect=()=>({top:335});
 f.table.querySelector=selector=>selector==='tbody tr'?{getBoundingClientRect:()=>({top:375})}:null;
 f.background.scrollTop=230;
 f.report.open();
 f.calls[1].resolve(reportPage(0));
 await Promise.resolve();
 await f.click('page',1);
 f.calls[2].resolve(reportPage(1));
 await Promise.resolve();
 assert.deepEqual([f.dialog.scrollTop,f.table.scrollTop,f.background.scrollTop],[124,0,230]);
 f.dialog.scrollTop=70;
 const refresh=f.report.refresh();
 f.calls[3].resolve(reportPage(1,'YENİ'));
 await refresh;
 assert.equal(f.dialog.scrollTop,70);
 f.dialog.clientHeight=212;
 await f.click('page',2);
 f.calls[4].resolve(reportPage(2));
 await Promise.resolve();
 assert.equal(f.dialog.scrollTop,0);
});

test('Aktarım sekmesi hatasında eski grubun satırları temizlenir ve aynı sorgu yinelenebilir',async context=>{
 const f=reportFixture(context);
 f.report.open();
 await f.click('group','incomplete');
 f.calls[2].reject(new Error('Bağlantı hatası'));
 f.calls[1].resolve(reportPage(0,'ÖNCEKİ GRUP'));
 await Promise.resolve();
 assert.match(f.table.innerHTML,/Bağlantı hatası/);
 assert.doesNotMatch(f.table.innerHTML,/ÖNCEKİ GRUP/);
 assert.equal(f.table.inert,false);
 await f.click('refresh','');
 assert.equal(f.calls[3].path,f.calls[2].path);
 f.calls[3].resolve(reportPage(0,'YENİ GRUP','failed'));
 await Promise.resolve();
 await f.click('page',1);
 f.calls[4].reject(new Error('Sayfa açılmadı'));
 await Promise.resolve();
 assert.match(f.table.innerHTML,/YENİ GRUP/);
 assert.equal(f.error.textContent,'Sayfa açılmadı');
 await f.click('page',1);
 assert.equal(f.calls[5].path,f.calls[4].path);
 f.calls[5].reject(Object.assign(new Error('Yetki yok'),{status:403}));
 await Promise.resolve();
 assert.doesNotMatch(f.table.innerHTML,/YENİ GRUP/);
 assert.equal(f.pages.innerHTML,'');
});

test('Tekrar dene ayrı bir yazma isteğidir, geç gelen onay yeni sekmeyi değiştirmez',async context=>{
 const f=reportFixture(context);
 f.report.open();
 await f.click('group','incomplete');
 f.calls[2].resolve(reportPage(0,'A','failed'));
 await Promise.resolve();
 assert.equal(f.report.canLeave(),true);
 const retry=f.click('retry','req|n11');
 await Promise.resolve();
 assert.equal(f.report.canLeave(),false);
 assert.equal(f.calls[3].method,'POST');
 assert.equal(f.calls[3].path,'/inventory/transfer-status?company=5');
 assert.equal(f.calls[3].body.previousId,'req');
 await f.click('group','completed');
 f.calls[4].resolve(reportPage(0,'B'));
 f.calls[3].resolve({readback:true});
 await retry;
 assert.equal(f.report.canLeave(),true);
 assert.equal(f.calls.length,5);
 assert.equal(f.note.textContent,'');
 assert.match(f.table.innerHTML,/Aktarıldı/);
});

test('Toplu ilan çıkışı değişen seçimi sorar, önizleme sırasında kapanmaz ve ilan göndermez',async()=>{
 const fields={},trigger={focus(){}},choices=[],requests=[],pending=Promise.withResolvers();
 const dialog=Object.assign(new EventTarget(),{
  open:false,setAttribute(){},remove(){},close(){this.open=false;this.dispatchEvent(new Event('close'));},
  querySelector:key=>fields[key]??={querySelectorAll:()=>[]}
 });
 let approve=false;
 const mount=fixture('new-product-publication',{
  document:{createElement:()=>dialog,body:{append(){}}},showDesktopDialog:d=>{d.open=true;},
  confirmAction:async()=>approve,marketplaceLogo:()=>'',esc,
  api:(_path,_method,body)=>{requests.push(body.action);return pending.promise;}
 },'mountPublicationBatch');
 fields['[data-selection]']={querySelectorAll:()=>choices};
 mount(trigger,{company:2,item:{key:'test',title:'Test'},channels:[{id:'n11',label:'n11'}],
  current:()=>true,signal:new AbortController().signal,version:()=>1,saved:new Map()});
 trigger.onclick();
 assert.equal(await dialog.canLeaveWorkspace(),true);
 choices.push({value:'n11'});
 assert.equal(await dialog.canLeaveWorkspace(),false);
 await fields['[data-close]'].onclick();assert.ok(dialog.open);
 const preview=fields['[data-preview]'].onclick();
 approve=true;
 assert.equal(await dialog.canLeaveWorkspace(),false);
 assert.equal(dialog.dispatchEvent(new Event('cancel',{cancelable:true})),false);
 await fields['[data-close]'].onclick();assert.ok(dialog.open);
 pending.resolve({rows:[],version:1});await preview;
 await fields['[data-close]'].onclick();
 assert.equal(dialog.open,false);
 assert.deepEqual(requests,['batch-preview']);
});

test('Belirsiz stok sonucu yeniden gönderim yerine doğrulama sunar, kapalı bağlantı yönlendirir',()=>{
 const data={items:[
  {requestId:'result-one',productKey:'a'.repeat(64),created:1700000000000,sku:'A',
   lines:[{provider:'Pazarama',state:'failed',retryable:true,retryMode:'verify'}]},
  {requestId:'result-two',productKey:'a'.repeat(64),created:1700000000000,sku:'A',
   lines:[{provider:'n11',state:'unconnected',retryable:false}]},
 ]};
 const html=transferTable(data);
 assert.match(html,/Sonucu doğrula/);
 assert.match(html,/Bağlantıyı kontrol et/);
 assert.doesNotMatch(html,/Tekrar dene/);
});

test('Aktarım bildirimi sırayı, kısmi kabulü, tamamlanan çalışmayı ve hatayı ayırır',()=>{
 for(const [value,kind] of [
  [{markets:{idefix:{state:'scheduled'}}},'pending'],
  [{markets:{idefix:{state:'active'},n11:{state:'waiting'}},inventory:'scheduled'},'pending'],
  [{markets:{idefix:{state:'active'}},inventory:'error'},'error'],
  [{markets:{idefix:{state:'active'}},setupRun:{state:'complete'}},'success'],
  [{markets:{idefix:{state:'active'}}},'info'],
  [{markets:{}},'error'],
 ])assert.equal(transferStartFeedback(value).kind,kind);
 assert.match(transferStartFeedback({markets:{idefix:{state:'scheduled'},n11:{state:'error'}}}).message,/Bazı bağlantılar/);
});

test('Yeniden aktarım bildirimi yalnız sunucunun onayladığı açık işlemde çıkar',()=>{
 const path='/integrations/n11?company=7',data={action:'retry'},result={message:'Aktarım sıraya alındı.'};
 assert.deepEqual(saveFeedbackFor(path,'POST',result,data),{kind:'pending',message:result.message});
 assert.equal(saveFeedbackFor(path,'GET',result,data),null);
 assert.equal(saveFeedbackFor(path,'POST',{},data),null);
});

test('Genel yenileme, okuma başarılıysa başarı ve hata oluştuysa nedenini bildirir',async()=>{
 const updates=[],messages=[],errors=[];
 const node={classList:{add(){},remove(){}},isConnected:true};
 const document={querySelector:()=>({set textContent(value){updates.push(value);}})};
 const bind=fixture('page-refresh',{i18nT:t,currentLocale:()=> 'tr',workspaceIcon:()=>'',document,showFeedback:(m,options)=>messages.push([m,options.kind])},'bindPageRefresh');
 const app={querySelector:()=>node};
 const click=async refresh=>{bind(app,{refresh,current:()=>true,notify:message=>errors.push(message)});await node.onclick();};
 await click(async()=>false);
 await click(async()=>{throw new Error('Bağlantı kesildi.');});
 await click(async()=>true);
 assert.deepEqual(messages,[['Liste yenilendi.','success']]);
 assert.deepEqual(errors,['Bağlantı kesildi.']);
 assert.equal(updates.length,1);
 assert.equal(node.disabled,false);
});

function newRecordsFixture(request){
 const messages=[],calls=[];
 const start={},refresh={},status={classList:{toggle(){}}};
 const panel={setAttribute(){},querySelector:key=>({'[data-new-records-start]':start,'[data-new-records-refresh]':refresh,'[data-new-records-status]':status})[key]};
 const bind=fixture('customer-new-records',{api:async(...args)=>{calls.push(args);return request(...args);},confirmMutation:async()=>true,
  t,text:String.raw,showFeedback:(message,options)=>messages.push([message,options.kind])},'bindNewRecordsPanel');
 const load=bind(panel,'/endpoint',()=>true);
 return {messages,calls,start,refresh,status,load};
}

test('Yeni kayıtların ilk durumu sessiz, kuyruğa alındı bildirimi yalnız tıklama sonrası görünür',async()=>{
 const f=newRecordsFixture(async(path,method)=>method==='POST'?{run:{state:'queued'}}:{run:null});
 await f.load();
 assert.deepEqual(f.messages,[]);
 await f.start.onclick();
 await f.start.onclick();
 assert.equal(f.calls.filter(args=>args[1]==='POST').length,1);
 assert.deepEqual(f.messages,[['Yeni kayıtlar sıraya alındı.','pending']]);
 assert.equal(f.start.disabled,true);
 await f.refresh.onclick();
 assert.deepEqual(f.messages.at(-1),['Aktarım durumu güncellendi.','success']);
});

test('Yeni kayıtlar için eksik kuyruk onayı veya geçersiz ağ yanıtı olumlu gösterilmez',async()=>{
 const f=newRecordsFixture(async()=>({run:null}));
 await f.load();
 await f.start.onclick();
 assert.deepEqual(f.messages,[['Aktarımın kuyruğa alındığı doğrulanamadı.','error']]);
 assert.equal(f.start.disabled,false);
});

function inboxFixture(provider,request){
 const messages=[],renders=[],calls=[];
 const state={company:7,user:{id:3,role:'admin'},view:'inbox',data:{channels:[{name:'Koçtaş',status:'active'}]}};
 const click=fixture('inbox',{
  api:async(...args)=>{calls.push(args);return request(...args);},t,labelMap:value=>value,sourceAnsweredLabel,
  pageSnapshot,workspaceToken:value=>({company:value.company}),sameWorkspace:(value,token)=>value.company===token.company,
  selectedQuestionProvider:()=>provider,selectedQuestionSort:()=> 'newest',selectedInboxStatus:()=> 'waiting',
  showFeedback:(message,options)=>messages.push([message,options.kind,renders.length]),toast:message=>messages.push([message,'error',renders.length]),
  document:{createElement:()=>({}),head:{append(){}}},
 },'inboxClick');
 const button={dataset:{inbox:'local'},isConnected:true};
 return {messages,calls,button,state,refresh:()=>click(button,state,()=>renders.push(1))};
}

test('Pazaryeri soruları başarıyı tablodan sonra, Koçtaş sıra kabulünü bir kez gösterir',async()=>{
 for(const [provider,expected] of [['hepsiburada','success'],['koctas','pending']]){
  const f=inboxFixture(provider,async(path,method)=>method==='POST'?{jobId:'job'}:{available:true,items:[]});
  await Promise.all([f.refresh(),f.refresh()]);
  assert.equal(f.calls.filter(args=>args[1]==='POST').length,provider==='koctas'?1:0);
  assert.match(f.messages[0][0],/^Liste yenilendi/);
  assert.deepEqual(f.messages[0].slice(1),[expected,1]);
  assert.equal(f.messages.length,1);
  assert.equal(f.button.disabled,false);
 }
});

test('Pazaryeri sorularında başarısız okuma ve reddedilen tarama başarı olarak bildirilmez',async()=>{
 const f=inboxFixture('koctas',async(path,method)=>{
  if(method==='POST')throw new Error('Koçtaş bağlantısı kapalı.');
  return {available:true,items:[]};
 });
 await f.refresh();
 assert.deepEqual(f.messages,[['Koçtaş bağlantısı kapalı.','error',1]]);
 const unavailable=inboxFixture('n11',async()=>({available:false,items:[]}));
 await unavailable.refresh();
 assert.deepEqual(unavailable.messages,[['Soru listesi şu anda alınamıyor.','error',1]]);
});
