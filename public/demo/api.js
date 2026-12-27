import {chat} from './chat.js';
import {assistant} from './assistant.js';
import {customer,operationShortcuts} from './customer.js';
import {operations,cargoLabels} from './operations.js';
import {delivery} from './delivery.js';
import {company,user,today,stamp,dashboard,analytics,paymentReport,shipmentRows,providers,period} from './data.js';
import {access,deliveryMode,inventory,orders,orderDetail,stockHistory} from './workspace-data.js';
import {applyWorkspaceDesign} from '../workspace-design-state.js';
import {demoFinancialView} from './visibility.js';
import {activeShipmentExport} from '../shipment-export-rows.js';
import {demoCustomPages} from './custom-pages.js';
export function setCsrf(){}
export function setOperatorToken(){}
const denied=()=>{const error=new Error('Bu işlem örnek mağazada kullanılamaz. Gerçek bir işlem yapılmadı.');error.status=403;return error;};
export async function upload(){throw denied();}
function homeSummary(monthly){
 const date=today(),month=date.slice(0,7);
 const channels=providers.map(channel=>{
  const row=period(channel,monthly?month+'-01':date,date);
  return {channel,orders:row.orders-row.cancelOrders,[monthly?'turnoverCents':'grossCents']:row.netCents};
 });
 return {showAmounts:true,channels,...(monthly?{month}:{date})};
}
export async function api(path,method='GET',data={}){
 const url=new URL(path,'https://demo.invalid'),route=url.pathname,q=url.searchParams;
 if(url.origin!=='https://demo.invalid')throw denied();
 if(q.getAll('company').some(value=>value!==String(company.id)))throw denied();
 if(data?.company!=null&&Number(data.company)!==company.id)throw denied();
 if(route==='/omnigo-ai'&&method==='POST')return assistant(data);
 const example=chat(route,q,data,method)??customer(route,q,data,method)??operations(route,q,data,method)??delivery(route,q,data,method);
 if(example!==undefined){
  applyWorkspaceDesign(example?.workspaceDesign);
  return structuredClone(example);
 }
 const readAction=method==='GET'||(method==='POST'&&['/shipments/search','/shipments/export'].includes(route));
 if(!readAction)throw denied();
 let result;
 if(route==='/status')result={needsSetup:false,demo:false,portalRole:'client'};
 else if(route==='/me')result={user,csrf:'',demo:false};
 else if(route==='/companies')result=[company];
 else if(route==='/custom-pages')result={items:demoCustomPages,version:1};
 else if(route.startsWith('/account/page-builder'))throw denied();
 else if(route==='/dashboard')result={...dashboard(q.get('month')||today().slice(0,7),q.get('from'),q.get('to')),homeMonth:homeSummary(true),publicDemo:true,
  workspaceAccess:access,storeMarketplaces:providers,shopifyAvailable:!deliveryMode,
  operationShortcuts:deliveryMode?{mailboxes:[],marketplaces:[]}:operationShortcuts,
  inventoryLayout:{marketplaceChannels:providers,settings:{mode:'both'}},
  marketplaceQuestionsPending:4,marketplaceRequestsPending:1,modules:{shipments:true,deliveries:deliveryMode},workspaceDesign:{mode:'balanced',version:0}};
 else if(route==='/inventory')result=inventory(q);
 else if(route==='/inventory/product')throw denied();
 else if(route==='/inventory/history')result=stockHistory(q);
 else if(route==='/orders')result=q.get('view')==='daily'?homeSummary(false):orders(q);
 else if(/^\/orders\/\d+$/.test(route))result=orderDetail(route.split('/').at(-1));
 else if(route==='/websites')result={items:[]};
 else if(route==='/shipments/editing')result={items:[],editing:false};
 else if(route==='/analytics/report')result=analytics(q.get('from'),q.get('to'),q.get('channel')||'all');
 else if(route==='/payments/calendar')result=paymentReport(q.get('from'),q.get('to'),q.get('channel')||'all');
 else if(route==='/sales/detail'){
  const report=analytics(q.get('from'),q.get('to'),q.get('channel')),products=report.products;
  result={...report,available:true,asOf:stamp(),topProducts:[...products].sort((a,b)=>b.netQuantity-a.netQuantity).slice(0,10),productCount:products.length,page:0,hasMore:false};
 }else if(route==='/shipments/revision')result={revision:'demo-1'};
 else if(['/shipments','/shipments/search','/shipments/export'].includes(route)){
  const month=q.get('month')||today().slice(0,7),provider=q.get('provider')||'all',city=q.get('city')||'all';
  if(!/^\d{4}-(0[1-9]|1[0-2])$/.test(month)||!(provider==='all'||[...providers,'Hepsiburada','PTT AVM'].includes(provider)))throw denied();
  let items=(provider==='all'?providers.flatMap((name,index)=>shipmentRows(month,name).map(row=>({...row,id:row.id+index*100,provider:name}))):shipmentRows(month,provider)).filter(row=>city==='all'||row.province===city);
  const totalRecords=items.length,filters=data.filters||{},query=String(data.query||'').toLocaleLowerCase('tr-TR');
  items=items.filter(row=>(!query||Object.values(row).join(' ').toLocaleLowerCase('tr-TR').includes(query))&&Object.entries(filters).every(([key,value])=>!value||(key==='dateFrom'?row.orderedAt.slice(0,10)>=value:key==='dateTo'?row.orderedAt.slice(0,10)<=value:['invoiced','cancelled','shipped'].includes(key)?Boolean(row[key])===(value==='yes'):row[key]===value)));
  if(route==='/shipments/export'&&Array.isArray(data.ids)){
   const selected=new Set(data.ids);items=items.filter(row=>selected.has(row.id));
  }
  const pageSize=[20,50,100].includes(Number(q.get('pageSize')))?Number(q.get('pageSize')):10,total=items.length,page=Math.min(Math.max(0,Number(q.get('page'))||0),Math.max(0,Math.ceil(total/pageSize)-1));
  result={company,city,provider,month,total,totalRecords,page,pageSize,hasMore:(page+1)*pageSize<total,revision:'demo-1',items:route==='/shipments/export'?items:items.slice(page*pageSize,(page+1)*pageSize),query,filters,undo:false,deleted:false};
  if(route==='/shipments/export')result=activeShipmentExport(result);
  else if(!deliveryMode)result=cargoLabels(result);
 }
 if(result===undefined)throw denied();
 if(['/dashboard','/inventory','/orders','/analytics/report','/payments/calendar','/sales/detail'].includes(route)||/^\/orders\/\d+$/.test(route)){
  const sales=['/dashboard','/analytics/report','/sales/detail'].includes(route);
  result={...demoFinancialView(result,sales),sensitiveVisibility:{cancellations:false,returns:false},...(sales?{turnoverDisplayBasis:'after_cancellations'}:{})};
  if(route==='/inventory')result.items=result.items.map(item=>({...item,sensitiveVisibility:result.sensitiveVisibility}));
 }
 applyWorkspaceDesign(result?.workspaceDesign);
 return structuredClone(result);
}
