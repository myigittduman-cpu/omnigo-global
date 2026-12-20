import {beginSaveFeedback,finishSaveFeedback,showFeedback} from './save-feedback.js';
import {mountSetupConnections} from './customer-setup-connections.js';
import {api} from './api.js';
import {esc} from './ui.js';
import {acceptDialogFieldDefaults,watchDialogDrafts} from './dialog-drafts.js';
import {html,t} from './i18n.js';
import {isDialogCancel} from './dialog-cancel.js';
import {confirmPendingChanges} from './pending-changes.js';
import {motionReduced} from './motion.js';
import {mountDirectMarketplaceEditor} from './direct-marketplace-editor.js';
import {openMarketplaceCredentials} from './marketplace-credentials.js';
import {setupProviders} from './customer-api-help.js';
import {showDesktopDialog} from './desktop-dialog.js';

export function openMarketplaceStoreName({dialog,item,company,current,action,save,button}){
 const doc=dialog.ownerDocument;
 const panel=doc.createElement('dialog');
 const title=t(action==='add'?'Mağazayı Ekle':'Mağaza Ayarları');
 const initial=item.storeName||'';
 panel.className='action-confirm-dialog marketplace-store-name-dialog';
 panel.setAttribute('aria-labelledby','marketplace-store-name-title');
 panel.innerHTML=html`<form><header class="marketplace-store-name-heading">
 <div><p class="form-help">${esc(company.name)} · ${esc(item.name)}</p><h2 id="marketplace-store-name-title">${esc(title)}</h2></div>
 <button type="button" class="btn" data-close aria-label="Kapat">×</button></header>
 <label>Pazaryerindeki mağaza adı<input name="storeName" value="${esc(initial)}" maxlength="150" required autofocus></label>
 <p class="form-error" role="alert"></p>
 <footer class="dialog-actions"><button type="button" class="btn" data-back>Vazgeç</button>
 <button type="submit" class="btn primary">Kaydet</button></footer></form>`;
 const form=panel.querySelector('form'),field=form.elements.storeName;
 const submit=form.querySelector('[type=submit]'),alert=form.querySelector('[role=alert]');
 const cancel=form.querySelector('[data-back]'),close=form.querySelector('[data-close]');
 let saving=false,dismissing=false;
 const active=()=>panel.open&&current();
 const changed=()=>field.value.trim()!==initial;
 const onUnload=event=>{if(active()&&(saving||changed()))event.preventDefault();};
 const persist=async()=>{
  if(saving||!active()||!form.reportValidity())return false;
  const name=field.value.trim();
  if(!name){alert.textContent=t('Pazaryerindeki mağaza adını girin.');field.focus();return false;}
  saving=true;field.disabled=submit.disabled=cancel.disabled=close.disabled=true;
  const feedback=beginSaveFeedback();let committed=false;
  alert.textContent='';
  try{
   const update=await save(name);
   if(!active())return false;
   committed=true;panel.close();update();
   return true;
  }catch(error){
   if(active()&&!error.cancelled)alert.textContent=error.message;
   return false;
  }finally{
   saving=false;field.disabled=submit.disabled=cancel.disabled=close.disabled=false;
   finishSaveFeedback(feedback,committed);
  }
 };
 const dismiss=async()=>{
  if(saving||dismissing||!panel.open)return;
  dismissing=true;
  try{
   if(active()&&changed()&&!await confirmPendingChanges({changes:[title],current:active,save:persist,discard:()=>true}))return;
   if(panel.open)panel.close();
  }finally{dismissing=false;}
 };
 cancel.onclick=close.onclick=dismiss;
 form.onsubmit=event=>{event.preventDefault();if(!dismissing)return persist();return false;};
 panel.addEventListener('cancel',event=>{if(isDialogCancel(event,panel)){event.preventDefault();void dismiss();}});
 const closeWithParent=()=>{if(!dialog.open&&panel.open)panel.close();};
 dialog.addEventListener('close',closeWithParent);
 panel.addEventListener('close',()=>{
  dialog.removeEventListener('close',closeWithParent);
  doc.defaultView.removeEventListener('beforeunload',onUnload);
  panel.remove();
  queueMicrotask(()=>{if(button.isConnected&&!button.disabled)button.focus({preventScroll:true});});
 },{once:true});
 panel.canLeaveWorkspace=()=>!saving&&!dismissing&&(!changed()||confirmPendingChanges({changes:[title],current:active,save:persist,discard:()=>true}));
 doc.body.append(panel);showDesktopDialog(panel,dialog);
 doc.defaultView.addEventListener('beforeunload',onUnload);
 if(!motionReduced(doc.documentElement))panel.animate?.([{opacity:0},{opacity:1}],{duration:140,easing:'ease-out'});
 return panel;
}

