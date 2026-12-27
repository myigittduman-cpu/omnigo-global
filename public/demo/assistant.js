import {analytics,company,paymentReport,providers,shift,today,totals} from './data.js';
import {inventory} from './workspace-data.js';
import {demoFinancialView} from './visibility.js';

const suggestions=[
 'Bugün hangi pazaryerinde ne kadar satış yaptık?',
 'Bugün öncelikle hangi sorunlarla ilgilenmeliyim?',
 'Bu hafta ne kadar hakediş bekliyoruz?',
 'Hangi ürünlerin stoğu tükenmek üzere?',
 'Kârlılığımız nasıl?',
 'Rakip fiyatlarına göre hangi ürünleri incelemeliyim?',
 'Olağandışı bir durum var mı?',
 'Bu ay en çok hangi ürünler satıldı?',
 'Son 30 günde satışlar nasıldı?'
];
const money=cents=>(cents/100).toLocaleString('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2})+' TL';
const date=day=>day.split('-').reverse().join('/');
const normalize=text=>text.toLocaleLowerCase('tr-TR').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i').replace(/[^a-z0-9]+/g,' ').trim();
const response=(intent,answer,bars=[],status='ok')=>({intent,answer,status,bars,suggestions:[...suggestions],model:'Omnigo AI · Demo'});

export function exampleRows(channel){
 const offset=providers.indexOf(channel);
 if(offset<0)return [];
 return inventory(new URLSearchParams()).items.map((item,index)=>{
  const sale=item.netCents/item.netQuantity;
  const offer=Math.round(sale*(0.91+((index+offset)%5)*0.05));
  const cost=Math.round(sale*(0.58+index*0.035));
  const fees=Math.round(sale*(0.12+offset*0.01))+12500;
  return {title:item.title,sku:item.sku,sale,offer,cost,fees,profit:sale-cost-fees,stock:item.totalQuantity};
 });
}

function productReport(text,provider,profit){
 const channel=provider??providers[0];
 const rows=exampleRows(channel);
 const sku=text.match(/\bdemo (\d+)\b/)?.[1];
 const selected=sku?rows.filter(row=>normalize(row.sku)==='demo '+sku):rows;
 const intent=profit?'profit':'competitors';
 if(!selected.length)return response(intent,'Örnek mağazada bu stok kodu bulunamadı.');
 const lines=[channel+' · '+(profit?'Ürün başına örnek kâr':'En düşük rakip teklifiyle karşılaştırma')];
 if(profit){
  selected.sort((a,b)=>b.profit-a.profit);
  lines.push('Satış fiyatından ürün maliyeti ve kesintiler düşülür.');
  for(const row of selected.slice(0,4)){
   lines.push(row.title+' · '+money(row.profit)+' · %'+(100*row.profit/row.sale).toLocaleString('tr-TR',{maximumFractionDigits:1}));
  }
 }else{
  selected.sort((a,b)=>(b.sale-b.offer)-(a.sale-a.offer));
  for(const row of selected.slice(0,4))lines.push(row.title+' · Satış '+money(row.sale)+', rakip '+money(row.offer)+', fark '+money(row.sale-row.offer));
  lines.push('Önce ürün ve varyant eşleşmesini kontrol edin. Fiyatlar değiştirilmez.');
 }
 return response(intent,lines.join('\n'));
}

function range(text,day){
 const first=day.slice(0,7)+'-01';
 const last=shift(first,-1);
 const monday=shift(day,-((new Date(day).getUTCDay()+6)%7));
 const days=text.match(/son (\d{1,3}) gun/);
 if(days&&Number(days[1])>0&&Number(days[1])<=366)return [shift(day,1-Number(days[1])),day];
 if(/gecen ay|onceki ay/.test(text))return [last.slice(0,7)+'-01',last];
 if(/bu ay|aylik/.test(text))return [first,day];
 if(/gecen hafta|onceki hafta/.test(text))return [shift(monday,-7),shift(monday,-1)];
 if(/hafta/.test(text))return [monday,day];
 if(/\bdun\b/.test(text))return [shift(day,-1),shift(day,-1)];
 return [day,day];
}

function payout(text,day,provider){
 const [start,end]=range(text,day);
 const {items,upcoming}=paymentReport(start,end);
 const include=row=>!provider||row.channel===provider;
 const pending=upcoming.periodItems.filter(include).sort((a,b)=>a.date.localeCompare(b.date));
 const sum=rows=>rows.reduce((total,row)=>total+row.expectedCents,0);
 const month=/\bay(ki)?\b|aylik/.test(text);
 const weekly=/bu hafta/.test(text);
 const last=weekly?shift(start,6):end;
 // Calendar fixtures are monthly, including when the query spans a year boundary.
 for(let month=start.slice(0,7);month<last.slice(0,7);){
  month=shift(month+'-28',4).slice(0,7);
  items.push(...paymentReport(month+'-01',last).items);
 }
 const rows=items.filter(row=>include(row)&&(month||row.expectedDate>=start&&row.expectedDate<=last));
 const lines=[];
 if(month||weekly||/bugun|dun|gecen hafta|onceki hafta|son \d+ gun/.test(text)){
  lines.push((month?start.slice(0,7):date(start)+' – '+date(last))+' ödeme takvimi');
  lines.push('Hesaba geçen · '+money(rows.reduce((total,row)=>total+(row.actualCents??0),0)));
  lines.push('Bekleyen kesinleşmiş · '+money(sum(rows.filter(row=>row.status==='pending'&&row.verification==='confirmed'))));
  lines.push('Tahmini · '+money(sum(rows.filter(row=>row.status==='pending'&&row.verification==='estimated'))));
 }
 if(last<day)return response('payouts',lines.join('\n'));
 const next=pending.filter(row=>month?row.date.slice(0,7)===start.slice(0,7):!weekly||row.date<=last);
 if(next.length){
  lines.push('Yaklaşan ödemeler · Bugünden itibaren','Beklenen ödeme tarihleri');
  for(const row of next.slice(0,8))lines.push(row.channel+', '+date(row.date)+' · '+money(row.amountCents)+' · '+(row.verification==='estimated'?'Tahmini':'Kesinleşmiş'));
 }else lines.push(weekly?'Bu haftanın kalan günlerinde planlı ödeme yok.':'Bu dönem için yaklaşan ödeme kaydı yok.');
 return response('payouts',lines.join('\n'));
}

function stock(text){
 const items=inventory(new URLSearchParams({pageSize:'50'})).items;
 const sku=text.match(/\bdemo (\d+)\b/)?.[1];
 const matches=items.filter(row=>sku?normalize(row.sku)==='demo '+sku:normalize(row.title).split(' ').some(word=>word.length>3&&text.includes(word)));
 if(sku&&!matches.length)return response('stock','Örnek mağazada bu stok kodu bulunamadı.');
 const rows=(matches.length?matches:items).sort((a,b)=>a.totalQuantity-b.totalQuantity);
 const count=rows.filter(row=>row.critical).length;
 const lines=[count?count+' ürün kritik stokta.':'Kritik stok uyarısı yok.','Stok adedi en düşük ürünler'];
 for(const row of rows.slice(0,5))lines.push(row.title+' · '+row.sku+' · '+row.totalQuantity+' adet');
 return response('stock',lines.join('\n'));
}

function sales(text,day,provider,intent){
 const [from,to]=range(text,day);
 const report=analytics(from,to,provider||'all');
 const current=demoFinancialView(report.totals,true);
 const previous=demoFinancialView(report.previousTotals,true);
 const channels=report.series.map(series=>{
  const row=demoFinancialView(totals(series.days),true);
  return {label:series.channel,cents:row.netCents,orders:row.orders};
 }).sort((a,b)=>b.cents-a.cents);
 const period=from===to?date(from):date(from)+' – '+date(to);
 const line=(label,orders,cents)=>label+' · '+orders+' sipariş · Toplam Ciro '+money(cents);
 const lines=[line(period,current.orders,current.netCents)];
 if(intent==='priorities'){
  const next=paymentReport(day,day).upcoming.periodItems.filter(row=>!provider||provider===row.channel).sort((a,b)=>a.date.localeCompare(b.date))[0];
  if(next)lines.push('Hakedişlerim ekranında '+date(next.date)+' tarihli ödeme planını inceleyin.');
  lines.push(stock('').answer.split('\n')[0]);
 }
 if(/en cok|cok satan|one cik|populer/.test(text)){
  const ranked=new Map();
  for(const item of report.products)ranked.set(item.title,(ranked.get(item.title)??0)+item.netQuantity);
  lines.push('Adede göre en çok satanlar');
  for(const [name,count] of [...ranked].sort((a,b)=>b[1]-a[1]).slice(0,5))lines.push(name+' · '+count+' adet');
 }else if(intent==='sales'||intent==='anomaly'){
  lines.push(line('Önceki dönem',previous.orders,previous.netCents));
  const change=current.netCents-previous.netCents;
  lines.push(change===0?'Ciro değişmedi.':'Ciro önceki döneme göre '+money(Math.abs(change))+(change>0?' arttı.':' azaldı.'));
 }
 lines.push('Seçilen dönemde pazaryeri performansı',...channels.map(row=>line(row.label,row.orders,row.cents)));
 return response(intent,lines.join('\n'),channels.map(({label,cents})=>({label,cents})));
}

/** Read-only simulation using only the same fixtures as the public customer screens. */
export function assistant(data){
 if(data?.company!==company.id)throw Object.assign(new Error('Bu mağazaya erişemezsiniz.'),{status:403});
 const {question,previousQuestion=''}=data;
 if(typeof question!=='string'||!question.trim()||typeof previousQuestion!=='string'||[...question].length>400||[...previousQuestion].length>400){
  throw Object.assign(new Error('Sorunuzu en fazla 400 karakterle yazın.'),{status:422});
 }
 const text=normalize(question);
 const requestedDays=text.match(/son (\d+) gun/);
 if(requestedDays&&(+requestedDays[1]<1||+requestedDays[1]>366))return response('help','1 ile 366 gün arasında bir dönem seçin.',[],'unknown');
 const previous=normalize(previousQuestion);
 const channel=value=>providers.find(name=>value.split(' ').includes(normalize(name)));
 const follow=/^(peki )?(bugun|dun|bu ay|gecen ay|bu hafta|gecen hafta|son \d{1,3} gun)( nasil| nasildi)?$/.test(text);
 const topic=follow&&previous?previous:text;
 const provider=channel(text)||(follow?channel(previous):undefined);
 const day=today();
 if(/yonetici|magazalari|baglanti|aktarim|iptal|iade|sifre|\bsil\b|degistir|guncelle|kaydet|gonder|yukselt|dusur/.test(topic)){
  return response('help','Örnek mağazanın satış, stok ve hakediş raporlarını inceleyebilirsiniz. Demo kayıtları değiştirmez.',[],'denied');
 }
 if(/\bkar\b|karli|kari\b|karimiz|maliyet|marj/.test(topic))return productReport(topic,provider,true);
 if(/rakip|fiyat|teklif/.test(topic))return productReport(topic,provider,false);
 if(/hakedis|odeme|tahsilat/.test(topic))return payout(text,day,provider);
 if(/stok|stog|tuken|demo \d/.test(topic))return stock(topic);
 if(/oncelik|oncelig|sorun/.test(topic))return sales(text,day,provider,'priorities');
 if(/olagandisi|anorm|sapma|degisim/.test(topic))return sales(text,day,provider,'anomaly');
 if(/ozet|gunum/.test(topic))return sales(text,day,provider,'summary');
 if(provider||follow||/sati|satt|satan|ciro|siparis|pazaryeri|one cik|populer|performans/.test(topic))return sales(text,day,provider,'sales');
 return response('help','Günlük özeti açabilir veya “Son 7 günde satışlar nasıldı?” diye sorabilirsiniz. Yanıtlar yalnızca örnek mağazanın verilerine dayanır.',[],'unknown');
}
