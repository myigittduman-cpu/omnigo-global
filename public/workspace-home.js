import {esc,icon,toast} from './ui.js';
import {t} from './i18n.js';
import {bindWorkspaceEmblem} from './workspace-emblem.js';
import {workspaceCompany} from './workspace-company.js';
import {gmailVisible,openGmail} from './gmail-workspace.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {homeStockActions,openHomeStockAction} from './home-stock-actions.js';
import {homeMarketplaceChannels,openMarketplaceProducts} from './home-marketplace-products.js';
import {canLeaveDialogDrafts} from './dialog-drafts.js';

const paths={
 operations:'M2 7l10-5 10 5-10 5zM2 12l10 5 10-5M2 17l10 5 10-5',
 fileCenter:'M2 6a2 2 0 0 1 2-2h5l3 3h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2zM3 10h18',
 mailboxes:'M3 5h18v14H3z M3 6l9 7 9-7',
 returns:'M4 7l4-4m-4 4 4 4M4 7h10a7 7 0 0 1 0 14h-3M5 15l4 4m0-4-4 4',
 analytics:'M4 20V11h4v9M11 20V4h4v16M18 20V8h4v12M2 20h21',
 support:'M3 14v-3a9 9 0 0 1 18 0v5a5 5 0 0 1-5 5h-3M3 11h4v7H5a2 2 0 0 1-2-2zM21 11h-4v7h3M11 21h3',
 status:'M3 3h18v18H3z M3 9h18 M9 3v18 M13 14l2 2 3-4',
 sale:'M8 6h8a6 6 0 0 1 0 12H8A6 6 0 1 1 8 6z M19 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0',
 history:'M3 7h18l-4-4m4 14H3l4 4',
 cards:'M3 7l9-5 9 5v10l-9 5-9-5ZM3 7l9 5 9-5m-9 5v10M7.5 4.5l9 5',
 product:'M4 3h10l4 4v4M4 3v18h7M13 3v5h5M7 12h4m3 5h8m-4-4v8',
 xml:'M8 7l-5 5 5 5m8-10 5 5-5 5m-2-14-4 18',
 templates:'M3 3h18v18H3zM3 9h18M10 9v12',
 categories:'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
 'category-add':'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 17.5h7m-3.5-3.5v7',
 'category-products':'M4 4h6v6H4zM14 5h7m-7 4h5M4 14h6v6H4zM14 15h7m-7 4h5',
 'category-edit':'M14 6l4 4M5 15l12-12 4 4L9 19l-5 1zM14 20h7',
 settings:'M4 6h6m4 0h6M4 12h11m4 0h1M4 18h2m4 0h10M10 4h4v4h-4zM15 10h4v4h-4zM6 16h4v4H6z'
};
const symbol=(id,fallback)=>Object.hasOwn(paths,id)?'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="'+paths[id]+'"/></svg>':icon(fallback);
const arrow='<span class="home-arrow" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m9 6 6 6-6 6"/></svg></span>';

export function homeCard(id,attributes,graphic,label,badge=''){
 return '<button type="button" class="home-card" '+attributes+'><span class="home-symbol">'+symbol(id,graphic)+'</span><span class="home-caption">'+label+'</span>'+badge+arrow+'</button>';
}
export function homeGroup(id,heading,items){
 return items.length?{id,heading,items}:null;
}
const stockGroups={products:'Ürün yönetimi',markets:'Pazaryeri işlemleri',categories:'Kategori yönetimi',stock:'Stok ve aktarım'};
const groupIcons={management:'templates',finance:'analytics',system:'support',products:'cards',stock:'history'};
function stockDirectory(actions){
 return Object.entries(stockGroups).map(([id,heading])=>{
  const items=actions.filter(action=>action.group===id).map(action=>
   '<button type="button" class="home-stock" data-home-stock="'+action.id+'">'+symbol(action.id,action.icon)+'<span>'+esc(t(action.label))+'</span>'+arrow+'</button>');
  return items.length?{id,heading:esc(t(heading)),items,stock:true}:null;
 });
}

