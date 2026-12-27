import {company,providers,stamp,today,shift} from './data.js';
import {inventory,returns} from './workspace-data.js';
import {exampleRows} from './assistant.js';
import {matchesDate,matchesText,paginate} from './record-filters.js';

const keys={n11:'n11',Pazarama:'pazarama','Koçtaş':'koctas',idefix:'idefix'};
const selected=(filter,...values)=>!filter||filter==='all'||values.includes(filter);

export function cargoLabels(result){
 return {...result,items:result.items.map(row=>{
  const code='DEMO-'+(1000+providers.indexOf(row.provider)*100+row.id%100);
  return {...row,orderNumber:code,shippingLabels:[{format:'CODE128',packageId:code,value:code,carrier:'Yurtiçi Kargo'}]};
 })};
}

function questions(){
 const samples=[
  ['waiting','Teslimat öncesi telefonla bilgi veriliyor mu?',''],
  ['answered','Kurulum için nasıl randevu alabilirim?','Teslimattan sonra yetkili servisle iletişime geçebilirsiniz.'],
  ['approval_pending','Ürünün garanti belgesi var mı?','Garanti belgesi ürün kutusunda yer alır.'],
  ['rejected','Mağazadan teslim alabilir miyim?','Bu ürün yalnızca adrese teslim edilir.']
 ];
 const catalog=inventory(new URLSearchParams()).items;
 const now=Date.now();
 return providers.flatMap((provider,index)=>samples.map(([status,question,replyBody],offset)=>{
  const {title,sku}=catalog[(index+offset)%catalog.length],id=100+index*10+offset;
  return {provider,providerKey:keys[provider],id,threadId:id,title,sku,productCode:sku,question,
   created:new Date(now-(index+4*offset)*3600000).toISOString(),readOnly:true,storeQuestion:true,
   canMarkRead:false,canInspect:true,canReply:false,status,replyBody,unread:status==='waiting'};
 }));
}

function inbox(q){
 const rows=questions(),provider=q.get('provider');
 const visible=rows.filter(row=>selected(provider,row.providerKey,row.provider));
 const items=visible.filter(row=>selected(q.get('status')||'waiting',row.status)&&matchesText([row.question,row.title,row.sku,row.replyBody],q.get('q')));
 items.sort((a,b)=>a.created.localeCompare(b.created)*(q.get('sort')==='oldest'?1:-1));
 return {available:true,waitingProviderCounts:Object.fromEntries(rows.filter(row=>row.unread).map(row=>[row.providerKey,1])),
  rejectedCount:visible.filter(row=>row.status==='rejected').length,...paginate(items,q,10)};
}

function thread(id){
 const row=questions().find(item=>String(item.id)===id);
 if(!row)return;
 const messages=[{sender:'CUSTOMER_USER',body:row.question,created:row.created}];
 if(row.status==='answered')messages.push({sender:'SHOP_USER',body:row.replyBody,created:row.created});
 return {...row,jobs:[],data:{recipients:[],questionStatus:0},messages,replySupported:false,attachmentsSupported:false};
}

export function requests(){
 const base=returns(new URLSearchParams()).items[0];
 return [{...base,type:'return',providerKey:'n11',skus:['DEMO-002']},
  {...base,id:'DEMO-IPTAL-002',type:'cancellation',provider:'Pazarama',providerKey:'pazarama',claimId:'DEMO-IPTAL-002',
   skus:['DEMO-002'],group:'approved',statusLabel:'İptal onaylandı',reason:'Yanlış ürün seçildi'}];
}

function claims(q){
 const items=requests().filter(row=>selected(q.get('type')||'return',row.type)&&selected(q.get('status'),row.group)
  &&selected(q.get('provider'),row.providerKey,row.provider)&&matchesText(row,q.get('search'))&&matchesDate(row.createdAt,q));
 return {...paginate(items,q,20),sources:providers.map(provider=>({provider,state:'ready',lastSuccessAt:stamp()}))};
}

function offers(provider,catalog){
 const stocks=new Map(catalog.map(item=>[item.sku,item.marketplaceStocks.find(entry=>entry.provider===provider)?.quantity]));
 return exampleRows(provider).map((row,index)=>({...row,stock:stocks.get(row.sku),barcode:'DEMO-BC-'+(index+1)}));
}

function marketplace(q){
 const provider=q.get('provider'),filter=q.get('filter')||'active';
 if(!providers.includes(provider)||!['active','unknown'].includes(filter))return;
 const now=Date.now(),checkedAt=new Date(now).toISOString(),previous=new Date(now-86400000).toISOString();
 const items=filter==='unknown'?[]:offers(provider,inventory(new URLSearchParams()).items).map(({title,sku,sale,offer,stock,barcode},index)=>{
  const listingKey=(providers.indexOf(provider)*100+index+1).toString(16).padStart(64,'0');
  const won=sale<=offer,previousPrice=index<5?sale+(won?-5000:5000):offer+5000;
  return {name:title,title,sku,brand:'Örnek',barcode,listingKey,status:'active',quantity:stock,
   priceCents:sale,competitorAt:checkedAt,competitorCents:offer,competitorSellerName:'Örnek mağaza',
   ownOfferRank:won?1:2,buyboxWon:won,competitorDeltaCents:offer-previousPrice,
   ...(index<5?{buyboxChangedAt:checkedAt,buyboxChange:won?'won':'lost'}:{}),
   competitorHistory:[{at:previous,priceCents:previousPrice},{at:checkedAt,priceCents:offer}]};
 }).filter(row=>matchesText([row.name,row.brand,row.sku,row.barcode],q.get('query')));
 return {provider,filter,companyId:company.id,ready:true,complete:true,showPrices:true,checkedAt,
  competitorSource:'ready',unverifiedCount:0,...paginate(items,q,20)};
}

