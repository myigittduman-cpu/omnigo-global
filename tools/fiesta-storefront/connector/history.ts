// Prefix for the signed Fiesta bridge. No caller-supplied path, company or projection.
type HistoryResource='sales'|'purchases'|'offers'|'movements';
const historyPaths={
  sales:'sales_invoices',purchases:'purchase_bills',offers:'sales_offers',movements:'stock_movements'
} as const;

function historyChoice(value:unknown,allowed:readonly string[]):string|null{
  return typeof value==='string'&&allowed.includes(value)?value:null;
}
function historyDate(value:unknown):string|null{
  if(typeof value!=='string'||!/^\d{4}-\d\d-\d\d$/.test(value))return null;
  const time=Date.parse(value+'T00:00:00Z');
  return Number.isFinite(time)&&new Date(time).toISOString().slice(0,10)===value?value:null;
}
function historyCurrency(value:unknown):string|null{
  return value==='TRL'?'TRY':historyChoice(value,['TRY','USD','EUR','GBP']);
}
function historyCents(value:unknown):number|null{
  if(typeof value!=='number'&&typeof value!=='string')return null;
  const match=/^(-?)(\d{1,12})(?:\.(\d{1,12}))?$/.exec(String(value));
  if(!match)return null;
  const digits3=(match[3]||'').padEnd(3,'0').slice(0,3);
  const cents=Number(match[2])*100+Math.floor((Number(digits3)+5)/10);
  return cents&&match[1]?-cents:cents;
}
function historyCode(value:unknown):string|null{
  if(typeof value!=='string')return null;
  const code=value.trim();
  if(!/^[A-Za-z0-9][A-Za-z0-9._/-]{0,39}$/.test(code)||!/[0-9]/.test(code))return null;
  if(/^TR\d{24}$/i.test(code)||/^\d{10,12}$/.test(code.replace(/[./-]/g,'')))return null;
  return code;
}
function historyNumber(a:Fields,offer:boolean):string|null{
  if(offer)return historyCode(a.offer_no)??historyCode(a.order_no);
  const number=historyCode(a.invoice_no);
  if(number!==null)return number;
  const series=a.invoice_series,id=a.invoice_id;
  if(typeof series!=='string'||!/^[A-Za-z0-9]{1,10}$/.test(series)||
     (typeof id!=='string'&&typeof id!=='number')||!/^\d{1,12}$/.test(String(id)))return null;
  return historyCode(series+String(id));
}
function historyLink(row:Fields,name:string):unknown{
  const rel=isObj(row.relationships)?row.relationships[name]:null;
  return isObj(rel)?rel.data:undefined;
}
function historyRelated(included:unknown,type:'payments'|'products'):Map<string,Fields>{
  const byId=new Map<string,Fields>();
  if(included===undefined)return byId;
  if(!Array.isArray(included)||included.length>675)throw new Upstream(502);
  let related=0,contacts=0,documents=0;
  for(const child of included){
    if(type==='payments'&&isObj(child)&&
       (child.type==='e_invoices'||child.type==='e_archives'||child.type==='e_smms')){
      if(++documents>25)throw new Upstream(502);
      continue;
    }
    if(type==='payments'&&isObj(child)&&child.type==='contacts'){
      if(++contacts>25)throw new Upstream(502);
      continue;
    }
    if(++related>625)throw new Upstream(502);
    if(!isObj(child)||child.type!==type)continue;
    if(!digits(child.id)||!isObj(child.attributes)||byId.has(child.id))throw new Upstream(502);
    byId.set(child.id,child);
  }
  return byId;
}
type HistoryPartyStatus='missing'|'invalid'|'employee'|'ambiguous'|'unlinked'|'person'|'unknownType'|'invalidTitle'|'unsupportedTitle'|
  'empty'|'unsafe'|'company'|'supplierAccount'|'unverifiedPayee'|'issuer'|'noIssuer'|'noIssuerType'|'unverifiedDocument'|'onlyPayee';
