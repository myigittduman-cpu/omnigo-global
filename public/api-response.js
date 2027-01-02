import {t} from './i18n.js';

const pendingReads=new Map();

/** Share the transport only while the exact scoped read is running. */
export async function sharePendingApiRead(key,read){
 const current=pendingReads.get(key);
 const entry=current??{request:read(),shared:false};
 if(current)entry.shared=true;
 else pendingReads.set(key,entry);
 try{
  const packet=await entry.request;
  return entry.shared?{...packet,result:structuredClone(packet.result)}:packet;
 }finally{
  if(!current)pendingReads.delete(key);
 }
}

// A transport interruption or unreadable success is not a rejection of a write.
export function uncertainApiOutcome(error){
 return !error?.cancelled&&(!error?.status||error.status===408||error.status>=500||error.uncertain===true);
}

function errorMessage(status,fallback){
 if(status===401)return t('Oturumunuz sona erdi. Lütfen tekrar giriş yapın.');
 if(status===403)return t('Bu işlem için yetkiniz bulunmuyor.');
 if(status===413)return t('Dosya veya işlem boyutu izin verilen sınırı aşıyor.');
 if(status===429)return t('Çok fazla istek gönderildi. Lütfen biraz bekleyip tekrar deneyin.');
 if([502,503,504].includes(status))return t('Sunucuya şu anda ulaşılamıyor. Lütfen biraz sonra tekrar deneyin.');
 if(status>=500)return t('Sunucuda bir sorun oluştu. Lütfen tekrar deneyin.');
 return t(fallback);
}

export async function readApiResponse(response,{fallback='İşlem tamamlanamadı.'}={}){
 if(response.ok&&response.status===204)return null;
 let result;
 try{result=await response.json();}
 catch(error){
  if(['AbortError','TimeoutError'].includes(error?.name))throw error;
  if(!response.ok)return {error:errorMessage(response.status,fallback)};
  const failure=new Error(t('Sunucudan geçerli bir yanıt alınamadı. Lütfen tekrar deneyin.'));
  failure.status=response.status;failure.uncertain=true;throw failure;
 }
 if(!response.ok&&(!result||typeof result!=='object'||Array.isArray(result)||typeof result.error!=='string'||!result.error.trim()))
  return {error:errorMessage(response.status,fallback)};
 return result;
}