// The synthetic catalog has one active, verified offer per SKU on every channel.
function comparisonCards(){
 const catalog=inventory(new URLSearchParams()).items;
 const channels=providers.map(name=>[name,new Map(offers(name,catalog).map(row=>[row.sku,row]))]);
 return catalog.map(({key,title,sku})=>{
  const markets=Object.fromEntries(channels.map(([provider,rows])=>{
   const {sale,stock,barcode}=rows.get(sku);
   const offer={sku,barcode,status:'active',quantity:stock,priceCents:sale};
   return [provider,{...offer,presence:'present',offers:[offer]}];
  }));
  return {key,name:title,sku,barcode:markets[providers[0]].barcode,markets};
 });
}

function comparison(route,q){
 const provider=q.get('provider')||'',target=q.get('target')||'',presence=q.get('presence')||'',filter=q.get('filter')||'all';
 if((provider&&!providers.includes(provider))||(target&&(!providers.includes(target)||provider===target||!presence))||
    !['','all','missing','present','review'].includes(presence)||!['all','active','closed'].includes(filter))return;
 const cards=comparisonCards(),checkedAt=stamp();
 if(route==='/inventory/set-analysis'){
  const matches=cards.map(({key,sku})=>({key,sku,evidence:providers,missing:[]}));
  return {company:company.id,cards,providers,issues:[],prices:true,costs:false,sets:[],matches,canSave:false};
 }
 const key=q.get('key');
 const rows=cards.filter(card=>(!key||card.key===key)&&matchesText([card.name,card.sku,card.barcode],q.get('query'))&&filter!=='closed');
 if(route==='/inventory/marketplace-changes'){
  const changes=rows.flatMap(card=>providers.filter(name=>!provider||provider===name).map(name=>({
   provider:name,at:checkedAt,title:card.name,sku:card.sku,status:'changed',
   changes:[{field:'Stok adedi',before:card.markets[name].quantity+1,after:card.markets[name].quantity}]
  })));
  return paginate(changes,q,10);
 }
 const channels=providers.map(name=>({name,code:keys[name],checkedAt,ready:true,complete:true,
  activeCount:cards.length,listingCount:cards.length,totalQuantity:cards.reduce((sum,card)=>sum+card.markets[name].quantity,0)}));
 const items=selected(presence,'present')?rows:[];
 const page=q.get('export')==='xlsx'?{items,total:items.length}:paginate(items,q,10);
 return {...page,company:company.id,companyName:company.name,provider,providers:channels,filter,cardCount:cards.length,showPrices:true,
  ...(presence?{presence,target,presenceCounts:{all:rows.length,present:rows.length,missing:0,review:0}}:{}),
  ...(key&&q.get('resolveAlias')==='1'?{resolvedKey:items[0]?.key??null}:{})};
}

function profit(q){
 const day=today(),channelFilter=q.get('channel');
 const items=providers.flatMap((channel,offset)=>!selected(channelFilter,channel,keys[channel])?[]:
  exampleRows(channel).map(({title,sku,sale,cost,fees},index)=>({
   orderNumber:'DEMO-'+(1000+offset*100+index),orderedAt:shift(day,-index)+'T10:00:00+03:00',channel,
   products:[{sku,title,quantity:1}],salesCents:sale,purchaseCents:cost,serviceCents:12500,commissionCents:fees-12500,
   commissionRateBasisPoints:1200+offset*100,commissionSource:channel==='n11'?'marketplace_rate':'marketplace_effective',
   afterDeductionsCents:sale-fees,status:'reconciled',financialStatus:'reconciled',purchaseStatus:'known',currentPurchaseCost:false
  }))).filter(row=>matchesDate(row.orderedAt,q)).sort((a,b)=>b.orderedAt.localeCompare(a.orderedAt));
 // Finance uses one-based page numbers, unlike the other workspace tables.
 const requested=Number(q.get('pageSize')),pageSize=[20,50,100].includes(requested)?requested:10;
 const page=Math.max(1,Math.min(Math.ceil(items.length/pageSize),Math.floor(Number(q.get('page'))||1)));
 return {rows:items.slice((page-1)*pageSize,page*pageSize),total:items.length,page,pageSize,
  from:q.get('from')||shift(day,-7),to:q.get('to')||day,marketplaces:providers};
}

export function operations(route,q,data,method){
 if(method!=='GET'||(q.has('company')&&q.get('company')!==String(company.id))||
    (data?.company!=null&&Number(data.company)!==company.id))return;
 switch(route){
  case '/inbox/notifications':return inbox(q);
  case '/returns':return claims(q);
  case '/inventory/categories':{
   const {categories}=inventory(new URLSearchParams());
   return {items:categories.map(({value,label,count})=>({id:value,name:label,path:label,count,active:true,parentId:'',version:1})),channels:providers};
  }
  case '/inventory/marketplace-status':
  case '/inventory/marketplace-changes':
  case '/inventory/set-analysis':return comparison(route,q);
  case '/inventory/marketplace-products':return marketplace(q);
  case '/finance/profitability':return profit(q);
 }
 if(/^\/inbox\/threads\/\d+$/.test(route))return thread(route.split('/').at(-1));
}
