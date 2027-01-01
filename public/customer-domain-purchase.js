import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {html,t} from './i18n.js';

const post=(action,fields={})=>api('/admin/users?webPurchase=1','POST',{action,...fields},{confirmed:true});

export function purchaseFields(){
 return html`<label>Alan adı işlemi<select name="domainMode">
  <option value="connect">Mevcut alan adını bağla</option><option value="purchase">Yeni alan adı satın al</option>
 </select></label>`;
}

export function purchasePanel(){
 return html`<section data-registration hidden class="store-setup-block">
  <strong>Spaceship · Omnigo Global</strong>
  <p class="form-help">1 yıl · Otomatik yenileme kapalı · WHOIS gizliliği açık. Premium adlar kapsam dışı. Tescil iade edilemez ve iptal edilemez.</p>
  <div data-registration-access hidden>
   <p class="form-help">İlk bağlantıda Spaceship hesap genelinde okuma ve yazma izni ister. Omnigo yetkiyi şifreli saklar. Her alım için fiyatı ayrıca onaylarsınız.</p>
   <button class="btn" type="button" data-registration-connect>Spaceship’i bağla</button>
  </div>
  <div data-registration-actions hidden>
   <button type="button" class="btn" data-registration-price>Fiyatı kontrol et</button>
   <button type="button" class="btn" data-registration-disconnect>Satın alma bağlantısını kaldır</button>
  </div>
  <div data-registration-note role="status" aria-live="polite"></div>
  <div data-registration-offer hidden class="store-setup-block">
   <strong data-registration-total></strong>
   <div data-registration-terms class="form-help"></div>
   <button type="button" class="btn primary" data-registration-approve></button>
  </div>
 </section>`;
}

