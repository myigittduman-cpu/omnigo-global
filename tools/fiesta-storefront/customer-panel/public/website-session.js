import {websiteLoginTarget} from './website-management-links.js';

let panelCsrf='';
const panelRoot='/website-management.html';
const stores=Object.freeze({fiesta:'Fiesta Ankastre'});
export const storeLabel=key=>Object.hasOwn(stores,key)?stores[key]:'';
const storeLogins=new Map();
export const storeEntry=key=>storeLogins.get(key)??(panelRoot+(storeLabel(key)?'?store='+key:''));
let panelEntry=panelRoot;
let events;
function leavePanel(){
 if(document.querySelector('[data-desk-dirty]'))return;
 location.replace(panelEntry);
}
function watchPanel(){
 if(typeof BroadcastChannel==='function'&&!events){
  events=new BroadcastChannel('omnigo-web-session');
  events.onmessage=event=>{if(event.data==='logout'&&panelCsrf)leavePanel();};
 }
 window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
}
export function addWebLogout(session,canLeave=async()=>true){
 if(!session.panel)return;
 const nav=document.querySelector('header nav');
 if(!nav||nav.querySelector('[data-web-logout]'))return;
 const button=document.createElement('button');
 button.type='button';button.className='btn';button.dataset.webLogout='';button.textContent='Çıkış yap';
 button.onclick=async()=>{
  if(button.disabled)return;
  button.disabled=true;
  try{
   if(!await canLeave())return;
   await session.session('logout','POST',{});
   location.replace(panelEntry);
  }catch(error){
   if(error.status===401){location.replace(panelEntry);return;}
   button.textContent=error.message+' · Yeniden dene';
  }finally{button.disabled=false;}
 };
 nav.append(button);
}
export async function panelRequest(action,method='GET',body){
 if(!/^(?:me|login|logout|manage(?:\/[a-z-]+)?)(?:\?|$)/.test(action))throw Error('Geçersiz site işlemi.');
 let response;
 try{response=await fetch('/api/website-session/panel/'+action,{
  method,credentials:'same-origin',cache:'no-store',redirect:'error',
  headers:{'Content-Type':'application/json','X-CSRF-Token':panelCsrf},
  ...(body?{body:JSON.stringify(body)}:{}),
 });}catch(cause){throw Error('Web paneline bağlanılamadı. İnternet bağlantınızı kontrol edin.',{cause});}
 const result=await response.json().catch(()=>null);
 if(!response.ok||!result){
  const error=Error(result?.error||'Site yönetimine ulaşılamadı.');
  error.status=response.status;
  throw error;
 }
 if(/^(?:login|me)(?:\?|$)/.test(action)){
  if(result.store){
   if(typeof result.loginUrl==='string'&&/^https:\/\/[a-z0-9.-]+\/admin\/login$/.test(result.loginUrl))storeLogins.set(result.store,result.loginUrl);
   panelEntry=storeEntry(result.store);
  }
  if(!panelCsrf)watchPanel();
  panelCsrf=result.csrf;
 }
 if(action==='logout'){panelCsrf='';events?.postMessage('logout');}
 const mediaUrl=url=>url.replace(/^\/api\/(?:websites|website-session\/manage)\/media\?/,'/api/website-session/panel/manage/media?');
 if(result.media)for(const key of Object.keys(result.media))result.media[key]=mediaUrl(result.media[key]);
 if(result.url)result.url=mediaUrl(result.url);
 return result;
}

// Keep only read-only navigation fields. The server checks membership on every request.
export function fiestaPanelTarget(value,origin){
 if(typeof value!=='string'||value.length>1600)return null;
 try{
  const clean=websiteLoginTarget(value,origin);
  if(!clean)return null;
  const dest=new URL(clean,origin),original=new URL(value,origin);
  if(dest.searchParams.get('company')!=='4'||!dest.searchParams.has('site'))return null;
  dest.searchParams.set('panel','1');
  const keep=(key,pattern)=>{
   const field=original.searchParams.get(key);
   if(field&&pattern.test(field))dest.searchParams.set(key,field);
  };
  if(dest.pathname===panelRoot){
   keep('section',/^\d{1,3}-\d{1,3}$/);
   if(dest.searchParams.has('section'))keep('desk',/^[a-zA-Z]{1,42}$/);
   keep('report',/^(pending|customers|items|cities|allOrders|chart|finance|returnChart)$/);
   if(original.hash==='#catalog-audit')dest.hash=original.hash;
  }else if(dest.pathname==='/website-builder.html'){
   keep('mode',/^(logo|bank|store|features|sequence)$/);
   if(/^#item-[a-f0-9]{64}$/.test(original.hash))dest.hash=original.hash;
  }else {keep('layout',/^classic$/);keep('order',/^[a-f0-9]{24}$/);}
  return dest.pathname+dest.search+dest.hash;
 }catch{return null;}
}

export function useFiestaPanel(company,status){
 return company===4&&status?.customer===true&&status.required===true
   &&status.configured===true&&status.siteOnlyCustomer===true;
}

export async function websiteSession(company){
 if(new URLSearchParams(location.search).get('panel')==='1'){
  let me;
  try{me=await panelRequest('me'+(company===4?'?store=fiesta':''));}
  catch(error){
   if(company===4&&error.status===401){
    const next=fiestaPanelTarget(location.pathname+location.search+location.hash,location.origin);
    error.panelLogin=storeEntry('fiesta')+(next?'&next='+encodeURIComponent(next):'');
   }
   throw error;
  }
  if(me.company!==company)throw Object.assign(Error('Bu mağazaya erişilemiyor.'),{status:403});
  return {required:true,customer:true,panel:true,entry:storeEntry(me.store),configured:true,me:async()=>me,
    session:panelRequest,request:(path,...args)=>panelRequest(path.replace(/^\/websites(?=\/|\?|$)/,'manage'),...args)};
 }
 const {api,upload}=await import('./api.js');
 const scope='?'+new URLSearchParams({company});
 const {required,configured,customer,siteOnlyCustomer}=await api('/website-session/status'+scope);
 if(useFiestaPanel(company,{required,configured,customer,siteOnlyCustomer})){
  const next=fiestaPanelTarget(location.pathname+location.search+location.hash,location.origin);
  if(next)throw Object.assign(Error('Fiesta web yönetimi açılıyor…'),{panelLogin:next,status:401});
 }
 const session=(action,method,data)=>api('/website-session/'+action+scope,method,data);
 const route=path=>required?path.replace(/^\/websites(?=\/|\?|$)/,'/website-session/manage'):path;
 return {
  required,configured,customer,siteOnlyCustomer,session,
  request:(path,...args)=>api(route(path),...args),
  upload:(path,...args)=>upload(route(path),...args),
  me:()=>required?session('me'):api('/me'),
 };
}
