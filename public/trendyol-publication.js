import {api} from './api.js';
import {loadingState,contentError} from './content-state.js';
import {confirmAction} from './action-confirmation.js';

const labels={
 queued:'Gönderim sırasına alındı.',
 sending:'Pazaryeri isteği işleniyor.',
 waiting:'İstek alındı. Pazaryeri onayı bekleniyor.',
 approved:'Pazaryerinde ürün onayı doğrulandı.',
 rejected:'İlan gönderilemedi veya pazaryeri başvuruyu reddetti.',
 action_required:'Pazaryeri katalog eşleşmesi için satıcı onayı gerekiyor.',
 match_queued:'Katalog eşleşmesi onay sırasına alındı.',
 match_sending:'Katalog eşleşmesi onaylanıyor.',
 match_waiting:'Pazaryeri katalog onayının sonucu bekleniyor.',
 catalog_required:'Bu barkod Koçtaş kataloğunda yok. Önce bir katalog kaydı gerekiyor.',
 stock_required:'Katalog onaylandı. Stok ve fiyat gönderim sırasına alındı.',
 stock_sending:'Stok ve fiyat gönderiliyor.',
 stock_waiting:'İdefix stok ve fiyat sonucu doğrulanıyor.',
 shipping_required:'İlan onaylandı. Teslimat bilgileri sırada.',
 shipping_sending:'Teslimat bilgileri Hepsiburada’ya gönderiliyor.',
 shipping_waiting:'Teslimat bilgileri Hepsiburada’dan doğrulanıyor.',
 shipping_rejected:'İlan onaylandı. Hepsiburada teslimat bilgilerini reddetti.',
 shipping_unknown:'İlan onaylandı. Teslimat güncellemesi doğrulanamadı.',
 uncertain:'Sonuç doğrulanamadı. Aynı barkod tekrar gönderilmeyecek.'
};
// Leave control characters visible to the n11 validator instead of stripping them.
export const n11BarcodeValue=value=>value.replace(/^ +| +$/g,'');

