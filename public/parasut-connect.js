import {api,setCsrf} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {parasutCheckKey} from './parasut-oauth-return.js';

const form=document.querySelector('[data-parasut-connect]');
const status=document.querySelector('[data-parasut-status]');
const company=form.elements.company;
const mode=form.elements.mode;
const updateRedirect=()=>{
 form.querySelector('[data-parasut-redirect]').value=mode.value?location.origin+'/parasut-oauth-'+mode.value+'.html':'';
};
mode.addEventListener('change',updateRedirect);
window.addEventListener('pageshow',updateRedirect);
window.addEventListener('beforeunload',event=>{
 if(form.elements.clientSecret.value){
  event.preventDefault();
  event.returnValue='';
 }
});

form.addEventListener('submit',async event=>{
 event.preventDefault();
 const data=Object.fromEntries(new FormData(form));
 const controls=[...form.elements];
 for(const control of controls)control.disabled=true;
 status.innerHTML=loadingState('Paraşüt onay ekranı hazırlanıyor…');
 try{
  const result=await api('/commerce/parasut/connection-check?company='+encodeURIComponent(data.company),'POST',{
   action:'start',mode:data.mode,clientId:data.clientId.trim(),clientSecret:data.clientSecret.trim(),companyId:data.companyId.trim(),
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
  status.replaceChildren();
 }catch(error){status.innerHTML=contentError(error.status===401?'Önce Yönetici Portalı’nda giriş yapıp bu ekranı yeniden açın.':error.message);}
}
void initialize();
