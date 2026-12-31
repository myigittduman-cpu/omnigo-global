import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {stripTypeScriptTypes} from 'node:module';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

// A private fake fetch is the only permitted transport in this test context.
const code=stripTypeScriptTypes(readFileSync(new URL('./history.ts',import.meta.url),'utf8'));
const baseUrl='https://accounting.invalid/v4/';
const config={company:'5555555',client:'unused-client',secret:'unused-secret'};
const profile={primary:'67890',grant:{access:'test-only'},checked:0};
const input={company:4,action:'history',resource:'sales',page:1};
const link=(type,id)=>({type,id});
const row=(type,id,attributes={},relationships={})=>({type,id,attributes,relationships});
const ref=(type,id)=>({data:link(type,id)});
const fixture=(data=[],included=[],meta={})=>({data,included,
  meta:{current_page:1,total_pages:data.length?1:0,total_count:data.length,...meta}});
const failure=status=>error=>error.status===status&&error.message==='service';
class Upstream extends Error{
  constructor(status){super('service');this.status=status;}
}
const isObj=v=>v!==null&&typeof v==='object'&&!Array.isArray(v);
const digits=v=>typeof v==='string'&&/^[1-9]\d{0,17}$/.test(v);
function harness(reply){
  const calls=[];
  const page=runInNewContext(code+'\nhistoryPage',{
    Upstream,isObj,digits,baseUrl,URLSearchParams,AbortSignal,
    integerValue:v=>(typeof v==='number'||typeof v==='string')&&/^-?\d{1,9}$/.test(String(v))?Number(v):null,
    relationship:(r,k)=>{const data=r.relationships?.[k]?.data;return data?.type===k+'s'&&digits(data.id)?data.id:'';},
    authorized:async(c,p,read)=>read(p.grant),
    jsonResponse:async response=>response,
    fetch:async(url,init)=>{
      calls.push({url:new URL(url),init});
      if(reply instanceof Error)throw reply;
      return structuredClone(typeof reply==='function'?reply(calls.length):reply);
    }
  });
  return {calls,read:async(options={},p=profile,c=config)=>structuredClone(await page(c,p,{...input,...options}))};
}
const invoice={issue_date:'2026-12-31',due_date:'2027-01-15',archived:false,invoice_no:'FA20260000000007',
  item_type:'invoice',payment_status:'partially_paid',net_total:'1000.005',remaining:'50',currency:'TRL',
  description:'HIDDEN',tax_number:'HIDDEN',billing_address:'HIDDEN',order_no:'HIDDEN'};

