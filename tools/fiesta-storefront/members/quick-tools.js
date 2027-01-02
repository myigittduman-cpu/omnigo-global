import {siteDirectory} from './website-directory.js';
import {siteLink} from './panel-navigation.js';
import {websiteScope} from './website-management-links.js';
import {loadCustomers} from './customers.js';

const normalize=v=>String(v??'').toLocaleLowerCase('tr').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i');
export function addQuickTools(session,data){
  const nav=document.querySelector('.web-builder-bar nav');
  if(!session.panel||!nav||nav.querySelector('[data-palette]'))return;
  const css=document.createElement('link');
  css.rel='stylesheet';css.href=new URL('./quick-tools.css',import.meta.url).href;
  document.head.append(css);
  const scope=websiteScope(data.company,data.key);
  const menu=siteDirectory(data.company,data.key,false).flatMap(item=>item.sections.flatMap(group=>group.items)).filter(i=>i.href);
  const launch=document.createElement('button');
  launch.className='btn';launch.type='button';launch.dataset.palette='';
  launch.textContent='Hızlı erişim';launch.title='Ürün, sipariş, müşteri veya ayar ara · Ctrl K';
  nav.prepend(launch);
  const windowBox=document.createElement('dialog');
  windowBox.className='og-quick';windowBox.setAttribute('aria-label','Hızlı erişim');
  windowBox.innerHTML='<div><strong>Hızlı erişim</strong><button type="button" aria-label="Kapat">×</button></div><input type="search" placeholder="Ürün, sipariş, müşteri veya ayar ara" aria-label="Ürün, sipariş, müşteri veya ayar ara"><section></section><small>Düzenlediğiniz sayfayı korumak için bağlantılar yeni sekmede açılır.</small>';
  document.body.append(windowBox);
  const input=windowBox.querySelector('input'),results=windowBox.querySelector('section');
  const all=[...menu,...data.site.catalog.map(p=>({title:p.title+' · '+p.sku,href:'/website-builder.html?'+scope+'&area=products#item-'+p.key}))];
  function shortcut(text,url,focus){
    const a=document.createElement('a');
    a.href=siteLink(url);a.textContent=text;a.rel='noopener';a.target='_blank';
    if(focus)a.href+='#customer-'+focus;
    return a;
  }
  let timer,revision=0;
  function paint(){
    const q=normalize(input.value.trim()),stamp=++revision;
    clearTimeout(timer);
    results.replaceChildren();
    if(!q){
      const ids=['customers','orders','returns','reports','desk-connection','desk-cache','appearance','desk-notifications','desk-account','desk-grants'];
      for(const id of ids){
        const action=menu.find(row=>row.id===id);
        if(action)results.append(shortcut(action.title,action.href));
      }
      results.append(shortcut('Mağazayı aç','/'));
      return;
    }
    const found=all.filter(r=>normalize(r.title).includes(q)).slice(0,15);
    found.forEach(item=>results.append(shortcut(item.title,item.href)));
    if(!found.length)results.textContent='Sonuç bulunamadı.';
    if(q.length<2)return;
    timer=setTimeout(async()=>{
      const [people,orders]=await Promise.all([
        loadCustomers(session,scope).catch(()=>[]),
        /^(og-)?[a-f0-9]{2,24}$/.test(q)?session.request('/websites/orders?'+scope+'&ref='+encodeURIComponent(q)).catch(()=>null):null
      ]);
      if(revision!==stamp||!windowBox.open)return;
      const matches=people.filter(p=>normalize([p.name,p.code,p.email,p.phone].join(' ')).includes(q)).slice(0,4);
      if(!found.length&&(matches.length||orders?.items?.length))results.textContent='';
      for(const person of matches)results.prepend(shortcut('Üye · '+person.name,menu.find(i=>i.id==='customers').href,person.id));
      for(const order of orders?.items?.slice(0,4)||[])results.prepend(shortcut(order.reference,'/website-orders.html?'+scope+'&order='+order.key));
    },350);
  }
  function open(){input.value='';paint();windowBox.showModal();input.focus();}
  launch.onclick=open;input.oninput=paint;
  windowBox.querySelector('button').onclick=()=>windowBox.close();
  windowBox.onclose=()=>{if(windowBox.open)return;clearTimeout(timer);revision++;input.value='';results.replaceChildren();};
  document.addEventListener('keydown',e=>{
    if((e.metaKey||e.ctrlKey)&&e.key.toLowerCase()==='k'&&!document.querySelector('dialog[open]')){e.preventDefault();open();}
  });
}
