import {showDesktopDialog} from './desktop-dialog.js';
import {imageLines,updateImages,mergeGallerySelection} from './listing-image-selection.js';
import {api,upload} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {esc} from './ui.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {confirmAction} from './action-confirmation.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {directDraftImageLimit,listingOptionField,bindListingOption} from './direct-listing-publication.js';
import {originCountries,verifiedOrigin} from './listing-card-defaults.js';

export function originField(value,required=false,hint=''){
 const caption='Menşe ülke kodu'+(required?' *':'');
 const html=listingOptionField({name:'origin',caption,required:required?' required':'',value:verifiedOrigin([value])});
 return hint?html.replace('</label>','<small class="form-help">'+esc(hint)+'</small></label>'):html;
}

export function bindOriginField(form,current,signal){
 const field=form?.elements.namedItem('origin');
 if(!field)return;
 const items=originCountries().map(({code,label})=>({id:code,label:label+' ('+code+')'}));
 const picker=bindListingOption(field,{items,current,signal});
 return value=>{
  const code=verifiedOrigin([value]);
  if(!code||field.value===code)return;
  if(![...field.options].some(option=>option.value===code))field.add(new Option(code,code));
  field.value=code;
  picker.refresh(items.map(({id,label})=>({id,path:label})));
 };
}
import {listingMissingText,listingReviewMessage,listingReviewState} from './listing-draft-details.js';

export const publicationChannelIds=new Set(['hepsiburada','n11','idefix','pttavm','pazarama','koctas','trendyol']);

export function publicationImageLimit(channel){
 if(channel.id==='ciceksepeti')return 5;
 if(channel.id==='amazontr')return 9;
 return channel.direct?directDraftImageLimit:channel.id==='n11'?10:8;
}

export function publicationGalleryImages(product){
 const ids=product?.images?.length?product.images:product?.image?[product.image]:[];
 return ids.map(id=>'gallery:'+id);
}

const labels={
 existing:'Mevcut ilan',ready:'Gönderime hazır',blocked:'İnceleme gerekli',queued:'Sırada',sending:'Gönderiliyor',waiting:'Pazaryeri onayı bekleniyor',
 approved:'Pazaryerinde doğrulandı',rejected:'Reddedildi',uncertain:'Sonuç doğrulanamadı',
 action_required:'Katalog eşleşmesi için onay gerekiyor',catalog_required:'Pazaryeri katalog kaydı gerekiyor',
 stock_required:'Stok ve fiyat sırada',stock_sending:'Stok ve fiyat gönderiliyor',stock_waiting:'Stok ve fiyat doğrulanıyor',
 match_queued:'Eşleşme onayı sırada',match_sending:'Eşleşme onaylanıyor',match_waiting:'Eşleşme sonucu bekleniyor'
};
const pending=new Set(['queued','sending','waiting','stock_required','stock_sending','stock_waiting','match_queued','match_sending','match_waiting']);
const blocked=new Set(['blocked','rejected','uncertain','action_required','catalog_required']);
const price=new Intl.NumberFormat('tr-TR',{style:'currency',currency:'TRY'});

function channelLogo(channel){
 return '<span class="publication-marketplace">'+(marketplaceLogo(channel.label)||'')+esc(channel.label)+'</span>';
}

const historyLabels=Object.entries({...labels,approved:'Onaylanan',waiting:'Bekleyen',rejected:'Reddedilen'});
function publicationHistory(states){
 return historyLabels.filter(([key])=>Number.isSafeInteger(states?.[key])&&states[key]>0)
  .map(([key,name])=>esc(name)+' '+states[key].toLocaleString('tr-TR')).join(' · ')||'—';
}

function publicationOperations(evidence){
 if(!evidence||!Object.keys(evidence).length)return '';
 const operations={listing:'Yeni ürün',offer:'Katalogdan satış',stock:'Stok',price:'Fiyat',open:'Açma',close:'Kapatma'};
 const states={verified:'Doğrulandı',pending:'Bekliyor',rejected:'Reddedildi',uncertain:'Sonuç belirsiz',
  failed:'Doğrulanamadı',unverified:'Kayıt yok',unsupported:'Desteklenmiyor',unchanged:'Değer zaten aynı'};
 return '<div class="publication-proof">'+Object.entries(operations).filter(([key])=>Object.hasOwn(evidence,key))
  .map(([key,label])=>{
   const value=evidence[key],attention=['failed','uncertain','rejected'].includes(value);
   const text=Object.hasOwn(states,value)?states[value]:'Bilinmiyor';
   return '<div'+(attention?' class="publication-missing"':'')+'><span>'+esc(label)+'</span> <span>'+esc(text)+'</span></div>';
  }).join('')+'</div>';
}

