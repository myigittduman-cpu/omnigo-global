const fields=['Bayi Toplam Hak Ediş','Planlanan Ödeme Tarihi','Sipariş No','Alt Sipariş No','Tip'];
const months=['ocak','şubat','mart','nisan','mayıs','haziran','temmuz','ağustos','eylül','ekim','kasım','aralık'];

function requireValid(ok,reason){
 if(!ok)throw new Error(reason);
}
function text(value){
 requireValid(typeof value==='string','invalid-cell');
 return value.normalize('NFC').replace(/\s+/gu,' ').trim();
}
const label=value=>text(value).toLocaleLowerCase('tr-TR');

function isoDay(value){
 requireValid(typeof value==='string'&&/^[1-9]\d{3}-\d{2}-\d{2}$/.test(value),'invalid-date');
 const time=Date.parse(value);
 requireValid(Number.isFinite(time)&&new Date(time).toISOString().slice(0,10)===value,'invalid-date');
 return value;
}

function plannedDay(value){
 const date=label(value);
 const numeric=/^(\d{1,2})([./])(\d{1,2})\2(\d{4})$/.exec(date);
 const named=/^(\d{1,2}) (\p{L}+) (\d{4})$/u.exec(date);
 if(!numeric&&!named)return isoDay(date);
 const day=(numeric??named)[1].padStart(2,'0');
 const month=String(numeric?numeric[3]:months.indexOf(named[2])+1).padStart(2,'0');
 return isoDay((numeric?numeric[4]:named[3])+'-'+month+'-'+day);
}

function money(value){
 // A dot is a grouping mark only when an explicit decimal comma follows it.
 const match=/^([+−-]?) *(₺)? *([+−-]?) *(\d{1,12}|\d{1,3}(?:\.\d{3}){1,3})(?:,(\d{1,2}))? *(TL|TRY|₺)?$/iu.exec(text(value));
 requireValid(match&&!(match[1]&&match[3])&&!(match[2]&&match[6])&&
  (!match[4].includes('.')||match[5]),'ambiguous-amount');
 const cents=Number(match[4].replaceAll('.',''))*100+Number((match[5]??'').padEnd(2,'0'));
 requireValid(Number.isSafeInteger(cents)&&cents<=100000000000,'invalid-amount');
 return /[−-]/.test(match[1]||match[3])?-cents:cents;
}

/** Project only dated future net credits. Never expose order identifiers in diagnostics. */
export function parseReport({headers,rows,today}){
 isoDay(today);
 requireValid(Array.isArray(headers)&&Array.isArray(rows),'invalid-table');
 const names=Array.from(headers,label);
 const indices=fields.map(field=>{
  const name=label(field),index=names.indexOf(name);
  requireValid(index>=0&&index===names.lastIndexOf(name),'missing-or-duplicate-column');
  return index;
 });
 const seen=new Set(),totals=new Map();
 for(const row of rows){
  requireValid(Array.isArray(row)&&row.length===headers.length,'invalid-row');
  const [amount,planned,order,suborder,type]=indices.map(i=>text(row[i]));
  requireValid(order&&suborder&&type&&!['-','—'].includes(order)&&!['-','—'].includes(suborder),'missing-key');
  const kind=label(type);
  const key=JSON.stringify([order,suborder,kind]);
  requireValid(!seen.has(key),'duplicate-entry');
  seen.add(key);
  const date=plannedDay(planned),cents=money(amount);
  requireValid(cents<=0||!/(?:iade|ıade|iptal|ıptal)/u.test(kind),'reversed-refund');
  if(date<today)continue;
  const total=(totals.get(date)??0)+cents;
  requireValid(Number.isSafeInteger(total),'amount-overflow');
  totals.set(date,total);
 }
 return [...totals].filter(([,total])=>total>0).sort(([a],[b])=>a.localeCompare(b))
  .map(([date,amountCents])=>({date,amountCents}));
}