type HistoryParty={companyName:string|null;partyStatus:HistoryPartyStatus};
type HistoryContact=HistoryParty&{supplier:boolean;businessId?:string};

function historyTitle(attributes:Fields):HistoryParty{
  if(attributes.contact_type==='person')return {companyName:null,partyStatus:'person'};
  if(attributes.contact_type!=='company')return {companyName:null,partyStatus:'unknownType'};
  const raw=attributes.name;
  if(typeof raw!=='string'||!raw.trim())return {companyName:null,partyStatus:'empty'};
  const name=raw.normalize('NFC').replace(/[\p{Zs}\t]+/gu,' ').replace(/[‐‑–—]/gu,'-')
    .replace(/["“”«»]/gu,"'").replace(/^ +| +$/g,'');
  if(name.length>200||!/\p{L}/u.test(name))return {companyName:null,partyStatus:'invalidTitle'};
  if(/(?:\d{7}|[\da-f]{24})/iu.test(name.replace(/[ +()./'’\-]/g,''))||
     /(?:@|www\.|\.(?:com|net|org|tr)\b)/iu.test(name))return {companyName:null,partyStatus:'unsafe'};
  if(!/^[\p{L}\p{M}\p{N} .,'’&()+/\-]+$/u.test(name))return {companyName:null,partyStatus:'unsupportedTitle'};
  return {companyName:name,partyStatus:'company'};
}
function historyCompanies(included:unknown):Map<string,HistoryContact>{
  const names=new Map<string,HistoryContact>();
  if(!Array.isArray(included))return names;
  for(const item of included){
    if(!isObj(item)||item.type!=='contacts'||!digits(item.id))continue;
    if(names.has(item.id)||!isObj(item.attributes)){
      names.set(item.id,{companyName:null,partyStatus:'ambiguous',supplier:false});
      continue;
    }
    const a=item.attributes;
    const businessId=a.contact_type==='company'&&typeof a.tax_number==='string'&&/^\d{10}$/.test(a.tax_number)
      ?a.tax_number:undefined;
    names.set(item.id,{...historyTitle(a),supplier:a.account_type==='supplier',businessId});
  }
  return names;
}
function historyBillDocuments(included:unknown):Map<string,Fields|null>{
  const documents=new Map<string,Fields|null>();
  if(Array.isArray(included))for(const item of included){
    if(!isObj(item)||item.type!=='e_invoices'||!digits(item.id))continue;
    documents.set(item.id,documents.has(item.id)?null:item);
  }
  return documents;
}
// Only use the document linked to this row. Business identifiers never leave the worker.
function historyDocumentParty(row:Fields,documents:Map<string,Fields|null>,buyer?:HistoryContact):HistoryParty|null{
  const inbound=row.type==='purchase_bills';
  if(!inbound&&(row.type!=='sales_invoices'||!buyer?.businessId))return null;
  const link=historyLink(row,'active_e_document');
  if(!isObj(link)||link.type!=='e_invoices'||!digits(link.id))return null;
  const doc=documents.get(link.id);
  if(!doc||!isObj(doc.attributes))return {companyName:null,partyStatus:'noIssuer'};
  const owner=historyLink(doc,'invoice'),a=doc.attributes;
  if(a.direction!==(inbound?'inbound':'outbound')||a.status==='failed'||(owner!==undefined&&
     (!isObj(owner)||owner.type!==row.type||owner.id!==row.id)))
    return {companyName:null,partyStatus:'unverifiedDocument'};
  const businessId=inbound?a.from_vkn:a.to_vkn;
  if(typeof businessId!=='string'||!/^\d{10}$/.test(businessId)||/^(\d)\1+$/.test(businessId)||
     (!inbound&&buyer?.businessId!==businessId))
    return {companyName:null,partyStatus:'noIssuerType'};
  const result=historyTitle({contact_type:'company',name:a.contact_name});
  return result.companyName?{companyName:result.companyName,partyStatus:inbound?'issuer':'company'}:result;
}
function historyCompanyName(row:Fields,companies:Map<string,HistoryContact>,documents:Map<string,Fields|null>):HistoryParty{
  const purchase=row.type==='purchase_bills';
  const primary=historyLink(row,purchase?'supplier':'contact');
  // A relationship containing just a link or metadata is not a supplier identifier.
  const fallback=purchase&&primary===undefined&&isObj(row.relationships)&&
    (!Object.hasOwn(row.relationships,'supplier')||isObj(row.relationships.supplier)&&
      !Object.hasOwn(row.relationships.supplier,'data')&&
      (isObj(row.relationships.supplier.links)||isObj(row.relationships.supplier.meta)));
  if(purchase&&primary==null){
    const issuer=historyDocumentParty(row,documents);
    if(issuer?.companyName)return issuer;
    const payee=historyLink(row,'pay_to');
    if(!fallback||payee==null)return issuer??{companyName:null,partyStatus:payee==null?'missing':'onlyPayee'};
  }
  const party=fallback?historyLink(row,'pay_to'):primary;
  if(party===null||party===undefined)return {companyName:null,partyStatus:'missing'};
  if(isObj(party)&&party.type==='employees')return {companyName:null,partyStatus:'employee'};
  if(!isObj(party)||party.type!=='contacts'||!digits(party.id))return {companyName:null,partyStatus:'invalid'};
  const contact=companies.get(party.id);
  if(!contact){
    const issuer=purchase?historyDocumentParty(row,documents):null;
    return issuer??{companyName:null,partyStatus:'unlinked'};
  }
  if(fallback){
    if(!contact.supplier||historyLink(row,'spender')!=null)return {companyName:null,partyStatus:'unverifiedPayee'};
    if(contact.companyName)return {companyName:contact.companyName,partyStatus:'supplierAccount'};
  }
  if(!contact.companyName&&contact.businessId&&row.type==='sales_invoices'){
    const alternative=historyDocumentParty(row,documents,contact);
    if(alternative?.companyName)return alternative;
  }
  return {companyName:contact.companyName,partyStatus:contact.partyStatus};
}
function historyPayments(row:Fields,children:Map<string,Fields>,seen:Set<string>){
  const refs=historyLink(row,'payments');
  // Missing or incomplete linkage is different from a verified empty payment list.
  if(!Array.isArray(refs)||refs.length>25)return null;
  const payments=[];
  for(const ref of refs){
    if(!isObj(ref)||ref.type!=='payments'||!digits(ref.id)||seen.has(ref.id))throw new Upstream(502);
    seen.add(ref.id);
    const child=children.get(ref.id);
    if(!child||!isObj(child.attributes))return null;
    const owner=historyLink(child,'payable');
    if(owner!==undefined&&(!isObj(owner)||owner.type!==row.type||owner.id!==row.id))throw new Upstream(502);
    const a=child.attributes;
    payments.push({date:historyDate(a.date),currency:historyCurrency(a.currency),amountCents:historyCents(a.amount)});
  }
  return payments.sort((a,b)=>(b.date??'').localeCompare(a.date??''));
}
function historyMovement(row:Fields,a:Fields,products:Map<string,Fields>,primary:string|undefined){
  const product=products.get(relationship(row,'product'));
  const sku=product&&isObj(product.attributes)?historyCode(product.attributes.code):null;
  const warehouse=relationship(row,'warehouse'),source=historyLink(row,'source');
  const type=isObj(source)?historyChoice(source.type,['shipment_documents','sales_invoice_details','purchase_bill_details']):null;
  const value=a.quantity;
  const quantity=(typeof value==='number'||typeof value==='string')&&/^-?\d{1,9}(?:\.\d{1,8})?$/.test(String(value))?Number(value):null;
  return {date:historyDate(a.date),quantity,sku,type,
    direction:quantity===null||quantity===0?null:quantity>0?'in':'out',
    mainWarehouse:warehouse&&digits(primary)?warehouse===primary:null};
}
function historyDocument(row:Fields,a:Fields,resource:HistoryResource,children:Map<string,Fields>,paymentIds:Set<string>){
  const offer=resource==='offers';
  const kind=offer?'offer':historyChoice(a.item_type,resource==='sales'?
    ['invoice','export','estimate','cancelled','recurring_invoice','recurring_estimate','recurring_export','refund']:
    ['purchase_bill','cancelled','recurring_purchase_bill','refund']);
  const status=offer?historyChoice(a.status,['accepted','rejected','waiting']):
    historyChoice(a.payment_status,['paid','overdue','unpaid','partially_paid','not_due','unscheduled']);
  return {date:historyDate(a.issue_date),dueDate:historyDate(a.due_date),number:historyNumber(a,offer),
    kind,status,currency:historyCurrency(a.currency),totalCents:historyCents(a.net_total),
    remainingCents:offer?null:historyCents(a.remaining),archived:typeof a.archived==='boolean'?a.archived:null,
    payments:offer?null:historyPayments(row,children,paymentIds)};
}
async function historyPage(c:SiteConfig,p:Profile,input:Fields){
  const {resource,page,archived}=input;
  if(input.action!=='history'||input.company!==4||!digits(c.company)||
     (resource!=='sales'&&resource!=='purchases'&&resource!=='offers'&&resource!=='movements')||
     typeof page!=='number'||!Number.isSafeInteger(page)||page<1||page>10000||
     (archived!==undefined&&(typeof archived!=='boolean'||resource==='movements'))||
     Object.keys(input).some(k=>!['company','action','resource','page','archived'].includes(k)))throw new Upstream(400);
  const path=historyPaths[resource],movement=resource==='movements';
  const query=new URLSearchParams({'page[number]':String(page),'page[size]':'25',sort:movement?'-id':'-issue_date'});
  if(archived!==undefined)query.set('filter[archived]',String(archived));
  const baseInclude=movement?'product':resource==='offers'?'contact':resource==='purchases'?'payments,pay_to':'payments,contact';
  const withDocument=resource==='sales'||resource==='purchases';
  query.set('include',withDocument?baseInclude+',active_e_document':baseInclude);
  const response=await authorized(c,p,async grant=>{
    const read=async()=>{
      const url=baseUrl+c.company+'/'+path+'?'+query;
      try{
        return await jsonResponse(await fetch(url,{method:'GET',headers:{Authorization:'Bearer '+grant.access,
          Accept:'application/vnd.api+json, application/json'},redirect:'error',signal:AbortSignal.timeout(10000)}));
      }catch(error){if(error instanceof Upstream)throw error;throw new Upstream(503);}
    };
    try{return await read();}
    catch(error){
      if(!withDocument||!(error instanceof Upstream)||(![400,422].includes(error.status)&&error.reason!=='size'))throw error;
      query.set('include',baseInclude);
      return read();
    }
  });
  const meta=isObj(response.meta)?response.meta:{};
  const pages=integerValue(meta.total_pages),total=integerValue(meta.total_count);
  if(!Array.isArray(response.data)||response.data.length>25||pages===null||pages<0||pages>10000||
     page>Math.max(1,pages)||(pages===0&&response.data.length>0)||
     (meta.current_page!==undefined&&integerValue(meta.current_page)!==page)||
     (total!==null&&(total<response.data.length||total>pages*25)))throw new Upstream(502);
  const children=historyRelated(response.included,movement?'products':'payments');
  const companies=historyCompanies(movement?undefined:response.included);
  const documents=historyBillDocuments(withDocument?response.included:undefined);
  const ids=new Set<string>(),paymentIds=new Set<string>();
  const rows=response.data.map((row:unknown)=>{
    if(!isObj(row)||row.type!==path||!digits(row.id)||!isObj(row.attributes)||ids.has(row.id))throw new Upstream(502);
    ids.add(row.id);
    const a=row.attributes;
    // Never relabel current invoices if the supplier ignored an archive filter.
    if(archived!==undefined&&a.archived!==archived)throw new Upstream(502);
    return movement?historyMovement(row,a,children,p.primary):
      {...historyDocument(row,a,resource,children,paymentIds),...historyCompanyName(row,companies,documents)};
  });
  return {resource,page,pages,total,rows};
}
