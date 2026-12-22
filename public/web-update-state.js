export const UPDATE_STORAGE_KEY='omnigo.web-update.v1';
export const UPDATE_FINALIZATION_MS=5000;
export const APPLIED_REQUIRED_WEB='omnigo.required-web.applied';
export function validRelease(value){return typeof value==='string'&&/^\d+\.\d+\.\d+$/.test(value);}
export function readPendingUpdate(storage,now=Date.now()){
 try{const value=JSON.parse(storage.getItem(UPDATE_STORAGE_KEY));return validRelease(value?.version)&&Number.isFinite(value?.createdAt)&&now-value.createdAt>=0&&now-value.createdAt<900000?value:null;}catch{return null;}
}
export function rememberUpdate(storage,version,now=Date.now(),logo,caption){
 if(!validRelease(version))throw Error('Güncelleme sürümü doğrulanamadı.');
 const value={version,createdAt:now};
 storage.setItem(UPDATE_STORAGE_KEY,JSON.stringify(value));
 // Resume the visible frame when storage has room. A frame is optional.
 if(logo||caption)try{storage.setItem(UPDATE_STORAGE_KEY,JSON.stringify({...value,logo,caption}));}catch{}
}
export function releaseAtLeast(actual,expected){
 if(!validRelease(actual)||!validRelease(expected))return false;
 const a=actual.split('.').map(Number),b=expected.split('.').map(Number);
 for(let i=0;i<3;i++)if(a[i]!==b[i])return a[i]>b[i];return true;
}
export function requiredWindowsUpdate(release,audience,installed,channel='setup'){
 if(!['admin','client','fiesta'].includes(audience)||!validRelease(installed))return null;
 if(channel==='store')return null;
 // Older customer executables did not identify their update channel.
 const legacyFrom=release?.requiredWindowsLegacyClientFrom;
 if(audience==='client'&&channel==='legacy'&&validRelease(legacyFrom)&&!releaseAtLeast(installed,legacyFrom))return null;
 const required=release?.requiredWindows?.[audience]??(audience==='fiesta'?release?.requiredWindows?.client:null);
 return validRelease(required)&&!releaseAtLeast(installed,required)?required:null;
}
export function requiredWebUpdate(release,applied,launch){
 // A fresh mobile document owns its version even when iOS clears website storage.
 if(validRelease(launch)&&validRelease(release?.version))return releaseAtLeast(launch,release.version)?null:release.version;
 const required=release?.requiredWeb;
 return validRelease(required)&&releaseAtLeast(release.version,required)&&!releaseAtLeast(applied,required)?release.version:null;
}
export async function readWebRelease(){
 const response=await fetch('/version.json',{cache:'no-store',credentials:'omit',signal:AbortSignal.timeout(15000)});
 if(!response.ok)throw Error('Güncelleme kontrol edilemedi. Bağlantınızı kontrol edip yeniden deneyin.');
 const release=await response.json();if(!validRelease(release.version))throw Error('Güncelleme sürümü doğrulanamadı.');return release.version;
}
