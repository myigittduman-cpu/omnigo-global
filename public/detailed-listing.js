import {api} from './api.js';

const finalLabels={approved:'Pazaryerinde doğrulandı',blocked:'Aktarım bekliyor',rejected:'Pazaryeri reddetti',
 uncertain:'Sonuç doğrulanamadı',existing:'Mevcut ilan bağlı',ready:'Gönderime hazır',queued:'Aktarım sırada',
 waiting:'Pazaryeri onayı bekleniyor',sending:'Pazaryerine gönderiliyor',action_required:'Katalog eşleşmesi için onay gerekiyor',
 catalog_required:'Önce pazaryerinde katalog kaydı gerekiyor',stock_required:'Stok ve fiyat sırada',
 shipping_required:'Teslimat bilgileri sırada',shipping_sending:'Teslimat bilgileri gönderiliyor',shipping_waiting:'Teslimat bilgileri doğrulanıyor',
 shipping_rejected:'Teslimat bilgileri reddedildi',shipping_unknown:'Teslimat sonucu doğrulanamadı',
 stock_waiting:'Stok ve fiyat doğrulanıyor',stock_sending:'Stok ve fiyat gönderiliyor',match_queued:'Eşleşme onayı sırada',
 match_sending:'Eşleşme onaylanıyor',match_waiting:'Eşleşme sonucu bekleniyor'};

export function listingResult(row){
 const label=finalLabels[row?.state]??'Sonuç doğrulanamadı';
 return [label,row?.message,row?.receipt&&!row.receipt.startsWith('catalog-')?'İşlem no '+row.receipt:''].filter(Boolean).join(' · ');
}

export function mountN11CatalogMatch(form,{url,signal,alive}){
 const input=form.elements.namedItem('seller.catalogId');
 if(!input)return;
 const tools=document.createElement('div');
 tools.className='product-field-wide listing-category-bar';
 tools.innerHTML='<button type="button" class="btn">Barkodla n11 kataloğunda ara</button>'+
  '<select aria-label="Eşleşen n11 katalog ürünü" hidden></select><p class="form-help" role="status"></p>';
 form.querySelector('[data-seller-fields]').append(tools);
 const button=tools.querySelector('button'),choose=tools.querySelector('select'),status=tools.querySelector('[role=status]');
 let matches=[];
 button.onclick=async()=>{
  button.disabled=true;choose.hidden=true;status.textContent='Barkod n11 kataloğunda aranıyor…';
  try{
   const {items}=await api(url+'&action=catalog-matches','GET',undefined,{signal});
   if(!alive())return;
   matches=items;
   choose.replaceChildren(new Option('Katalog ürününü seçin',''),...items.map(row=>new Option(row.title+' · '+row.id,row.id)));
   choose.hidden=!items.length;
   status.textContent=items.length?'Katalogdaki açıklama ve mevcut ürün bilgileri satışa açılan kayda uygulanır.':'Kart barkoduyla eşleşen n11 katalog ürünü bulunamadı.';
  }catch(failure){if(alive())status.textContent=failure.message;}
  finally{button.disabled=false;}
 };
 choose.onchange=()=>{
  const match=matches.find(row=>row.id===choose.value);
  if(!match)return;
  input.value=match.id;input.dispatchEvent(new Event('input',{bubbles:true}));
  const category=form.elements.categoryId;
  category.value=match.categoryId;
  category.dispatchEvent(new Event('input',{bubbles:true}));category.dispatchEvent(new Event('change',{bubbles:true}));
 };
}

export function mountDeliveryChoices(form,provider,{url,signal,alive}){
 const container=form.closest('details'),parent=form.querySelector('[data-seller-fields]');
 if(!parent||!['pttavm','n11','hepsiburada'].includes(provider))return;
 const names={n11:['shippingTemplate','seller.secondShippingTemplate'],pttavm:['seller.deliveryProfile'],
  hepsiburada:['seller.deliveryProfile','seller.dispatchAddress','seller.returnAddress']}[provider];
 const note=document.createElement('p');
 note.className='form-help product-field-wide';note.setAttribute('role','status');
 const button=document.createElement('button');
 button.type='button';button.className='btn';button.textContent='Teslimat seçeneklerini yenile';
 parent.after(button,note);
 let loaded=false;
 async function load(){
  button.disabled=true;note.textContent='Teslimat seçenekleri okunuyor…';
  try{
   const {items,fields}=await api(url+'&action=delivery-options','GET',undefined,{signal});
   if(!alive())return;
   loaded=true;note.textContent=provider==='hepsiburada'?
    (Object.keys(fields??{}).length?'Hepsiburada hesap ve ilan bilgileri yüklendi.':'Kayıtlı teslimat seçeneği okunamadı.'):
    (items?.length?'':'Pazaryerinde kayıtlı teslimat seçeneği bulunamadı.');
   for(const name of names){
    const input=form.elements.namedItem(name);
    if(!input)continue;
    const previous=input.value;
    const choices=fields?.[name]??items??[];
    if(!choices.length)continue;
    const replacement=document.createElement('select');
    replacement.name=name;replacement.required=input.required;
    if(input.hasAttribute('aria-required'))replacement.setAttribute('aria-required',input.getAttribute('aria-required'));
    replacement.add(new Option('Seçin',''));
    for(const row of choices)replacement.add(new Option(row.label,row.value));
    if(previous&&!choices.some(item=>item.value===previous))replacement.add(new Option(previous+' · önceki kayıt',previous));
    replacement.value=previous;
    input.replaceWith(replacement);
   }
  }catch(failure){if(alive())note.textContent=failure.message;}
  finally{button.disabled=false;}
 }
 button.onclick=load;
 container.addEventListener('toggle',()=>{if(container.open&&!loaded&&!button.disabled)void load();},{signal});
 if(container.open)void load();
}