function publicationSettingsTable(rows){
 const permission=value=>value===true?'Açık':value===false?'Kapalı':value===null?'İlk deneme':'—';
 const toggle=value=>value===true?'Destekleniyor':value===false?'Desteklenmiyor':'—';
 return `<p class="form-help">İzinler mağaza ayarlarını gösterir. Stok izni fiyat gönderimini doğrulamaz. Aç/kapat desteği, Omnigo’nun stok ve fiyatı koruyarak satış durumunu değiştirebildiği kanalları gösterir. Geçmiş, bu bağlantıdaki ürün ve katalog başvurularını ve son stok, fiyat, açma ve kapatma işlemlerini gösterir. “Değer zaten aynı” durumunda gönderim doğrulanmamıştır.</p>
  <div class="corporate-table-viewport product-workspace-table publication-preview-table" role="region" tabindex="0" aria-label="Pazaryeri gönderim ayarları">
   <table class="corporate-table" aria-label="Pazaryeri izinleri ve ilan kontrolleri"><thead><tr>
    <th scope="col">Pazaryeri</th><th scope="col">Mağaza ayarları</th><th scope="col">Yeni ilan ve görsel</th>
    <th scope="col">Fiyat güncelleme koşulu</th><th scope="col">Bu ürün</th><th scope="col">Kanal geçmişi · Tüm ürünler</th>
   </tr></thead><tbody>${rows.map(row=>`<tr>
    <th scope="row">${channelLogo(row)}</th>
    <td><div>İlan izni · ${permission(row.listing)}</div><div>Stok izni · ${permission(row.stock)}</div></td>
    <td class="publication-state">${esc(row.mode||'—')}${row.issue?`<small class="publication-missing">${esc(row.issue)}</small>`:''}
     <div><small>Görsel · ${esc(row.media||'—')}</small></div></td>
    <td class="publication-state">${esc(row.priceRule||'—')}</td>
    <td>${esc(row.identity||'—')}<div><small>Aç/kapat · ${toggle(row.toggle)}</small></div></td><td><div>${publicationHistory(row.states)}</div>${publicationOperations(row.evidence)}</td>
   </tr>`).join('')}</tbody></table>
  </div>`;
}

export async function loadPublicationSettings(panel,{url,channelMap,active,signal,read=api}){
 const current=()=>panel.isConnected&&active()&&!signal.aborted;
 if(!current())return;
 const body=panel.querySelector('[data-settings-body]');
 body.innerHTML=loadingState('Gönderim ayarları yükleniyor…',{compact:true});
 try{
  const {channels}=await read(url+'&action=channel-settings','GET',undefined,{signal});
  if(!current())return;
  const rows=channels.filter(row=>channelMap.has(row.provider));
  panel.hidden=!rows.length;
  body.innerHTML=rows.length?publicationSettingsTable(rows):'';
 }catch(failure){
  if(!current()||failure.name==='AbortError')return;
  panel.hidden=false;
  body.innerHTML=contentError('Gönderim ayarları alınamadı.')+'<button type="button" class="btn" data-retry-settings>Tekrar dene</button>';
  body.querySelector('[data-retry-settings]').onclick=()=>loadPublicationSettings(panel,{url,channelMap,active,signal,read});
 }
}

export function publicationPreparation(channels,item,product,drafts){
 const uniform=values=>values.length>0&&values.every(value=>value===values[0])?values[0]:null;
 const price=uniform(drafts.map(draft=>draft.priceCents));
 const vat=uniform(drafts.map(draft=>draft.vatRate));
 const origin=product.origin||uniform(drafts.map(draft=>draft.submissionFields?.origin).filter(Boolean))||'';
 const hasGallery=publicationGalleryImages(product).length>0;
 return `<form class="form-grid publication-preparation" data-publication-preparation>
  <fieldset><legend>Ortak ilan bilgileri</legend>
   <div class="manual-field-grid publication-preparation-fields">
    <label class="publication-shared-copy">İlan başlığı<input name="title" maxlength="500" value="${esc(item.title)}"></label>
    <label>Marka<input readonly value="${esc(item.brand||'')}"></label>
    <label>Barkod<input readonly value="${esc(item.barcode||'')}"></label>
    <label>Stok adedi<input name="quantity" type="number" min="0" max="100000000" step="1" value="${esc(item.storeQuantity??item.quantity??'')}"></label>
    <label>Satış fiyatı (₺)<input name="price" inputmode="decimal" maxlength="20" value="${esc(displayMoneyAmount(price))}"></label>
    <label>KDV (%)<input name="vatRate" type="number" min="0" max="100" step="1" value="${esc(vat??'')}"></label>
    ${originField(origin)}
    <label class="publication-shared-copy">Açıklama<textarea name="description" maxlength="8000" rows="3">${esc(product.description||'')}</textarea></label>
   </div>
   <label class="publication-gallery-default"><input name="includeImage" type="checkbox" ${hasGallery?'checked':'disabled'}>Galeri görsellerini kullan</label>
  </fieldset>
  <fieldset><legend>Pazaryerlerini seçin</legend>
   <div class="publication-channel-selection">${channels.map(channel=>`<label><input type="checkbox" name="provider" value="${esc(channel.id)}" checked>${channelLogo(channel)}</label>`).join('')}</div>
  </fieldset>
  <div class="product-editor-actions"><button type="submit" class="btn primary">Seçili yeni taslakları hazırla</button></div>
  <p class="form-error" role="alert" data-editor-error></p><p role="status" data-editor-status></p>
 </form>`;
}