export function publicationFields(form){
 const input=new FormData(form);
 const fields={};
 for(const key of ['origin','condition','preparingDay','desi','warranty','weight']){
  if(!input.has(key))continue;
  const value=String(input.get(key)).trim();
  if(value==='')continue;
  fields[key]=key==='origin'?value.toUpperCase():key==='condition'?value:Number(value);
 }
 if(input.has('trendyolBarcode'))fields.trendyolBarcode=String(input.get('trendyolBarcode')).trim();
 if(input.has('n11Barcode'))fields.n11Barcode=n11BarcodeValue(String(input.get('n11Barcode')));
 if(input.has('images'))fields.images=String(input.get('images')).split(/\r?\n/).map(value=>value.trim()).filter(Boolean);
 return fields;
}
function bindKoctasOptions(details,url,current,signal){
 const condition=details.querySelector('[name="condition"]');
 if(!condition)return;
 const note=document.createElement('small');
 note.setAttribute('role','status');
 condition.closest('label').after(note);
 let loading=false,loaded=false;
 function select(name,rows,preferred){
  const field=details.querySelector('[name="'+name+'"]');
  if(!field||!rows?.length)return;
  const picker=document.createElement('select');
  for(const attr of field.attributes){
   if(!['value','maxlength','pattern','type','placeholder'].includes(attr.name))picker.setAttribute(attr.name,attr.value);
  }
  const saved=field.value.trim();
  picker.add(new Option('Seçin',''));
  for(const {label,code} of rows)picker.add(new Option(label===code?label:label+' ('+code+')',code));
  const stale=saved&&!rows.some(row=>row.code===saved);
  if(stale){
   picker.add(new Option(saved+' · Yeniden seçin',saved));
   picker.setCustomValidity('Koçtaş listesinden geçerli bir seçenek seçin.');
   picker.addEventListener('change',()=>{if(picker.value!==saved){picker.setCustomValidity('');picker.lastElementChild.remove();}},{once:true,signal});
  }
  picker.value=saved||preferred||'';
  picker.selectedOptions[0]?.setAttribute('selected','');
  field.replaceWith(picker);
  picker.dispatchEvent(new Event('change',{bubbles:true}));
 }
 async function load(){
  if(loaded||loading||!current())return;
  loading=true;
  note.textContent='Koçtaş seçenekleri alınıyor…';
  try{
   const data=await api(url+'&action=seller-options','GET',undefined,{signal});
   if(!current()||signal.aborted)return;
   select('shippingTemplate',data.logistics,data.shippingTemplate);
   select('condition',data.conditions,data.condition);
   const days=details.querySelector('[name="preparingDay"]');
   if(days&&!days.value&&Number.isInteger(data.preparingDay)&&data.preparingDay>=0&&data.preparingDay<=30){
    days.value=String(data.preparingDay);
    days.dispatchEvent(new Event('input',{bubbles:true}));
   }
   loaded=Boolean(data.conditions?.length&&data.logistics?.length);
   if(loaded){note.remove();return;}
   note.textContent='Bazı Koçtaş seçenekleri eksik. ';
  }catch{
   if(!current()||signal.aborted)return;
   note.textContent='Koçtaş seçenekleri alınamadı. ';
  }finally{loading=false;}
  const retry=document.createElement('button');
  retry.className='btn';retry.type='button';retry.textContent='Yeniden dene';
  retry.onclick=load;note.append(retry);
 }
 details.addEventListener('toggle',()=>{if(details.open)void load();},{signal});
 if(details.open)void load();
}
function barcodeDirectory(url,current,signal){
 const panel=document.createElement('details');
 const summary=document.createElement('summary');
 const body=document.createElement('div');
 panel.dataset.barcodeDirectory='';
 panel.style.gridColumn='1 / -1';
 panel.style.minWidth='0';
 body.style.overflowWrap='anywhere';
 summary.textContent='Hepsiburada barkodları';
 panel.append(summary,body);
 let loading=false;
 function line(text,strong=false){
  const element=document.createElement(strong?'strong':'div');
  element.textContent=text;
  body.append(element);
 }
 panel.addEventListener('toggle',async()=>{
  if(!panel.open||loading||!current())return;
  loading=true;
  body.innerHTML=loadingState('Barkodlar karşılaştırılıyor…',{compact:true});
  try{
   const data=await api(url+'&action=catalog-matches','GET',undefined,{signal});
   if(!current()||signal.aborted||!panel.isConnected)return;
   body.replaceChildren();
   const when=seconds=>seconds?new Date(seconds*1000).toLocaleString('tr-TR'):'Tarih bilinmiyor';
   line(data.startedAt?'Kayıtlı katalog taraması · '+when(data.startedAt):'Satıcı ürün aktarımı');
   if(!data.sources.length){line('Karşılaştırılabilecek doğrulanmış barkod yok.');return;}
   line('Karşılaştırılan barkodlar · '+data.sources.join(' · '));
   if(!data.items.length){line('Taranan kayıtlarda birebir eşleşme bulunamadı.');return;}
   line(data.items.length>1?'Birden fazla ürün kodu eşleşti. Ürün seçeneklerini kontrol edin.':'Barkod eşleşmesi satış onayı anlamına gelmez.');
   for(const item of data.items){
    line(item.code+' · '+item.title,true);
    line('Eşleşen · '+item.matched.join(' · '));
    if(item.sellerMatches?.length)line('Satıcı aktarımı · '+item.sellerMatches.join(' · ')+' · '+when(item.sellerCheckedAt));
    if(item.snapshotMatches?.length)line('Kayıtlı katalog · '+item.snapshotMatches.join(' · ')+' · '+when(item.snapshotAt));
    if(item.stale||item.sellerStale&&item.sellerMatches?.length)line('30 dakikadan eski veya tarihi doğrulanamadı. Göndermeden önce kaynağı kontrol edin.');
    const other=item.barcodes.filter(value=>!item.matched.includes(value));
    if(other.length)line('Aynı ürün kodundaki diğer barkodlar · '+other.join(' · '));
   }
  }catch(error){
   if(current()&&!signal.aborted)body.innerHTML=contentError(error.message);
  }finally{loading=false;}
 },{signal});
 return panel;
}

