import {esc,icon,toast} from './ui.js';
import {t} from './i18n.js';
import {bindWorkspaceEmblem} from './workspace-emblem.js';
import {workspaceCompany} from './workspace-company.js';
import {gmailVisible,openGmail} from './gmail-workspace.js';
import {marketplaceLogo,isWebLabel,webChannel} from './marketplace-branding.js';
import {homeMarketplaceChannels,openMarketplaceProducts} from './home-marketplace-products.js';
import {canReadWebOrders,openWebOrders} from './vizyona-web-orders.js';
import {canLeaveDialogDrafts} from './dialog-drafts.js';
import {openHomeStockAction} from './home-stock-actions.js';
import {homeSalesSection} from './home-daily-orders.js';
import {openProfitEstimate} from './inventory-profit-estimate.js';
import {competitorChannels,openCompetitorAnalysis} from './competitor-analysis.js';
import {createAiButton} from './omnigo-ai.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

const paths={
 parasutInvoices:'M5 3h14v18l-3-2-4 2-4-2-3 2V3ZM8 8h8m-8 4h8m-8 4h4',
 competitorAnalysis:'M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0ZM15 15l6 6M6 12l3-3 2 2 3-4',
 profitEstimate:'M6 2h12a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zM8 7h8M8 12h1m3 0h1m3 0h1M8 17h1m3 0h1m3 0h1',
 fileCenter:'M2 6a2 2 0 0 1 2-2h5l3 3h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2zM3 10h18',
 mailboxes:'M3 5h18v14H3z M3 6l9 7 9-7',
 returns:'M4 7l4-4m-4 4 4 4M4 7h10a7 7 0 0 1 0 14h-3M5 15l4 4m0-4-4 4',
 analytics:'M4 20V11h4v9M11 20V4h4v16M18 20V8h4v12M2 20h21',
 support:'M3 14v-3a9 9 0 0 1 18 0v5a5 5 0 0 1-5 5h-3M3 11h4v7H5a2 2 0 0 1-2-2zM21 11h-4v7h3M11 21h3',
};
const symbol=(id,fallback)=>Object.hasOwn(paths,id)?'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="'+paths[id]+'"/></svg>':icon(fallback);
const arrow='<span class="home-arrow" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m9 6 6 6-6 6"/></svg></span>';