export function publicationDraftDefaults(form,product){
 const values=new FormData(form);
 const number=name=>values.get(name)===''?null:Number(values.get(name));
 return {
  title:String(values.get('title')).trim(),description:String(values.get('description')).trim(),
  quantity:number('quantity'),priceCents:parseMoneyAmount(values.get('price'),{optional:true}),vatRate:number('vatRate'),
  origin:String(values.get('origin')).toUpperCase(),images:values.has('includeImage')?publicationGalleryImages(product):[]
 };
}

export function mountPublicationBatch(trigger,{company,item,channels,current,signal,version,saved,selection:selectionDefaults,onPreview,editDraft,draftMissing}){
 if(!trigger)return;
 const url='/inventory/product-publication?'+new URLSearchParams({company,productKey:item.key});
 const channelMap=new Map(channels.map(channel=>[channel.id,channel]));
 trigger.onclick=()=>{
  if(!current())return;
  const dialog=document.createElement('dialog');
  dialog.className='action-confirm-dialog new-product-publication-dialog';
  dialog.setAttribute('aria-label','Pazaryerlerine aktar');
  const chosen=selectionDefaults?.();
  dialog.innerHTML=`<header><h2>Pazaryerlerine aktar</h2><button type="button" class="btn" data-close>Kapat</button></header>
   <div class="dialog-body publication-batch-body">
    <section class="publication-batch-product" aria-label="Ürün bilgileri">
     <h3>${esc(item.title)}</h3>
     <dl><div><dt>Stok kodu</dt><dd>${esc(item.sku||'—')}</dd></div>
      ${item.barcode?`<div><dt>Barkod</dt><dd>${esc(item.barcode)}</dd></div>`:''}</dl>
    </section>
    <fieldset data-selection><legend>Pazaryerleri</legend>
     <div class="publication-batch-channels">${channels.map(channel=>{
      const hasDraft=saved.has(channel.id);
      return `<label class="publication-batch-channel">
       <input type="checkbox" value="${esc(channel.id)}" ${(chosen?chosen.has(channel.id):hasDraft)?'checked':''}>
       <span class="publication-batch-logo" aria-hidden="true">${marketplaceLogo(channel.label)||''}</span>
       <span class="publication-batch-name">${esc(channel.label)}</span>
       <small class="publication-batch-draft">${hasDraft?'Taslak var':'Taslak yok'}</small>
      </label>`;
     }).join('')}</div>
    </fieldset>
    <p role="alert" class="form-error"></p>
    <div data-result aria-live="polite"></div>
    <footer class="product-editor-actions"><button type="button" class="btn" data-preview>Gönderimi önizle</button>
     <button type="button" class="btn primary" data-submit disabled>Onayla ve gönder</button></footer>
    <details hidden class="permission-sections" data-channel-settings>
     <summary>Pazaryeri gönderim ayarları ve kontrolleri</summary>
     <div data-settings-body></div>
    </details>
   </div>`;
  const selection=dialog.querySelector('[data-selection]'),output=dialog.querySelector('[data-result]');
  const error=dialog.querySelector('[role=alert]'),preview=dialog.querySelector('[data-preview]'),submit=dialog.querySelector('[data-submit]');
  const close=dialog.querySelector('[data-close]');
  const controller=new AbortController();
  const active=()=>dialog.open&&current()&&!controller.signal.aborted;
  let verification=null,rows=[],timer,busy=false,editProvider=null;
  const shut=()=>{if(dialog.open)dialog.close();};
  signal.addEventListener('abort',shut,{once:true});
  dialog.addEventListener('close',()=>{
   signal.removeEventListener('abort',shut);
   controller.abort();clearTimeout(timer);dialog.remove();
   if(!current()||signal.aborted)return;
   if(editProvider)editDraft(editProvider);
   else trigger.focus({preventScroll:true});
  },{once:true});
  const selectedChannels=()=>[...selection.querySelectorAll('input:checked')].map(input=>input.value);
  let initialSelection=JSON.stringify(selectedChannels()),checking=false;
  async function canLeave(){
   if(busy||checking||!active())return false;
   if(JSON.stringify(selectedChannels())===initialSelection)return true;
   checking=true;
   try{
    return await confirmAction('Pazaryeri seçimleriniz kaydedilmeyecek. Çıkmak istiyor musunuz?',{approveLabel:'Kaydetmeden çık'})&&active()&&!busy;
   }finally{checking=false;}
  }
  const dismiss=async()=>{if(await canLeave()&&active()&&!busy)shut();};
  dialog.canLeaveWorkspace=canLeave;
  close.onclick=dismiss;
  dialog.addEventListener('cancel',event=>{if(event.target===dialog){event.preventDefault();void dismiss();}});
  close.autofocus=true;
  function lock(value){
   busy=value;selection.disabled=value;preview.disabled=value;close.disabled=value;
   output.querySelectorAll('[data-edit-draft]').forEach(button=>{button.disabled=value;});
   submit.disabled=value||!verification?.approved.length;
  }
  output.onclick=event=>{
   const button=event.target.closest('[data-edit-draft]');
   if(!button||!active()||busy||!editDraft||!channelMap.has(button.dataset.editDraft))return;
   editProvider=button.dataset.editDraft;
   shut();
  };
  function stateCell(row){
   const initial=row.state==='blocked'&&!saved.has(row.provider)&&channelMap.has(row.provider);
   const missing=listingMissingText(row.missingFields)||(initial?listingMissingText(draftMissing?.(row.provider)):'');
   const failed=blocked.has(row.state)||Boolean(missing);
   const editable=editDraft&&(missing||row.state==='blocked'||row.state==='rejected');
   const state=listingReviewState(row);
   const status=failed?'error':state==='approved'?'success':'pending';
   const message=listingReviewMessage(row);
   const detail=message&&message!==missing?`<div>${esc(message)}</div>`:'';
   const action=editable?`<button type="button" class="btn" data-edit-draft="${esc(row.provider)}" aria-label="${esc(channelMap.get(row.provider).label)} taslağını aç" ${busy?'disabled':''}>Taslağı aç</button>`:'';
   return `<td class="publication-state" data-state="${status}">
    <span>${failed?'<span aria-hidden="true">×</span> ':state==='approved'?'<span aria-hidden="true">✓</span> ':''}${esc(labels[state]??state)}</span>
    ${missing?`<strong class="publication-missing">${esc(missing)}</strong>`:''}${detail}
    ${row.receipt?`<small>İşlem ${esc(row.receipt)}</small>`:''}${action}</td>`;
  }
  function render(){
   output.innerHTML=rows.length?`<div class="product-workspace-table publication-preview-table" tabindex="0" aria-label="İlan gönderim sonuçları"><table class="corporate-table">
    <thead><tr><th>Pazaryeri</th><th>İlan ve kategori</th><th>Stok</th><th>Satış fiyatı</th><th>Taslak görselleri</th><th>Durum</th></tr></thead><tbody>
    ${rows.map(row=>`<tr><th scope="row">${channelLogo(channelMap.get(row.provider))}</th><td>${esc(row.title||'—')}${row.categoryId?`<br><small>${esc(row.categoryId)}</small>`:''}</td>
     <td>${esc(row.quantity??'—')}</td><td>${row.priceCents==null?'—':esc(price.format(row.priceCents/100))}</td><td>${row.usesCatalogImages?'Katalog görselleri':esc(row.imageCount??'—')}</td>
     ${stateCell(row)}</tr>`).join('')}</tbody></table></div>`:'';
  }
  async function refresh(){
   clearTimeout(timer);
   try{
    const updates=await api(url+'&action=batch-status','GET',undefined,{signal:controller.signal});
    if(!active())return;
    const known=new Map(updates.rows.map(row=>[row.provider,row]));
    rows=rows.map(row=>pending.has(row.state)&&known.has(row.provider)?{...row,...known.get(row.provider)}:row);
    render();
   }catch(failure){if(active())error.textContent=failure.message;}
   finally{if(active()&&rows.some(row=>pending.has(row.state)))timer=setTimeout(refresh,12000);}
  }
  selection.onchange=()=>{
   verification=null;submit.disabled=true;
   if(rows.length)error.textContent='Pazaryeri seçimi değişti. Gönderimi yeniden önizleyin.';
  };
  preview.onclick=async()=>{
   if(!active()||busy)return;
   const selected=selectedChannels().map(provider=>({provider}));
   if(!selected.length){error.textContent='En az bir pazaryeri seçin.';return;}
   clearTimeout(timer);verification=null;error.textContent='';lock(true);
   try{
    const result=await api(url,'POST',{action:'batch-preview',version:version(),channels:selected},{signal:controller.signal});
    if(!active())return;
    rows=result.rows;
    onPreview?.(rows);
    const approved=rows.filter(row=>listingReviewState(row)==='ready').map(row=>({provider:row.provider}));
    verification={version:result.version,approved};
    render();
    if(rows.some(row=>pending.has(row.state)))void refresh();
   }catch(failure){if(active())error.textContent=failure.message;}
   finally{if(active())lock(false);}
  };
  submit.onclick=async()=>{
   if(!active()||busy||!verification?.approved.length)return;
   const reviewed=verification;
   lock(true);error.textContent='';
   try{
    const names=reviewed.approved.map(choice=>channelMap.get(choice.provider).label).join(', ');
    if(!await confirmAction(names+' için önizlemedeki ilanları gönder?',{heading:'Canlı ilan gönderimi',scope:item.sku,approveLabel:'İlanları gönder'}))return;
    if(!active()||reviewed!==verification||reviewed.version!==version())return;
    const {rows:results}=await api(url,'POST',{action:'batch-submit',confirmed:true,version:reviewed.version,channels:reviewed.approved},{signal:controller.signal});
    if(!active())return;
    initialSelection=JSON.stringify(selectedChannels());
    const sent=new Map(results.map(row=>[row.provider,row]));
    rows=rows.map(row=>sent.has(row.provider)?{...row,...sent.get(row.provider)}:row);
    onPreview?.(results);
    verification=null;
    render();
    if(rows.some(row=>pending.has(row.state)))void refresh();
   }catch(failure){if(active())error.textContent=failure.message;}
   finally{if(active())lock(false);}
  };
  document.body.append(dialog);
  showDesktopDialog(dialog);
  void loadPublicationSettings(dialog.querySelector('[data-channel-settings]'),{url,channelMap,active,signal:controller.signal});
 };
}

