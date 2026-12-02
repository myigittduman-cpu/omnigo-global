/** Yalnız site önizlemesi için sabit yollar; oturum ve anahtar URL'ye taşınmaz. */
export function storefrontWebHref(company){
 const id=Number(company);if(!Number.isSafeInteger(id)||id<1||id>2147483647)throw Error('Mağaza seçimini kontrol edin.');
 return '/storefront-web.html?company='+id;
}
export function storefrontWebIntent(href){
 const url=new URL(href);if(url.pathname!=='/')return null;
 for(const [param,kind] of [['sitePreview','preview'],['siteEditor','editor']]){
  const value=url.searchParams.get(param);if(value===null)continue;
  if(!/^[1-9][0-9]{0,9}$/.test(value)||Number(value)>2147483647)return null;
  return {kind,company:Number(value)};
 }return null;
}
export function prepareStorefrontWeb(company,host=window){
 const href=storefrontWebHref(company);
 if(host.__OMNIGO_DESKTOP__)return {close(){},async open(){
  if(typeof host.__TAURI_INTERNALS__?.invoke!=='function')throw Error('Tarayıcı bağlantısı hazır değil.');
  try{await host.__TAURI_INTERNALS__.invoke('desktop_action',{action:'storefront_preview:'+Number(company)});}
  catch{throw Error('Tarayıcıda görüntülemek için Windows uygulamasını güncelleyip yeniden açın.');}
 }};
 const tab=host.open('about:blank','_blank');
 if(!tab)throw Error('Tarayıcı yeni sekmeyi engelledi. Bu site için açılır pencerelere izin verip tekrar deneyin.');
 tab.opener=null;
 return {close:()=>{if(!tab.closed)tab.close();},async open(){if(tab.closed)throw Error('Önizleme sekmesi kapatıldı. Yeniden deneyin.');tab.location.replace(href);}};
}
