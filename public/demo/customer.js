import {company,user,products,providers,today,stamp,shift,tickets,daily,totals,dates,paymentReport} from './data.js';
import {matchesDate,matchesText,paginate} from './record-filters.js';
import {preferences,orders,orderDetail,returns} from './workspace-data.js';
import {requests} from './operations.js';

// Synthetic, tab-local records only. Reloading the demo starts a fresh session.
export const operationShortcuts={mailboxes:['siparis@example.invalid','destek@example.invalid'],marketplaces:[]};
const now=()=>new Date().toISOString();
const text=(value,max)=>typeof value==='string'?value.trim().slice(0,max):'';
let settings={preferences:{...preferences},version:0};
function account(route,q,data,method){
 if(route==='/account/preferences'){
  if(method==='GET')return settings;
  if(method!=='PUT'||!data.preferences||data.version!==settings.version)return;
  const allowed=Object.entries(preferences).flatMap(([key,sample])=>{
   const value=data.preferences[key];
   if(typeof value!==typeof sample||typeof value==='string'&&!/^[\w-]{1,40}$/.test(value))return [];
   return [[key,value]];
  });
  settings={preferences:{...settings.preferences,...Object.fromEntries(allowed)},version:settings.version+1};
  return settings;
 }
 if(method!=='GET')return;
 if(route==='/account/session')return {keepSession:false};
 if(route==='/account/workspace-design')return {workspaceDesign:{mode:'balanced',version:0}};
 if(!['/account/sessions','/account/activity'].includes(route))return;
 const rows=route==='/account/sessions'?[{name:user.name,company:company.name,current:true,lastLogin:stamp()}]:
  ['Örnek hesap açıldı','Ürün listesi görüntülendi'].map(action=>({action,actor:user.name,target:company.name,createdAt:stamp()}));
 const items=rows.filter(row=>matchesText(row,q.get('q')));
 return {items,total:items.length,page:1,pages:1,pageSize:Number(q.get('pageSize'))||25,hasMore:false};
}

const threads=structuredClone(tickets);
const seenRequests=new Map();
let messageId=Math.max(...threads.flatMap(t=>t.messages.map(row=>row.id)));
function support(route,q,data,method){
 const match=/^\/support\/tickets(?:\/(\d+)(\/reply)?)?$/.exec(route);
 if(!match)return;
 const item=threads.find(row=>row.id===Number(match[1]));
 if(method==='GET'&&!match[2]){
  if(!match[1])return paginate(threads,q,20);
  if(!item)return;
  const before=Number(q.get('before'));
  const messages=item.messages.filter(row=>!before||row.id<before);
  return {...item,messages:messages.slice(-20),hasOlder:messages.length>20};
 }
 const body=text(data.body,3000),subject=text(data.subject,150);
 if(method!=='POST'||!body)return;
 const key=data.requestId?route+'#'+text(data.requestId,128):'';
 if(key&&seenRequests.has(key))return seenRequests.get(key);
 let ticket;
 if(!match[1]&&subject&&['question','issue'].includes(data.category)){
  ticket={id:Math.max(...threads.map(row=>row.id))+1,subject,category:data.category,messages:[],hasOlder:false};
 }else if(match[2]&&item&&item.status!=='closed'){
  ticket=item;threads.splice(threads.indexOf(ticket),1);
 }else return;
 ticket.status='open';ticket.updated=now();
 ticket.messages.push({id:++messageId,sender_role:'client',created:ticket.updated,body});
 threads.unshift(ticket);
 const response={id:ticket.id};
 if(key)seenRequests.set(key,response);
 return response;
}

const channels=Object.fromEntries(providers.map(name=>[name==='Koçtaş'?'koctas':name.toLowerCase(),name]));
const cases=['open','waiting','closed'].map((status,index)=>({
 kind:'support',ref:'demo-case-'+index,provider:Object.keys(channels)[index],status,version:1,
 subject:['Paket ölçüsü kontrolü','Teslimat bilgisi güncellemesi','Fatura kontrolü'][index],
 ticket:'DEMO-'+(900+index),orderNumber:'DEMO-'+(1000+index),date:today(),history:[],attachments:[]
}));
for(const row of requests()){
 cases.push({kind:row.type,provider:row.providerKey,ref:row.id,ticket:row.claimId,orderNumber:row.orderNumber,
  subject:row.product,sourceStatus:row.statusLabel,date:row.createdAt,status:'open',version:1,history:[],attachments:[]});
}
function marketCases(route,data,method){
 const reply=route==='/support/market-cases/reply';
 if(!reply&&route!=='/support/market-cases')return;
 if(method==='GET'&&!reply)return {providers:channels,create:true,status:true,reply:true,items:cases};
 if(method!=='POST'||data.attachments||data.deleteAttachment||!reply&&data.kind!=='support')return;
 const old=cases.find(row=>row.ref===data.ref);
 if(reply&&(!old||old.kind!==data.kind||Number(data.version)!==old.version))return;
 if(!reply&&(!Object.hasOwn(channels,data.provider)||!text(data.subject,200)||!text(data.ticket,100)))return;
 const note=text(data.note,2400);
 if(!note||!['note','response'].includes(data.event)||!['open','waiting','closed'].includes(data.status))return;
 const item=reply?old:{kind:'support',ref:'demo-case-'+cases.length,version:0,attachments:[],history:[],
  provider:data.provider,date:text(data.date,10),ticket:text(data.ticket,100),subject:text(data.subject,200),orderNumber:text(data.orderNumber,100)};
 for(const field of ['damage','report','claim','outcome'])item[field]=text(data[field],500);
 item.status=data.status;item.version++;item.updated=now();
 item.history.push({event:data.event,author:user.name,date:now(),status:data.status,note});
 if(!reply)cases.unshift(item);
 return item;
}

