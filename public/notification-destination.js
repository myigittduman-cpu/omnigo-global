// Resolve notification destinations without broadening the account's page permissions.
import {customerCan} from './customer-access.js';
import {customerOrderView} from './customer-order-notifications.js';
import {sameWorkspace} from './workspace-context.js';
export const isMarketplaceChangeNotice=item=>Array.isArray(item?.events)&&item.events.includes('marketplace_product_changed');
export const isSetupNotice=item=>Array.isArray(item?.events)&&item.events.some(event=>['store_setup_started','store_setup_issue','store_setup_completed'].includes(event));

// Use the authorized detail response, never a product key supplied by a launch URL.
export function marketplaceChangeDestination(detail,state,token){
 const notice=detail.marketplaceChange,company=Number(token.company);
 const current=()=>state.user?.role==='admin'&&sameWorkspace(state,token)&&
  state.data?.workspaceAccess?.grants?.inventory?.viewMarketplaceStocks!==false;
 if(!current()||!isMarketplaceChangeNotice(detail)||!Number.isSafeInteger(company)||company<=0||
    Number(notice?.companyId)!==company||detail.companyId!=null&&Number(detail.companyId)!==company||
    !Number.isSafeInteger(notice.auditId)||notice.auditId<=0||
    typeof notice.productKey!=='string'||!/^[a-f0-9]{64}$/.test(notice.productKey)||
    typeof notice.provider!=='string'||!notice.provider.trim()||notice.provider.trim().toLowerCase()==='shopify')return null;
 const endpoint=path=>'/inventory'+path+(path.includes('?')?'&':'?')+new URLSearchParams({company});
 return {notice,endpoint,current};
}
const summaryPages=new Set(['orders','returns','shipments','deliveries','inventory','support']);

// Rebuild a page-only intent. Store summaries never open the administrator's event detail.
export function clientSummaryDestination(item,state){
 const companyId=Number(state.company);
 if(item?.clientSummary!==true||state.user?.role!=='client'||!Number.isSafeInteger(companyId)||companyId<=0||
    companyId!==Number(item.companyId)||companyId!==Number(state.user.companyId??state.user.company_id)||
    !summaryPages.has(item.view)||!customerCan(state,item.view))return null;
 return {companyId,type:item.view==='returns'?'order':'operation',view:item.view};
}
const pages={
 admin:new Set(['orders','shipments','support','payments','returns','inventory','connections','overview']),
 client:new Set(['orders','shipments','deliveries','support','payments','inventory','overview'])
};
export function notificationView(detail={},role,defaultView='orders'){
 const allowed=pages[role];if(!allowed)return null;
 if(role==='client'&&detail.view==='returns'&&detail.type==='order'&&!hasNotificationDetail(detail))return 'returns';
 if(isMarketplaceChangeNotice(detail))return role==='admin'&&detail.type==='operation'?'inventory':null;
 if(detail.view==='shopify'){
  const section=detail.type==='order'?'orders':detail.type==='operation'?'payments':null;
  return section&&detail.shopifySection===section?'shopify':null;
 }
 let requested=customerOrderView(detail)||detail.view;
 if(!requested&&typeof detail.url==='string'&&detail.url.startsWith('/?')){
  try{requested=new URL(detail.url,'https://notification.invalid').searchParams.get('view');}catch{}
 }
 if(requested==='overview'&&detail.type!=='operation')return null;
 if(requested)return allowed.has(requested)?requested:null;
 const events=Array.isArray(detail.events)?detail.events:[];
 const inferred=isSetupNotice(detail)?'overview':events.some(event=>['payment_updated','upcoming_payout_amount_changed'].includes(event))?'payments':events.some(event=>['inventory_low','inventory_restocked','inventory_restock_delayed','inventory_adjusted','purchase_price_updated','marketplace_import_started','marketplace_import_completed','marketplace_import_failed'].includes(event))?'inventory':events.includes('return_updated')?'returns':
  ['support','user','resolved'].includes(detail.type)?'support':detail.type==='shipment'?'shipments':detail.type==='integration'?'connections':detail.type?'orders':defaultView;
 return inferred===defaultView||allowed.has(inferred)?inferred:null;
}
export const hasNotificationDetail=detail=>Number.isSafeInteger(Number(detail?.noticeId))&&Number(detail.noticeId)>0;
