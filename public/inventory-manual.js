import {api} from './api.js';
import {esc,openDialog} from './ui.js';
import {showFeedback} from './save-feedback.js';
import {t} from './i18n.js';
import {openManagementScreen} from './management-screen.js';
import {manualProductView,quickStockCardView,manualProductDetails,manualDescriptionLabels} from './inventory-manual-view.js';
import {bindStockCategorySearch} from './stock-category-search.js';
import {detailedProductView} from './detailed-product-view.js';
import {bindDetailedProduct,detailedDetails} from './detailed-product.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';
import {bindMatchSuggestions} from './inventory-match-suggestions.js';

const providerFields=(providers,links=[])=>providers.map((provider,index)=>{
 const link=links.find(x=>x.provider===provider),active=link?.state==='active';
 return `<div class="inventory-provider"><label class="inventory-check"><input type="checkbox" name="market${index}" value="${esc(provider)}" ${active?'checked disabled':''}><span>${esc(provider)}</span></label>${active?'<small class="inventory-live">Canlı aktarım açık</small>':`<label class="inventory-code">Pazaryerindeki stok kodu <small>(farklıysa)</small><input name="code${index}" maxlength="180" value="${esc(link?.code||'')}" placeholder="Üründeki stok kodu kullanılacak"></label>`}${link?.reason?`<small class="inventory-history-note">${esc(link.reason)}</small>`:''}</div>`;
}).join('');
const selection=(form,providers)=>providers.flatMap((provider,index)=>form.elements['market'+index]?.checked&&!form.elements['market'+index].disabled?[{provider,code:form.elements['code'+index]?.value||''}]:[]);
const note='<p class="muted">Yalnız seçtiğiniz pazaryerleri, aynı stok kodu ile doğrulanır. Canlı stok başarılı eşleşmeden sonra pazaryerinden okunur. Siparişler mağaza stoğundan düşülmez. Pazaryerlerine stok yazılmaz.</p>';

