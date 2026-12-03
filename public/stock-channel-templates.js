import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {esc,openDialog} from './ui.js';

export function openStockChannelTemplates(category,{endpoint,current}){
 const dialog=openDialog('Kanal şablonları',loadingState('Kanal şablonları yükleniyor…'),{className:'inventory-dialog'});
 const panel=dialog.querySelector('.dialog-body');
 const active=()=>current()&&dialog.open&&panel.isConnected;
 const url=endpoint('/channel-templates?'+new URLSearchParams({categoryId:category.id}));
 async function load(){
  try{
   const {items}=await api(url);
   if(!active())return;
   panel.innerHTML=`<p>${esc(category.path)}</p><p class="form-help">[name] ürün adı, [sku] stok kodu, [barcode] barkod, [description] ana açıklama ve [description1] – [description5] ek açıklamalardır.</p>
    ${items.map(item=>`<form class="form-grid stock-template-form" data-template-channel="${esc(item.id)}">
     <h3 class="full-width">${esc(item.label)}</h3>
     <label class="full-width">Başlık şablonu<input name="title" maxlength="500" value="${esc(item.title)}" required></label>
     <label class="full-width">Açıklama şablonu<textarea name="description" rows="4" maxlength="8000">${esc(item.description)}</textarea></label>
     <p class="form-error full-width" role="alert"></p><button type="submit" class="btn primary">Kaydet</button><p role="status"></p>
    </form>`).join('')||'<p>Bu mağazada tanımlı pazaryeri bulunmuyor.</p>'}`;
   for(const [index,form] of [...panel.querySelectorAll('form')].entries()){
    const item=items[index],button=form.querySelector('button[type=submit]'),error=form.querySelector('.form-error');
    let version=item.version;
    form.onsubmit=async event=>{
     event.preventDefault();if(!active()||button.disabled)return false;
     const input={title:form.elements.title.value,description:form.elements.description.value};
     for(const field of form.elements)field.disabled=true;
     error.textContent='';
     try{
      const saved=await api(url,'PUT',{categoryId:category.id,provider:item.id,version,...input});
      if(active()){version=saved.version;form.querySelector('[role=status]').textContent='Şablon kaydedildi.';}
      return true;
     }catch(failure){if(active())error.textContent=failure.message;return false;}
     finally{for(const field of form.elements)field.disabled=false;}
    };
   }
  }catch(error){if(active())panel.innerHTML=contentError(error.message);}
 }
 void load();
}

export async function mountStockChannelPreview(panel,item,{company,current,signal}){
 panel.innerHTML=loadingState('Kanal önizlemeleri hazırlanıyor…',{compact:true});
 try{
  const {items}=await api('/inventory/channel-preview?'+new URLSearchParams({company,productKey:item.key}),'GET',undefined,{signal});
  if(!current())return;
  panel.innerHTML=items.map(channel=>`<details class="panel stock-cards-panel"><summary>${esc(channel.label)}</summary>
   ${channel.templateCategory?`<p class="muted">${esc(channel.templateCategory)}</p>`:''}
   <h4>${esc(channel.title)}</h4><p class="stock-channel-preview-copy">${esc(channel.description)}</p>
  </details>`).join('')||'<p>Bu mağazada tanımlı pazaryeri bulunmuyor.</p>';
 }catch(error){if(current()&&error.name!=='AbortError')panel.innerHTML=contentError(error.message);}
}
