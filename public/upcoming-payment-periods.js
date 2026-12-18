import {shiftCalendarDay,validCalendarDate} from './calendar-date.js';
import {marketplaceVisible} from './marketplace-visibility.js';

function containing(date){
 const month=date.slice(0,7),day=Number(date.slice(8));
 const first=day<10?1:day<20?10:20;
 const start=month+'-'+String(first).padStart(2,'0');
 const [year,number]=month.split('-').map(Number);
 const end=first===20?new Date(Date.UTC(year,number,0)).toISOString().slice(0,10):month+(first===1?'-09':'-19');
 return {start,end};
}

export function upcomingPaymentPeriods(items=[],today){
 const payments=items.filter(item=>validCalendarDate(item?.date)&&marketplaceVisible(item.channel))
  .sort((a,b)=>a.date.localeCompare(b.date));
 const periods=new Map();
 for(const payment of payments){
  const bounds=containing(payment.date);
  if(!periods.has(bounds.start))periods.set(bounds.start,{...bounds,lastPaymentDay:null,items:[]});
  const period=periods.get(bounds.start);
  period.items.push(payment);
  period.lastPaymentDay=payment.date;
 }
 const focus=validCalendarDate(today)?today:payments[0]?.date;
 if(!focus)return [];
 const active=containing(focus);
 const dates=[active.start,...periods.keys()].sort();
 for(let cursor=containing(dates[0]);cursor.start<=dates.at(-1);cursor=containing(shiftCalendarDay(cursor.end,1))){
  if(!periods.has(cursor.start))periods.set(cursor.start,{...cursor,lastPaymentDay:null,items:[]});
 }
 return [periods.get(active.start),...[...periods.values()].filter(p=>p.start<active.start).sort((a,b)=>b.start.localeCompare(a.start)),
  ...[...periods.values()].filter(p=>p.start>active.start).sort((a,b)=>a.start.localeCompare(b.start))];
}

export function selectUpcomingPaymentPeriod(periods,selectedStart){
 if(!periods.length)return {period:null,page:0,pages:0};
 const start=validCalendarDate(selectedStart)?containing(selectedStart).start:selectedStart;
 const selected=Math.max(0,periods.findIndex(period=>period.start===start));
 return {period:periods[selected],page:selected+1,pages:periods.length};
}

export function upcomingPaymentMonths(periods,channel='all'){
 const months=new Map();
 const chronologicalPeriods=[...periods].sort((a,b)=>a.start.localeCompare(b.start));
 for(const period of chronologicalPeriods){
  for(const payment of period.items){
   if(channel!=='all'&&payment.channel!==channel)continue;
   const month=payment.date.slice(0,7);
   if(!months.has(month))months.set(month,[]);
   months.get(month).push(payment);
  }
 }
 return Array.from(months,([month,items])=>({month,items}));
}
