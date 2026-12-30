type Fields = Record<string,unknown>;
type WebOrder = {
  reference:string; issued:string; total:number; state:string; approved:boolean;
};
type OrderLine = {sku:string; units:number; gross:number};
type Mapping = Record<string,{id:string;vat:number}>;
type Invoice = {id:string; number:string; date:string; total:number};
type Check = {label:string; ok:boolean; note:string};
const digits = (v:unknown):v is string=>typeof v==='string' && /^[1-9]\d{0,23}$/.test(v);
const isObj = (v:unknown):v is Fields=>!!v && typeof v==='object' && !Array.isArray(v);
const calendar = (v:unknown):v is string=>typeof v==='string' && /^\d{4}-\d\d-\d\d$/.test(v) && Number.isFinite(Date.parse(v)) && new Date(v).toISOString().slice(0,10)===v;
const todayTR = ()=>new Date(Date.now()+10800000).toISOString().slice(0,10);
function pennies(raw:unknown):number{
  if(typeof raw!=='string'&&typeof raw!=='number')throw new Error('total');
  const m=/^(\d{1,9})(?:[.,](\d{1,2})0*)?$/.exec(String(raw).trim());
  if(!m)throw new Error('total');
  return Number(m[1])*100+Number((m[2]||'').padEnd(2,'0'));
}
function validateOrder(order:WebOrder):void{
  if(order.state!=='paid'||!order.approved||!/^OG-[A-F0-9]{24}$/.test(order.reference)
    ||!calendar(order.issued)||order.issued>todayTR()||!Number.isSafeInteger(order.total)||order.total<1)throw new Error('order');
}
// Assemble a preview in memory. There is no API write path.
function draft(order:WebOrder,items:OrderLine[],mapping:Mapping,contact:string){
  validateOrder(order);
  if(!items.length||!digits(contact))throw new Error('contact');
  let sum=0;
  const lines=items.map(item=>{
    const p=mapping[item.sku];
    if(!p||!digits(p.id)||!Number.isInteger(p.vat)||p.vat<0||p.vat>100||
      !Number.isInteger(item.units)||item.units<1||item.units>10000||!Number.isInteger(item.gross)||item.gross<1||item.gross>999999999)throw new Error('line');
    const div=item.units*(100+p.vat), scaled=Math.round(item.gross*10000/div);
    if(Math.round(scaled*div/10000)!==item.gross)throw new Error('rounding');
    sum+=item.gross;
    return {type:'sales_invoice_details',attributes:{quantity:item.units,unit_price:(scaled/10000).toFixed(4),vat_rate:p.vat},
      relationships:{product:{data:{type:'products',id:p.id}}}};
  });
  if(sum!==order.total)throw new Error('sum');
  return {data:{type:'sales_invoices',attributes:{item_type:'invoice',issue_date:todayTR(),currency:'TRL',order_no:order.reference,order_date:order.issued},
    relationships:{contact:{data:{type:'contacts',id:contact}},details:{data:lines}}}};
}
function matchInvoice(order:WebOrder,id:string,row:unknown):Invoice{
  validateOrder(order);
  if(!digits(id)||!isObj(row)||row.id!==id||row.type!=='sales_invoices'||!isObj(row.attributes))throw new Error('invoice');
  const a=row.attributes;
  if(a.item_type!=='invoice'||a.archived!==false||a.cancelled||a.order_no!==order.reference||
     (a.currency!=='TRL'&&a.currency!=='TRY')||!calendar(a.issue_date)||a.issue_date<order.issued||a.issue_date>todayTR()||
     typeof a.invoice_no!=='string'||!/^[A-Za-z0-9][A-Za-z0-9._/-]{1,63}$/.test(a.invoice_no)||pennies(a.net_total)!==order.total)throw new Error('mismatch');
  return {id,number:a.invoice_no,date:a.issue_date,total:order.total};
}
function simulation():Check[]{
  const order={reference:'OG-0000000000000000000000AB',total:300000,state:'paid',approved:true,issued:todayTR()};
  const items=[{sku:'TEST-01',units:2,gross:240000},{sku:'TEST-02',units:1,gross:60000}];
  const map={'TEST-01':{id:'11',vat:20},'TEST-02':{id:'22',vat:20}};
  const doc=draft(order,items,map,'88').data;
  const net=doc.relationships.details.data.reduce((sum,{attributes:a})=>sum+Math.round(Number(a.unit_price)*100*a.quantity),0);
  const total=doc.relationships.details.data.reduce((sum,{attributes:a})=>sum+Math.round(Number(a.unit_price)*a.quantity*(100+a.vat_rate)),0);
  const example={type:doc.type,id:'123',attributes:{...doc.attributes,invoice_no:'TEST-0001',net_total:(total/100).toFixed(2),archived:false}};
  const matched=matchInvoice(order,example.id,example);
  const rejects=(fn:()=>unknown)=>{try{fn();return false;}catch{return true;}};
  const dedupe=new Map<string,Invoice>();
  function link(invoice:Invoice){if(dedupe.has(order.reference))return false;dedupe.set(order.reference,invoice);return true;}
  return [
    {label:'Sipariş ve eşleştirme',ok:doc.relationships.details.data.length===2&&doc.relationships.contact.data.id==='88',note:'Ödenmiş örnek sipariş, 1 cari, 2 ürün, 3 adet'},
    {label:'Fatura önizlemesi',ok:net===250000&&total===order.total,note:'2.500,00 TL matrah + 500,00 TL KDV = 3.000,00 TL'},
    {label:'Belge doğrulaması',ok:matched.number==='TEST-0001'&&matched.total===total,note:'Örnek yanıtın sipariş numarası, tarihi ve tutarı eşleşmeli.'},
    {label:'Hatalı belge',ok:rejects(()=>matchInvoice(order,'123',{...example,attributes:{...example.attributes,net_total:'2999.99'}}))&&
      rejects(()=>matchInvoice(order,'123',{...example,attributes:{...example.attributes,order_no:'OTHER'}})),note:'Farklı sipariş ve bir kuruşluk fark reddedilmeli.'},
    {label:'Mükerrer kayıt',ok:link(matched)&&!link(matched)&&dedupe.size===1,note:'Aynı belge ikinci kez kaydedilmemeli.'},
    {label:'İptal ve iade',ok:['returned','cancelled','awaiting_card'].every(state=>rejects(()=>draft({...order,state},items,map,'88'))),note:'İptal edilen, iade edilen veya ödeme bekleyen sipariş durdurulmalı.'},
  ];
}