test('signed input selects exactly one bounded read, newest documents first',async()=>{
  for(const [resource,path,include] of [['sales','sales_invoices','payments,contact,active_e_document'],['purchases','purchase_bills','payments,pay_to,active_e_document'],
    ['offers','sales_offers','contact'],['movements','stock_movements','product']]){
    const {calls,read}=harness(fixture([],[],{current_page:'2',total_pages:'3',total_count:'61'}));
    const result=await read({resource,page:2,...(resource==='movements'?{}:{archived:false})});
    assert.deepEqual(result,{resource,page:2,pages:3,total:61,rows:[]});
    assert.equal(calls.length,1);
    const [{url,init}]=calls;
    assert.equal(url.origin+url.pathname,baseUrl+config.company+'/'+path);
    assert.equal(url.searchParams.get('page[number]'),'2');
    assert.equal(url.searchParams.get('page[size]'),'25');
    assert.equal(url.searchParams.get('sort'),resource==='movements'?'-id':'-issue_date');
    assert.equal(url.searchParams.get('include'),include);
    assert.equal(url.searchParams.get('filter[archived]'),resource==='movements'?null:'false');
    assert.equal(init.method,'GET');
    assert.equal(init.redirect,'error');
    assert.equal(init.body,undefined);
    assert.equal(init.headers.Authorization,'Bearer test-only');
    assert.ok(init.signal instanceof AbortSignal);
    assert.ok(!url.href.includes('test-only'));
  }
});
test('sale projects only safe fields, with payments linked to this invoice, newest first',async()=>{
  const sale=row('sales_invoices','81220',invoice,{
    contact:ref('contacts','1500'),payments:{data:[link('payments','221'),link('payments','222')]}});
  const included=[
    row('payments','222',{date:'2026-12-31',currency:'TRY',amount:'1.25',notes:'HIDDEN'},{payable:ref('sales_invoices','81220')}),
    row('contacts','1500',{name:'HIDDEN',email:'HIDDEN',phone:'HIDDEN'}),
    row('payments','999',{date:'2026-12-31',currency:'TRY',amount:'9.00',notes:'HIDDEN'}),
    row('payments','221',{date:'2026-12-30',currency:'TRL',amount:30,notes:'HIDDEN'})];
  const {read}=harness(fixture([sale],included));
  const result=await read();
  assert.deepEqual(result.rows,[{number:'FA20260000000007',date:'2026-12-31',dueDate:'2027-01-15',kind:'invoice',
    status:'partially_paid',currency:'TRY',totalCents:100001,remainingCents:5000,archived:false,companyName:null,partyStatus:'unknownType',
    payments:[{date:'2026-12-31',currency:'TRY',amountCents:125},{date:'2026-12-30',currency:'TRY',amountCents:3000}]}]);
  assert.doesNotMatch(JSON.stringify(result),/HIDDEN|81220|5555555|test-only|unused-|67890/);
});
test('archived bill preserves exact zeros, negatives and sequence, ignoring free text',async()=>{
  const bill=row('purchase_bills','501',{...invoice,invoice_no:null,invoice_series:'T',invoice_id:'0007',archived:true,
    net_total:'-2.675',remaining:'0',item_type:'refund',currency:'EUR',payment_status:'paid'},{payments:{data:[]}});
  const {read,calls}=harness(fixture([bill]));
  const result=await read({resource:'purchases',archived:true});
  assert.equal(calls[0].url.searchParams.get('filter[archived]'),'true');
  assert.deepEqual(result.rows,[{date:invoice.issue_date,dueDate:invoice.due_date,number:'T0007',kind:'refund',
    status:'paid',currency:'EUR',totalCents:-268,remainingCents:0,archived:true,payments:[],companyName:null,partyStatus:'missing'}]);
  await assert.rejects(read({resource:'purchases',archived:false}),failure(502));
});
test('offers never expose text, contact fields, hidden IDs or invoice details',async()=>{
  const offer=row('sales_offers','9900',{...invoice,status:'accepted',order_no:'OFF-334',content:'HIDDEN'});
  const {read}=harness(fixture([offer]));
  const {rows}=await read({resource:'offers'});
  assert.deepEqual(rows,[{number:'OFF-334',kind:'offer',date:invoice.issue_date,dueDate:invoice.due_date,
    status:'accepted',currency:'TRY',totalCents:100001,remainingCents:null,archived:false,payments:null,companyName:null,partyStatus:'missing'}]);
});
test('unknown values retain null, with no currency conversion or zero substitution',async()=>{
  for(const number of ['+90 555 111 11 11','5551112233','11111111111','TR'+'1'.repeat(24),'name@example.test','Buyer 123','a'.repeat(96)]){
    const item=row('sales_invoices','1',{invoice_no:number,issue_date:'2025-02-29',due_date:'tomorrow',
      archived:'false',net_total:'1,20',remaining:[],item_type:'HIDDEN',currency:'HIDDEN',payment_status:'HIDDEN'});
    const result=await harness(fixture([item])).read();
    const {partyStatus,...unknown}=result.rows[0];
    assert.equal(partyStatus,'missing');
    assert.ok(Object.values(unknown).every(v=>v===null));
  }
});
test('movement uses its own product link and signed quantity without exposing product or warehouse IDs',async()=>{
  const movements=['-1.25',2,0,'?'].map((quantity,i)=>row('stock_movements',String(10-i),{quantity,date:'2026-12-22',
    detail_no:'HIDDEN'},{warehouse:ref('warehouses',i?'48155':profile.primary),product:ref('products',i?'4':'3'),
      source:ref(i?'contacts':'sales_invoice_details','3345')}));
  const related=[row('products','4',{code:'name@example.test'}),row('products','3',{name:'HIDDEN',code:'FA-123'})];
  const {read}=harness(fixture(movements,related));
  const {rows}=await read({resource:'movements'});
  assert.deepEqual(rows[0],{sku:'FA-123',date:'2026-12-22',quantity:-1.25,mainWarehouse:true,
    type:'sales_invoice_details',direction:'out'});
  assert.deepEqual(rows.slice(1).map(r=>[r.sku,r.quantity,r.mainWarehouse,r.type,r.direction]),
    [[null,2,false,null,'in'],[null,0,false,null,null],[null,null,false,null,null]]);
  assert.equal((await read({resource:'movements'},{...profile,primary:undefined})).rows[0].mainWarehouse,null);
});
test('partial payment sets never appear complete and a mismatched owner is rejected',async()=>{
  const sale=row('sales_invoices','1',invoice,{payments:{data:[link('payments','12')]}});
  assert.equal((await harness(fixture([sale])).read()).rows[0].payments,null);
  const unrelated=row('payments','12',{amount:'34.50'},{payable:ref('purchase_bills','1')});
  await assert.rejects(harness(fixture([sale],[unrelated])).read(),failure(502));
  const shared=row('payments','12',{amount:'34.50'});
  await assert.rejects(harness(fixture([sale,{...sale,id:'2'}],[shared])).read(),failure(502));
  const excessive={...sale,relationships:{payments:{data:Array.from({length:26},(_,i)=>link('payments',String(i+1)))}}};
  assert.equal((await harness(fixture([excessive])).read()).rows[0].payments,null);
});
test('rejects cross-company, alternate action, path, projection, archive and page injection before transport',async()=>{
  const {read,calls}=harness(fixture());
  for(const bad of [{company:5},{company:'4'},{action:'estimate'},{resource:'__proto__'},{resource:'../contacts'},
    {page:0},{page:'2'},{page:10001},{page:1.3},{archived:'true'},{resource:'movements',archived:false},
    {include:'contact'},{id:42},{path:'contacts'},{profile:{}}])await assert.rejects(read(bad),failure(400));
  await assert.rejects(read({},profile,{...config,company:'1/contacts'}),failure(400));
  assert.equal(calls.length,0);
});
test('metadata, archive mismatches, duplicate records, and invalid types fail closed',async()=>{
  const sale=row('sales_invoices','24',invoice);
  for(const bad of [fixture([sale],[],{current_page:2}),fixture([sale],[],{total_pages:0}),
    fixture([sale],[],{total_pages:10001}),fixture([sale],[],{total_count:0}),fixture([sale,sale]),
    fixture([row('contacts','2',invoice)]),fixture(Array(26).fill(sale)),fixture([sale],Array(626).fill({})),{}]){
    await assert.rejects(harness(bad).read(),failure(502));
  }
  await assert.rejects(harness(fixture([sale])).read({archived:true}),failure(502));
  assert.deepEqual(await harness(fixture()).read(),{resource:'sales',page:1,pages:0,total:0,rows:[]});
});
test('quota errors propagate and unexpected transport details stay private',async()=>{
  await assert.rejects(harness(new Upstream(429)).read(),failure(429));
  await assert.rejects(harness(new Error('HIDDEN')).read(),failure(503));
});