// Selection belongs to one signed-in workspace, never to another store or user.
const selections=new WeakMap();
function scope(state){return JSON.stringify([state.user.id,state.user.role,state.company]);}
function homeSections(groups){
 const sections=groups.filter(Boolean);
 if(!sections.length)return '';
 const initial=sections.find(group=>group.id==='operations')||sections[0];
 const buttons=sections.map(group=>
  '<button type="button" class="home-rail-button" data-home-group="'+group.id+'" aria-controls="home-panel-'+group.id+'" aria-pressed="'+(initial===group)+'">'+
  symbol(groupIcons[group.id]||group.id,'store')+'<span>'+group.heading+'</span>'+arrow+'</button>');
 const panels=sections.map(group=>{
  const {id,heading,items,stock}=group;
  return '<section class="home-group" data-'+(stock?'stock':'menu')+'-group="'+id+'" data-home-panel="'+id+'" id="home-panel-'+id+
   '" aria-labelledby="workspace-menu-'+id+'" aria-hidden="'+(initial!==group)+'"'+(initial===group?'':' inert')+'>'+
   '<h2 id="workspace-menu-'+id+'">'+heading+'</h2><div class="'+(stock?'home-stocks':'home-tiles')+'">'+items.join('')+'</div></section>';
 });
 return '<div class="home-sections"><div class="home-rail" role="group" aria-labelledby="home-sections-title"><h2 id="home-sections-title">'+esc(t('Bölümler'))+
  '</h2>'+buttons.join('')+'</div><div class="home-panels">'+panels.join('')+'</div></div>';
}
export function selectHomeGroup(root,state,id){
 const key=scope(state);
 const previous=selections.get(state);
 const selected=id||(previous?.key===key?previous.id:null);
 if(!selected)return;
 const buttons=Array.from(root.querySelectorAll('[data-home-group]'));
 if(!buttons.some(button=>button.dataset.homeGroup===selected)){
  selections.delete(state);
  return;
 }
 selections.set(state,{key,id:selected});
 for(const button of buttons)button.setAttribute('aria-pressed',String(button.dataset.homeGroup===selected));
 for(const panel of root.querySelectorAll('[data-home-panel]')){
  const inactive=panel.dataset.homePanel!==selected;
  panel.toggleAttribute('inert',inactive);
  panel.setAttribute('aria-hidden',String(inactive));
 }
}
export function homeDirectory(state,groups,actions,shortcuts,panels){
 const channels=homeMarketplaceChannels(state);
 const markets=channels.map(name=>'<button type="button" data-home-market="'+esc(name)+'" aria-label="'+esc(name+' · '+t('Satışa açık ürünler'))+'">'+(marketplaceLogo(name,'')||esc(name))+'</button>');
 const sellers=shortcuts.marketplaces?.links.filter(link=>channels.includes(link.label));
 const menus={...shortcuts};
 const mailbox=menus.mailboxes&&gmailVisible(state)?'<button type="button" class="workspace-shortcut-link home-mail" data-open-gmail>'+icon('inbox')+esc(t('E-posta'))+'</button>':'';
 if(sellers?.length)menus.marketplaces={...menus.marketplaces,links:sellers};
 else delete menus.marketplaces;
 const sellerLink=menus.marketplaces?'<button type="button" class="home-sellers" data-workspace-shortcut-toggle aria-expanded="false" aria-controls="workspace-shortcuts-marketplaces">'+icon('store')+esc(t('Satıcı panelleri'))+'</button>':'';
 return homeSections(state.user.role==='admin'?[...groups,...stockDirectory(actions)]:groups)+
 (markets.length?'<section class="home-group"><div class="home-market-heading"><h2>'+esc(t('Pazaryerlerim'))+'</h2>'+sellerLink+'</div><div class="home-markets">'+markets.join('')+'</div></section>'+
 '<p class="home-market-hint"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="8"/><path d="M10 9v5m0-9v2"/></svg>'+esc(t('Satışa açık ürünleri görmek için pazaryeri logosunu seçin.'))+'</p>':'')+
 '<div class="workspace-directory home-popovers">'+panels(menus).replace(/(<div id="workspace-shortcuts-mailboxes"[^>]*>)/,value=>value+mailbox)+'</div>';
}
export function homeOperations(state,actions,buttons,shortcuts){
 if(!shortcuts.mailboxes&&gmailVisible(state))buttons.push(homeCard('mailboxes','data-open-gmail','inbox',esc(t('Maillerim'))));
 if(state.user.role==='client')for(const action of actions)buttons.push(homeCard(action.id,'data-home-stock="'+action.id+'"',action.icon,esc(t(action.label))));
}