export function openManualProduct({endpoint,current,refresh,onOpen,providers=[],online=true,horoz=false,newProductWorkflow=false,marketplaceStockOnly=false,quickCard=false}){
 const detailLabels={...manualProductDetails,...detailedDetails};
 const view=quickCard?quickStockCardView():newProductWorkflow?detailedProductView(detailLabels,manualDescriptionLabels):
  manualProductView({horoz,online,marketplaceStockOnly,marketplaces:providerFields(providers)});
 const dialog=quickCard?openDialog('Stok Kartı Ekle',view,{className:'inventory-dialog quick-stock-card-dialog'}):
  openManagementScreen({},newProductWorkflow?'Yeni Ürün Aç':'Stok Kartı Ekle',view,{className:'inventory-dialog manual-product-dialog'});
 const form=dialog.querySelector('form'),error=form.querySelector('[role=alert]');
 const tabs=[...form.querySelectorAll('[data-manual-tab]')],panels=[...form.querySelectorAll('[data-manual-panel]')];
 const scroller=form.querySelector('.manual-product-panels');
 const categorySearch=bindStockCategorySearch(form.querySelector('[data-stock-category-search]'));
 const controller=new AbortController(),alive=()=>current()&&dialog.open&&form.isConnected;
 const detailed=newProductWorkflow?bindDetailedProduct(form,{endpoint,alive,signal:controller.signal}):null;
 let requestId=crypto.randomUUID(),signature='',busy=false,uncertain=false,savedProduct=null;
 function select(tab){
  for(const button of tabs){const active=button.dataset.manualTab===tab;button.setAttribute('aria-selected',String(active));button.tabIndex=active?0:-1;}
  for(const panel of panels)panel.hidden=panel.dataset.manualPanel!==tab;
  if(scroller)scroller.scrollTop=0;
 }
 for(const [index,button] of tabs.entries()){
  button.onclick=()=>select(button.dataset.manualTab);
  button.onkeydown=event=>{
   if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
   event.preventDefault();
   const next=event.key==='Home'?0:event.key==='End'?tabs.length-1:(index+(event.key==='ArrowRight'?1:-1)+tabs.length)%tabs.length;
   select(tabs[next].dataset.manualTab);tabs[next].focus();
  };
 }
 const group=form.querySelector('[data-market-selection]');
 if(group)form.elements.tracking.onchange=()=>{const live=form.elements.tracking.value==='live';group.hidden=!live;group.disabled=!live;};
 dialog.addEventListener('omnigo-dialog-dismiss',event=>{if(busy)event.preventDefault();});
 dialog.addEventListener('close',()=>controller.abort(),{once:true});
 void api(endpoint('/categories'),'GET',undefined,{signal:controller.signal}).then(({items,channels=[]})=>{
  if(!alive())return;
  categorySearch.load(items);
  detailed?.channels(channels);
  // Channel controls are inserted among existing fields. Preserve edits made while the request was pending.
  acceptDialogFieldDefaults(form,['categoryId'],{reorder:Boolean(detailed)});
 }).catch(()=>{if(alive())categorySearch.fail();});
 form.onsubmit=async event=>{
  event.preventDefault();if(busy||!alive()||detailed?.blocked())return false;error.textContent='';
  const invalid=!savedProduct&&[...form.elements].find(field=>field.willValidate&&!field.validity.valid&&field.name!=='sourceUrl'&&!field.matches('[data-image-link],[data-description-url]'));
  if(invalid){
   const panel=invalid.closest('[data-manual-panel]');if(panel)select(panel.dataset.manualPanel);
   detailed?.focusDescription(invalid);invalid.reportValidity();
   if(detailed?.invalid(invalid))error.textContent='En az bir ürün görseli ekleyin.';
   return false;
  }
  const categoryError=!savedProduct&&categorySearch.validate();
  if(categoryError){select('general');error.textContent=categoryError;categorySearch.focus();return false;}
  const connect=form.elements.tracking?.value==='live',selected=connect?selection(form,providers):[];
  if(connect&&!selected.length){select('stock');error.textContent='En az bir pazaryeri seçin.';return false;}
  const values=names=>Object.fromEntries(names.map(name=>[name,form.elements[name]?.value??'']));
  let publication;
  try{publication=detailed?.publication();}catch(failure){select('general');error.textContent=failure.message;return false;}
  const payload={...values(['title','sku','barcode','brand','model','categoryId']),quantity:marketplaceStockOnly?null:Number(form.elements.quantity?.value??publication?.quantity??0),
   connect,providers:selected,details:values(Object.keys(quickCard?{}:detailed?detailLabels:manualProductDetails)),descriptions:manualDescriptionLabels.map((_,i)=>form.elements['description'+i]?.value??''),...(publication?{publication}:{})};
  const next=JSON.stringify(payload);
  if((uncertain||savedProduct)&&next!==signature){error.textContent='Önce önceki kayıt isteğini aynı bilgilerle yeniden kontrol edin.';return false;}
  if(next!==signature){signature=next;requestId=crypto.randomUUID();}
  busy=true;const disabled=[...form.querySelectorAll('input,select,textarea,button')].filter(field=>!field.disabled&&(!field.matches('[data-manual-tab]')||!detailed));
  disabled.forEach(field=>{field.disabled=true;});
  try{
   const result=savedProduct??await api(endpoint('/products'),'POST',{...payload,requestId},{signal:controller.signal});
   savedProduct=result;
   if(detailed)await detailed.saveContent(result.key,result.purchasePriceCents,requestId);
   if(!alive())return false;
   // The pending-changes dialog owns navigation after a successful save.
   if(event.detail?.saveBeforeLeave){
    void refresh();
    showFeedback(t(quickCard?'Stok kartı oluşturuldu.':'Ürün kaydedildi.'));
    return true;
   }
   const openCard=quickCard||detailed||event.submitter?.hasAttribute('data-save-and-open');
   if(openCard)dialog.addEventListener('close',()=>{if(current())onOpen?.({...payload,key:result.key},{newProduct:newProductWorkflow&&!connect});},{once:true});
   dialog.close();void refresh();
   if(quickCard)showFeedback(t('Stok kartı oluşturuldu.'));
   else if(!openCard)showFeedback(t('Ürün kaydedildi. Bu kaydı bulmak için Tüm ürünler görünümünü kullanabilirsiniz.'));
  }catch(failure){
   uncertain=!failure.cancelled&&(!failure.status||failure.status>=500);
   if(alive())error.textContent=savedProduct?'Stok kartı oluşturuldu. İçerik kaydı tamamlanamadı. '+failure.message+' Aynı ekrandan yeniden deneyebilirsiniz.':uncertain?'Kayıt sonucu alınamadı. Bilgileri değiştirmeden yeniden kaydedin.':failure.message;
  }finally{busy=false;disabled.forEach(field=>{field.disabled=false;});}
  return false;
 };
}

export function openProductMatching(item,{endpoint,current,refresh,providers=[],canSuggest=()=>false}){
 const dialog=openDialog('Pazaryerleri ile eşleştir',`<form class="form-grid" data-product-matching><p><strong>${esc(item.title)}</strong></p><p class="muted">Stok kodu: ${esc(item.sku)}${item.barcode?' · Barkod: '+esc(item.barcode):''}</p><fieldset><legend>Pazaryerlerini seçin</legend>${providerFields(providers,item.links)}</fieldset>${note}<p class="muted">Eşleşmeyen pazaryerinin nedeni ürünün yanında gösterilir. Diğer aktif bağlantılar devam eder; yeniden denemek başlangıç zamanlarını değiştirmez.</p><p class="form-error" role="alert"></p><button type="submit">Canlı aktarımı başlat</button></form>`,{className:'inventory-dialog'});
 const form=dialog.querySelector('form');let busy=false;
 bindMatchSuggestions(dialog,item,{providers,canSuggest,endpoint});
 form.onsubmit=async event=>{event.preventDefault();if(busy||!current())return false;const error=form.querySelector('[role=alert]');error.textContent='';const selected=selection(form,providers);if(!selected.length){error.textContent='Eşleştirilecek en az bir pazaryeri seçin.';return false;}busy=true;form.querySelector('button').disabled=true;
  try{
   const result=await api(endpoint('/matching'),'POST',{productKey:item.key,providers:selected});
   if(!current()||!dialog.open)return;
   if(result.queued!==true)throw new Error(t('Pazaryeri eşleştirmesi sıraya alınamadı.'));
   form.reset();dialog.close();
   showFeedback(t('Pazaryeri eşleştirmesi sıraya alındı.'),{kind:'pending'});
   await refresh();
  }
  catch(e){error.textContent=e.message;return false;}finally{busy=false;form.querySelector('button').disabled=false;}
 };
}
