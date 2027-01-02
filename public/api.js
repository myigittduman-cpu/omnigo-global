import {clearPageSnapshots,pageRevision,transferReadGuard} from './workspace-page-cache.js';
import {restoreNativeSession,syncNativeSession,forgetNativeSession} from './native-session.js';
import {applyWorkspaceDesign} from './workspace-design-state.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {updateReviewNotice} from './store-review.js';
import {confirmMutation} from './action-confirmation.js';
import {reportSaveFeedback} from './save-feedback.js';
import {marketplaceAccessCompany} from './marketplace-access-policy.js';
import {managementGrant,clearManagementGrants} from './management-access-state.js';
import {readApiResponse,sharePendingApiRead} from './api-response.js';
import {applyPortalMaintenance,checkPortalMaintenance} from './portal-maintenance.js';
let csrf='';
let operatorToken='';
export function setOperatorToken(value){if(operatorToken!==value){clearPageSnapshots();clearManagementGrants();}operatorToken=value;}
export function setCsrf(value){if(csrf!==value)clearPageSnapshots();if(!value||csrf&&csrf!==value)clearManagementGrants();csrf=value;}
function accessHeaders(path,method,data){const company=marketplaceAccessCompany(path,method,data),grant=company===null?'':managementGrant();return grant?{'X-Omnigo-Management-Grant':grant}:{};}
export async function upload(path,data,{signal}={}){
 const archive=/^\/file-center\/archive\?company=[1-9][0-9]*$/.test(path);
 if(!archive)await confirmMutation(path,'POST',data);
 const saveOwner=csrf,operatorOwner=operatorToken;
 const response=await fetch('/api'+path,{method:'POST',signal,credentials:'same-origin',headers:{'X-CSRF-Token':csrf,'X-Omnigo-Operator':operatorToken,...accessHeaders(path,'POST')},body:data});
 const result=await readApiResponse(response,{fallback:'Dosya yüklenemedi.'});
 if(!response.ok||!result){const error=new Error(i18nT(result?.error)||i18nT('Dosya yüklenemedi.'));error.status=response.status;throw error;}
 if(!archive){
  clearPageSnapshots(saveOwner===csrf&&operatorOwner===operatorToken?path:'',data);
  if(saveOwner===csrf&&operatorOwner===operatorToken)reportSaveFeedback(path,'POST',result,data);
 }
 return result;
}
export async function api(path,method='GET',data,{confirmed=false,signal,accessRetried=false,readingAgain=false}={}){
 if(!confirmed)await confirmMutation(path,method,data);
 await restoreNativeSession();
 const saveOwner=csrf,operatorOwner=operatorToken;
 const tracked=method==='GET'&&/^\/(?:(?:admin|management)\/)?(?:dashboard|month-closing|overview\/monthly-closing|orders|returns|shipments|deliveries|city-products|analytics|payments|finance|inbox|marketplace-questions|notifications|shopify|support|file-center|inventory|delivery|reports|connection-health|marketplaces)(?:[/?]|$)/.test(path);
 const valid=tracked?transferReadGuard(path):null;
 const scopedHeaders=accessHeaders(path,method,data);
 const read=async()=>{
  const response=await fetch('/api'+path,{method,signal,cache:'no-store',credentials:'same-origin',headers:{
   'Content-Type':'application/json','X-CSRF-Token':saveOwner,'X-Omnigo-Operator':operatorOwner,...scopedHeaders
  },...(data?{body:JSON.stringify(data)}:{})});
  return {response,result:await readApiResponse(response)};
 };
 const {response,result}=valid&&!signal&&!data
  ?await sharePendingApiRead(JSON.stringify([path,pageRevision(),scopedHeaders]),read):await read();
 if(!response.ok){
  if(response.status===503&&result?.maintenance?.active)applyPortalMaintenance(result.maintenance);
  if(response.status===401&&path==='/me')await forgetNativeSession().catch(()=>{});
  const company=marketplaceAccessCompany(path,method,data),current=()=>saveOwner===csrf&&operatorOwner===operatorToken&&!signal?.aborted;
  if(response.status===423&&company!==null&&!accessRetried&&current()){
   const {renewMarketplaceAccess}=await import('./marketplace-access.js');
   if(await renewMarketplaceAccess(company,current))return api(path,method,data,{confirmed:true,signal,accessRetried:true});
  }
  const error=new Error(i18nT(result.error)||i18nT('İşlem tamamlanamadı.'));error.status=response.status;throw error;
 }
 // A late response must not restore rows from before a successful change.
 if(valid&&!valid()){
  if(signal?.aborted||saveOwner!==csrf||operatorOwner!==operatorToken)throw new DOMException('Context changed','AbortError');
  if(readingAgain)throw new Error(i18nT('Veriler yeniden değişti. Güncel kayıtlar bekleniyor.'));
  return api(path,method,data,{confirmed:true,signal,accessRetried,readingAgain:true});
 }
 await syncNativeSession(path,method,result);
 if(path==='/login'||path==='/login/mfa/verify'||path==='/logout')void checkPortalMaintenance();
 applyWorkspaceDesign(result?.workspaceDesign);updateReviewNotice(result);
 const notificationStateWrite=method==='POST'&&/^\/notifications\/(?:read-all|dismiss-all|undo|[^/?]+\/\d+\/read)(?:\?|$)/.test(path);
 if(method!=='GET'&&path!=='/feature-visits'&&path!=='/omnigo-ai'&&!notificationStateWrite&&!path.startsWith('/shipments/search')&&!path.startsWith('/push/')&&!path.startsWith('/chat/')&&!path.startsWith('/admin/marketplace-access'))clearPageSnapshots(saveOwner===csrf&&operatorOwner===operatorToken?path:'',data);
 if(path!=='/feature-visits'&&saveOwner===csrf&&operatorOwner===operatorToken)reportSaveFeedback(path,method,result,data);
 return result;
}
