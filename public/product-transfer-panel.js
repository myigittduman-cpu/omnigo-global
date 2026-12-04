import {api} from './api.js';
import {esc,platform} from './ui.js';
import {loadingState,contentError} from './content-state.js';
import {listingTransferStatus} from './marketplace-listing-editor-view.js';

export function productTransferResults(result){
 if(!result.requestId)return '<p class="form-help">Bu ürün için kayıtlı bir stok/fiyat gönderimi bulunmuyor.</p>';
 return `<p class="form-help">${result.done?'Son gönderim tamamlandı. Her pazaryerinin doğrulama sonucu aşağıdadır.':'Son gönderimin sonuçları doğrulanıyor. Bu ekran yeni gönderim başlatmaz.'}</p><div class="product-workspace-table" tabindex="0" aria-label="Son ürün aktarımının sonuçları"><table class="corporate-table"><thead><tr><th>Pazaryeri</th><th>Sonuç / Açıklama</th></tr></thead><tbody>${(result.lines||[]).map(line=>`<tr><th scope="row">${platform(line.provider)}</th><td data-listing-state>${listingTransferStatus(line,{started:true})}</td></tr>`).join('')}</tbody></table></div><p class="form-help">İşlem numarası: ${esc(result.requestId)}</p>`;
}
export function mountProductTransfers(panel,{company,key,current,visible,openUpdates}){
 panel.innerHTML=`<div class="stock-cards-sections"><button type="button" class="btn primary" data-transfer-update>İlan stok ve fiyatlarını güncelle</button><button type="button" class="btn" data-transfer-refresh>Sonuçları yenile</button></div><div data-transfer-results>${loadingState('Aktarım sonuçları okunuyor…')}</div>`;
 panel.querySelector('[data-transfer-update]').onclick=openUpdates;
 const content=panel.querySelector('[data-transfer-results]');let controller,timer;
 async function refresh(){
  if(!current())return;
  clearTimeout(timer);controller?.abort();controller=new AbortController();const own=controller;
  try{
   const data=await api('/inventory/active-marketplace-stock?'+new URLSearchParams({company,transfer:key}),'GET',undefined,{signal:own.signal});
   if(!current()||own.signal.aborted)return;
   content.innerHTML=productTransferResults(data);
   if(!data.done&&visible())timer=setTimeout(()=>void refresh(),3000);
  }catch(error){if(current()&&!own.signal.aborted)content.innerHTML=contentError(error.message);}
 }
 panel.querySelector('[data-transfer-refresh]').onclick=()=>void refresh();
 void refresh();return {refresh,dispose(){clearTimeout(timer);controller?.abort();}};
}
