// The public path describes a page. The server supplies the site identity after sign-in.
const lookup=new Map(Object.entries(adminPages).map(([path,value])=>[value,path]));
export function siteLink(value){
 const target=new URL(value,location.href);
 if(target.origin!==location.origin||!/^\/website-(management|builder|orders|returns)\.html$/.test(target.pathname))return String(value);
 const params=target.searchParams;
 for(const key of ['company','site','panel'])params.delete(key);
 const order=params.get('order');
 params.delete('order');
 params.sort();
 const item=/^#item-[a-f0-9]{64}$/.test(target.hash)?target.hash:'';
 const path=lookup.get(target.pathname+target.search+(item?'':target.hash));
 if(!path)throw Error('Bu yönetim sayfasına ulaşılamadı.');
 return path+(order&&/^[a-f0-9]{24}$/.test(order)?'/'+order:'')+item;
}
export async function panelParams(){
 try{
  const order=location.pathname.match(/^\/admin\/(?:siparisler(?:\/klasik)?|iadeler)\/([a-f0-9]{24})$/)?.[1];
  const path=order?location.pathname.slice(0,-25):location.pathname;
  const dest=new URL(adminPages[path],location.origin);
  const response=await fetch('/admin/api/manage?company='+companyId,{credentials:'same-origin',cache:'no-store',redirect:'error'});
  if(response.status===401){
   location.replace('/admin/login');
   return await new Promise(()=>{});
  }
  if(!response.ok)throw Error('Siteye ulaşılamadı.');
  const {items}=await response.json();
  const project=items.filter(item=>item.domain===location.hostname&&item.publishedVersion);
  if(project.length!==1||!/^[a-f0-9]{32}$/.test(project[0].key))throw Error('Mağaza eşleşmedi.');
  if(order)dest.searchParams.set('order',order);
  dest.searchParams.set('company',String(companyId));
  dest.searchParams.set('site',project[0].key);
  dest.searchParams.set('panel','1');
  return dest.searchParams;
 }catch(error){
  const box=document.createElement('main');
  box.textContent='Mağaza bilgileri yüklenemedi. ';
  const back=document.createElement('a');back.href='/admin/login';back.textContent='Girişe dön';
  box.append(back);document.body.replaceChildren(box);
  throw error;
 }
}
function localAnchors(node){
 if(!(node instanceof Element))return;
 const selector='a[href^="/website-"]';
 const list=node.matches(selector)?[node]:node.querySelectorAll(selector);
 for(const a of list){
  if(!/^\/website-(management|builder|orders|returns)\.html$/.test(a.pathname))continue;
  a.setAttribute('href',siteLink(a.href));
 }
}
new MutationObserver(changes=>{
 for(const change of changes){
  if(change.type==='attributes')localAnchors(change.target);
  else for(const node of change.addedNodes)localAnchors(node);
 }
}).observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['href']});
localAnchors(document.body);
