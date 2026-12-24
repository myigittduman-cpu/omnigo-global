import test from 'node:test';
import assert from 'node:assert/strict';
import {api} from '../public/demo/api.js';
import {today,providers,period,company} from '../public/demo/data.js';

test('Demo daily and current month summaries use the same synthetic sales after cancellations',async()=>{
 const date=today(),month=date.slice(0,7);
 const day=await api('/orders?company='+company.id+'&view=daily');
 const dashboard=await api('/dashboard?month=2023-01');
 assert.equal(day.date,date);
 assert.equal(dashboard.homeMonth.month,month);
 for(const [summary,from,key] of [[day,date,'grossCents'],[dashboard.homeMonth,month+'-01','turnoverCents']]){
  assert.equal(summary.showAmounts,true);
  assert.deepEqual(summary.channels,providers.map(channel=>{
   const row=period(channel,from,date);
   return {channel,orders:row.orders-row.cancelOrders,[key]:row.netCents};
  }));
 }
 await assert.rejects(api('/orders?company=1&view=daily'),error=>error.status===403);
});
