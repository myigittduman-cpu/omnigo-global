import {orderCenter} from './parasut-orders.js?v=fiesta10';
import {webChannel} from './marketplace-branding.js';
import {api,setCsrf} from './api.js';
import {loadSetupTheme} from './user-preferences.js';
import {contentError,loadingState} from './content-state.js';
import {parasutCheckKey} from './parasut-oauth-return.js';

// The workspace only mounts the active store's settings. Standalone OAuth
// enrollment still owns its session bootstrap and store selector.
export function mountConnection(scope,store=null){
 const form=scope.querySelector('[data-parasut-connect]');
 const status=scope.querySelector('[data-parasut-status]');
 const company=form.elements.company;
 const mode=form.elements.mode;
 const paytr=scope.querySelector('[data-fiesta-paytr]');
 const paytrStatus=paytr.querySelector('[data-paytr-status]');
 const paytrUrl='/commerce/fiesta/paytr?company=4';
 let version=null;
 async function loadPaytr(){
  const active=company.value==='4'&&company.selectedOptions[0]?.text==='FIESTA ANKASTRE';
  paytr.hidden=!active;
  paytr.closest('details').hidden=!active;
  if(!active){paytr.reset();version=null;return;}
  try{
   const saved=await api(paytrUrl);
   if(!paytr.hidden){version=saved.version;paytrStatus.textContent=saved.message;}
  }catch(error){paytrStatus.textContent=error.message;}
 }
 paytr.addEventListener('submit',async event=>{
  event.preventDefault();
  if(paytr.hidden||version===null)return;
  const button=paytr.querySelector('button');
  button.disabled=true;
  try{
   const saved=await api(paytrUrl,'PUT',{...Object.fromEntries(new FormData(paytr)),version,mode:'test'});
   version=saved.version;paytr.reset();paytrStatus.textContent=saved.message;
  }catch(error){paytrStatus.textContent=error.message;}
  finally{button.disabled=false;}
 });
 company.addEventListener('change',loadPaytr);
 const dedicated=()=>company.value==='4';
 const connect=document.createElement('a');
 connect.href='https://www.fiestaankastre.com/admin/parasut';
 connect.target='_blank';connect.rel='noopener noreferrer';
 connect.className='btn primary';connect.textContent='Fiesta üzerinden Paraşüt’e bağlan';
 const notice=document.createElement('p');
 notice.textContent='Yetkilendirme Fiesta Ankastre sayfasında açılır. Bağladıktan sonra bu ekrana dönüp erişimi kontrol edin. Yeni doğrulanmış siparişler satış teklifi olarak aktarılır. Resmî e-Fatura ve e-Arşiv için ayrıca yönetici onayı gerekir. Pazaryeri stok gönderimi kapalıdır.';
 const verify=document.createElement('button');
 verify.type='button';verify.className='btn';verify.textContent='Fiesta bağlantısını kontrol et';
 const info=document.createElement('p');info.setAttribute('role','status');
 const panel=document.createElement('div');panel.append(notice,connect,verify,info);
 const submit=form.querySelector('[type=submit]').parentElement;
 const fields=['mode','clientId','clientSecret','companyId'].map(name=>form.elements[name]);
 const redirect=form.querySelector('[data-parasut-redirect]');
 submit.before(panel);
 let revision=0;
 verify.onclick=async()=>{
  if(!dedicated()||verify.disabled)return;
  const current=revision;
  verify.disabled=true;
  info.innerHTML=loadingState('Fiesta erişimi kontrol ediliyor…');
  try{
   const result=await api('/commerce/parasut/connection-check?company=4','POST',{mode:'live',action:'verifySales'});
   if(current!==revision||!dedicated())return;
   info.textContent=result.message;
   if(Number.isInteger(result.productCount)&&Number.isInteger(result.warehouseCount)){
    info.append(document.createTextNode(' '+result.productCount+' ürün, '+result.warehouseCount+' depo.'));
   }
  }catch(error){if(current===revision&&dedicated())info.innerHTML=contentError(error.message);}
  finally{verify.disabled=false;}
 };
 const trialButton=document.createElement('button');
 trialButton.className='btn secondary';trialButton.type='button';trialButton.textContent='Sipariş ve stok denemesi';
 const trialBox=document.createElement('div');
 trialBox.hidden=true;
 trialBox.dataset.fiestaTrial='';
 panel.append(trialButton,trialBox);
 let demoVersion=0,demoSources={},demoProducts=[],trialPending=false;
 function node(tag,text){
  const el=document.createElement(tag);el.textContent=text;return el;
 }
 function trialSelect(title,options){
  const label=node('label',title),select=document.createElement('select');
  for(const [id,label] of options)select.add(new Option(label,id));
  label.append(select);trialBox.append(label);return select;
 }
 function trialAction(text,fn){
  const button=node('button',text);button.type='button';button.className='btn secondary';
  button.onclick=fn;trialBox.append(button);return button;
 }
 function renderTrial({item,version,sources,products,expired}){
  demoVersion=version;
  if(sources){demoSources=sources;demoProducts=products;}
  trialBox.replaceChildren(node('strong','Deneme · Fiesta Ankastre'),node('small','Gerçek fatura kesilmez, stok değişmez ve kanallara veri gönderilmez. Örnek birim fiyat KDV hariç 100 TL. Depo yenilendiğinde deneme sıfırlanır.'));
  if(expired)trialBox.append(node('p','Ana depo yenilendi. Yeni bir deneme başlatabilirsiniz.'));
  if(item){
   const states={draft:'Taslak hazır · Onay bekliyor',approved:'Deneme onaylandı · Depo hareketi bekleniyor',cancelled:'İptal edildi · Rezervasyon bırakıldı',finalized:'Deneme tamamlandı'};
   trialBox.append(node('strong',states[item.state]),node('span',`${item.reference} · ${demoSources[item.source]} · ${item.sku} × ${item.quantity} · ${(item.total/100).toLocaleString('tr-TR')} TL`),
     node('span',`Başlangıç ${item.before} · Ana depo ${item.balance} · Rezerve ${item.held} · Kullanılabilir ${item.available}`));
   if(item.state==='draft'){
    const type=trialSelect('Deneme belgesi',[['e_archive','e-Arşiv'],['e_invoice','e-Fatura']]);
    trialAction('Deneme taslağını onayla',()=>trialRequest('approve',{type:type.value}));
    trialAction('Deneme siparişini iptal et',()=>trialRequest('cancel'));
   }
   if(item.state==='approved')trialAction('Faturayı ve depo hareketini simüle et',()=>trialRequest('settle'));
   if(item.state==='finalized'){
    const details=document.createElement('details'),list=document.createElement('ul');
    details.append(node('summary',`${item.type==='e_archive'?'e-Arşiv':'e-Fatura'} denemesi · ${Object.keys(item.targets).length} örnek stok hedefi`),list);
    for(const [id,qty] of Object.entries(item.targets))list.append(node('li',`${demoSources[id]} · ${qty} adet`));
    trialBox.append(details);
   }
  }
  if(!item||['finalized','cancelled'].includes(item.state)){
   if(!demoProducts.length){trialBox.append(node('p','Denemeye uygun ürün bulunamadı.'));return;}
   const source=trialSelect('Sipariş kanalı',Object.entries(demoSources));
   const product=trialSelect('Ana depo ürünü',demoProducts.map(p=>[p.id,`${p.sku} · ${p.quantity} adet · ${p.name}`]));
   const label=node('label','Adet'),qty=document.createElement('input');
   qty.type='number';qty.min='1';qty.value='1';qty.step='1';label.append(qty);trialBox.append(label);
   const setMax=()=>{qty.max=String(Math.min(1000,demoProducts[product.selectedIndex].quantity));qty.value='1';};
   product.onchange=setMax;setMax();
   trialAction('Deneme siparişi oluştur',()=>{if(qty.reportValidity()&&qty.value)void trialRequest('create',{product:product.value,quantity:Number(qty.value),source:source.value});});
  }
 }
 async function trialRequest(step,fields={}){
  if(!dedicated()||trialPending)return;
  const current=revision;trialPending=true;
  trialBox.hidden=false;trialButton.disabled=true;
  trialBox.querySelectorAll('button').forEach(button=>button.disabled=true);
  const message=node('p','Deneme kontrol ediliyor…');message.setAttribute('role','status');
  trialBox.querySelector('[role=status]')?.remove();trialBox.append(message);
  try{
   const response=await api('/commerce/parasut/connection-check?company=4','POST',{action:'trial',mode:'test',step,version:demoVersion,...fields});
   if(current!==revision||!dedicated())return;
   if(!response.test)throw Error('Deneme yanıtı doğrulanamadı.');
   renderTrial(response);trialButton.textContent='Deneme durumunu yenile';
  }catch(error){if(current===revision)message.textContent=error.message;}
  finally{trialPending=false;trialButton.disabled=false;trialBox.querySelectorAll('button').forEach(button=>button.disabled=false);}
 }
 trialButton.onclick=()=>trialRequest('status');


 let stores=[];
 const state={user:null,company:null,data:null,contextRevision:0};
 const selectedFiesta=()=>dedicated()&&state.user?.role==='admin'&&state.user.id!=null&&webChannel(state.data?.company)?.id==='website';
 const closeHistory=()=>{
  const dialog=document.querySelector('#dialog.fiesta-history-dialog');
  if(dialog?.open)dialog.close();
  dialog?.querySelector('[data-results]')?.replaceChildren();
 };
 const orders=scope.querySelector('[data-order-center]');
 let settingsOrigin=null;
 function revealSettings(){
  settingsOrigin={page:window.scrollY,app:scope.scrollTop};
  scope.querySelector('#baglanti').scrollIntoView({block:'start',behavior:'instant'});
 }
 const center=store?null:orderCenter(orders,async()=>{
  const current=revision;
  const valid=()=>current===revision&&selectedFiesta();
  if(!valid())return;
  const {openFiestaHistory}=await import('./fiesta-parasut-history.js');
  if(valid())await openFiestaHistory(state,valid);
 },{openSettings:revealSettings});
 const updateRedirect=()=>{
  revision++;
  settingsOrigin=null;
  if(!store)closeHistory();
  const selected=stores.find(store=>String(store.id)===company.value);
  state.company=selected?Number(selected.id):null;
  state.data=selected?{company:selected}:null;
  state.contextRevision=revision;
  trialBox.hidden=true;trialBox.replaceChildren();demoProducts=[];demoSources={};trialButton.textContent='Sipariş ve stok denemesi';
  const special=dedicated();
  center?.activate(selectedFiesta());
  panel.hidden=!special;submit.hidden=special;info.replaceChildren();if(!form.hidden)status.replaceChildren();
  for(const field of [...fields,redirect]){
    field.closest('label').hidden=special;
    field.disabled=special;
    if(special&&field!==mode)field.value='';
  }
  redirect.value=!special&&mode.value?location.origin+'/parasut-oauth-'+mode.value+'.html':'';
 };
 if(store){
  stores=[store];
  company.add(new Option(store.name,String(store.id),true,true));
  company.disabled=true;
  form.hidden=false;
  updateRedirect();
  void loadPaytr();
  return {
   busy:()=>trialPending||paytr.querySelector('button').disabled,
   edited:()=>[...paytr.querySelectorAll('input')].some(field=>field.value),
   dispose(){revision++;paytr.reset();form.reset();}
  };
 }
 window.addEventListener('pagehide',closeHistory);
 const back=scope.querySelector('[data-invoice-back]');
 back.addEventListener('click',event=>{
  if(settingsOrigin){
   event.preventDefault();
   scope.scrollTop=settingsOrigin.app;window.scrollTo({top:settingsOrigin.page,behavior:'instant'});
   settingsOrigin=null;return;
  }
  if(center.back()){event.preventDefault();return;}
  if(!center.canLeave()){event.preventDefault();return;}
  const previous=window.navigation?.entries().find(entry=>entry.index===window.navigation.currentEntry.index-1);
  const origin=previous?.url||document.referrer;
  if(origin&&new URL(origin).origin===location.origin){
   event.preventDefault();history.back();
  }
 });
 mode.addEventListener('change',updateRedirect);
 company.addEventListener('change',updateRedirect);
 window.addEventListener('pageshow',event=>{if(event.persisted)updateRedirect();});
 window.addEventListener('beforeunload',event=>{
  if(form.elements.clientSecret.value){
   event.preventDefault();
   event.returnValue='';
  }
 });

 form.addEventListener('submit',async event=>{
  event.preventDefault();
  if(dedicated())return;
  const data=Object.fromEntries(new FormData(form));
  const controls=[...form.elements];
  for(const control of controls)control.disabled=true;
  status.innerHTML=loadingState('Paraşüt onay ekranı hazırlanıyor…');
  try{
   const result=await api('/commerce/parasut/connection-check?company='+encodeURIComponent(data.company),'POST',{
    action:'start',mode:data.mode,saveConnection:false,
    salesAccess:false,clientId:data.clientId.trim(),clientSecret:data.clientSecret.trim(),companyId:data.companyId.trim(),
   });
   const target=new URL(result.url);
   const host=data.mode==='live'?'https://id.parasut.com':'https://id-staging.parasut.com';
   const state=target.searchParams.get('state');
   if(target.origin!==host||!/^[a-f0-9]{64}$/.test(state??''))throw Error('Paraşüt onay adresi doğrulanamadı.');
   sessionStorage.setItem(parasutCheckKey,JSON.stringify({company:Number(data.company),mode:data.mode,state}));
   form.elements.clientSecret.value='';
   location.replace(target.href);
  }catch(error){
   status.innerHTML=contentError(error.message);
   for(const control of controls)control.disabled=false;
  }
 });

 async function initialize(){
  scope.setAttribute('aria-busy','true');
  status.innerHTML=loadingState('Mağazalar hazırlanıyor…');
  try{
   const me=await api('/me');
   if(me.user?.role!=='admin'||!me.csrf)throw Error('Bu ekran yalnız Yönetici Portalı’nda kullanılabilir.');
   setCsrf(me.csrf);
   if(scope.matches('[data-invoice-standalone]'))void loadSetupTheme();
   stores=await api('/companies');
   state.user=me.user;
   const selected=new URLSearchParams(location.search).get('company');
   company.add(new Option('Mağaza seçin',''));
   for(const store of stores)company.add(new Option(store.name,String(store.id),false,String(store.id)===selected));
   if(!stores.length)throw Error('Önce bir mağaza oluşturun.');
   updateRedirect();
   form.hidden=false;
   status.replaceChildren();
   void loadPaytr();
  }catch(error){status.innerHTML=contentError(error.status===401?'Önce Yönetici Portalı’nda giriş yapıp bu ekranı yeniden açın.':error.message);}
  finally{scope.removeAttribute('aria-busy');}
 }
 void initialize();
}

const standalone=document.querySelector('main[data-invoice-standalone]');
if(standalone)mountConnection(standalone);