export function mountHomePanel(header,topbar,state,signal,navigate){
 const company=state.companies.find(c=>Number(c.id)===Number(state.company));
 const admin=state.user.role==='admin';
 const actions=topbar.querySelector('.top-actions');
 const oldAccount=actions.querySelector('.account');
 const account=document.createElement('button');
 account.type='button';account.className='home-profile';account.dataset.homeProfile='';
 account.append(...oldAccount.childNodes);account.insertAdjacentHTML('beforeend','<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>');
 const controls=[actions.querySelector('.notification-center'),actions.querySelector('[data-open-settings]'),actions.querySelector('#logout')];
 for(const [index,label] of ['Bildirimler','Ayarlar','Çıkış'].entries()){
  const button=index===0?controls[0].querySelector('button'):controls[index];
  const caption=document.createElement('span');caption.textContent=t(label);button.append(caption);
 }
 const logo=topbar.querySelector('.mobile-brand img');
 const clock=actions.querySelector('.workspace-clock');
 const brand=document.createElement('div');brand.className='home-brand';
 const store=document.createElement('div');store.className='home-account';
 store.innerHTML=workspaceCompany(company,{companies:state.companies,canSwitch:admin,selectLabel:t('Mağaza değiştir'),storeIcon:true});
 const name=store.querySelector('.workspace-company-label');if(name)name.textContent=t('Seçili mağaza');
 store.append(account);
 const slot=document.createElement('div');slot.dataset.homeChat='';
 actions.replaceChildren(slot,...controls);
 topbar.replaceChildren(brand,store,actions,clock);
 const emblem=bindWorkspaceEmblem(brand,topbar,logo);
 emblem?.showHome();
 signal.addEventListener('abort',()=>emblem?.dispose(),{once:true});
 const navigateSection=(section,category)=>navigate('stockCards',{position:{
  section,...(category?{stockCategory:category.id,stockCategoryLabel:category.path}:{})
 }});
 async function activate(button,selectedCategoryId){
  if(!button||button.disabled||button.hasAttribute('aria-busy'))return;
  const current=()=>button.isConnected&&!signal.aborted&&!header.parentElement?.querySelector('[data-full-page-back]');
  button.setAttribute('aria-busy','true');
  try{
   if(!await canLeaveDialogDrafts()||!current())return;
   if(button.hasAttribute('data-open-gmail'))await openGmail(state);
   else if(button.dataset.homeMarket)await openMarketplaceProducts(button.dataset.homeMarket,state);
   else await openHomeStockAction(button.dataset.homeStock,state,current,navigateSection,selectedCategoryId);
  }catch(error){if(current())toast(error.message||t('İşlem tamamlanamadı.'));}
  finally{button.removeAttribute('aria-busy');}
 }
 header.addEventListener('click',event=>{
  const section=event.target.closest('button[data-home-group]');
  if(section)return selectHomeGroup(header,state,section.dataset.homeGroup);
  void activate(event.target.closest('button[data-home-stock],button[data-home-market],button[data-open-gmail]'));
 },{signal});
 return categoryId=>activate(header.querySelector('button[data-home-stock="category-products"]'),categoryId);
}
export {homeStockActions};