export function mountMarketplacePublication(details,{company,item,channel,current,signal,version,detailed=false,onRefresh=()=>{}}){
 const url='/inventory/product-publication?'+new URLSearchParams({company,productKey:item.key,provider:channel.id});
 const status=details.querySelector('[data-publication-status]');
 const form=details.querySelector('[data-publication-form]'),button=form.querySelector('[type=submit]');
 if(channel.id==='koctas')bindKoctasOptions(details,url,current,signal);
 const matchButton=document.createElement('button');
 matchButton.type='button';
 matchButton.className='btn';
 matchButton.textContent='Katalog eşleşmesini incele';
 matchButton.hidden=true;
 const reviewable=['idefix','hepsiburada','koctas'].includes(channel.id);
 if(reviewable)status.after(matchButton);
 let directory,rejectedReceipt;
 const originalLabel=button.textContent;
 if(channel.id==='hepsiburada'){
  for(const [name,caption] of [['weight','Paket desisi'],['warranty','Garanti süresi (ay)']]){
   const control=form.querySelector('[name="'+name+'"]');
   if(!control)continue;
   control.required=false;
   const text=control.closest('label')?.firstChild;
   if(text?.nodeType===3)text.textContent=caption+' · Kategoriye göre';
  }
 }
 let reviewingMatch=false;
 let timer;
 const stop=()=>clearTimeout(timer);
 signal.addEventListener('abort',stop,{once:true});
 function show(job,connected=false){
  button.removeAttribute('title');
  const reason=channel.id==='hepsiburada'&&job.state==='rejected'&&typeof job.message==='string'?job.message:'';
  status.textContent=reason||labels[job.state]||'İlan durumu okunuyor.';
  if(channel.id==='hepsiburada'&&job.state==='waiting'&&job.importAccepted===true)
   status.textContent='Dosya kabul edildi. Hepsiburada katalog incelemesi sürüyor.'+(typeof job.message==='string'?' '+job.message:'');
  if(job.shippingReceipt)status.textContent+=' Kargo işlem no '+job.shippingReceipt;
  else if(job.receipt&&!['catalog-review','catalog-missing'].includes(job.receipt))status.textContent+=' İşlem no: '+job.receipt;
  rejectedReceipt=channel.id==='hepsiburada'&&connected&&job.state==='rejected'&&job.canImport===true?job.receipt:null;
  if(channel.id==='hepsiburada'){
   button.hidden=detailed&&!rejectedReceipt;
   button.textContent=rejectedReceipt?'Yeni ürün olarak gönder':originalLabel;
   if(rejectedReceipt)status.textContent+=' Kaynak barkod korunur. Kategori, özellikler ve görselleri kontrol edin.';
  }
  button.disabled=!(connected&&(rejectedReceipt||(['n11','pttavm'].includes(channel.id)&&job.state==='rejected')||(channel.id==='koctas'&&job.state==='catalog_required')));
  matchButton.hidden=!(reviewable&&job.state==='action_required'&&connected);
  stop();
  if(['queued','sending','waiting','action_required','match_queued','match_sending','match_waiting','stock_required','stock_sending','stock_waiting','shipping_required','shipping_sending','shipping_waiting'].includes(job.state)){
   stop();
   timer=setTimeout(()=>void refresh(),job.state==='action_required'?60000:12000);
  }
 }
 async function refresh(){
  try{
   const data=await api(url,'GET',undefined,{signal});
   if(!current())return;
   if(channel.id==='hepsiburada'&&data.barcodeDirectoryAvailable){
    if(!directory){
     directory=barcodeDirectory(url,current,signal);
     matchButton.after(directory);
    }
   }else if(directory){
    directory.remove();
    directory=undefined;
   }
   onRefresh(data.job);
   if(data.job){show(data.job,data.connected);return;}
   matchButton.hidden=true;
   button.disabled=!data.ready||!data.connected;
   const approvalPending=!data.connected&&data.connectionMessage?.endsWith('ilan gönderim yetkisi henüz doğrulanmadı.');
   button.title=approvalPending?'Bu mağazada ilan gönderimi henüz etkinleştirilmedi.':'';
   status.textContent=!data.ready?'İlan kuyruğu hazır değil.':approvalPending?'':data.connectionMessage||'';
  }catch(error){if(current())status.textContent=error.message;}
 }
 matchButton.onclick=async()=>{
  if(!current()||reviewingMatch)return;
  reviewingMatch=true;
  matchButton.disabled=true;
  try{
   const match=await api(url+'&action=review-match','GET',undefined,{signal});
   if(!current()||signal.aborted||matchButton.hidden)return;
   if(channel.id==='hepsiburada'&&match.merchantProduct&&match.catalogProduct){
    const proceed=await new Promise(resolve=>{
     const element=(tag,text='')=>{
      const node=document.createElement(tag);
      node.textContent=text;
      return node;
     };
     const panel=element('section');
     panel.setAttribute('aria-label','Katalog eşleşmesini karşılaştır');
     panel.style.cssText='grid-column:1/-1;min-width:0;max-width:100%;overflow-wrap:anywhere';
     const scroll=element('div');
     scroll.style.overflowX='auto';
     const table=element('table');
     table.style.cssText='width:100%;min-width:34rem;table-layout:fixed';
     const head=element('thead'),body=element('tbody'),heading=element('tr');
     for(const label of ['Alan','Gönderilen ilan','Hepsiburada kataloğu']){
      const cell=element('th',label);
      cell.scope='col';
      if(label==='Alan')cell.style.width='7rem';
      heading.append(cell);
     }
     head.append(heading);
     const products=[match.merchantProduct,match.catalogProduct];
     for(const [key,label] of [['image','Görsel'],['sku','Kod'],['barcode','Barkod'],['brand','Marka'],['name','Ürün adı']]){
      const row=element('tr'),title=element('th',label);
      title.scope='row';
      row.append(title);
      products.forEach((product,index)=>{
       const value=product[key];
       const cell=element('td',value||'Bilgi yok');
       cell.style.cssText='white-space:normal;overflow-wrap:anywhere';
       if(key==='sku')cell.textContent=(index?'Katalog kodu · ':'Satıcı SKU · ')+value;
       if(key==='image'){
        cell.textContent='Görsel yok';
        if(typeof value==='string'&&value.startsWith('https://')){
         const image=element('img');
         image.alt=index?'Hepsiburada katalog görseli':'Gönderilen ilan görseli';
         image.width=96;
         image.height=96;
         image.style.objectFit='contain';
         image.referrerPolicy='no-referrer';
         image.onerror=()=>{cell.textContent='Görsel yüklenemedi';};
         image.src=value;
         cell.replaceChildren(image);
        }
       }
       row.append(cell);
      });
      body.append(row);
     }
     table.append(head,body);
     scroll.append(table);
     const note=element('p','Barkod eşleşti. Marka, model ve ürün özelliklerini kontrol edin. Bekletirseniz Hepsiburada’ya yanıt gönderilmez.');
     note.className='form-help';
     const actions=element('div'),hold=element('button','Eşleşmiyor, beklet'),next=element('button','Aynı ürün, devam et');
     actions.className='dialog-actions';
     actions.style.flexWrap='wrap';
     hold.type=next.type='button';
     hold.className='btn';
     next.className='btn primary';
     const cancel=()=>finish(false);
     const observer=new MutationObserver(()=>{if(matchButton.hidden)cancel();});
     function finish(accepted){
      observer.disconnect();
      signal.removeEventListener('abort',cancel);
      panel.remove();
      resolve(accepted);
     }
     hold.onclick=cancel;
     next.onclick=()=>finish(true);
     actions.append(hold,next);
     panel.append(scroll,note,actions);
     matchButton.after(panel);
     signal.addEventListener('abort',cancel,{once:true});
     observer.observe(matchButton,{attributes:true,attributeFilter:['hidden']});
     scroll.tabIndex=0;
     scroll.focus({preventScroll:true});
    });
    if(!proceed||!current()||signal.aborted||matchButton.hidden)return;
   }
   const description=[`${channel.label} kataloğu`,match.name,match.brand,match.category||match.catalogCode,`Barkod ${match.barcode}`].filter(Boolean).join(' · ');
   const approved=await confirmAction(
    `${description}. Bu ürün stok kartınızla eşleşiyorsa onaylayın. Onaydan sonra ilan taslaktaki stok ve fiyat ile satışa açılabilir.`,
    {scope:item.title,approveLabel:'Eşleşmeyi onayla'}
   );
   if(!current()||signal.aborted||matchButton.hidden||!approved)return;
   const result=await api(url,'POST',{provider:channel.id,action:'approve-match',fingerprint:match.fingerprint,confirmed:true},{signal});
   if(current())show(result);
  }catch(error){
   if(current())status.textContent=error.message;
  }finally{
   reviewingMatch=false;
   matchButton.disabled=false;
  }
 };
 form.onsubmit=async event=>{
  event.preventDefault();
  if(!current()||button.disabled)return false;
  const fields=publicationFields(form);
  if(rejectedReceipt)fields.rejectedReceipt=rejectedReceipt;
  const savedVersion=version();
  button.disabled=true;
  const confirm=rejectedReceipt?await confirmAction('Hızlı katalog isteği reddedildi. Aynı satıcı kodu ve barkod ile kaydedilen taslak yeni ürün olarak gönderilsin mi?',{scope:item.title}):channel.id==='koctas'||await confirmAction(`Kaydedilmiş ilan taslağını seçili mağazanın ${channel.label} hesabına göndermek istiyor musunuz?`,{scope:item.title});
  if(!current())return false;
  if(!confirm){button.disabled=false;return false;}
  try{
   const result=await api(url,'POST',{provider:channel.id,version:savedVersion,...fields,confirmed:true},{signal});
   if(current())show(result);
   return true;
  }catch(error){
   if(current()){status.textContent=error.message;button.disabled=false;}
   return false;
  }
 };
 if(detailed){
  button.hidden=true;
  form.querySelector('[data-save-publication]').hidden=true;
  details.addEventListener('toggle',()=>{if(details.open)void refresh();else stop();},{signal});
  if(details.open)void refresh();
 }else void refresh();
 return refresh;
}
