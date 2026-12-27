import test from 'node:test';
import assert from 'node:assert/strict';
import {customer,operationShortcuts} from '../public/demo/customer.js';
import {company,tickets,providers} from '../public/demo/data.js';
import {preferences} from '../public/demo/workspace-data.js';
import {requests} from '../public/demo/operations.js';
import {api} from '../public/demo/api.js';

function request(path,method='GET',data={}){
 const [route,query]=path.split('?');
 return customer(route,new URLSearchParams(query),data,method);
}

test('demo customer routes reject foreign scopes and unsupported sensitive actions',()=>{
 for(const route of ['/account/password/request','/account/deletion-request','/gmail/send','/support/tickets/1/status','/file-center/archive/selection']){
  assert.equal(request(route,'POST',{status:'closed'}),undefined);
 }
 assert.equal(request('/support/tickets','POST'),undefined);
 assert.equal(request('/support/tickets/1','DELETE'),undefined);
 assert.equal(request('/support/tickets?company='+company.id+'&company=2'),undefined);
 assert.equal(request('/support/tickets','POST',{company:1,category:'issue',subject:'Test',body:'Message'}),undefined);
 assert.equal(request('/dashboard'),undefined);
 assert.ok(operationShortcuts.mailboxes.every(mailbox=>mailbox.endsWith('@example.invalid')));
 assert.deepEqual(operationShortcuts.marketplaces,[]);
});

test('customer session preferences are readable but the demo cannot change account security',async()=>{
 assert.deepEqual(await api('/account/session'),{keepSession:false});
 for(const [path,method] of [['/account/session','PUT'],['/account/sessions/revoke','POST'],['/account/security','GET'],['/account/security/email/request','POST']]){
  await assert.rejects(api(path,method,{keepSession:true}),error=>error.status===403);
 }
 assert.deepEqual(await api('/account/session'),{keepSession:false});
 assert.equal((await api('/account/sessions?page=1&pageSize=25')).items[0].current,true);
});

test('demo preferences use a versioned local copy and do not retain arbitrary fields',()=>{
 const initial=request('/account/preferences');
 const next=request('/account/preferences','PUT',{version:initial.version,preferences:{language:'en',secret:'hidden'}});
 assert.equal(next.preferences.language,'en');
 assert.equal(next.preferences.secret,undefined);
 assert.equal(preferences.language,'tr');
 assert.equal(request('/account/preferences','PUT',initial),undefined);
 assert.equal(request('/account/sessions').items[0].current,true);
 assert.ok(request('/account/activity').total);
});

test('ticket creation and replies are idempotent and synthetic fixtures remain immutable',()=>{
 const path='/support/tickets';
 const payload={requestId:'test',subject:'Ürün dosyası',category:'question',body:'Listeyi nereden görebilirim?'};
 const {id}=request(path,'POST',payload);
 assert.equal(request(path,'POST',payload).id,id);
 const detail=path+'/'+id,reply={requestId:'reply',body:'Dosya Merkezi bölümünü buldum.'};
 request(detail+'/reply','POST',reply);
 request(detail+'/reply','POST',reply);
 const item=request(detail);
 assert.equal(item.messages.length,2);
 assert.equal(request(detail+'?before='+item.messages[1].id).messages.length,1);
 item.messages.pop();
 assert.equal(request(detail).messages.length,2);
 assert.equal(request(path).total,tickets.length+1);
 assert.equal(request(path+'/1').messages.length,2);
});

test('marketplace cases allow local tracking notes and reject stale changes and uploads',()=>{
 const path='/support/market-cases';
 const data=request(path);
 assert.deepEqual(Object.values(data.providers),providers);
 for(const row of requests()){
  const linked=data.items.find(i=>i.kind===row.type&&i.provider===row.providerKey&&i.ref===row.id);
  assert.equal(linked.ticket,row.claimId);
  const updated=request(path+'/reply','POST',{kind:linked.kind,ref:linked.ref,version:linked.version,event:'note',note:'İncelendi',status:'waiting'});
  assert.equal(updated.orderNumber,row.orderNumber);
  assert.equal(updated.history.length,1);
 }
 const item=request(path,'POST',{ticket:'D-1234',subject:'Örnek kayıt',date:'2026-12-17',kind:'support',provider:'n11',status:'open',note:'Açıldı',event:'note'});
 const update={ref:item.ref,version:item.version,kind:item.kind,status:'closed',note:'Tamamlandı',event:'response'};
 assert.equal(request(path+'/reply','POST',{...update,attachments:[{}]}),undefined);
 const changed=request(path+'/reply','POST',update);
 assert.equal(changed.status,'closed');
 assert.equal(changed.history.length,2);
 assert.equal(request(path+'/reply','POST',update),undefined);
});

test('notifications are scoped by category and support read, dismiss and undo',()=>{
 const path='/notifications',category='?category=client-marketplaces';
 const original=request(path+category),other=request(path+'?category=stocks');
 assert.ok(original.counts.unread>0);
 request(path+'/read-all'+category,'POST',{through:original.through});
 assert.equal(request(path+category).counts.unread,0);
 request(path+'/dismiss-all'+category,'POST',{through:original.through});
 const hidden=request(path+category);
 assert.equal(hidden.counts.all,0);
 request(path+'/undo'+category,'POST',{undoId:hidden.undoId});
 assert.equal(request(path+category).counts.all,original.counts.all);
 assert.deepEqual(request(path+'?category=stocks').items,other.items);
 assert.equal(request(path+'/resolved/4').targetId,1);
 assert.equal(request(path+'/operation/6').view,'payments');
});

test('file center supports stock, brand and text filters and store-specific archive',()=>{
 const path='/file-center/products';
 const all=request(path+'?availability=all'),other=request(path+'?availability=other');
 assert.equal(request(path).total+other.total,all.total);
 assert.equal(request(path+'?query=DEMO-001').total,1);
 assert.ok(request(path+'?brand='+encodeURIComponent(all.brands[0].value)).total<all.total);
 assert.deepEqual(request('/file-center/archive?scope=shopify').items.map(i=>i.category),['shopify']);
 assert.equal(request('/file-center/shopify?query=DEMO-001').currency,'TRY');
});

test('Shopify reports, order drill-down, returns and payments are isolated from other stores',()=>{
 const range='from=2026-12-01&to=2026-12-27';
 const sale=request('/dashboard?scope=shopify&'+range).sales[0];
 const report=request('/analytics/report?channel=Shopify&'+range);
 assert.equal(report.totals.netCents,sale.netCents);
 assert.equal(report.channel,'Shopify');
 assert.deepEqual(report.series.map(item=>item.channel),['Shopify']);
 assert.ok(report.products.every(item=>item.channel==='Shopify'));
 const payments=request('/payments/calendar?channel=Shopify&'+range);
 assert.ok(payments.items.length&&payments.items.every(i=>i.channel==='Shopify'));
 const order=request('/orders?provider=shopify').items[0];
 const detail=request('/orders/'+order.id);
 assert.equal(detail.provider,'Shopify');
 assert.equal(detail.orderNumbers[0],order.orderNumbers[0]);
 assert.equal(request('/orders/1001'),undefined);
 assert.equal(request('/returns?provider=shopify').items[0].provider,'shopify');
 assert.equal(request('/returns?provider=shopify&type=cancellation').total,0);
});
