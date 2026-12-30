// Signed Fiesta orders only. Automatic intake only creates contacts and offers. Issuance requires a separate signed action.
type EstimateLine={id:string;quantity:number;vat:number;unit:string;gross:number};
type EstimateOrder={source:string;reference:string;key:string;date:string;total:number;lines:EstimateLine[];contact:Record<string,string>};
function estimateAssert(valid:unknown):asserts valid { if(!valid)throw new Upstream(422); }
function estimateOrder(input:Fields):EstimateOrder{
  const {source,reference,key,date,total,lines,buyer}=input;
  estimateAssert(input.confirmed===true&&input.live===true&&typeof source==='string'&&
    ['amazontr','ciceksepeti','hepsiburada','idefix','koctas','mediamarkt','n11','pazarama','pttavm','teknosa','trendyol','website','omnigo'].includes(source)&&
    typeof reference==='string'&&/^[a-zA-Z0-9][a-zA-Z0-9._:/-]{0,89}$/.test(reference)&&!/(?:^|[-._:/])(test|demo|deneme|prova)/i.test(reference)&&
    typeof key==='string'&&/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-a[0-9a-f]{3}-[0-9a-f]{12}$/.test(key)&&
    calendar(date)&&date<=todayTR()&&typeof total==='number'&&Number.isSafeInteger(total)&&total>0&&total<=999999999&&
    Array.isArray(lines)&&lines.length>=1&&lines.length<=60&&isObj(buyer));
  const {name,address,kind,email,tax,office,city,district}=buyer;
  estimateAssert((kind==='person'||kind==='company')&&typeof name==='string'&&safeField(name,200).length>=2&&
    typeof address==='string'&&safeField(address,600).length>=5&&!/[*•]/.test(name+address)&&!/^(test|deneme|demo|prova)\b/i.test(name));
  const contact:Record<string,string>={name,address,contact_type:kind,account_type:'customer'};
  if(kind==='company'){
    estimateAssert(typeof tax==='string'&&/^\d{10,11}$/.test(tax)&&typeof office==='string'&&safeField(office,100).length>1);
    contact.tax_number=tax;contact.tax_office=office;
  }
  if(email){estimateAssert(typeof email==='string'&&email.length<=160&&/^[^@\s*]+@[^@\s*]+\.[^@\s*]+$/.test(email));contact.email=email;}
  if(safeField(city,80))contact.city=String(city);
  if(safeField(district,80))contact.district=String(district);
  const items=lines.map((raw:unknown)=>{
    estimateAssert(isObj(raw));
    const {id,quantity,unit,vat,gross}=raw;
    estimateAssert(digits(id)&&typeof quantity==='number'&&Number.isInteger(quantity)&&quantity>0&&quantity<=10000&&
      typeof unit==='string'&&/^\d{1,8}\.\d{4}$/.test(unit)&&typeof vat==='number'&&Number.isInteger(vat)&&vat>=0&&vat<=100&&
      typeof gross==='number'&&Number.isInteger(gross)&&gross>0&&
      Math.floor((Number(unit.replace('.',''))*quantity*(100+vat)+5000)/10000)===gross);
    return {id,quantity,unit,vat,gross};
  });
  estimateAssert(items.reduce((sum,line)=>sum+line.gross,0)===total);
  return {source,reference,key,date,total,lines:items,contact};
}
function offerApi(c:SiteConfig,p:Profile,path:string,body?:Fields):Promise<Fields>{
  if(body&&!['contacts','sales_offers','sales_invoices','e_invoices','e_archives'].includes(path))throw new Upstream(403);
  return authorized(c,p,async grant=>jsonResponse(await fetch(baseUrl+c.company+'/'+path,{
    method:body?'POST':'GET',headers:{Authorization:'Bearer '+grant.access,Accept:'application/json','Content-Type':'application/json'},
    ...(body?{body:JSON.stringify(body)}:{}),redirect:'error',signal:AbortSignal.timeout(8000)
  })));
}
function sameBuyer(row:unknown,fields:Record<string,string>):boolean{
  if(!isObj(row)||row.type!=='contacts'||!digits(row.id)||!isObj(row.attributes))return false;
  const a=row.attributes;
  return a.archived!==true&&Object.entries(fields).every(([k,v])=>String(a[k]??'').trim()===v);
}
async function resolveCustomer(c:SiteConfig,p:Profile,db:Store,fields:Record<string,string>):Promise<string>{
  const search:Record<string,string>=fields.tax_number?{'filter[tax_number]':fields.tax_number}:fields.email?{'filter[email]':fields.email}:{'filter[name]':fields.name};
  const response=await offerApi(c,p,'contacts?'+new URLSearchParams({...search,'page[size]':'25'}));
  estimateAssert(Array.isArray(response.data)&&isObj(response.meta)&&Number(response.meta.total_pages)<=1);
  const rows=response.data.filter(r=>sameBuyer(r,fields));
  if(rows.length===1)return String(rows[0].id);
  estimateAssert(!rows.length&&(!response.data.length||(!fields.tax_number&&!fields.email)));
  // A lost contact POST response must not create another customer, even with eventual consistency.
  const fingerprint=await sidFor('fa-contact:'+JSON.stringify(fields));
  await db.prepare('CREATE TABLE IF NOT EXISTS fiesta_customer_guard(fingerprint TEXT PRIMARY KEY)').run();
  const claim=await db.prepare('INSERT OR IGNORE INTO fiesta_customer_guard VALUES(?)').bind(fingerprint).run();
  estimateAssert(claim.meta.changes===1);
  const created=await offerApi(c,p,'contacts',{data:{type:'contacts',attributes:fields}});
  estimateAssert(isObj(created.data)&&sameBuyer(created.data,fields));
  return String(created.data.id);
}
