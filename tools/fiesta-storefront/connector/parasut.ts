type Env={FIESTA_DB?:Store;FIESTA_PARASUT_ID?:string;FIESTA_PARASUT_SECRET?:string;FIESTA_PARASUT_COMPANY?:string};
type SiteConfig={client:string;secret:string;company:string};
type Grant={access:string;refresh:string;until:number;valid:number;offline:boolean};
type AuthState={state:string;verifier:string;expires:number};
type Profile={primary?:string;loggedOut?:boolean;grant:Grant;checks:Check[];checked:number};
const domain='https://www.fiestaankastre.com';
const home='/admin/parasut';
const callback='/parasut-oauth-live.html';
const issuer='https://id.parasut.com/realms/parasut/protocol/openid-connect';
const baseUrl='https://api.parasut.com/v4/';
const authCookie='__Host-fa-oauth';
const loginCookie='__Host-fa-invoice';
const encoder=new TextEncoder();
const decoder=new TextDecoder();
const seconds=()=>Math.floor(Date.now()/1000);
const random=(size:number)=>crypto.getRandomValues(new Uint8Array(size));
const encode64=(b:Uint8Array)=>btoa(String.fromCharCode(...b)).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
const decode64=(s:string)=>Uint8Array.from(atob(s.replace(/-/g,'+').replace(/_/g,'/')),x=>x.charCodeAt(0));
function configuration(env:Env):SiteConfig|null{
  const client=env.FIESTA_PARASUT_ID,secret=env.FIESTA_PARASUT_SECRET,company=env.FIESTA_PARASUT_COMPANY;
  if(!env.FIESTA_DB||!client||!secret||!digits(company)||!/^[:A-Za-z0-9._-]{5,512}$/.test(client)||!/^[!-~]{10,512}$/.test(secret))return null;
  return {client,secret,company};
}
async function key(config:SiteConfig):Promise<CryptoKey>{
  const material=await crypto.subtle.importKey('raw',encoder.encode(config.secret),'HKDF',false,['deriveKey']);
  return crypto.subtle.deriveKey({name:'HKDF',hash:'SHA-256',salt:encoder.encode(config.client),info:encoder.encode('fiesta:invoices:v1:'+config.company)},material,{name:'AES-GCM',length:256},false,['encrypt','decrypt']);
}
function cookie(headers:Headers,name:string,value:string,life:number):void{
  headers.append('Set-Cookie',name+'='+value+'; Max-Age='+life+'; Secure; HttpOnly; Path=/; SameSite=Lax');
}
function clearSession(headers:Headers,name:string):void{
  cookie(headers,name,'',0);
}
async function seal(headers:Headers,secret:CryptoKey,name:string,value:AuthState,secondsLeft:number):Promise<void>{
  const iv=random(12);
  const sealed=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:encoder.encode(name)},secret,encoder.encode(JSON.stringify(value)));
  const chunks=(encode64(iv)+'.'+encode64(new Uint8Array(sealed))).match(/.{1,3450}/g)||[];
  const limit=1;
  if(chunks.length>limit||!chunks.length||secondsLeft<=0)throw new Error('storage');
  for(let i=0;i<limit;i++)cookie(headers,name+(i||''),chunks[i]||'',chunks[i]?secondsLeft:0);
}
async function openSession(request:Request,secret:CryptoKey,name:string):Promise<Fields|null>{
  try{
    const cookies=new Map<string,string>();
    for(const pair of (request.headers.get('cookie')||'').split(';')){
      const [k,v]=pair.trim().split('=');
      if(k&&v)cookies.set(k,v);
    }
    let text=cookies.get(name)||'';
    if(text.length>13800||!/^[A-Za-z0-9_-]{16}\.[A-Za-z0-9_-]+$/.test(text))return null;
    const [iv,ciphertext]=text.split('.');
    const clear=await crypto.subtle.decrypt({name:'AES-GCM',iv:decode64(iv),additionalData:encoder.encode(name)},secret,decode64(ciphertext));
    const decoded:unknown=JSON.parse(decoder.decode(clear));
    return isObj(decoded)?decoded:null;
  }catch{return null;}
}
class Upstream extends Error{constructor(readonly status:number,readonly reason='http'){super('service');}}
async function jsonResponse(response:Response):Promise<Fields>{
  if(!response.ok)throw new Upstream(response.status);
  if(!response.body)throw new Upstream(502,'empty');
  const stream=response.body.getReader(),utf=new TextDecoder();
  let data='',total=0;
  try{
    while(true){
      const {done,value}=await stream.read();if(done)break;
      total+=value.length;
      if(total>1048576){await stream.cancel();throw new Upstream(502,'size');}
      data+=utf.decode(value,{stream:true});
    }
    const result:unknown=JSON.parse(data+utf.decode());
    if(!isObj(result))throw new Upstream(502);
    return result;
  }catch(e){if(e instanceof Upstream)throw e;throw new Upstream(502,'json');}finally{stream.releaseLock();}
}
// The identity provider is the only POST destination. Accounting resources are read-only.
// This is only a lifetime hint for the UI, never a source of identity or access rights.
function offlineHint(token:string):boolean{
  try{
    const parts=token.split('.');
    if(parts.length!==3)return false;
    const payload:unknown=JSON.parse(decoder.decode(decode64(parts[1])));
    return isObj(payload)&&payload.typ==='Offline'&&payload.iss===issuer.split('/protocol/')[0];
  }catch{return false;}
}
async function exchange(c:SiteConfig,input:{code:string;verifier:string}|{refresh:string}):Promise<Grant>{
  const params=new URLSearchParams({client_id:c.client,client_secret:c.secret});
  if('code' in input){
    params.set('grant_type','authorization_code');params.set('code',input.code);
    params.set('redirect_uri',domain+callback);params.set('code_verifier',input.verifier);
  }else{params.set('grant_type','refresh_token');params.set('refresh_token',input.refresh);}
  let r:Fields;
  try{
    r=await jsonResponse(await fetch(issuer+'/token',{method:'POST',body:params.toString(),headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'},redirect:'error',signal:AbortSignal.timeout(12000)}));
  }catch(error){if(error instanceof Upstream)throw error;throw new Upstream(503);}
  const access=r.access_token,refresh=r.refresh_token,lifetime=r.expires_in,idle=r.refresh_expires_in;
  if(typeof access!=='string'||typeof refresh!=='string'||!/^[!-~]{1,16384}$/.test(access)||!/^[!-~]{1,16384}$/.test(refresh)
      ||String(r.token_type).toLowerCase()!=='bearer'||typeof lifetime!=='number'||!Number.isSafeInteger(lifetime)||lifetime<1||
      typeof idle!=='number'||!Number.isSafeInteger(idle)||idle<0)throw new Upstream(502,typeof access!=='string'?'access':typeof refresh!=='string'?'refresh':typeof idle!=='number'?'idle':'lifetime');
  // Only the direct HTTPS token response from the configured issuer is consumed.
  // OAuth 2.0 section 5.1 permits omission of an unchanged scope.
  const scopes=typeof r.scope==='string'?r.scope.trim().split(/\s+/):[];
  const offline=idle===0&&(r.scope===undefined||scopes.includes('offline_access')||offlineHint(refresh));
  const grant={access,refresh,until:seconds()+lifetime,valid:seconds()+Math.min(2592000,idle||2592000),offline};

  if('code' in input&&idle===0){
    // Confirm renewal with the issuer before persisting any offline grant.
    const confirmed=await exchange(c,{refresh});
    return confirmed;
  }
  return grant;
}
type Resource='sales_invoices'|'warehouses'|'products';
const probes:Record<Resource,string>={sales_invoices:'Satış faturaları',warehouses:'Depolar',products:'Ürünler'};
async function readApi(c:SiteConfig,grant:Grant,resource:Resource,id?:string):Promise<unknown>{
  if(!Object.hasOwn(probes,resource)||(id!==undefined&&(resource!=='sales_invoices'||!digits(id))))throw new Error('invalid path');
  const url=baseUrl+c.company+'/'+resource+(id?'/'+id:'?page%5Bsize%5D=1');
  try{
    const result=await jsonResponse(await fetch(url,{method:'GET',headers:{Authorization:'Bearer '+grant.access,Accept:'application/json'},redirect:'error',signal:AbortSignal.timeout(10000)}));
    if(!id){
      if(!Array.isArray(result.data))throw new Upstream(502,'collection');
      if(result.data.length>25)throw new Upstream(502,'size');
      if(result.data.some(row=>!isObj(row)||row.type!==resource))throw new Upstream(502,'resource');
    }
    return result.data;
  }catch(error){if(error instanceof Upstream)throw error;throw new Upstream(503);}
}
function explanation(status:number):string{
  switch(status){
    case 401:case 400:return 'Yetkiyi yenilemek için Paraşüt hesabınızla tekrar bağlanın.';
    case 403:return 'Paraşüt’te firma için Uygulama Entegrasyonları iznini ve kullanıcı rolünü kontrol edin.';
    case 404:return 'İlgili kayda bu firmadan erişilemiyor.';
    case 429:return 'İstek sınırına ulaşıldı. Lütfen daha sonra deneyin.';
    default:return 'Paraşüt yanıtı doğrulanamadı. Daha sonra yeniden deneyin.';
  }
}
async function readVerified(c:SiteConfig,profile:Profile,resource:Resource,id?:string):Promise<unknown>{
  return authorized(c,profile,grant=>readApi(c,grant,resource,id));
}
async function authorized<T>(c:SiteConfig,profile:Profile,read:(grant:Grant)=>Promise<T>):Promise<T>{
  if(profile.grant.valid<=seconds())throw new Upstream(401);
  const fresh=profile.grant.until<=seconds()+45;
  if(fresh)profile.grant=await exchange(c,{refresh:profile.grant.refresh});
  try{return await read(profile.grant);}
  catch(error){
    if(fresh||!(error instanceof Upstream)||error.status!==401)throw error;
    profile.grant=await exchange(c,{refresh:profile.grant.refresh});
    return read(profile.grant);
  }
}
async function probe(c:SiteConfig,profile:Profile):Promise<void>{
  const checks:Check[]=[];
  for(const name of Object.keys(probes) as Resource[]){
    try{
      const data=await readVerified(c,profile,name);
      checks.push({label:probes[name],ok:true,note:Array.isArray(data)&&data.length?'Okuma doğrulandı':'Okuma doğrulandı, kayıt yok'});
    }catch(error){
      if(error instanceof Upstream)throw new Upstream(error.status,name+'-'+error.reason);
      throw error;
    }
  }
  profile.checked=seconds();profile.checks=checks;
}
