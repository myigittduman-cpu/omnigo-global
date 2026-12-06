import {websiteEditorAreas,websiteLoginHref,websiteManagementHref} from './website-management-links.js';
import {setCsrf} from './api.js';
import {websiteSession} from './website-session.js';
import {websiteId,escapeWebsite as esc} from './website-format.js';
import {websiteFields} from './website-builder-fields.js';
import {mountWebsitePreview} from './website-preview.js';
import {createValueDraftGuard} from './value-draft-guard.js';
import {bindMoneyInputs} from './money-inputs.js';
import {parseMoneyAmount} from './money-value.js';
import {bindWebsiteRichEditors} from './website-rich-editor.js';
import {storefrontPaymentLabels} from './storefront-payment-methods.js';
import {replaceWebsiteRows} from './website-rich-text.js';
const params=new URL(location.href).searchParams,company=Number(params.get('company')),key=params.get('site'),host=document.querySelector('[data-builder-fields]'),status=document.querySelector('[data-builder-status]'),saveButton=document.querySelector('[data-builder-save]'),publishButton=document.querySelector('[data-builder-publish]');
const areaName=params.get('area');
const area=Object.hasOwn(websiteEditorAreas,areaName)?websiteEditorAreas[areaName]:null;
if(area)document.querySelector('.web-builder-bar strong').textContent=area.title;
let session,data,site,preview,guard,loading=false,uploads=0,revision=0;
const endpoint=path=>path+'?company='+company+'&site='+key;
const ref=path=>{const parts=path.split('.');if(parts.some(k=>['__proto__','constructor','prototype'].includes(k)))return null;const k=parts.pop(),object=parts.reduce((v,p)=>v?.[p],site);return object&&k in object?{object,key:k}:null;};
const rows=path=>path.split('.').reduce((v,p)=>v?.[p],site);
const read=()=>structuredClone(site);
const update=()=>{revision++;preview?.update();status.textContent='Kaydedilmemiş değişiklikler';};
function paint(){
 const opened=new Set([...host.querySelectorAll('details[open]>summary')].map(el=>el.textContent));
 host.innerHTML=websiteFields(site,data.media,data.publishedVersion);
 for(const group of host.querySelectorAll('details.web-builder-group')){
  const title=group.querySelector('summary').textContent;
  if(session.customer&&websiteEditorAreas.settings.groups.includes(title)){group.remove();continue;}
  if(area)group.hidden=!area.groups.includes(title);
  if(opened.size||area)group.open=!group.hidden&&(opened.has(title)||!opened.size);
 }
 const publicLink=host.querySelector('[data-web-public]');
 if(publicLink){publicLink.href=data.publicUrl;publicLink.hidden=!data.publishedVersion;}
}
async function domain(action='GET'){
 const box=host.querySelector('[data-web-domain-status]');if(!box)return;try{
  const r=await session.request(endpoint(action==='verify'?'/websites/domain-verify':'/websites/domain'),action==='GET'?'GET':action==='verify'?'POST':'PUT',action==='PUT'?{hostname:host.querySelector('[data-web-domain]').value}:undefined);
  host.querySelector('[data-web-domain]').value=r.hostname;box.innerHTML=`<p>${esc(r.status)}</p><dl><dt>TXT adı</dt><dd>${esc(r.txtName)}</dd><dt>TXT değeri</dt><dd>${esc(r.txtValue)}</dd><dt>Yönlendirme hedefi</dt><dd>${esc(r.target)}</dd></dl>`;
 }catch(e){box.textContent=e.message;}
}
async function save(value){
 if(uploads)throw Error('Görsel yüklemesinin bitmesini bekleyin.');const saved=await session.request(endpoint('/websites'),'PUT',{version:data.version,site:value});data={...data,...saved};status.textContent='Taslak '+data.version+' kaydedildi.';return true;
}
async function initialize(){
 try{
  if(!Number.isSafeInteger(company)||company<1||!/^[a-f0-9]{32}$/.test(key||''))throw Error('Geçerli bir site düzenleme bağlantısı kullanın.');
  session=await websiteSession(company);const me=await session.me();setCsrf(me.csrf);
  if(session.customer&&areaName==='settings'){location.replace(websiteManagementHref(company,key));return;}
  data=await session.request(endpoint('/websites'));site=structuredClone(data.site);site.richText={...site.richText};paint();
  preview=mountWebsitePreview(document.querySelector('.web-builder-canvas'),document.querySelector('iframe'),()=>({...data,site}));
  guard=createValueDraftGuard({label:'Web sitesi taslağı',read,current:()=>host.isConnected,write:save,restore:value=>{site=value;paint();preview.update();}});guard.attach({open:true});
  const orders=document.querySelector('[data-builder-orders]');orders.href='/website-orders.html?company='+company+'&site='+key;orders.hidden=false;
  saveButton.disabled=false;publishButton.hidden=session.customer;publishButton.disabled=session.customer;
  status.textContent='Taslak '+data.version+(data.publishedVersion?' · Yayında '+data.publishedVersion:' · Henüz yayımlanmadı');if(!session.customer)void domain();
 }catch(e){status.textContent=e.message;host.innerHTML='<p>'+esc(e.message)+'</p>'+(e.status===401?'<a href="'+esc(session?.required?websiteManagementHref(company,key):websiteLoginHref())+'">Site yönetimine giriş yap</a>':'');}
}
host.addEventListener('input',event=>{
 const f=event.target,path=f.dataset.webField;if(!path||!site||loading)return;
 if(path.startsWith('checkout.')){site.checkout={...site.checkout,[path.slice(9)]:f.value};update();return;}
 const r=ref(path);if(!r)return;
 let value=f.value;if(path.endsWith('.priceCents')){try{value=parseMoneyAmount(value||'0');}catch{return;}}
 r.object[r.key]=value;
 if(path.startsWith('navigation.')&&path.endsWith('.kind')){r.object.target='';paint();}
 update();
});
host.addEventListener('change',async event=>{
 const input=event.target,method=input.dataset.webPayment;
 if(input.dataset.webCheckout==='enabled'&&site&&!loading){site.checkout={...site.checkout,enabled:input.checked};update();return;}
 if(method&&Object.hasOwn(storefrontPaymentLabels,method)&&site&&!loading){
  site.shop.paymentMethods={...site.shop.paymentMethods,[method]:input.checked};
  update();return;
 }
 if(input.dataset.webSection){const section=input.dataset.webSection;if(input.checked&&!site.sections.includes(section))site.sections.push(section);if(!input.checked)site.sections=site.sections.filter(k=>k!==section);paint();update();return;}
 const path=input.dataset.webAsset,file=input.files?.[0];if(!path||!file||loading)return;const r=ref(path);if(!r)return;
 if(file.size>5242880||!['image/png','image/jpeg','image/webp'].includes(file.type)){status.textContent='En fazla 5 MB JPEG, PNG veya WebP seçin.';input.value='';return;}
 uploads++;input.disabled=true;status.textContent='Görsel yükleniyor…';
 try{const bytes=new Uint8Array(await file.arrayBuffer());let binary='';for(let i=0;i<bytes.length;i+=16384)binary+=String.fromCharCode(...bytes.subarray(i,i+16384));const result=await session.request(endpoint('/websites/media'),'POST',{bytes:btoa(binary)});if(ref(path)?.object!==r.object)return;data.media[result.key]=result.url;r.object[r.key]=result.key;paint();update();}
 catch(e){status.textContent=e.message;}finally{uploads--;if(input.isConnected)input.disabled=false;}
});
let draggedSection=null;
host.addEventListener('dragstart',event=>{
 const section=event.target.closest('[data-web-section-position]');
 if(!section||!site||loading)return;
 draggedSection=Number(section.dataset.webSectionPosition);
 event.dataTransfer.setData('text/plain',section.querySelector('h3').textContent);
 event.dataTransfer.effectAllowed='move';
});
host.addEventListener('dragover',event=>{
 if(draggedSection!==null&&event.target.closest('[data-web-section-position]'))event.preventDefault();
});
host.addEventListener('drop',event=>{
 const section=event.target.closest('[data-web-section-position]');
 if(!section||draggedSection===null||loading)return;
 event.preventDefault();
 const from=draggedSection,to=Number(section.dataset.webSectionPosition);
 draggedSection=null;
 if(from===to||!site.sections[from]||!site.sections[to])return;
 const [value]=site.sections.splice(from,1);
 site.sections.splice(to,0,value);
 paint();update();
});
host.addEventListener('dragend',()=>{draggedSection=null;});
document.addEventListener('click',async event=>{
 const button=event.target.closest('button');if(!button||button.disabled||loading)return;
 if(button.hasAttribute('data-builder-close')){if(!guard||await guard.canLeave()){guard?.dispose();location.assign(websiteManagementHref(company,key));}return;}
 if(!site)return;
 const fresh={catalog:()=>({key:websiteId(),title:'',sku:'',priceCents:0,imageKey:null,description:'',specifications:'',categoryId:''}),'shop.categories':()=>({id:'c'+websiteId().slice(0,10),label:'',parentId:null,imageKey:null}),'shop.pages':()=>({id:'p'+websiteId().slice(0,10),title:'',kind:'custom',body:'',imageKey:null,galleryKeys:[]}),navigation:()=>({label:'',kind:'home',target:''})};
 const group=button.dataset.webAdd||button.dataset.webRemove||button.dataset.webMove;
 if(group){const list=rows(group);if(!Array.isArray(list))return;const at=Number(button.dataset.index);
  if(button.dataset.webAdd){const limit={catalog:100,'shop.categories':40,'shop.pages':16,navigation:24}[group];if(!limit||list.length>=limit){status.textContent='Bu alandaki kayıt sınırına ulaşıldı.';return;}list.push(fresh[group]());}
  if(button.dataset.webRemove){const removed=list[at];replaceWebsiteRows(site,group,list.filter((_,i)=>i!==at));if(group==='shop.categories'){site.catalog.forEach(p=>{if(p.categoryId===removed.id)p.categoryId='';});replaceWebsiteRows(site,'navigation',site.navigation.filter(n=>n.kind!=='category'||n.target!==removed.id));}if(group==='shop.pages')replaceWebsiteRows(site,'navigation',site.navigation.filter(n=>n.kind!=='page'||n.target!==removed.id));}
  if(button.dataset.webMove){const next=at+Number(button.dataset.step);if(next>=0&&next<list.length){const reordered=[...list];[reordered[at],reordered[next]]=[reordered[next],reordered[at]];replaceWebsiteRows(site,group,reordered);}}
  paint();update();return;
 }
 if(button.dataset.webClear){const r=ref(button.dataset.webClear);if(r){r.object[r.key]=null;paint();update();}return;}
 if(button.dataset.builderWidth){preview.width(button.dataset.builderWidth);return;}
 if(button.hasAttribute('data-web-domain-save')){await domain('PUT');return;}
 if(button.hasAttribute('data-web-domain-verify')){await domain('verify');return;}
 if(button.hasAttribute('data-builder-save')||button.hasAttribute('data-builder-publish')||button.hasAttribute('data-web-unpublish')){
  loading=true;saveButton.disabled=true;publishButton.disabled=true;try{
   if(!await guard.save())return;
   if(button.hasAttribute('data-builder-publish')||button.hasAttribute('data-web-unpublish')){data=await session.request(endpoint(button.hasAttribute('data-web-unpublish')?'/websites/unpublish':'/websites/publish'),'POST',{version:data.version});status.textContent=data.publishedVersion?'Site yayımlandı.':'Site yayından kaldırıldı.';paint();}
  }catch(e){status.textContent=e.message;}finally{loading=false;saveButton.disabled=false;publishButton.disabled=false;}
 }
});
document.querySelector('[data-builder-orders]').addEventListener('click',async event=>{
 event.preventDefault();const link=event.currentTarget;
 if(!loading&&(!guard||await guard.canLeave())){guard?.dispose();location.assign(link.href);}
});
bindWebsiteRichEditors(host,(path,value,document)=>{if(loading||!site)return;const r=ref(path);if(!r)return;r.object[r.key]=value;site.richText[path]=document;update();});
bindMoneyInputs(host);void initialize();
