import {shiftCalendarDay,validCalendarDate} from './calendar-date.js';
import {marketplaceVisible} from './marketplace-visibility.js';

function containing(date){
 const month=date.slice(0,7),day=1+10*Math.floor(Math.min(20,Number(date.slice(8))-1)/10);
 const start=month+'-'+String(day).padStart(2,'0');
 const [year,number]=month.split('-').map(Number);
 const end=day===21?new Date(Date.UTC(year,number,0)).toISOString().slice(0,10):shiftCalendarDay(start,9);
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
 if(!periods.has(active.start))periods.set(active.start,{...active,lastPaymentDay:null,items:[]});
 const past=[...periods.keys()].filter(start=>start<active.start).sort();
 if(past.length){
  const earliest=past[0];let cursor=containing(shiftCalendarDay(active.start,-1));
  while(cursor.start>=earliest){if(!periods.has(cursor.start))periods.set(cursor.start,{...cursor,lastPaymentDay:null,items:[]});cursor=containing(shiftCalendarDay(cursor.start,-1));}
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