const notices=[
 ['client-marketplaces','orders','new_order','Yeni bir örnek sipariş geldi.'],
 ['customer-orders','deliveries','client_delivery_added','Sipariş teslimat listesine eklendi.'],
 ['stocks','inventory','inventory_low','Örnek ürünün stok seviyesi azaldı.'],
 ['resolved','support','support','Dönem raporu talebiniz yanıtlandı.'],
 ['client-marketplaces','orders','new_order','İkinci örnek sipariş geldi.']
].map(([category,view,event,message],i)=>({id:i+1,category,view,events:[event],message,companyId:company.id,company:company.name,
 createdAt:new Date(Date.now()-60000*(i+1)).toISOString(),read:i===4,...(view==='support'?{type:'resolved',targetId:1}:{type:'operation',clientSummary:true})}));
notices.push({id:6,type:'operation',category:'payments',events:['payment_updated'],view:'payments',operation:'approved',
 companyId:company.id,company:company.name,payoutChannel:providers[0],payoutDate:today(),createdAt:now(),read:false});
const undo=new Map();
let undoId=0;
function notifications(route,q,data,method){
 const category=q.get('category')||'all';
 const visible=key=>notices.filter(row=>!row.hidden&&(key==='all'||row.category===key));
 const rows=visible(category);
 const counts=entries=>{const read=entries.filter(row=>row.read).length;return {all:entries.length,read,unread:entries.length-read};};
 if(route==='/notifications'&&method==='GET'){
  const filter=q.get('filter')||'all';
  const items=rows.filter(row=>filter==='all'||filter===(row.read?'read':'unread'));
  return {items,counts:counts(rows),totalUnread:counts(visible('all')).unread,hasMore:false,through:{operation:6,resolved:4},
   categoryCounts:Object.fromEntries(notices.map(({category:key})=>[key,counts(visible(key))])),undoId:undo.get(category)?.id??null};
 }
 if(route==='/notifications/operation/6'&&method==='GET')return notices.at(-1);
 if(route==='/notifications/resolved/4'&&method==='GET')return {targetId:1};
 if(method!=='POST')return;
 if(route==='/notifications/operation/6/read')notices.at(-1).read=true;
 else if(route==='/notifications/resolved/4/read')notices[3].read=true;
 else if(route==='/notifications/read-all')rows.forEach(row=>row.read=true);
 else if(route==='/notifications/dismiss-all'){
  undo.set(category,{id:++undoId,rows});rows.forEach(row=>row.hidden=true);
 }else if(route==='/notifications/undo'&&undo.has(category)&&undo.get(category).id===data.undoId){
  undo.get(category).rows.forEach(row=>row.hidden=false);undo.delete(category);
 }else return;
 return {ok:true};
}

const brands=['Örnek Ev','Örnek Mutfak'];
function files(route,q){
 const shopify=route==='/file-center/shopify'||q.get('scope')==='shopify';
 if(route==='/file-center/archive'){
  const items=(shopify?['shopify']:['stock','orders','finance']).map((category,index)=>({
   category,id:'demo-'+category,type:index===1?'pdf':'xlsx',createdAt:stamp(),
   name:['Ürün listesi.xlsx','Sipariş dökümü.pdf','Finans raporu.xlsx'][index]
  }));
  return paginate(items,q,10);
 }
 if(!['/file-center/products','/file-center/shopify'].includes(route))return;
 const items=products(['Shopify']).map((p,i)=>{
  const quantity=i===7?0:i+2,sku='DEMO-'+String(i+1).padStart(3,'0'),barcode='ORNEK-'+(100+i);
  const price=p.grossCents/p.quantity;
  return {key:'demo-product-'+i,name:p.title,sku,barcode,quantity,brand:brands[i%2],price:price/100,status:quantity?'ACTIVE':'DRAFT',
   purchasePriceCents:Math.round(price*.65),marketplaceIdentifiers:providers.map(provider=>({provider,sku,barcode})),
   markets:Object.fromEntries(providers.map((provider,j)=>[provider,{listed:i!==j,status:i===j?'not_found':quantity?'active':'closed'}]))};
 }).filter(row=>matchesText([row.name,row.sku,row.barcode,row.brand],q.get('query'))&&(!q.get('brand')||q.get('brand')===row.brand));
 if(shopify)return {items,currency:'TRY',next:null};
 const sort=q.get('sort');
 if(sort==='name_desc'||sort==='name_asc')items.sort((a,b)=>a.name.localeCompare(b.name,'tr')*(sort==='name_desc'?-1:1));
 if(sort==='category')items.sort((a,b)=>a.brand.localeCompare(b.brand,'tr'));
 const availability=q.get('availability')||'stocked';
 return {...paginate(items.filter(item=>availability==='all'||(availability==='stocked')===(item.quantity>0)),q,10),
  brands:brands.map(label=>({label,value:label})),providers:providers.map(name=>({name,ready:true})),showPurchasePrice:true};
}

