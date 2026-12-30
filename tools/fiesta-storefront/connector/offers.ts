type OperationRecord={external_id:string|null;stamp:string};
async function operationStore(db:Store):Promise<void>{
  await db.prepare('CREATE TABLE IF NOT EXISTS fiesta_write_guard(op TEXT PRIMARY KEY,stamp TEXT NOT NULL,external_id TEXT)').run();
}
async function operationRead(db:Store,op:string):Promise<OperationRecord|null>{
  return db.prepare('SELECT external_id,stamp FROM fiesta_write_guard WHERE op=?').bind(op).first<OperationRecord>();
}
async function operationStart(db:Store,op:string,stamp:string):Promise<void>{
  const result=await db.prepare('INSERT OR IGNORE INTO fiesta_write_guard(op,stamp) VALUES(?,?)').bind(op,stamp).run();
  if(result.meta.changes!==1)throw new Upstream(409);
}
async function operationFinish(db:Store,op:string,id:string):Promise<void>{
  const result=await db.prepare('UPDATE fiesta_write_guard SET external_id=? WHERE op=? AND external_id IS NULL').bind(id,op).run();
  if(result.meta.changes!==1)throw new Upstream(409);
}
function orderLinks(o:EstimateOrder,contact:string,kind:'sales_offer_details'|'sales_invoice_details',warehouse?:string){
  const data=o.lines.map(line=>({type:kind,attributes:{quantity:line.quantity,vat_rate:line.vat,unit_price:Number(line.unit)},
    relationships:{product:{data:{type:'products',id:line.id}},...(warehouse?{warehouse:{data:{type:'warehouses',id:warehouse}}}:{})}}));
  return {contact:{data:{type:'contacts',id:contact}},details:{data}};
}
function addressFields(o:EstimateOrder){
  const {address,city,district,tax_number,tax_office}=o.contact;
  return {billing_address:address,city,district,tax_number,tax_office};
}
function verifiedLines(r:Fields,o:EstimateOrder,id:string,kind:'sales_offers'|'sales_invoices'){
  const d=r.data;
  estimateAssert(isObj(d)&&d.type===kind&&d.id===id&&isObj(d.attributes)&&Array.isArray(r.included)&&isObj(d.relationships));
  const a=d.attributes,contact=relationship(d,'contact');
  estimateAssert(a.archived===false&&a.order_no===o.reference&&a.currency==='TRL'&&pennies(a.net_total)===o.total&&
    contact&&r.included.some(v=>isObj(v)&&v.id===contact&&sameBuyer(v,o.contact)));
  const rel=d.relationships.details;
  estimateAssert(isObj(rel)&&Array.isArray(rel.data)&&rel.data.length===o.lines.length);
  const pending=o.lines.slice(),details:Record<string,EstimateLine>={};
  for(const ref of rel.data){
    estimateAssert(isObj(ref)&&ref.type===(kind==='sales_offers'?'sales_offer_details':'sales_invoice_details')&&digits(ref.id)&&!details[ref.id]);
    const detail=r.included.find(v=>isObj(v)&&v.type===ref.type&&v.id===ref.id);
    estimateAssert(isObj(detail)&&isObj(detail.attributes));
    const attr=detail.attributes;
    const index=pending.findIndex(line=>line.id===relationship(detail,'product')&&line.quantity===integerValue(attr.quantity)&&
      line.vat===integerValue(attr.vat_rate)&&Number(line.unit)===Number(attr.unit_price));
    estimateAssert(index>=0&&Number(attr.discount_value??0)===0);
    details[ref.id]=pending.splice(index,1)[0];
  }
  return {a,contact,details,relationships:d.relationships};
}
const offerMemo=(o:EstimateOrder)=>'Omnigo '+o.source+' '+o.key;
async function verifiedOffer(c:SiteConfig,p:Profile,o:EstimateOrder,id:string){
  const response=await offerApi(c,p,'sales_offers/'+id+'?include=contact,details,details.product,sales_invoice');
  const {a,contact,relationships}=verifiedLines(response,o,id,'sales_offers');
  estimateAssert(a.description===offerMemo(o)&&(a.status==='accepted'||a.status==='waiting')&&
    isObj(relationships.sales_invoice)&&relationships.sales_invoice.data===null);
  return contact;
}
async function processOffer(c:SiteConfig,p:Profile,db:Store,input:Fields){
  const o=estimateOrder(input),op='offer:'+o.key;
  await operationStore(db);
  const stamp=await sidFor(JSON.stringify(o));
  const saved=await operationRead(db,op);
  if(saved)estimateAssert(saved.stamp===stamp);
  let id=saved?.external_id;
  if(input.action==='verifyOffer')estimateAssert(digits(id)&&id===input.id);
  if(!id&&saved){
    // A missing POST response is reconciled by exact reference, never by repeating the POST.
    const q=new URLSearchParams({'filter[query]':o.key,'page[size]':'25'});
    const lookup=await offerApi(c,p,'sales_offers?'+q);
    estimateAssert(Array.isArray(lookup.data)&&isObj(lookup.meta)&&integerValue(lookup.meta.total_pages)===1);
    const matches=lookup.data.filter(v=>isObj(v)&&v.type==='sales_offers'&&digits(v.id)&&isObj(v.attributes)&&v.attributes.description===offerMemo(o)&&v.attributes.order_no===o.reference);
    estimateAssert(matches.length===1&&digits(matches[0].id));id=String(matches[0].id);
  }
  if(!id){
    estimateAssert(input.action==='createOffer'&&!saved);
    const customer=await resolveCustomer(c,p,db,o.contact);
    await operationStart(db,op,stamp);
    const result=await offerApi(c,p,'sales_offers',{data:{type:'sales_offers',
      attributes:{issue_date:todayTR(),order_no:o.reference,description:offerMemo(o),currency:'TRL',...addressFields(o)},
      relationships:orderLinks(o,customer,'sales_offer_details')}});
    estimateAssert(isObj(result.data)&&result.data.type==='sales_offers'&&digits(result.data.id));id=result.data.id;
  }
  await verifiedOffer(c,p,o,id);
  if(!saved?.external_id)await operationFinish(db,op,id);
  return {kind:'sales_offer',id,key:o.key,total:o.total};
}
