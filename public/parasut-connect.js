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
const bills=document.createElement('button');
bills.type='button';bills.className='btn';bills.textContent='Alış faturalarını göster';
const billList=document.createElement('div');
let billPage=1;
bills.onclick=async()=>{
 bills.disabled=true;
 try{
  const result=await api('/commerce/parasut/connection-check?company=4','POST',{mode:'live',action:'bills',page:billPage});
  if(company.value!=='4'||mode.value!=='live')return;
  if(billPage===1)billList.replaceChildren();
  for(const bill of result.items){
   const details=document.createElement('details'),summary=document.createElement('summary');
   summary.textContent=[bill.date,bill.number||bill.id,bill.supplier].filter(Boolean).join(' · ');
   details.append(summary);
   for(const line of bill.lines){const p=document.createElement('p');p.textContent=(line.description||'Fatura kalemi')+' · '+(line.quantity??'—');details.append(p);}
   billList.append(details);
  }
  if(!result.items.length&&billPage===1)billList.textContent='Kayıtlı alış faturası bulunamadı.';
  billPage=result.hasNext?billPage+1:1;
  bills.textContent=result.hasNext?'Sonraki faturaları getir':'Alış faturalarını yenile';
 }catch(error){status.innerHTML=contentError(error.message);}
 finally{bills.disabled=false;}
};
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
const save=document.createElement('button');
save.type='submit';
save.className='btn primary';
save.textContent='Fiesta alış faturalarını bağla';
const linkSales=document.createElement('button');
linkSales.type='submit';linkSales.className='btn primary';linkSales.textContent='Fiesta satış faturalarını bağla';
const verifySales=document.createElement('button');
verifySales.type='button';verifySales.className='btn';verifySales.textContent='Satış bağlantısını kontrol et';
const salesStatus=document.createElement('p');
salesStatus.setAttribute('role','status');
verifySales.onclick=async()=>{
 if(company.value!=='4'||mode.value!=='live')return;
 verifySales.disabled=true;
 salesStatus.innerHTML=loadingState('Satış faturası erişimi kontrol ediliyor…');
 try{
  const result=await api('/commerce/parasut/connection-check?company=4','POST',{mode:'live',action:'verifySales'});
  if(!verifySales.hidden)salesStatus.textContent=result.message;
 }catch(error){if(!verifySales.hidden)salesStatus.innerHTML=contentError(error.message);}
 finally{verifySales.disabled=false;}
};
form.querySelector('[type=submit]').parentElement.before(linkSales,verifySales,salesStatus);
form.querySelector('[type=submit]').after(save);
save.after(bills,billList);
const updateRedirect=()=>{
 save.hidden=company.value!=='4'||company.selectedOptions[0]?.text!=='FIESTA ANKASTRE'||mode.value!=='live';
 linkSales.hidden=verifySales.hidden=salesStatus.hidden=save.hidden;
 salesStatus.replaceChildren();
 bills.hidden=save.hidden;billList.replaceChildren();billPage=1;bills.textContent='Alış faturalarını göster';
 form.querySelector('[data-parasut-redirect]').value=mode.value?location.origin+'/parasut-oauth-'+mode.value+'.html':'';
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
 const data=Object.fromEntries(new FormData(form));
 const controls=[...form.elements];
 for(const control of controls)control.disabled=true;
 status.innerHTML=loadingState('Paraşüt onay ekranı hazırlanıyor…');
 try{
  const result=await api('/commerce/parasut/connection-check?company='+encodeURIComponent(data.company),'POST',{
   action:'start',mode:data.mode,saveConnection:event.submitter===save||event.submitter===linkSales,
   salesAccess:event.submitter===linkSales,clientId:data.clientId.trim(),clientSecret:data.clientSecret.trim(),companyId:data.companyId.trim(),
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