const galleryTypes=['image/jpeg','image/png','image/webp'];
const validGalleryFile=file=>file.size>0&&file.size<=5242880&&galleryTypes.includes(file.type);

// A folder is a local selection aid, never a product or variant identifier.
export function listingImageFolders(files){
 const folders=new Map(),order=new Intl.Collator('tr',{numeric:true});
 for(const file of files){
  if(!validGalleryFile(file))continue;
  const path=file.webkitRelativePath??'';
  const folder=path.slice(0,Math.max(0,path.lastIndexOf('/')));
  if(!folders.has(folder))folders.set(folder,[]);
  folders.get(folder).push(file);
 }
 return [...folders].sort(([a],[b])=>order.compare(a,b)).map(([name,entries])=>({
  name,images:entries.sort((a,b)=>order.compare(a.name,b.name))
 }));
}

function openImageFolder(files,{item,channel,available,existing,active,signal,uploadFiles,button}){
 const folders=listingImageFolders(files);
 if(!folders.length)throw new Error('Klasörde 5 MB sınırına uygun JPEG, PNG veya WebP bulunamadı.');
 const skipped=files.length-folders.reduce((sum,folder)=>sum+folder.images.length,0);
 const dialog=document.createElement('dialog');
 dialog.className='action-confirm-dialog new-product-publication-dialog';
 dialog.setAttribute('aria-label','Klasörden görsel seç');
 dialog.innerHTML=`<header><h2>${esc(channel.label)} · Klasörden görsel seç</h2><button type="button" class="btn" data-close>Vazgeç</button></header>
  <p>${[item.title,item.sku,item.barcode].filter(Boolean).map(value=>esc(value)).join(' · ')}</p>
  <p>Yalnız bu stok kartına ait görselleri seçin. ${existing?'Seçtikleriniz mevcut sıranın sonuna eklenir.':'İlk seçtiğiniz görsel kapak olur.'} ${skipped?skipped+' dosya türü veya boyutu nedeniyle atlandı.':''}</p>
  <label>Ürün veya varyant klasörü
   <select data-folder>${folders.length>1?'<option value="">Klasör seçin</option>':''}${folders.map(({name,images},index)=>
    '<option value="'+index+'">'+esc(name||'Seçilen klasör')+' ('+images.length+')</option>').join('')}</select>
  </label>
  <div class="new-product-gallery"></div>
  <div class="product-editor-actions">
   <button type="button" class="btn" data-previous>Önceki</button><span data-folder-page></span><button type="button" class="btn" data-next>Sonraki</button>
  </div>
  <p class="form-help" role="status"></p>
  <button type="button" class="btn primary" data-upload disabled>Galeriye yükle ve ilana ekle</button>`;
 const select=dialog.querySelector('[data-folder]'),gallery=dialog.querySelector('.new-product-gallery');
 const submit=dialog.querySelector('[data-upload]'),status=dialog.querySelector('[role=status]');
 const previous=dialog.querySelector('[data-previous]'),next=dialog.querySelector('[data-next]'),page=dialog.querySelector('[data-folder-page]');
 const selected=[],pageSize=12;
 let offset=0,revision=0;
 function update(){
  for(const input of gallery.querySelectorAll('input')){
   const index=selected.indexOf(input.file);
   input.checked=index>=0;
   input.disabled=!input.ready||(!input.checked&&selected.length>=available);
   input.nextElementSibling.textContent=input.checked?(existing+index===0?'Kapak':(existing+index+1)+'. görsel'):input.ready?'Seç':'';
  }
  submit.disabled=selected.length===0;
  status.textContent=selected.length+' / '+available+' görsel seçildi. Yükledikten sonra görsel sırasını değiştirebilirsiniz.';
 }
 async function render(){
  const batch=++revision;
  const images=folders[select.value]?.images??[];
  previous.hidden=next.hidden=page.hidden=images.length<=pageSize;
  previous.disabled=offset===0;next.disabled=offset+pageSize>=images.length;
  page.textContent=(1+offset/pageSize)+' / '+Math.ceil(images.length/pageSize);
  const slice=images.slice(offset,offset+pageSize);
  gallery.innerHTML=slice.map(file=>`<label><canvas width="108" height="108" aria-hidden="true"></canvas>
   <span><input type="checkbox" disabled><span></span></span><span>${esc(file.name)}</span></label>`).join('');
  const rows=[...gallery.querySelectorAll('label')];
  update();
  // Decode one preview at a time. No blob URL or external request is needed.
  for(const [i,row] of rows.entries()){
   if(!dialog.open||!active()||revision!==batch)return;
   const input=row.querySelector('input'),file=slice[i],canvas=row.querySelector('canvas');
   let image;
   try{
    image=await createImageBitmap(file);
    if(!dialog.open||!active()||revision!==batch)return;
    if(image.width>4096||image.height>4096||image.width*image.height>16000000){
     canvas.hidden=true;
     input.replaceWith('En fazla 4096 × 4096 piksel ve 16 megapiksel seçin.');continue;
    }
    const scale=Math.min(canvas.width/image.width,canvas.height/image.height);
    const width=image.width*scale,height=image.height*scale;
    canvas.getContext('2d').drawImage(image,(canvas.width-width)/2,(canvas.height-height)/2,width,height);
    input.file=file;input.ready=true;
    input.onchange=()=>{
     if(!dialog.open||!active()||revision!==batch)return;
     const index=selected.indexOf(file);
     if(input.checked&&index<0&&selected.length<available)selected.push(file);
     if(!input.checked&&index>=0)selected.splice(index,1);
     update();
    };
    update();
   }catch{
    canvas.hidden=true;
    input.replaceWith('Görsel okunamadı.');
   }finally{image?.close();}
  }
 }
 select.onchange=()=>{selected.length=0;offset=0;void render();};
 previous.onclick=()=>{offset-=pageSize;void render();};
 next.onclick=()=>{offset+=pageSize;void render();};
 const close=()=>{if(dialog.open)dialog.close();};
 dialog.querySelector('[data-close]').onclick=close;
 submit.onclick=()=>{
  if(!dialog.open||!active()||!selected.length||selected.length>available)return;
  close();
  return uploadFiles([...selected]);
 };
 signal.addEventListener('abort',close,{once:true});
 dialog.addEventListener('close',()=>{
  signal.removeEventListener('abort',close);dialog.remove();
  if(active())button.focus({preventScroll:true});
 },{once:true});
 document.body.append(dialog);showDesktopDialog(dialog);void render();
}