export async function openMarketEditor({dialog,item,company,current,button,direct,onSaved,change,refresh,initialStep=0}){
 const steps=['Mağaza adı','API bağlantısı','Görünürlük ve bağlantı','Son kontrol'];
 const panel=document.createElement('dialog');
 panel.className='marketplace-editor-dialog';
 panel.setAttribute('aria-labelledby','marketplace-editor-title');
 panel.innerHTML=html`<header class="marketplace-editor-heading">
  <button type="button" class="btn" data-prev>← Geri dön</button>
  <div><h2 id="marketplace-editor-title">Mağaza Ayarları</h2><p>${esc(company.name)} · ${esc(item.name)}</p></div>
  <button type="button" class="btn" data-close aria-label="Kapat">×</button>
 </header>
 <div class="market-editor">
  <nav aria-label="Mağaza ayarları">${steps.map((label,i)=>html`
   <button type="button" class="btn" data-go="${i}">${t(label)}</button>`).join('')}</nav>
  <div class="market-editor-main">
   <h3 data-step-heading tabindex="-1"></h3>
   <div data-connections></div><div data-direct-name hidden></div><div data-direct-api hidden></div>
   <section data-policy hidden><p data-policy-status></p><form class="form-grid">
    <label>Yapılacak işlem<select required name="action"></select></label>
    <p class="form-error" role="alert"></p><button type="submit" class="btn">Kaydet</button>
   </form></section>
   <section data-review hidden>
    <p data-review-status role="status"></p>
    <div data-transfer-status role="status" hidden></div>
    <button type="button" class="btn" data-transfer-start hidden>Aktarımı başlat</button>
    <button type="button" class="btn" data-transfer-refresh hidden>Durumu yenile</button>
    <button type="button" class="btn" data-review-check hidden>Bağlantıyı kontrol et</button>
   </section><p data-editor-error role="alert"></p>
  </div>
  <footer><span data-step-count></span><div class="market-editor-footer-actions"><button type="button" class="btn" data-view-credentials hidden>API bilgilerini göster</button><button type="button" class="btn" data-next>İlerle</button></div></footer>
 </div>`;
 const root=panel.querySelector('[data-connections]'),nameMount=panel.querySelector('[data-direct-name]');
 const apiMount=panel.querySelector('[data-direct-api]'),policy=panel.querySelector('[data-policy]');
 const policyForm=policy.querySelector('form'),review=panel.querySelector('[data-review]');
 const reviewStatus=review.querySelector('[data-review-status]'),reviewCheck=review.querySelector('[data-review-check]');
 const transferStatus=review.querySelector('[data-transfer-status]'),startTransfer=review.querySelector('[data-transfer-start]');
 const refreshTransfer=review.querySelector('[data-transfer-refresh]');
 const next=panel.querySelector('[data-next]'),heading=panel.querySelector('[data-step-heading]');
 const reveal=panel.querySelector('[data-view-credentials]');
 reveal.onclick=()=>{
  if(!live()||!item.configured||step!==1)return;
  const fields=direct?item.fields:setupProviders.find(entry=>entry.key===item.provider)?.fields;
  if(fields)openMarketplaceCredentials({parent:panel,current:live,company,item,fields,button:reveal});
 };
 const error=panel.querySelector('[data-editor-error]');
 const live=()=>panel.open&&current();
 let step=initialStep,moving=false,busy=false,refreshNeeded=false,reviewRevision=0,apiEditor;
 const history=[];
 const endpoint='/management/marketplaces/'+encodeURIComponent(item.provider)+'?company='+Number(company.id);
 const policyOptions=()=>{
  policy.querySelector('[data-policy-status]').textContent=t(!item.selected?'Henüz eklenmedi':item.hidden?'Kart gizli':'Kart görünür');
  policyForm.hidden=!item.selected;
  policyForm.elements.action.innerHTML=html`<option value="">İşlem seçin</option>
   <option value="${item.hidden?'show':'hide'}">${t(item.hidden?'Kartı göster':'Kartı gizle')}</option>
   ${item.configured?'<option value="disconnect">Bağlantıyı kaldır</option>':''}
   <option value="delete">Mağaza tanımını sil</option>`;
  acceptDialogFieldDefaults(policyForm,['action']);
 };
 const update=saved=>{
  onSaved(saved);
  apiEditor?.applyStatus(saved);
  reveal.hidden=step!==1||!item.configured;
  if(step===2)policyOptions();
 };
 const paintTransfer=transfer=>{
  transferStatus.replaceChildren();
  const labels={idle:'Başlatılmadı',pending:'Sırada',running:'Aktarılıyor',blocked:'Kontrol gerekli',failed:'Yeniden denenecek'};
  const shopify=item.provider==='shopify';
  const jobs=shopify?[['orders','Sipariş'],['requests','İptal ve iade'],['finance','Finans']]:[['orders','Sipariş'],['stock','Stok']];
  for(const [type,label] of jobs){
   const job=transfer?.[type];
   const status=job?.error||t(job?.partial?'Aktarılıyor':job?.lastSuccessAt&&job.state==='pending'?'Aktarım tamamlandı':labels[job?.state||'idle']||'Durum alınamadı');
   const line=document.createElement('p');
   line.textContent=t(label)+' · '+status;
   transferStatus.append(line);
  }
  const states=jobs.map(([type])=>transfer?.[type]?.state).filter(Boolean);
  // Scheduled Shopify reads stay pending between runs. Keep manual refresh available.
  startTransfer.hidden=!item.configured||(!shopify&&states.length>0&&states.every(state=>['pending','running'].includes(state)));
 };
 const loadTransfer=async revision=>{
  try{
   const result=await api(endpoint);
   if(live()&&reviewRevision===revision){
    paintTransfer(result.transfer);
    reviewStatus.textContent=result.setupNotice||t(result.configured?'API bilgileri kayıtlı.':'API bilgileri bekleniyor.');
    if(result.setupNotice)startTransfer.hidden=true;
   }
  }catch(failure){if(live()&&reviewRevision===revision)transferStatus.textContent=failure.message;}
 };
 const drafts=watchDialogDrafts(panel,t('Mağaza Ayarları'));
 if(direct){
  nameMount.innerHTML=html`<form class="form-grid">
   <label>Mağaza adı<input name="storeName" value="${esc(item.storeName)}" maxlength="150" required></label>
   <p class="form-error" role="alert"></p><p class="form-help" role="status"></p>
   <button type="submit" class="btn">Mağaza adını kaydet</button>
  </form>`;
  const form=nameMount.querySelector('form'),field=form.elements.storeName;
  const syncNameStep=()=>{
   // A new connection must have a store record before credentials can be saved.
   for(const tab of panel.querySelectorAll('[data-go]'))tab.disabled=!item.selected&&tab.dataset.go!=='0';
   next.disabled=!item.selected;
   if(!item.selected)form.querySelector('[role=status]').textContent=t('API bağlantısına geçmek için önce mağaza adını kaydedin.');
  };
  syncNameStep();
  form.onsubmit=async event=>{
   event.preventDefault();
   const storeName=field.value.trim();
   const alert=form.querySelector('[role=alert]'),status=form.querySelector('[role=status]');
   alert.textContent='';status.textContent='';
   if(!storeName){alert.textContent=t('Pazaryerindeki mağaza adını girin.');return false;}
   if(busy||!live())return false;
   busy=true;
   try{
    const saved=await api(endpoint,'POST',{action:item.selected?'edit':'add',storeName,version:item.version});
    if(!live())return false;
    field.defaultValue=field.value=saved.storeName;update(saved);syncNameStep();status.textContent=saved.message;return true;
   }catch(failure){if(live())alert.textContent=failure.message;return false;}
   finally{busy=false;}
  };
 }
 async function show(index,focus=true){
  if(!live())return;
  step=index;
  const revision=++reviewRevision;
  heading.textContent=t(steps[index]);
  for(const control of panel.querySelectorAll('[data-go]'))control.setAttribute('aria-current',Number(control.dataset.go)===index?'step':'false');
  root.hidden=direct||index>1;
  root.dataset.mode=index===0?'name':'api';
  nameMount.hidden=!direct||index!==0;
  apiMount.hidden=!direct||index!==1;
  reveal.hidden=index!==1||!item.configured;
  policy.hidden=index!==2;
  review.hidden=index!==3;
  panel.querySelector('[data-step-count]').textContent=t('Adım')+' '+(index+1)+' / '+steps.length;
  next.textContent=t(index===steps.length-1?'Tamamla':'İlerle');
  panel.querySelector('.market-editor-main').scrollTop=0;
  if(focus)heading.focus({preventScroll:true});
  if(index===1&&direct&&!apiEditor){
   apiEditor=mountDirectMarketplaceEditor({mount:apiMount,item,company,current:live,onSaved:update,onCompleted:returnAfterApiSave});
  }
  if(index===2)policyOptions();
  if(index!==3)return;
  if(direct){
   reviewStatus.textContent=t(item.configured?'API bilgileri kayıtlı.':'API bilgileri bekleniyor.');
   transferStatus.hidden=false;
   reviewCheck.hidden=!item.configured;
   refreshTransfer.hidden=!item.configured;
   startTransfer.hidden=true;
   await loadTransfer(revision);
   return;
  }
  reviewStatus.textContent=t('Bağlantı durumu alınıyor…');
  try{
   const report=await api('/admin/connection-health?company='+company.id);
   if(live()&&reviewRevision===revision)reviewStatus.textContent=report.items.find(entry=>entry.channel===item.name)?.message||t('Bağlantı durumu doğrulanamadı.');
  }catch(failure){if(live()&&reviewRevision===revision)reviewStatus.textContent=failure.message;}
 }
 async function move(index,{back=false}={}){
  if(index===step||moving||busy||apiEditor?.busy())return;
  moving=true;
  try{
   if(!await drafts.canLeave({withinDialog:true})||!live())return;
   if(index<0||index>=steps.length)panel.close();
   else{
    if(back)history.pop();
    else history.push(step);
    void show(index);
   }
  }finally{moving=false;}
 }
 const goBack=()=>move(history.at(-1)??-1,{back:true});
 function returnAfterApiSave(){
  if(!moving)setTimeout(()=>{if(live())void goBack();},0);
 }
 const close=()=>move(-1);
 panel.querySelector('[data-close]').onclick=close;
 panel.querySelector('[data-prev]').onclick=goBack;
 next.onclick=()=>move(step+1);
 refreshTransfer.onclick=async()=>{
  if(busy||!live())return;
  busy=true;refreshTransfer.disabled=true;
  try{await loadTransfer(reviewRevision);}
  finally{busy=false;refreshTransfer.disabled=false;}
 };
 reviewCheck.onclick=async()=>{
  if(!direct||!item.configured||busy||!live())return;
  busy=true;reviewCheck.disabled=true;
  reviewStatus.textContent=t('Bağlantı kontrol ediliyor…');
  try{
   const result=await api(endpoint,'POST',{action:'check'});
   if(live())reviewStatus.textContent=result.message;
  }catch(failure){if(live())reviewStatus.textContent=failure.message;}
  finally{busy=false;reviewCheck.disabled=false;}
 };
 startTransfer.onclick=async()=>{
  if(!direct||!item.configured||busy||!live())return;
  busy=true;startTransfer.disabled=true;
  try{
   const result=await api(endpoint,'POST',{action:'start',version:item.version});
   if(live()){paintTransfer(result.transfer);reviewStatus.textContent=result.message;}
  }catch(failure){if(live())reviewStatus.textContent=failure.message;}
  finally{busy=false;startTransfer.disabled=false;}
 };
 for(const control of panel.querySelectorAll('[data-go]'))control.onclick=()=>move(Number(control.dataset.go));
 panel.addEventListener('cancel',event=>{if(isDialogCancel(event,panel)){event.preventDefault();void close();}});
 policyForm.onsubmit=async event=>{
  event.preventDefault();
  if(busy||!live())return false;
  const selected=policyForm.elements.action.value,alert=policyForm.querySelector('[role=alert]');
  if(!selected)return false;
  busy=true;alert.textContent='';
  try{
   const result=await change(selected);
   if(direct&&live()){
    update(result);
    if(!item.selected)panel.close();
   }else{
    refreshNeeded=true;
    if(live())panel.close();
   }
   return true;
  }catch(failure){if(live())alert.textContent=failure.message;return false;}
  finally{busy=false;}
 };
 const closeWithParent=()=>{if(!dialog.open&&panel.open)panel.close();};
 dialog?.addEventListener('close',closeWithParent);
 panel.addEventListener('close',async()=>{
  dialog?.removeEventListener('close',closeWithParent);drafts.dispose();panel.remove();
  if(!current())return;
  if(refreshNeeded){
   try{await refresh();}catch(failure){showFeedback(failure.message,{kind:'error'});}
  }
  const card=dialog?.querySelector('[data-marketplace="'+item.provider+'"]');
  const action=button.hasAttribute('data-marketplace-api')?'[data-marketplace-api]':'[data-marketplace-configure]';
  const activeButton=button.isConnected&&!button.disabled?button:
   card?.querySelector(action+':not(:disabled)')||card?.querySelector('[data-marketplace-add]:not(:disabled)');
  queueMicrotask(()=>activeButton?.focus({preventScroll:true}));
 },{once:true});
 panel.canLeaveWorkspace=options=>!busy&&!moving&&!apiEditor?.busy()&&drafts.canLeave(options);
 document.body.append(panel);showDesktopDialog(panel,dialog);
 void show(initialStep);
 if(!direct){
  try{
   await mountSetupConnections(root,{company,markets:[item],current:live,onChange:()=>{refreshNeeded=true;void change(null);},onCredentialsSaved:returnAfterApiSave});
   const details=root.querySelector('[data-setup-provider]');if(details)details.open=true;
  }catch(failure){if(live())error.textContent=failure.message;}
 }
 return panel;
}
