import {pinKey} from './sections.js';
import {attachTools} from './console.js';
import {siteLink} from './panel-navigation.js';
import {escapeWebsite as esc} from './website-format.js';
import {websiteManagementHref,websiteScope} from './website-management-links.js';
import {siteDirectory} from './website-directory.js?v=og-ops4';

const link=(href,label)=>'<a href="'+esc(siteLink(href))+'">'+esc(label)+'</a>';
const normalize=value=>String(value).toLocaleLowerCase('tr-TR').replaceAll('ı','i');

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