export function bindPurchase(form,current,paint){
 const select=form.elements.domainMode;
 if(!select)return null;
 const panel=form.querySelector('[data-registration]'),host=form.elements.webHost;
 const part=key=>panel.querySelector('[data-registration-'+key+']');
 const note=part('note'),offer=part('offer'),approve=part('approve'),price=part('price');
 let sequence=0,connected=false,loading=false,busy=false,offerData=null,intent=false,company=null,done=false;
 let expiry=null,channel=null,limit=null;
 const chosen=()=>select.value==='purchase'&&!done;
 const valid=id=>id===sequence&&current()&&chosen();
 const domain=()=>host.value.trim().toLowerCase().replace(/^www\./,'');
 const cleanup=()=>{clearTimeout(limit);channel?.close();channel=null;};
 const clear=()=>{
  sequence++;clearTimeout(expiry);offerData=null;offer.hidden=true;
  part('terms').textContent='';part('total').textContent='';note.textContent='';
 };
 const update=()=>{
  panel.hidden=!chosen();
  form.querySelector('[data-existing-domain]').hidden=chosen();
  host.required=chosen();
  part('access').hidden=connected||loading;
  part('actions').hidden=!connected;
  price.disabled=loading||busy||!domain();
  approve.disabled=!offerData||busy||loading;
  part('connect').disabled=part('disconnect').disabled=loading||busy;
  select.disabled=busy||!!company||done;
  host.readOnly=busy||!!company;
  paint();
 };
 const fail=error=>{note.innerHTML=contentError(error.message);};
 const lookup=async()=>{
  if(!chosen()||!connected||loading||busy||!domain())return;
  clear();
  const id=sequence;
  loading=true;update();note.innerHTML=loadingState('Bir yıllık tescil fiyatı alınıyor…',{compact:true});
  try{
   const data=await post('quote',{hostname:host.value,company});
   if(!valid(id))return;
   if(data.domain!==domain()||!Number.isSafeInteger(data.cents)||data.cents<=0||!data.quote||!data.description||!data.method)
    throw new Error(t('Fiyat doğrulanamadı.'));
   const amount=(data.cents/100).toLocaleString('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2})+' USD';
   part('total').textContent=data.domain+' · '+amount+' · '+data.method;
   part('terms').textContent=data.description;
   approve.textContent=(company?t('Alan adını satın al'):t('Mağazayı oluştur ve alan adını satın al'))+' · '+amount;
   note.textContent=t('Aşağıdaki tutarı ve Spaceship koşullarını kontrol edin. Onayınızla ödeme alınır.');
   offerData=data;offer.hidden=false;
   expiry=setTimeout(()=>{
    if(!valid(id)||busy)return;
    clear();note.textContent=t('Teklif süresi doldu. Fiyatı yeniden kontrol edin.');update();
   },110000);
  }catch(error){if(valid(id))fail(error);}
  finally{if(valid(id)){loading=false;update();}}
 };
 const access=async(action,fields={})=>{
  clear();const id=sequence;loading=true;update();
  note.innerHTML=loadingState('Spaceship bağlantısı kontrol ediliyor…',{compact:true});
  try{
   const result=await post(action,fields);
   if(!valid(id))return;
   connected=result.connected===true;
   note.textContent=connected?t('Tescil bağlantısı hazır.'):t('Yeni alan adı almak için Spaceship’i bağlayın.');
  }catch(error){if(valid(id)){connected=false;fail(error);}}
  finally{if(valid(id)){loading=false;update();}}
  if(valid(id)&&connected&&domain())await lookup();
 };
 part('connect').onclick=async()=>{
  if(loading||busy||!chosen())return;
  const popup=window.open('about:blank','_blank');
  if(!popup){fail(new Error(t('Bağlantı için açılır pencereye izin verin.')));return;}
  popup.opener=null;cleanup();clear();const id=sequence;
  loading=true;update();note.textContent=t('Açılan Spaceship penceresinden erişimi onaylayın.');
  try{
   const {url,state}=await post('connect');
   if(!valid(id)){popup.close();return;}
   const destination=new URL(url);
   if(destination.origin!=='https://www.spaceship.com'||destination.pathname!=='/connect/authorize'||
      !/^[a-f0-9]{64}$/.test(state)||state!==destination.searchParams.get('state'))throw new Error(t('Bağlantı adresi doğrulanamadı.'));
   channel=new BroadcastChannel('og-registration-'+state);
   channel.onmessage=event=>{
    if(!valid(id)||event.data?.state!==state)return;
    cleanup();
    if(event.data.code)void access('callback',{code:event.data.code,state});
    else{loading=false;note.textContent=t('Bağlantı onaylanmadı.');update();}
   };
   limit=setTimeout(()=>{cleanup();if(valid(id)){loading=false;note.textContent=t('Bağlantı süresi doldu.');update();}},600000);
   popup.location.replace(destination.href);
  }catch(error){popup.close();if(valid(id)){loading=false;fail(error);update();}}
 };
 part('disconnect').onclick=()=>{if(!busy&&!loading&&window.confirm(t('Omnigo’daki satın alma yetkisini kaldırmak istiyor musunuz? Bekleyen tescillerin takibi durabilir. DNS bağlantısı korunur.')))void access('disconnect');};
 select.onchange=()=>{
  cleanup();clear();loading=false;connected=false;update();
  if(chosen())void access('status');
 };
 host.addEventListener('input',()=>{
  if(!chosen()||!connected||busy)return;
  clear();loading=false;update();
 });
 host.addEventListener('blur',()=>{if(!offerData)void lookup();});
 price.onclick=lookup;
 approve.onclick=()=>{
  if(!offerData||busy||loading||!current())return;
  intent=true;
  try{form.requestSubmit();}finally{intent=false;}
 };
 form.closest('dialog')?.addEventListener('close',()=>{cleanup();clear();},{once:true});
 return {
  chosen,
  focus:()=>panel.scrollIntoView({block:'center'}),
  confirmed:()=>intent&&chosen()&&!!offerData&&offerData.domain===domain(),
  async buy(store){
   const {domain:hostname,cents,quote}=offerData;
   busy=true;clear();update();
   note.innerHTML=loadingState('Tescil isteği gönderiliyor…',{compact:true});
   try{
    const result=await post('purchase',{hostname,cents,quote,confirm:true,company,store});
    if(!Number.isSafeInteger(result.id)||result.id<1||company&&company!==result.id)throw new Error(t('Mağaza bilgisi doğrulanamadı.'));
    if(current()){
     company=result.id;done=result.state!=='changed';
     note.textContent=result.message;
     if(!done)price.textContent=t('Güncel fiyatı al');
    }
    return result;
   }catch(error){
    if(current())note.textContent=t('İşlem tamamlanmadı. Yeniden onay vermeden önce mağaza listesini ve Spaceship siparişlerini kontrol edin.');
    throw error;
   }finally{busy=false;if(current())update();}
  }
 };
}
