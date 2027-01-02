import {pinKey,serviceBadge,syncCardStatus} from './sections.js';
import {attachTools} from './console.js';
import {siteLink} from './panel-navigation.js';
import {escapeWebsite as esc} from './website-format.js';
import {websiteManagementHref,websiteScope} from './website-management-links.js';
import {siteDirectory} from './website-directory.js?v=og-ops4';
import {catalogFeed} from './catalog-feed.js';

const link=(href,label,id)=>'<a href="'+esc(siteLink(href))+'">'+esc(label)+serviceBadge(id)+'</a>';
const normalize=value=>String(value).toLocaleLowerCase('tr-TR').replaceAll('ı','i');

function panelSearch(index,session,scope,data,input,list,normalize){
  const entries=index.map(row=>({...row,term:normalize(row.title)}));
  const allowed=index.find(row=>row.id==='products'&&row.href);
  if(!allowed)return ()=>entries;
  const feed=catalogFeed(session,scope,data);
  let rows=entries,previous='';
  function apply(view){
    const items=view.items.map((p,i)=>{
      const shared=i>=view.project.site.catalog.length;
      const title=[p.title,p.sku,shared?'Omnigo Stok Kartları':''].filter(Boolean).join(' · ');
      const href=shared?siteLink(allowed.href)+'#stock-'+encodeURIComponent(p.sku):
        '/website-builder.html?'+scope+'&area=products#item-'+encodeURIComponent(p.key);
      return {title,href,term:normalize(title+' '+(p.barcode||''))};
    });
    const signature=JSON.stringify(items);
    if(previous===signature)return;
    rows=entries.concat(items);
    if(previous&&!list.hidden&&document.activeElement===input&&input.value.trim()){
      input.dispatchEvent(new Event('input',{bubbles:true}));
    }
    previous=signature;
  }
  apply(feed.current);
  const unsubscribe=feed.subscribe(apply);
  const refresh=()=>{
    if(!input.isConnected)return dispose();
    if(document.hidden||document.activeElement!==input)return;
    void feed.refreshIfDue()?.catch(()=>{});
  };
  const timer=setInterval(refresh,55000);
  function dispose(){
    clearInterval(timer);unsubscribe();rows=entries;
    input.removeEventListener('focus',refresh);
    document.removeEventListener('visibilitychange',refresh);
    window.removeEventListener('web-signed-out',dispose);
  }
  input.addEventListener('focus',refresh);
  document.addEventListener('visibilitychange',refresh);
  window.addEventListener('web-signed-out',dispose);
  return ()=>rows;
}

export function panelLinks(menu,section){
  /* menu markup */
  return links;
}

export function enablePanel({root,menu,menuSearch,hub,brand,site,company,section,scope,data,session,orders}){
  /* navigation controller */
  /* menu events */
  return selected=>{
    section=selected;
    choose(selected);
  };
}

export function mountPanel(session,data,company,site,canLeave){
  const root=document.querySelector('[data-management-main]');
  const side=root.querySelector('.shop-workspace > aside');
  const menuSearch=side.querySelector('input');
  const hub=websiteManagementHref(company,site),scope=websiteScope(company,site);
  const orders='/website-orders.html?'+scope;
  const brand=esc(data.site.brand||'İsimsiz site');
  const menu=siteDirectory(company,site,session.customer&&!session.panel);
  const sections=menu.flatMap(group=>group.sections);
  const current=()=>{
    const path=location.pathname.replace(/\/[a-f0-9]{24}$/,'');
    return sections.find(s=>s.items.some(i=>i.href&&siteLink(i.href).split('#')[0]===path))||
      sections.find(s=>s.key===({'/admin/urunler/duzenle':'1-0','/admin/siparisler/klasik':'0-0'})[path]);
  };
  const section=current();
  side.insertAdjacentHTML('beforeend',panelLinks(menu,section));
  const nav=document.querySelector('[data-management-nav]');
  nav.insertAdjacentHTML('afterbegin',link(hub,'Site yönetimi')+link(orders,'Siparişler')+
    link('/website-returns.html?'+scope,'İptal ve iadeler')+link(hub+'&view=reports','Satış raporu'));
  const choose=enablePanel({root,menu,menuSearch,hub,brand,site,company,section,scope,data,session,orders});
  if(canLeave){
    document.addEventListener('click',async event=>{
      if(event.defaultPrevented||event.button!==0||event.altKey||event.metaKey||event.ctrlKey||event.shiftKey)return;
      const anchor=event.target.closest('.og-head a,.og-pins a,.shop-workspace > aside a,.og-fly a');
      if(!anchor||anchor.target||anchor.download||anchor.origin!==location.origin)return;
      event.preventDefault();
      const target=anchor.href;
      try{
        if(await canLeave())location.assign(target);
      }catch(error){
        document.querySelector('[data-builder-status]').textContent=error.message;
      }
    },true);
  }
  return ()=>choose(current());
}
