import test from 'node:test';
import assert from 'node:assert/strict';
import {api} from '../public/demo/api.js';
import {company,today} from '../public/demo/data.js';
import {overviewPaymentForecast} from '../public/overview-payments.js';

test('Demo müşteri görünümünde satış, asistan ve ödeme rakamları tutarlıdır',async()=>{
 const day=today(),month=day.slice(0,7);
 const data=await api('/dashboard?month='+month);
 assert.equal(data.workspaceAccess.overviewLayout,'tabs');
 assert.equal(data.workspaceAccess.grants.inbox.view,true);
 assert.equal(data.workspaceAccess.grants.connections,undefined);
 const result=await api('/omnigo-ai','POST',{company:company.id,question:'Bugün hangi pazaryerinde ne kadar satış yaptık?'});
 const summary=await api('/orders?view=daily');
 assert.deepEqual(Object.fromEntries(result.bars.map(b=>[b.label,b.cents])),Object.fromEntries(summary.channels.map(c=>[c.channel,c.grossCents])));
 const calendar=await api('/payments/calendar?from='+month+'-01&to='+day);
 assert.equal(overviewPaymentForecast(data).totals.paidThisMonthCents,calendar.summary.receivedCents);
 const filtered=await api('/payments/calendar?from='+month+'-01&to='+day+'&channel=n11');
 assert.ok(filtered.items.length&&filtered.items.every(i=>i.channel==='n11'));
});

test('Örnek sohbet yalnız bellekte çalışır ve farklı şirketi reddeder',async()=>{
 const list=await api('/chat/threads');
 const path='/chat/threads/'+list.threads[0].id;
 const first=await api(path);
 await api(path+'/messages','POST',{text:'Örnek mesaj'});
 const second=await api(path);
 assert.equal(second.messages.length,first.messages.length+1);
 assert.equal(second.messages.at(-1).text,'Örnek mesaj');
 for(const [route,method,data] of [
  [path+'?company='+company.id+'&company=1','GET',{}],
  [path+'/messages','POST',{company:7,text:'test'}],
  ['/omnigo-ai','POST',{company:1,question:'Bugün'}],
  ['/admin/users','GET',{}],['/chat/threads','DELETE',{}],['/account/password','PUT',{}]
 ])await assert.rejects(api(route,method,data),e=>e.status===403);
});