const shop='Shopify';
function shopPayments(from,to){
 const payment=paymentReport(from,to);
 const items=payment.items.filter(row=>row.channel===providers[0]&&row.expectedDate>=from&&row.expectedDate<=to).map(row=>({...row,channel:shop}));
 const sum=condition=>items.reduce((total,item)=>total+(condition(item)?item.actualCents??item.expectedCents:0),0);
 return {from,to,channel:shop,marketplaces:[shop],items,summary:{receivedCents:sum(i=>i.status==='paid'),
  estimatedCents:sum(i=>i.verification==='estimated'),confirmedCents:sum(i=>i.verification==='confirmed'&&i.status!=='paid')},
  upcoming:{today:today(),periodItems:payment.upcoming.periodItems.filter(i=>i.channel===providers[0]).map(i=>({...i,channel:shop}))}};
}
function shopify(route,q){
 const detail=/^\/orders\/(81\d{3})$/.exec(route);
 if(detail){
  const row=orderDetail(Number(detail[1])-80000);if(!row)return;
  const number='SHOP-'+row.id;
  return {...row,id:Number(detail[1]),provider:shop,orderNumbers:[number],externalId:number,
   packages:row.packages.map(pack=>({...pack,provider:shop,orderNumber:number}))};
 }
 if(!['scope','provider','channel'].some(key=>q.get(key)?.toLowerCase()==='shopify'))return;
 if(route==='/orders'){
  const rows=orders(new URLSearchParams()).items.map(row=>({...row,id:row.id+80000,provider:'shopify',
   orderNumbers:['SHOP-'+row.id],externalId:'SHOP-'+row.id}));
  return {...paginate(rows.filter(row=>matchesText(row,q.get('query'))&&matchesDate(row.createdAt,q)&&
   (!q.get('status')||q.get('status')==='all'||q.get('status')===row.state)),q,20),providers:[shop],sources:[]};
 }
 if(route==='/returns'){
  const row={...returns(new URLSearchParams()).items[0],provider:'shopify',orderNumber:'SHOP-1001',id:'SHOP-IADE-1',type:'return'};
  const show=q.get('type')!=='cancellation'&&['all','pending',null].includes(q.get('status'))&&matchesText(row,q.get('search'));
  return {...paginate(show?[row]:[],q,20),sources:[]};
 }
 if(!['/dashboard','/analytics/report','/payments/calendar','/sales/detail'].includes(route))return;
 const month=q.get('month')||today().slice(0,7);
 const from=q.get('from')||month+'-01',to=q.get('to')||(month===today().slice(0,7)?today():new Date(Date.UTC(+month.slice(0,4),+month.slice(5),0)).toISOString().slice(0,10));
 const days=dates(from,to).map(day=>daily(shop,day)),summary=totals(days);
 if(route==='/dashboard')return {company,sales:[{channel:shop,available:true,...summary}],from,to};
 const payments=shopPayments(from,to);
 if(route==='/payments/calendar')return payments;
 const previousFrom=shift(from,-days.length),previousTo=shift(from,-1);
 const catalog=products([shop]);
 return {company,channel:shop,from,to,previousFrom,previousTo,generatedAt:stamp(),availableChannels:1,selectedChannels:1,comparisonAvailable:true,
  refundsVerified:true,notes:[],series:[{channel:shop,available:true,asOf:stamp(),days}],totals:summary,
  previousTotals:totals(dates(previousFrom,previousTo).map(day=>daily(shop,day))),products:catalog,payments,
  ...(route==='/sales/detail'?{available:true,asOf:stamp(),topProducts:catalog,productCount:catalog.length,page:0,hasMore:false}:{})};
}

export function customer(route,q,data={},method='GET'){
 if(q.getAll('company').some(id=>id!==String(company.id))||!data||data.company!=null&&Number(data.company)!==company.id)return;
 let result;
 if(route.startsWith('/account/'))result=account(route,q,data,method);
 else if(route.startsWith('/support/tickets'))result=support(route,q,data,method);
 else if(route.startsWith('/support/market-cases'))result=marketCases(route,data,method);
 else if(route==='/notifications'||route.startsWith('/notifications/'))result=notifications(route,q,data,method);
 else if(method==='GET')result=route.startsWith('/file-center/')?files(route,q):shopify(route,q);
 if(result!==undefined)return structuredClone(result);
}