function mountGalleryUpload(trigger,{path,imageField,cap,current,signal,version,onVersion,read,send,names,onBusy,folderSelectionEnabled,item,channel}){
 const button=document.createElement('button'),input=document.createElement('input'),status=document.createElement('p');
 button.type='button';button.className='btn';button.textContent='Bilgisayardan yükle';
 input.type='file';input.multiple=true;input.accept=galleryTypes.join(',');input.hidden=true;
 status.className='form-help';status.setAttribute('role','status');status.hidden=true;
 trigger.after(button,input);
 trigger.closest('section').append(status);
 imageField.addEventListener?.('input',()=>{status.hidden=true;},{signal});
 const active=()=>current()&&!signal.aborted;
 button.onclick=()=>{if(active()&&!trigger.disabled&&!button.disabled)input.click();};
 input.onchange=()=>{
  const files=Array.from(input.files??[]);
  input.value='';
  return uploadFiles(files);
 };
 if(folderSelectionEnabled&&'webkitdirectory' in input&&typeof createImageBitmap==='function'){
  const folder=input.cloneNode(),pick=document.createElement('button');
  folder.webkitdirectory=true;
  pick.type='button';pick.className='btn';pick.textContent='Klasörden seç';
  input.after(pick,folder);
  pick.onclick=()=>{if(active()&&!trigger.disabled&&!button.disabled)folder.click();};
  folder.onchange=async()=>{
   const files=Array.from(folder.files??[]);
   folder.value='';
   if(!active()||!files.length||pick.disabled||trigger.disabled||button.disabled||imageField.matches(':disabled'))return;
   const draft=imageField.value,before=version(),existing=imageLines(imageField).length;
   pick.disabled=true;
   try{
    if(existing>=cap)throw new Error('İlanda en fazla '+cap+' görsel seçilebilir. Önce bir görsel kaldırın.');
    const content=await read(path,'GET',undefined,{signal});
    if(!active()||trigger.disabled||imageField.matches(':disabled')||trigger.closest('details')?.open===false)return;
    if(content.version!==before||before!==version()||draft!==imageField.value)
     throw new Error('Ürün içeriği değişti. Kartı yenileyip tekrar deneyin.');
    if(content.images.length>=12)throw new Error('Ürün galerisinde yer kalmadı. Görseller ve Açıklamalar bölümünü kontrol edin.');
    status.hidden=true;
    openImageFolder(files,{item,channel,available:Math.min(12-content.images.length,cap-existing),existing,active,signal,button:pick,
     uploadFiles:selection=>{
      if(!active())return;
      if(before!==version()||draft!==imageField.value){
       status.hidden=false;status.textContent='Ürün veya görseller değişti. Klasörü tekrar seçin.';return;
      }
      return uploadFiles(selection,content);
     }
    });
   }catch(failure){if(active()){status.hidden=false;status.textContent=failure.message;}}
   finally{pick.disabled=false;}
  };
 }
 async function uploadFiles(files,content=null){
  if(!active()||!files.length||trigger.disabled||button.disabled)return;
  const editor=trigger.closest('.product-channel-content');
  if(editor?.inert||imageField.matches(':disabled'))return;
  button.disabled=trigger.disabled=true;
  if(editor)editor.inert=true;
  onBusy?.(true);
  let added=0;
  status.hidden=false;
  try{
   const selected=imageLines(imageField);
   if(selected.length+files.length>cap)throw new Error('Bu ilanda en fazla '+cap+' görsel seçebilirsiniz.');
   for(const file of files){
    if(!validGalleryFile(file))
     throw new Error(file.name+' için en fazla 5 MB boyutunda JPEG, PNG veya WebP seçin.');
   }
   status.textContent='Ürün galerisi kontrol ediliyor…';
   content??=await read(path,'GET',undefined,{signal});
   if(!active())return;
   if(content.images.length+files.length>12)throw new Error('Ürün galerisinde en fazla 12 görsel saklanabilir.');
   for(const file of files){
    if(!Number.isSafeInteger(content.version)||version()!==content.version)
     throw new Error('Ürün içeriği değişti. Kartı yenileyip tekrar deneyin.');
    status.textContent=(added+1)+' / '+files.length+' görsel yükleniyor…';
    const body=new FormData();
    body.set('version',String(content.version));body.set('image',file);body.set('uploadId',crypto.randomUUID());
    const saved=await send(path,body,{signal});
    if(!active())return;
    // A concurrent edit must not be mistaken for our upload or silently overwrite the draft.
    const last=saved.images?.at(-1)?.id;
    if(saved.version!==content.version+1||version()!==content.version||saved.images?.length!==content.images.length+1||
       !/^[a-f0-9]{48}$/.test(last)||content.images.some((image,i)=>image.id!==saved.images[i].id||image.id===last))
     throw new Error('Yükleme sonucu doğrulanamadı. Tekrar yüklemeden önce ürün galerisini kontrol edin.');
    content=saved;
    names.set(last,file.name);
    onVersion(content.version,content.images);
    selected.push('gallery:'+last);
    updateImages(imageField,selected);
    added++;
   }
   status.textContent=added+' görsel galeriye ve ilana eklendi. İlan taslağını kaydedin.';
  }catch(failure){
   if(active())status.textContent=(added?added+' görsel eklendi. İlan taslağını kaydedin. ':'')+failure.message;
  }finally{
   if(editor)editor.inert=false;
   if(active())onBusy?.(false);
   status.hidden=false;
   button.disabled=trigger.disabled=false;
  }
 }
}

