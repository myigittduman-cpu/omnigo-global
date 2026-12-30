import {api,setCsrf} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {parasutCheckKey} from './parasut-oauth-return.js';

const form=document.querySelector('[data-parasut-connect]');
const status=document.querySelector('[data-parasut-status]');
const company=form.elements.company;
const mode=form.elements.mode;
const paytr=document.querySelector('[data-fiesta-paytr]');
const paytrStatus=paytr.querySelector('[data-paytr-status]');
const paytrUrl='/commerce/fiesta/paytr?company=4';
let version=null;
async function loadPaytr(){
 const active=company.value==='4'&&company.selectedOptions[0]?.text==='FIESTA ANKASTRE';
 paytr.hidden=!active;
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
notice.textContent='Yetkilendirme Fiesta Ankastre sayfasında açılır. Bağladıktan sonra bu ekrana dönüp erişimi kontrol edin. Yalnız ürün, depo ve fatura eşleştirmesi okunur.';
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
const updateRedirect=()=>{
 revision++;
 const special=dedicated();
 panel.hidden=!special;submit.hidden=special;info.replaceChildren();if(!form.hidden)status.replaceChildren();
 for(const field of [...fields,redirect]){
   field.closest('label').hidden=special;
   field.disabled=special;
   if(special&&field!==mode)field.value='';
 }
 redirect.value=!special&&mode.value?location.origin+'/parasut-oauth-'+mode.value+'.html':'';
};
mode.addEventListener('change',updateRedirect);
company.addEventListener('change',updateRedirect);
window.addEventListener('pageshow',updateRedirect);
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
 status.innerHTML=loadingState('Mağazalar hazırlanıyor…');
 try{
  const me=await api('/me');
  if(me.user?.role!=='admin'||!me.csrf)throw Error('Bu ekran yalnız Yönetici Portalı’nda kullanılabilir.');
  setCsrf(me.csrf);
  const stores=await api('/companies');
  const selected=new URLSearchParams(location.search).get('company');
  company.add(new Option('Mağaza seçin',''));
  for(const store of stores)company.add(new Option(store.name,String(store.id),false,String(store.id)===selected));
  if(!stores.length)throw Error('Önce bir mağaza oluşturun.');
  updateRedirect();
  form.hidden=false;
  await loadPaytr();
  status.replaceChildren();
 }catch(error){status.innerHTML=contentError(error.status===401?'Önce Yönetici Portalı’nda giriş yapıp bu ekranı yeniden açın.':error.message);}
}
void initialize();