const company=(id,name,contact_type='company')=>row('contacts',id,{name,contact_type,
  short_name:'PRIVATE',email:'PRIVATE',phone:'PRIVATE',tax_number:'PRIVATE',iban:'PRIVATE',address:'PRIVATE'});
test('company titles are joined by the exact relationship, never by row position or owner of the account',async()=>{
  for(const [resource,path] of [['sales','sales_invoices'],['offers','sales_offers']]){
    const data=['35671','7783','35671','7790'].map((id,i)=>row(path,String(100+i),invoice,{contact:ref('contacts',id)}));
    const {read,calls}=harness(fixture(data,[company('7783','Örnek & Kardeşler A.Ş.'),
      company('35671','  Deney  Mobilya Ltd. Şti.  '),company('7790','PRIVATE','person'),company('5000','PRIVATE')]));
    const result=await read({resource});
    assert.deepEqual(result.rows.map(r=>r.companyName),['Deney Mobilya Ltd. Şti.','Örnek & Kardeşler A.Ş.','Deney Mobilya Ltd. Şti.',null]);
    assert.doesNotMatch(JSON.stringify(result),/PRIVATE|35671|7783|7790|5555555/);
    assert.equal(calls.length,1);
  }
});
test('a purchase only takes the supplier title, never an unrelated payee, spender or employee',async()=>{
  const supplier=ref('contacts','70'),other=ref('contacts','71'),employee=ref('employees','70');
  const data=[{supplier,pay_to:supplier},{supplier,pay_to:other},{supplier,pay_to:employee},
    {pay_to:other},{spender:supplier},{supplier:employee},{supplier}].map((links,i)=>
      row('purchase_bills',String(i+1),{...invoice,item_type:'purchase_bill'},links));
  const {read,calls}=harness(fixture(data,[company('71','PRIVATE'),row('employees','70',{name:'PRIVATE'}),
    company('70','Atölye 42 Sanayi A.Ş.')]));
  const result=await read({resource:'purchases'});
  const title='Atölye 42 Sanayi A.Ş.';
  assert.deepEqual(result.rows.map(r=>r.companyName),[title,title,title,null,null,null,title]);
  assert.doesNotMatch(JSON.stringify(result),/PRIVATE/);
  assert.equal(calls.length,1);
});
test('a supplier account is used only when its direct payment link is the only party on the bill',async()=>{
  const record=company('41','  Örnek\u00a0–\u00a0Ticaret  ');
  record.attributes.account_type='supplier';
  const pay_to=ref('contacts','41'),spender=ref('employees','19');
  const data=[{pay_to},{pay_to,spender},{pay_to,supplier:{data:null}},{pay_to,supplier:ref('contacts','50')},
    {pay_to,supplier:{}},{pay_to:spender},{pay_to:ref('contacts','71')}].map((links,i)=>
      row('purchase_bills',String(i+1),{...invoice,item_type:'purchase_bill'},links));
  const customer=company('71','PRIVATE');customer.attributes.account_type='customer';
  const {read,calls}=harness(fixture(data,[record,customer]));
  const {rows}=await read({resource:'purchases'});
  assert.deepEqual(rows.map(r=>r.companyName),['Örnek - Ticaret',null,null,null,null,null,null]);
  assert.equal(rows[0].partyStatus,'supplierAccount');
  assert.equal(calls.length,1);
  assert.doesNotMatch(JSON.stringify(rows),/PRIVATE|employees|contacts/);
});
test('a full page of payments can include each linked company without raising the payment limit',async()=>{
  const included=[],data=[];
  for(let i=0;i<25;i++){
    const id=String(i+1),refs=[];
    included.push(company(id,'Örnek Ticaret'));
    for(let j=0;j<25;j++){
      const key=String(i*25+j+1);
      included.push(row('payments',key,{amount:'1.00'},{payable:ref('sales_invoices',id)}));
      refs.push(link('payments',key));
    }
    data.push(row('sales_invoices',id,invoice,{contact:ref('contacts',id),payments:{data:refs}}));
  }
  const {rows}=await harness(fixture(data,included)).read();
  assert.equal(rows.length,25);
  assert(rows.every(r=>r.companyName==='Örnek Ticaret'&&r.payments.length===25));
  await assert.rejects(harness(fixture(data,included.concat(company('26','Unused')))).read(),failure(502));
});
test('only the bill’s linked inbound company e-invoice can fill a missing supplier',async()=>{
  const bill=row('purchase_bills','40',{item_type:'purchase_bill'},{active_e_document:ref('e_invoices','73')});
  const a={contact_name:'Örnek Ticaret A.Ş.',from_vkn:'1234567890',to_vkn:'PRIVATE',direction:'inbound',status:'successful'};
  const doc=row('e_invoices','73',a,{invoice:ref('purchase_bills','40')});
  const data=fixture([bill],[{...doc,id:'75',attributes:{...a,contact_name:'PRIVATE'}},doc]);
  const {read,calls}=harness(data);
  const response=await read({resource:'purchases'});
  assert.equal(response.rows[0].companyName,a.contact_name);
  assert.equal(response.rows[0].partyStatus,'issuer');
  assert.equal(calls.length,1);
  assert.doesNotMatch(JSON.stringify(response),/PRIVATE|1234567890|from_vkn|contact_name/);
  for(const included of [[doc,doc],[{...doc,id:'74'}],[{...doc,relationships:{invoice:ref('purchase_bills','42')}}],
    ...[{direction:'outbound'},{status:'failed'},{from_vkn:'12345678901'},{from_vkn:null},
      {contact_name:'PRIVATE@example.test'}].map(change=>[{...doc,attributes:{...a,...change}}])]){
    const out=await harness(fixture([bill],included)).read({resource:'purchases'});
    assert.equal(out.rows[0].companyName,null);
  }
});
test('unsupported e-document includes retain the original bill list without retrying rate limits',async()=>{
  const {read,calls}=harness(n=>{if(n===1)throw new Upstream(400);return fixture();});
  assert.equal((await read({resource:'purchases'})).rows.length,0);
  assert.equal(calls.length,2);
  assert.equal(calls[1].url.searchParams.get('include'),'payments,pay_to');
  const limited=harness(new Upstream(429));
  await assert.rejects(limited.read({resource:'purchases'}),failure(429));
  assert.equal(limited.calls.length,1);
});
test('an alternative sales title requires the linked outbound invoice and the same confirmed corporate buyer',async()=>{
  const sale=row('sales_invoices','95',invoice,{contact:ref('contacts','331'),active_e_document:ref('e_invoices','736')});
  const contact=company('331','PRIVATE@example.test');
  contact.attributes.tax_number='1234567890';
  const attrs={contact_name:'Örnek “Ticaret” A.Ş.',to_vkn:'1234567890',direction:'outbound',status:'successful'};
  const doc=row('e_invoices','736',attrs,{invoice:ref('sales_invoices','95')});
  const {read,calls}=harness(fixture([sale],[contact,doc]));
  const response=await read();
  assert.equal(calls.length,1);
  assert.equal(response.rows[0].companyName,"Örnek 'Ticaret' A.Ş.");
  assert.doesNotMatch(JSON.stringify(response),/PRIVATE|1234567890|businessId|to_vkn|contact_name/);
  for(const change of [{to_vkn:'1234567899'},{direction:'inbound'},{status:'failed'},{contact_name:'PRIVATE@mail.test'}]){
    const result=await harness(fixture([sale],[contact,{...doc,attributes:{...attrs,...change}}])).read();
    assert.equal(result.rows[0].companyName,null);
  }
  contact.attributes.contact_type='person';
  const individual=await harness(fixture([sale],[contact,doc])).read();
  assert.equal(individual.rows[0].companyName,null);
  assert.equal(individual.rows[0].partyStatus,'person');
});
test('unknown party, ambiguous identifiers, unsafe text and out-of-scope fields are suppressed',async()=>{
  const sale=row('sales_invoices','11',{...invoice,archived:true},{contact:ref('contacts','888')});
  for(const children of [[],[company('123','PRIVATE')],[company('888','PRIVATE'),company('888','PRIVATE')],
    [company('888','PRIVATE','person')],[company('888','PRIVATE','unknown')],[company('888','PRIVATE'.repeat(40))],
    [company('888','PRIVATE@example.test')],[company('888','PRIVATE\u0000')],[company('888','<b>PRIVATE</b>')],
    [company('888','PRIVATE +90 (000) 555-11-11')],[company('888','PRIVATE TR00 0000 0000 0000 0000 0000 00')]]){
    const result=await harness(fixture([sale],children)).read({archived:true});
    assert.equal(result.rows[0].companyName,null);
    assert.doesNotMatch(JSON.stringify(result),/PRIVATE/);
  }
  const blocked=harness(fixture([sale]));
  await assert.rejects(blocked.read({companyName:'PRIVATE'}),failure(400));
  assert.equal(blocked.calls.length,0);
});