export function mountListingGalleryPicker(trigger,{company,item,imageField,channel,current,signal,version,onVersion,read=api,send=upload,names=new Map(),onBusy,folderSelectionEnabled=false}){
 const path='/inventory/product-content?'+new URLSearchParams({company,productKey:item.key});
 const cap=publicationImageLimit(channel);
 if(version&&onVersion)mountGalleryUpload(trigger,{path,imageField,cap,current,signal,version,onVersion,read,send,names,onBusy,folderSelectionEnabled,item,channel});
 trigger.onclick=async()=>{
  if(!current()||signal.aborted||trigger.disabled||imageField.matches(':disabled'))return;
  const draft=imageField.value;
  const section=trigger.closest('form, section');
  const status=section.querySelector('[role=status]');
  trigger.disabled=true;
  try{
   const content=await read(path,'GET',undefined,{signal});
   if(!current())return;
   if(signal.aborted||draft!==imageField.value||trigger.closest('details')?.open===false||imageField.matches(':disabled'))return;
   if(!content.images.length){status.textContent=onVersion?'Galeri boş. Bilgisayardan yükle düğmesini kullanın.':'Önce Görseller ve Açıklamalar bölümüne görsel yükleyin.';return;}
   const existing=new Set(imageField.value.split(/\r?\n/).map(value=>value.trim().replace(/^gallery:/,'')));
   const dialog=document.createElement('dialog');
   dialog.className='action-confirm-dialog new-product-publication-dialog';
   dialog.setAttribute('aria-label','İlan görsellerini seç');
   dialog.innerHTML=`<header><h2>${esc(channel.label)} görselleri</h2><button type="button" class="btn" data-close>Vazgeç</button></header>
    <p>En fazla ${cap} görsel seçin. Mevcut bağlantılar ve sıra korunur. Yeni seçimler sona eklenir.</p>
    <div class="new-product-gallery">${content.images.map((image,index)=>`<label><img src="${esc(image.url)}" alt="Ürün görseli ${index+1}">
     <span><input type="checkbox" name="galleryChoice" value="${esc(image.id)}" ${existing.has(image.id)?'checked':''}> ${esc(names.get(image.id)||((index+1)+'. görsel'))}</span></label>`).join('')}</div>
    <p class="form-error" role="alert"></p><button type="button" class="btn primary" data-use>Seçimi kullan</button>`;
   const close=()=>{if(dialog.open)dialog.close();};
   dialog.querySelector('[data-close]').onclick=close;
   dialog.querySelector('[data-use]').onclick=()=>{
    if(signal.aborted||!current()||imageField.matches(':disabled'))return;
    const selected=[...dialog.querySelectorAll('input:checked')].map(input=>'gallery:'+input.value);
    const allowed=new Set(content.images.map(image=>'gallery:'+image.id));
    if(draft!==imageField.value||selected.some(value=>!allowed.has(value))){
     dialog.querySelector('[role=alert]').textContent='Görseller değişti. Galeriyi tekrar açın.';return;
    }
    const next=mergeGallerySelection(imageLines(imageField),selected);
    if(next.length>cap){dialog.querySelector('[role=alert]').textContent='Bağlantılarla birlikte en fazla '+cap+' görsel seçin.';return;}
    updateImages(imageField,next);
    status.textContent=selected.length+' galeri görseli seçildi. İlan taslağını kaydedin.';
    close();
   };
   signal.addEventListener('abort',close,{once:true});
   dialog.addEventListener('close',()=>{
    signal.removeEventListener('abort',close);dialog.remove();if(current())trigger.focus({preventScroll:true});
   },{once:true});
   document.body.append(dialog);showDesktopDialog(dialog);
  }catch(failure){if(current())status.textContent=failure.message;}
  finally{if(current())trigger.disabled=false;}
 };
}
