import {websiteSiteView} from './website-site-view.js';
const root=document.querySelector('[data-website-root]');let data,query='';
function paint(){if(!data)return;const s=data.site;root.dataset.theme=s.theme;root.dataset.accent=s.accent;root.innerHTML=websiteSiteView(data,location.hash.slice(1)||'home',query);document.title=s.shop.seo.title||s.brand;let meta=document.head.querySelector('meta[name="description"]');if(!meta){meta=document.createElement('meta');meta.name='description';document.head.append(meta);}meta.content=s.shop.seo.description||'';}
window.addEventListener('hashchange',()=>{paint();window.scrollTo({top:0,behavior:'instant'});});
root.addEventListener('submit',e=>{if(e.target.matches('[data-web-search]')){e.preventDefault();query=e.target.elements.query.value.trim();paint();}});
if(document.body.hasAttribute('data-website-frame'))window.addEventListener('message',e=>{if(e.origin!==location.origin||e.source!==parent||e.data?.type!=='website-preview'||!e.data.data?.site)return;data=e.data.data;paint();});
else{
 const local=document.body.hasAttribute('data-website-export');const site=new URL(location.href).searchParams.get('site');
 if(!local&&!/^[a-f0-9]{32}$/.test(site||''))root.textContent='Geçerli site bağlantısı kullanın.';
 else fetch(local?'./website-data.json':'/api/website-public?site='+site,{credentials:'omit',cache:'no-store'}).then(async r=>{if(!r.ok)throw Error('Yayımlanmış site bulunamadı.');return r.json();}).then(value=>{data=value;paint();}).catch(e=>root.textContent=e.message);
}
