// The portal cannot turn an automated offer submission into an official issue.
// A fresh, single-use proof binds the order, approved offer, actor and fiscal fields.
type FiscalKind='e_invoice'|'e_archive';
type FiscalOrder=ReturnType<typeof fiscalOrder>;
function fiscalOrder(input:Fields){
  const o=estimateOrder(input);
  const {offer,warehouse,actor,documentType,options}=input;
  estimateAssert(digits(offer)&&digits(warehouse)&&digits(actor)&&isObj(options)&&
    (documentType==='e_invoice'||documentType==='e_archive'));
  const type:FiscalKind=documentType;
  const {tax,city,district,scenario,shipping,carrier,carrierTax,shipDate,url,payment,platform,paidOn}=options;
  estimateAssert(typeof tax==='string'&&/^[1-9]\d{9,10}$/.test(tax)&&!/^(\d)\1+$/.test(tax)&&
    (!o.contact.tax_number||o.contact.tax_number===tax)&&safeField(city,80)&&safeField(district,80)&&
    (shipping==='cargo'||shipping==='pickup')&&(scenario==='basic'||scenario==='commercial'));
  const shipment=shipping==='cargo'?{title:safeField(carrier,140),vkn:safeField(carrierTax,10),date:shipDate}:undefined;
  if(shipment)estimateAssert(shipment.title&&/^\d{10}$/.test(shipment.vkn)&&calendar(shipDate)&&shipDate>=o.date);
  const online=o.source!=='omnigo'||options.online===true;
  const internet_sale=online?{url:safeField(url,200),payment_type:payment,payment_platform:safeField(platform,100),payment_date:paidOn}:undefined;
  if(internet_sale)estimateAssert(/^https:\/\/[a-z0-9.-]+(?:\/[a-z0-9_./-]*)?$/i.test(internet_sale.url)&&
    ['KREDIKARTI/BANKAKARTI','EFT/HAVALE','KAPIDAODEME','ODEMEARACISI'].includes(String(payment))&&
    calendar(paidOn)&&paidOn<=todayTR()&&internet_sale.payment_platform);
  return {o,offer,warehouse,actor,type,tax,city:safeField(city,80),district:safeField(district,80),
    scenario,shipment,internet_sale};
}
async function inboxCheck(c:SiteConfig,p:Profile,f:FiscalOrder,date:string){
  const query=new URLSearchParams({tax_number:f.tax,issue_date:date});
  const r=await offerApi(c,p,'e_invoice_inbox_checks?'+query);
  estimateAssert(Array.isArray(r.data)&&(!isObj(r.meta)||!r.meta.warning)&&r.data.length<=1);
  if(!r.data.length){
    estimateAssert(f.type==='e_archive');
    return '';
  }
  const entry=r.data[0];
  estimateAssert(f.type==='e_invoice'&&isObj(entry)&&isObj(entry.attributes));
  const a=entry.attributes,to=safeField(a.e_invoice_address,250);
  estimateAssert((a.vkn===undefined||String(a.vkn)===f.tax)&&/^urn:mail:[^@\s]+@[^@\s]+$/i.test(to));
  return to;
}
async function checkedWarehouse(c:SiteConfig,p:Profile,f:FiscalOrder){
  const warehouses=await inventoryPage(c,p,'warehouses',1);
  const main=warehouses.rows.filter(w=>!w.archived&&w.name?.toLocaleUpperCase('tr-TR')==='ANA DEPO');
  estimateAssert(warehouses.pages===1&&main.length===1&&main[0].id===f.warehouse);
  const units:Record<string,number>={};
  for(const line of f.o.lines)units[line.id]=(units[line.id]||0)+line.quantity;
  const levels:Record<string,number>={};
  for(const [id,amount] of Object.entries(units)){
    const result=await inventoryPage(c,p,'inventory_levels',1,id);
    const rows=result.rows.filter(r=>'warehouse' in r&&r.warehouse===f.warehouse);
    const q=rows.length===1&&'quantity' in rows[0]?rows[0].quantity:null;
    estimateAssert(result.pages===1&&typeof q==='number'&&q>=amount);
    levels[id]=q;
  }
  return levels;
}
async function invoiceLookup(c:SiteConfig,p:Profile,key:string){
  try{
    const r=await offerApi(c,p,'sales_invoices/find_by_external_reference_key?external_reference_key='+key);
    estimateAssert(isObj(r.data)&&r.data.type==='sales_invoices'&&digits(r.data.id));
    return r.data.id;
  }catch(e){if(e instanceof Upstream&&e.status===404)return null;throw e;}
}
function officialInvoice(f:FiscalOrder,date:string,customer:string){
  return {data:{type:'sales_invoices',attributes:{item_type:'invoice',issue_date:date,due_date:date,order_date:f.o.date,
    order_no:f.o.reference,description:offerMemo(f.o),currency:'TRL',shipment_included:true,...addressFields(f.o),
    tax_number:f.tax,city:f.city,district:f.district},
    relationships:{...orderLinks(f.o,customer,'sales_invoice_details',f.warehouse),
      sales_offer:{data:{type:'sales_offers',id:f.offer}},
      external_reference_key:{data:{type:'external_reference_keys',attributes:{key:f.o.key}}}}}};
}
async function checkedInvoice(c:SiteConfig,p:Profile,f:FiscalOrder,id:string,date:string){
  const r=await offerApi(c,p,'sales_invoices/'+id+'?include=details,details.product,contact,active_e_document');
  const result=verifiedLines(r,f.o,id,'sales_invoices');
  const {a,relationships}=result;
  estimateAssert(a.item_type==='invoice'&&a.order_date===f.o.date&&a.issue_date===date&&a.shipment_included===true&&
    String(a.tax_number)===f.tax&&a.description===offerMemo(f.o));
  if(isObj(relationships.sales_offer))estimateAssert(isObj(relationships.sales_offer.data)&&relationships.sales_offer.data.id===f.offer);
  const active=relationships.active_e_document;
  estimateAssert(isObj(active)&&'data' in active);
  return {...result,document:active.data};
}
function documentBody(f:FiscalOrder,to:string,id:string){
  return f.type==='e_invoice'?
    {data:{type:'e_invoices',attributes:{scenario:f.scenario,to},relationships:{invoice:{data:{type:'sales_invoices',id}}}}}:
    {data:{type:'e_archives',attributes:{internet_sale:f.internet_sale,shipment:f.shipment},relationships:{sales_invoice:{data:{type:'sales_invoices',id}}}}};
}
function jobId(value:unknown):value is string{
  return typeof value==='string'&&/^[0-9a-zA-Z_-]{1,120}$/.test(value);
}
async function checkedMovements(c:SiteConfig,p:Profile,details:Record<string,EstimateLine>,warehouse:string){
  const wanted=new Set(Object.keys(details)),found:Record<string,number>={};
  let pages=1;
  for(let i=1;i<=Math.min(pages,5)&&wanted.size;i++){
    const q=new URLSearchParams({'page[number]':String(i),'page[size]':'25',sort:'-id',include:'product,warehouse'});
    const result=await offerApi(c,p,'stock_movements?'+q);
    estimateAssert(Array.isArray(result.data)&&isObj(result.meta));
    pages=integerValue(result.meta.total_pages)??0;
    for(const row of result.data){
      if(!isObj(row)||row.type!=='stock_movements')continue;
      const source=historyLink(row,'source');
      if(!isObj(source)||source.type!=='sales_invoice_details'||!digits(source.id)||!Object.hasOwn(details,source.id))continue;
      const line=details[source.id];
      estimateAssert(wanted.has(source.id)&&isObj(row.attributes)&&integerValue(row.attributes.quantity)===-line.quantity&&
        relationship(row,'warehouse')===warehouse&&relationship(row,'product')===line.id);
      wanted.delete(source.id);found[line.id]=(found[line.id]??0)+line.quantity;
    }
  }
  return wanted.size?null:found;
}
async function pollDocument(c:SiteConfig,p:Profile,db:Store,f:FiscalOrder,date:string){
  const {o}=f,op='invoice:'+o.key,record=await operationRead(db,op);
  estimateAssert(record&&record.stamp===await sidFor(JSON.stringify([f,date])));
  const invoice=record.external_id??await invoiceLookup(c,p,o.key);
  const pending={key:o.key,offer:f.offer,total:o.total,invoice,state:'waiting'};
  if(!invoice)return {...pending,state:'uncertain'};
  const job=await operationRead(db,'edoc:'+o.key);
  if(job&&jobId(job.external_id)){
    try{
      const status=await offerApi(c,p,'trackable_jobs/'+job.external_id);
      estimateAssert(isObj(status.data)&&status.data.id===job.external_id&&isObj(status.data.attributes));
      const state=status.data.attributes.status;
      if(state==='error')return {...pending,state:'failed'};
      if(state==='running')return pending;
      estimateAssert(state==='done');
    }catch(e){if(!(e instanceof Upstream&&e.status===404))throw e;}
  }
  const invoiceData=await checkedInvoice(c,p,f,invoice,date);
  const doc=invoiceData.document;
  if(doc===null)return {...pending,state:job?.external_id?'waiting':'uncertain'};
  estimateAssert(isObj(doc)&&doc.type===f.type+'s'&&digits(doc.id));
  const electronic=await offerApi(c,p,doc.type+'/'+doc.id);
  estimateAssert(isObj(electronic.data)&&electronic.data.id===doc.id&&electronic.data.type===doc.type&&isObj(electronic.data.attributes));
  const attr=electronic.data.attributes;
  if(attr.status==='failed'||attr.cancelled===true||attr.archived===true)return {...pending,state:'failed'};
  if(f.type==='e_invoice'&&attr.status!=='successful'||attr.status==='waiting')return pending;
  const number=safeField(invoiceData.a.invoice_no,65)||safeField(attr.invoice_no,65);
  if(!number)return pending;
  const issued={...pending,number,document:doc.id,type:f.type,date};
  const movements=await checkedMovements(c,p,invoiceData.details,f.warehouse);
  if(!movements)return {...issued,state:'stock_pending'};
  const balances:Record<string,number>={};
  for(const id of Object.keys(movements)){
    const result=await inventoryPage(c,p,'inventory_levels',1,id);
    const rows=result.rows.filter(r=>'warehouse' in r&&r.warehouse===f.warehouse);
    const q=rows.length===1&&'quantity' in rows[0]?rows[0].quantity:null;
    estimateAssert(result.pages===1&&typeof q==='number'&&q>=0);
    balances[id]=q;
  }
  return {...issued,state:'issued',warehouse:f.warehouse,movements,balances};
}
async function fiscalAction(c:SiteConfig,p:Profile,db:Store,input:Fields){
  const f=fiscalOrder(input),{o}=f;
  await operationStore(db);
  const offer=await operationRead(db,'offer:'+o.key);
  estimateAssert(offer?.external_id===f.offer&&offer.stamp===await sidFor(JSON.stringify(o)));
  if(input.action==='checkDocument'){
    estimateAssert(calendar(input.dateOfIssue));
    return pollDocument(c,p,db,f,input.dateOfIssue);
  }
  const date=todayTR(),op='invoice:'+o.key;
  estimateAssert(!(await operationRead(db,op)));
  const contact=await verifiedOffer(c,p,o,f.offer);
  const to=await inboxCheck(c,p,f,date);
  const levels=await checkedWarehouse(c,p,f);
  const fingerprint=await sidFor(JSON.stringify([f,date,contact,to,levels]));
  if(input.action==='prepareDocument'){
    const proof=encode64(random(30)),expires=seconds()+300;
    await operationStart(db,'proof:'+proof,fingerprint);
    await operationFinish(db,'proof:'+proof,String(expires));
    return {key:o.key,offer:f.offer,total:o.total,type:f.type,date,proof,expires,levels,to};
  }
  estimateAssert(input.action==='issueDocument'&&input.consent==='ISSUE_OFFICIAL'&&input.dateOfIssue===date&&
    typeof input.proof==='string'&&/^[a-zA-Z0-9_-]{40}$/.test(input.proof));
  const proof=await operationRead(db,'proof:'+input.proof);
  estimateAssert(proof?.stamp===fingerprint&&Number(proof.external_id)>seconds());
  estimateAssert(await invoiceLookup(c,p,o.key)===null);
  await operationStart(db,op,await sidFor(JSON.stringify([f,date])));
  const created=await offerApi(c,p,'sales_invoices',officialInvoice(f,date,contact));
  estimateAssert(isObj(created.data)&&created.data.type==='sales_invoices'&&digits(created.data.id));
  const invoice=created.data.id;
  await operationFinish(db,op,invoice);
  const confirmed=await checkedInvoice(c,p,f,invoice,date);
  estimateAssert(confirmed.document===null&&confirmed.contact===contact);
  await operationStart(db,'edoc:'+o.key,invoice);
  const accepted=await offerApi(c,p,f.type+'s',documentBody(f,to,invoice));
  estimateAssert(isObj(accepted.data)&&accepted.data.type==='trackable_jobs'&&jobId(accepted.data.id));
  await operationFinish(db,'edoc:'+o.key,accepted.data.id);
  return {key:o.key,offer:f.offer,total:o.total,state:'waiting',invoice};
}
