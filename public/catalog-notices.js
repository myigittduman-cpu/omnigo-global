import {esc,openDialog,platform} from './ui.js';
import {currentLocale,html,t} from './i18n.js';
import {preserveDialogView} from './dialog-view.js';
const catalogFieldNames={title:'Ürün adı',sku:'Satıcı stok kodu',barcode:'Barkod',quantity:'Stok adedi',offerPriceCents:'Satış fiyatı',saleActive:'Satışa açık',saleState:'Satış durumu',brand:'Marka',model:'Model',imageCandidates:'Görseller',imageBrand:'Görsel markası',invoiceCatalogId:'Fatura katalog kodu',invoiceModel:'Fatura modeli',sourceCatalogId:'Pazaryeri katalog kodu',stockBarcode:'Stok barkodu',stockHasVariants:'Varyantlı stok',stockWriteEligible:'Stok gönderimine uygun',
 'content.description':'Ürün açıklaması','content.attributes':'Ürün özellikleri','content.category':'Kategori','content.categoryId':'Kategori kodu','content.images':'İlan görselleri'};
function catalogValue(field,value){
 if(value===null||value===undefined||value==='')return '—';
 if(field.startsWith('content.'))return t('Kaynakta kayıtlı');
 if(field==='offerPriceCents')return (Number(value)/100).toLocaleString(currentLocale(),{style:'currency',currency:'TRY'});
 if(typeof value==='boolean')return value?'Evet':'Hayır';
 return Array.isArray(value)?value.join(', '):String(value);
}
const statuses={
 review:['İncelemeye alındı','waiting'],resolved:['Eşleşme doğrulandı','ready'],
 changed:['Güncellendi','ready'],added:['Yeni ilan','ready'],
};

function noticeRow(item){
 const [label,state]=statuses[item.status]??['Katalog bildirimi','waiting'];
 const changes=Object.entries(item.changes??{});
 const date=new Date(item.at);
 return html`<li class="catalog-notice-entry">
 <header><h4>${esc(item.title||item.sku||item.listing)}</h4><span class="health-badge ${state}">${esc(t(label))}</span></header>
 <p class="catalog-notice-meta">${item.sku?html`<span>${t('Stok kodu')} <strong>${esc(item.sku)}</strong></span>`:''}
 <span>${t('İlan')} <strong>${esc(item.listing)}</strong></span>
 <time datetime="${esc(item.at)}">${Number.isFinite(date.getTime())?esc(date.toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'})):'—'}</time></p>
 ${item.reason?html`<p class="catalog-notice-reason">${esc(item.reason)}</p>`:''}
 ${changes.length?html`<dl class="catalog-notice-values">${changes.map(([field,{before,after}])=>html`<div><dt>${esc(t(catalogFieldNames[field]||field))}</dt>
 ${field.startsWith('content.')?html`<dd>${esc(t('Güncellendi'))}</dd>`:html`<dd><span aria-label="${esc(t('Eski değer')+' '+catalogValue(field,before))}">${esc(catalogValue(field,before))}</span>
 <span aria-hidden="true">→</span><strong aria-label="${esc(t('Yeni değer')+' '+catalogValue(field,after))}">${esc(catalogValue(field,after))}</strong></dd>`}</div>`).join('')}</dl>`:''}</li>`;
}

export function catalogNoticeButton(feed,channel){
 const review=feed?.open??[],recent=feed?.recent??[];
 if(!review.length&&!recent.length)return '';
 const title=t('Son katalog bildirimleri');
 const onReview=new Set(review.map(item=>item.listing+'|'+item.at));
 const history=recent.filter(item=>item.status!=='review'||!onReview.has(item.listing+'|'+item.at));
 const section=(label,items)=>items.length?html`<section>
 <h3>${esc(t(label))} <small>${items.length}</small></h3>
 <ol>${[...items].sort((a,b)=>Date.parse(b.at)-Date.parse(a.at)).map(noticeRow).join('')}</ol></section>`:'';
 return html`<button class="btn catalog-notice-button" type="button" data-catalog-notice aria-haspopup="dialog">${esc(title)}</button>
 <template data-catalog-notice-title="${esc(title)}"><div class="catalog-notice-screen">
 <div class="catalog-notice-channel">${platform(channel)} <strong>${esc(channel)}</strong></div>
 ${section('İnceleme bekleyen ilanlar',review)}${section('Son değişiklikler',history)}</div></template>`;
}

export function openCatalogNotices(button,parent=null){
 const template=button.nextElementSibling;
 if(!template?.matches('template[data-catalog-notice-title]'))return;
 const restore=parent?.open?preserveDialogView(parent):null;
 const dialog=openDialog(template.dataset.catalogNoticeTitle,template.innerHTML,
  {className:'connection-control-dialog catalog-notice-dialog',dismissWithinDialog:Boolean(restore)});
 const back=dialog.querySelector('.close');
 if(restore){
  const scope=new AbortController();
  dialog.addEventListener('omnigo-dialog-dismiss',event=>{
   event.preventDefault();
   scope.abort();
   restore();
  },{signal:scope.signal});
  dialog.addEventListener('close',()=>scope.abort(),{once:true,signal:scope.signal});
  back.classList.add('btn','management-screen-back');
  back.textContent='← '+t('Geri dön');
  back.setAttribute('aria-label',t('Geri dön'));
  back.parentNode.prepend(back);
 }
 back.focus({preventScroll:true});
}
