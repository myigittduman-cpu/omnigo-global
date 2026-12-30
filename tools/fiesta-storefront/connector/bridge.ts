interface Statement {
  bind(...args:(string|number)[]):Statement;
  first<T>():Promise<T|null>;
  run():Promise<{meta:{changes:number}}>;
}
interface Store {prepare(sql:string):Statement}
type Stored={sid:string;sealed:string};
const verifySpki='%%PUBLIC_KEY%%';
async function sidFor(value:string):Promise<string>{
  return encode64(new Uint8Array(await crypto.subtle.digest('SHA-256',encoder.encode(value))));
}
async function encryptRow(k:CryptoKey,sid:string,p:Profile):Promise<string>{
  const iv=random(12);
  const bytes=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:encoder.encode('fiesta:v1:'+sid)},k,encoder.encode(JSON.stringify(p)));
  return encode64(iv)+'.'+encode64(new Uint8Array(bytes));
}
async function decryptRow(k:CryptoKey,row:Stored):Promise<Profile|null>{
  const [nonce,value]=row.sealed.split('.');
  const bytes=await crypto.subtle.decrypt({name:'AES-GCM',iv:decode64(nonce),additionalData:encoder.encode('fiesta:v1:'+row.sid)},k,decode64(value));
  const data:unknown=JSON.parse(decoder.decode(bytes));
  return loadProfile(isObj(data)?data:null);
}
async function register(db:Store,p:Profile,h:Headers,k:CryptoKey):Promise<void>{
  if(!p.checks.length||!p.checks.every(c=>c.ok))throw new Upstream(403);
  const raw=encode64(random(32)),sid=await sidFor(raw);
  await db.prepare('CREATE TABLE IF NOT EXISTS fiesta_session(id INTEGER PRIMARY KEY CHECK(id=1),sid TEXT NOT NULL,sealed TEXT NOT NULL,lease TEXT,until_ts INTEGER NOT NULL DEFAULT 0)').run();
  const r=await db.prepare('INSERT INTO fiesta_session(id,sid,sealed) VALUES(1,?,?) ON CONFLICT(id) DO UPDATE SET sid=excluded.sid,sealed=excluded.sealed,lease=NULL,until_ts=0 WHERE fiesta_session.until_ts<?')
    .bind(sid,await encryptRow(k,sid,p),seconds()).run();
  if(r.meta.changes!==1)throw new Upstream(503);
  cookie(h,loginCookie,raw,Math.min(28800,p.grant.valid-seconds()));
}
async function browserId(req:Request):Promise<string>{
  const match=(req.headers.get('cookie')||'').match(/(?:^|;\s*)__Host-fa-invoice=([A-Za-z0-9_-]{43})(?:;|$)/);
  return match?sidFor(match[1]):'';
}
async function getBrowser(db:Store,k:CryptoKey,sid:string):Promise<Profile|null>{
  if(!sid)return null;
  const row=await db.prepare('SELECT sid,sealed FROM fiesta_session WHERE id=1 AND sid=?').bind(sid).first<Stored>();
  const p=row?await decryptRow(k,row):null;return p?.loggedOut?null:p;
}
// Serialize refresh-token rotation across the app and interactive reads.
async function withGrant<T>(db:Store,k:CryptoKey,sid:string|null,read:(p:Profile)=>Promise<T>):Promise<T>{
  const lease=encode64(random(24));
  const row=await db.prepare("UPDATE fiesta_session SET lease=?,until_ts=? WHERE id=1 AND until_ts<? AND (?='' OR sid=?) RETURNING sid,sealed")
    .bind(lease,seconds()+115,seconds(),sid??'',sid??'').first<Stored>();
  if(!row)throw new Upstream(409);
  let profile:Profile|null=null;
  try{
    profile=await decryptRow(k,row);
    if(!profile||sid&&profile.loggedOut)throw new Upstream(401);
    return await read(profile);
  }finally{
    const sealed=profile?await encryptRow(k,row.sid,profile):row.sealed;
    const r=await db.prepare('UPDATE fiesta_session SET sealed=?,lease=NULL,until_ts=0 WHERE id=1 AND sid=? AND lease=?')
      .bind(sealed,row.sid,lease).run();
    if(r.meta.changes!==1)throw new Upstream(503);
  }
}
async function signedInput(req:Request,db:Store):Promise<Fields>{
  const time=req.headers.get('X-Fiesta-Time')||'',nonce=req.headers.get('X-Fiesta-Nonce')||'',sig=req.headers.get('X-Fiesta-Signature')||'';
  if(req.method!=='POST'||new URL(req.url).search||req.headers.get('Content-Type')!=='application/json'||!/^([1-9]\d{0,4})$/.test(req.headers.get('Content-Length')||'')||
      !/^\d{10}$/.test(time)||Math.abs(seconds()-Number(time))>60||!/^[a-f0-9]{48}$/.test(nonce)||!/^[A-Za-z0-9+/]{512}$/.test(sig))throw new Upstream(403);
  const body=await req.text();
  if(encoder.encode(body).length>24576)throw new Upstream(400);
  const key=await crypto.subtle.importKey('spki',decode64(verifySpki),{name:'RSASSA-PKCS1-v1_5',hash:'SHA-256'},false,['verify']);
  const payload=encoder.encode(['fiesta-parasut-v1',time,nonce,body].join('\n'));
  if(!await crypto.subtle.verify('RSASSA-PKCS1-v1_5',key,decode64(sig),payload))throw new Upstream(403);
  const data:unknown=JSON.parse(body);
  if(!isObj(data)||data.company!==4)throw new Upstream(403);
  await db.prepare('CREATE TABLE IF NOT EXISTS fiesta_nonce(nonce TEXT PRIMARY KEY,expiry INTEGER NOT NULL)').run();
  if(nonce.startsWith('0'))await db.prepare('DELETE FROM fiesta_nonce WHERE expiry<?').bind(seconds()).run();
  const r=await db.prepare('INSERT OR IGNORE INTO fiesta_nonce VALUES(?,?)').bind(nonce,seconds()+150).run();
  if(r.meta.changes!==1)throw new Upstream(409);
  return data;
}
type InventoryList='products'|'warehouses'|'inventory_levels';
function integerValue(v:unknown):number|null{
  if(typeof v!=='number'&&typeof v!=='string'||!(/^-?\d{1,9}(?:\.0+)?$/).test(String(v)))return null;
  return Number(v);
}
const safeField=(v:unknown,size:number)=>typeof v==='string'&&v.length<=size&&!/[\u0000-\u001f]/.test(v)?v.trim():'';
function relationship(row:Fields,key:string):string{
  const rel=isObj(row.relationships)?row.relationships[key]:null;
  return isObj(rel)&&isObj(rel.data)&&digits(rel.data.id)&&rel.data.type===key+'s'?rel.data.id:'';
}
function priceFields(a:Fields){
  function price(value:unknown,currency:unknown):number|null{
    if(!['TRY','TRL'].includes(String(currency))||!/^\d{1,7}(?:\.\d{1,10})?$/.test(String(value)))return null;
    const [whole,fraction='']=String(value).split('.');
    const cents=Number(whole)*100+Math.floor((Number(fraction.padEnd(3,'0').slice(0,3))+5)/10);
    return cents>0?cents:null;
  }
  return {purchaseCents:price(a.buying_price,a.buying_currency),saleCents:price(a.list_price,a.currency)};
}
function includedCard(v:unknown){
  if(!isObj(v)||v.type!=='products'||!digits(v.id)||!isObj(v.attributes))throw new Upstream(502);
  const a=v.attributes;
  return {id:v.id,name:safeField(a.name,512),code:safeField(a.code,128),barcode:safeField(a.barcode,64),
    tracked:a.inventory_tracking===true,archived:a.archived!==false,unit:safeField(a.unit,40),vat:integerValue(a.vat_rate),...priceFields(a)};
}
async function inventoryPage(c:SiteConfig,p:Profile,list:InventoryList,page:number,id?:string,byDepot=false,archived=false){
  if(!Number.isSafeInteger(page)||page<1||page>10000||(list==='inventory_levels'&&!digits(id)))throw new Upstream(400);
  const q=new URLSearchParams({'page[number]':String(page),'page[size]':'25'});
  const path=list==='inventory_levels'?(byDepot?'warehouses/':'products/')+id+'/inventory_levels':list;
  if(archived)q.set('filter[archived]','true');
  if(list==='inventory_levels')q.set('include','product,warehouse');
  const url=baseUrl+c.company+'/'+path+'?'+q;
  const response=await authorized(c,p,async grant=>{
    try{
      return await jsonResponse(await fetch(url,{method:'GET',headers:{Authorization:'Bearer '+grant.access,Accept:'application/vnd.api+json, application/json'},redirect:'error',signal:AbortSignal.timeout(10000)}));
    }catch(e){if(e instanceof Upstream)throw e;throw new Upstream(503);}
  });
  const meta=isObj(response.meta)?response.meta:{};
  const pages=integerValue(meta.total_pages),total=integerValue(meta.total_count);
  if(!Array.isArray(response.data)||response.data.length>25||pages===null||pages<0||pages>10000||page>Math.max(1,pages)||
     (pages===0&&response.data.length>0)||(meta.current_page!==undefined&&integerValue(meta.current_page)!==page))throw new Upstream(502);
  const included=new Map<string,ReturnType<typeof includedCard>>();
  if(byDepot&&Array.isArray(response.included)){
    for(const item of response.included){
      if(!isObj(item)||item.type!=='products')continue;
      const card=includedCard(item);
      if(included.has(card.id))throw new Upstream(502);
      included.set(card.id,card);
    }
  }
  const rows=response.data.map((v:unknown)=>{
    if(!isObj(v)||v.type!==list||!digits(v.id)||!isObj(v.attributes))throw new Upstream(502);
    const a=v.attributes;
    if(list==='warehouses')return {id:v.id,name:safeField(a.name,255),primary:a.is_default===true||a.default===true||a.is_main===true,archived:a.archived===true};
    if(list==='products')return {id:v.id,name:safeField(a.name,512),code:safeField(a.code,128),barcode:safeField(a.barcode,64),
      tracked:a.inventory_tracking===true,archived:a.archived!==false,unit:safeField(a.unit,40),vat:integerValue(a.vat_rate),...priceFields(a)};
    if(byDepot){
      const product=relationship(v,'product');
      if(!product||relationship(v,'warehouse')!==id)throw new Upstream(502);
      return {id:v.id,product,warehouse:id,quantity:integerValue(a.stock_count),card:included.get(product)??null};
    }
    if(relationship(v,'product')!==id||!relationship(v,'warehouse'))throw new Upstream(502);
    return {product:id,warehouse:relationship(v,'warehouse'),quantity:integerValue(a.stock_count)};
  });
  return {rows,page,pages,total};
}
async function dispatch(c:SiteConfig,p:Profile,db:Store,input:Fields):Promise<unknown>{
  switch(input.action){
    case 'history':return historyPage(c,p,input);
    case 'createOffer':case 'verifyOffer':return processOffer(c,p,db,input);
    case 'prepareDocument':case 'issueDocument':case 'checkDocument':return fiscalAction(c,p,db,input);
    case 'status':return {offline:p.grant.offline,checked:p.checked,ok:p.checks.every(v=>v.ok),mode:'read'};
    case 'products':case 'warehouses':return inventoryPage(c,p,input.action,Number(input.page));
    case 'archivedProducts':return inventoryPage(c,p,'products',Number(input.page),undefined,false,true);
    case 'mainLevels':{
      if(input.page===1||!p.primary){
        const overview=await inventoryPage(c,p,'warehouses',1);
        const open=overview.rows.filter(r=>r.archived===false);
        const main=open.filter(r=>r.name?.toLocaleUpperCase('tr-TR')==='ANA DEPO');
        if(overview.pages!==1||overview.total!==overview.rows.length||main.length!==1||open.some(r=>r.primary&&r.id!==main[0].id)||!digits(main[0].id))throw new Upstream(422);
        p.primary=main[0].id;
      }
      return inventoryPage(c,p,'inventory_levels',Number(input.page),p.primary,true);
    }
    case 'levels':if(!digits(input.id))throw new Upstream(400);
      return inventoryPage(c,p,'inventory_levels',Number(input.page),input.id);
    case 'match':{
      if(!digits(input.id)||typeof input.reference!=='string'||!calendar(input.issued)||typeof input.total!=='number'||input.approved!==true||input.state!=='paid')throw new Upstream(400);
      const order={reference:input.reference,issued:input.issued,total:input.total,approved:input.approved,state:input.state};
      try{validateOrder(order);}catch{throw new Upstream(400);}
      const row=await readVerified(c,p,'sales_invoices',input.id);
      try{return matchInvoice(order,input.id,row);}catch{throw new Upstream(422);}
    }
    default:throw new Upstream(400);
  }
}
async function bridge(req:Request,db:Store,c:SiteConfig,k:CryptoKey):Promise<Response>{
  const headers=baseHeaders();headers.set('Content-Type','application/json');
  try{
    const input=await signedInput(req,db);
    if(!await db.prepare("SELECT name FROM sqlite_master WHERE type='table' AND name='fiesta_session'").first())throw new Upstream(409);
    const data=await withGrant(db,k,null,p=>dispatch(c,p,db,input));
    return Response.json({data},{headers});
  }catch(e){
    const status=e instanceof Upstream&&[400,401,403,404,409,422,429,502,503].includes(e.status)?e.status:503;
    return Response.json({error:status},{status,headers});
  }
}