export function homeCard(id,attributes,graphic,label,badge=''){
 return '<button type="button" class="home-card" data-home-item="'+esc(id)+'" '+attributes+'><span class="home-symbol">'+symbol(id,graphic)+'</span><span class="home-caption">'+label+'</span>'+badge+arrow+'</button>';
}
export function homeGroup(id,heading,items){
 return items.length?{id,heading,items}:null;
}
function canEstimateProfit(state){
 const company=Number(state.company);
 return state.user?.role==='admin'&&!state.demo&&Number.isSafeInteger(company)&&company>0&&company===Number(state.data?.company?.id);
}
export function homeDirectory(state,groups,shortcuts,panels,showDaily=false,priority=null,showSummary=false){
 const channels=homeMarketplaceChannels(state);
 const markets=channels.map(name=>'<button type="button" data-home-market="'+esc(name)+'" aria-label="'+esc(name+' · '+t('Satışa açık ürünler'))+'">'+(marketplaceLogo(name,'')||esc(name))+'</button>');
 const channel=webChannel(state.data?.company);
 if(channel&&!channels.includes(channel.label)&&(channels.length||channel.id==='website'&&canReadWebOrders(state))){
  const label=esc(t(canReadWebOrders(state)?channel.label+' · Siparişler':channel.label));
  markets.push('<button type="button" data-home-market="'+esc(channel.label)+'" aria-label="'+label+'" title="'+label+'">'+marketplaceLogo(channel.label,'')+'</button>');
 }
 const menus=shortcuts;
 const mailbox=menus.mailboxes&&gmailVisible(state)?'<button type="button" class="workspace-shortcut-link home-mail" data-open-gmail>'+icon('inbox')+esc(t('E-posta'))+'</button>':'';
 const sellerLink=menus.marketplaces?.links.length?'<button type="button" class="home-sellers" data-workspace-shortcut-toggle aria-expanded="false" aria-controls="workspace-shortcuts-marketplaces">'+icon('store')+esc(t('Satıcı panelleri'))+'</button>':'';
 const analysis=competitorChannels(state).length?homeCard('competitorAnalysis','data-competitor-analysis','analytics',esc(t('Rakip Fiyat Analizi'))):'';
 const sectionsToRender=groups.filter(Boolean);
 const invoiceLink=canEstimateProfit(state)&&Number(state.company)===4?homeCard('parasutInvoices','data-parasut-invoices','finance','Paraşüt · Faturalar'):'';
 if((analysis||invoiceLink)&&!sectionsToRender.some(group=>group.id==='finance')){
  const system=sectionsToRender.findIndex(group=>group.id==='system');
  sectionsToRender.splice(system<0?sectionsToRender.length:system,0,{id:'finance',heading:esc(t('Finans ve analiz')),items:[]});
 }
 const directory=sectionsToRender.map(({id,heading,items})=>{
  const calculator=id==='finance'&&items.length&&canEstimateProfit(state)?homeCard('profitEstimate','data-profit-estimate','analytics',esc(t('Tahmini Kâr'))):'';
  const invoices=id==='finance'?invoiceLink:'';
  return '<section class="home-group" data-menu-group="'+id+'" aria-labelledby="workspace-menu-'+id+'"><h2 id="workspace-menu-'+id+'">'+heading+'</h2><div class="home-tiles">'+items.join('')+invoices+calculator+(id==='finance'?analysis:'')+'</div></section>';
 });
 const tools=priority?groups.filter(Boolean).flatMap(group=>group.items).concat(invoiceLink?[invoiceLink]:[]):[];
 const sections=priority?'<div class="home-sections vizyona-home">'+
  (priority.length?'<div class="vizyona-priority">'+priority.join('')+'</div>':'')+
  (tools.length?'<div class="vizyona-tools">'+tools.join('')+'</div>':'')+'</div>':
  '<div class="home-sections">'+directory.join('')+'</div>';
 return sections+(showSummary?homeSalesSection(state,showDaily,Boolean(priority)):'')+
 (markets.length||sellerLink?'<section class="home-group"><div class="home-market-heading"><h2>'+esc(t('Pazaryerlerim'))+'</h2>'+sellerLink+'</div>'+(markets.length?'<div class="home-markets">'+markets.join('')+'</div>':'')+'</section>':'')+(markets.length?
 '<p class="home-market-hint"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="8"/><path d="M10 9v5m0-9v2"/></svg>'+esc(t(channel?.id==='website'&&canReadWebOrders(state)?(channels.length?'Ürünler için pazaryeri logosunu, web siparişleri için Fiesta Ankastre logosunu seçin.':'Web siparişleri için Fiesta Ankastre logosunu seçin.'):'Satışa açık ürünleri görmek için pazaryeri logosunu seçin.'))+'</p>':'')+
 '<div class="workspace-directory home-popovers">'+panels(menus).replace(/(<div id="workspace-shortcuts-mailboxes"[^>]*>)/,value=>value+mailbox)+'</div>';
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
 const wordmark=document.createElement('span');
 wordmark.innerHTML='OMNIGO GLOBAL<small>E-TİCARET DANIŞMANLIĞI</small>';
 const store=document.createElement('div');store.className='home-account';
 store.innerHTML=workspaceCompany(company,{companies:state.companies,canSwitch:admin,selectLabel:t('Mağaza değiştir'),storeIcon:true});
 const name=store.querySelector('.workspace-company-label');if(name)name.textContent=t('Seçili mağaza');
 clock.insertAdjacentHTML('afterbegin',icon('payments'));
 store.append(clock);

 const slot=document.createElement('div');slot.dataset.homeChat='';
 actions.replaceChildren(slot,...controls);
 if(company&&!state.data?.publicDemo)store.append(createAiButton(state,signal));
 if(gmailVisible(state)&&!state.data?.operationShortcuts?.mailboxes?.length){
  const mail=document.createElement('button');
  mail.type='button';mail.dataset.openGmail='';mail.className='home-header-mail';
  mail.setAttribute('aria-label',t('E-posta'));mail.title=t('E-posta');mail.innerHTML=icon('inbox');
  actions.prepend(mail);
 }
 topbar.replaceChildren(brand,store,actions,account);
 const emblem=bindWorkspaceEmblem(brand,topbar,logo);
 brand.append(wordmark);
 emblem?.showHome();
 signal.addEventListener('abort',()=>emblem?.dispose(),{once:true});
 async function activate(button){
  if(!button||button.disabled||button.hasAttribute('aria-busy'))return;
  const token=workspaceToken(state);
  const current=()=>button.isConnected&&!signal.aborted&&!header.parentElement?.querySelector('[data-full-page-back]');
  button.setAttribute('aria-busy','true');
  try{
   if(!await canLeaveDialogDrafts()||!current())return;
   if(button.hasAttribute('data-competitor-analysis')){
    if(sameWorkspace(state,token)&&competitorChannels(state).length)await openCompetitorAnalysis(state);
   }
   else if(button.hasAttribute('data-parasut-invoices')){
    const allowed=()=>current()&&sameWorkspace(state,token)&&canEstimateProfit(state)&&Number(state.company)===4;
    if(!allowed())return;
    const {openParasutInvoices}=await import('./parasut-invoices.js');
    if(allowed())await openParasutInvoices(state,allowed);
   }
   else if(button.hasAttribute('data-profit-estimate')){
    const active=()=>current()&&sameWorkspace(state,token)&&canEstimateProfit(state);
    if(!active())return;
    const endpoint=query=>'/inventory'+query+'&'+new URLSearchParams({company:token.company});
    openProfitEstimate({endpoint,current:active});
   }
   else if(['cards','categories'].includes(button.dataset.inventoryEntry))await navigate('inventory',{position:{section:button.dataset.inventoryEntry}});
   else if(button.hasAttribute('data-open-gmail'))await openGmail(state);
   else if(isWebLabel(button.dataset.homeMarket)){
    if(current()&&sameWorkspace(state,token)&&button.dataset.homeMarket===webChannel(state.data.company)?.label){
     if(canReadWebOrders(state))await openWebOrders(state,{},navigate);
     else toast(t('Siparişleri görüntüleme yetkiniz yok.'));
    }
   }
   else if(button.dataset.homeMarket)await openMarketplaceProducts(button.dataset.homeMarket,state);
  }catch(error){if(current())toast(error.message||t('İşlem tamamlanamadı.'));}
  finally{button.removeAttribute('aria-busy');}
 }
 header.addEventListener('click',event=>{
  void activate(event.target.closest('button[data-home-market],button[data-open-gmail],button[data-inventory-entry],button[data-profit-estimate],button[data-parasut-invoices],button[data-competitor-analysis]'));
 },{signal});
 return categoryId=>openHomeStockAction('category-products',state,
  ()=>header.isConnected&&!signal.aborted&&!header.parentElement?.querySelector('[data-full-page-back]'),
  (section,category)=>navigate('stockCards',{position:{section,stockCategory:category.id,stockCategoryLabel:category.path}}),categoryId);
}
