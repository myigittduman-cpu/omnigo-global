import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {html,t,text} from './i18n.js';
import {notificationDetailShell} from './notification-detail.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {esc} from './ui.js';

const adminRoute='/admin/orders/trendyol-cargo';
const clean=value=>String(value??'').trim();
const mismatch=()=>new Error(t('Paket veya barkod güncel değil. Yazdırmadan önce kargo fişlerini yenileyin.'));
const samePackage=(value,target)=>clean(value?.packageId)===target.packageId&&clean(value?.orderNumber)===target.orderNumber;
const keyFor=({orderNumber,packageId})=>JSON.stringify([orderNumber,packageId]);

export function trendyolPackages(rows){
 const unique=new Map();
 for(const row of rows){
  if(row.provider!=='Trendyol')continue;
  const orderNumber=clean(row.orderNumber);
  if(!orderNumber||!row.shippingLabels?.length||row.draft||row.cancelled||row.customerReadOnly)throw mismatch();
  for(const label of row.shippingLabels){
   const target={shipmentId:row.id,orderNumber,packageId:clean(label.packageId),barcode:clean(label.value),carrier:clean(label.carrier)};
   const key=keyFor(target),previous=unique.get(key);
   if(!target.packageId||previous&&(previous.barcode!==target.barcode||previous.carrier!==target.carrier))throw mismatch();
   if(!previous)unique.set(key,target);
  }
 }
 return [...unique.values()];
}

export function cargoChoices(state,target,live){
 if(state.user?.role!=='admin'||state.demo||!samePackage(live,target)||live.pending!==false||live.canChangeTrendyolCargo!==true||!live.version||!Array.isArray(live.choices))return [];
 return live.choices.filter(item=>clean(item?.code)&&clean(item?.name));
}

export function currentBarcode(target,live){
 return samePackage(live,target)&&live.pending===false&&target.barcode!==''&&clean(live.barcode)===target.barcode&&
  (!target.carrier||clean(live.carrier)===target.carrier);
}

async function checkPackage(state,token,target,signal){
 if(!sameWorkspace(state,token)||!['admin','client'].includes(state.user?.role))throw mismatch();
 const query=new URLSearchParams({company:token.company,orderNumber:target.orderNumber,packageId:target.packageId});
 const admin=state.user.role==='admin';
 if(!admin){
  if(!Number.isSafeInteger(target.shipmentId)||target.shipmentId<1)throw mismatch();
  query.set('shipmentId',target.shipmentId);query.set('print','1');
 }
 const result=await api((admin?adminRoute:'/trendyol-cargo/print-check')+'?'+query,'GET',undefined,{signal});
 if(!sameWorkspace(state,token)||!samePackage(result,target))throw mismatch();
 return result;
}

export async function verifyTrendyolPrint(state,rows,token=workspaceToken(state)){
 for(const target of trendyolPackages(rows)){
  const live=await checkPackage(state,token,target);
  if(!currentBarcode(target,live))throw mismatch();
 }
}

function packagePanel(state,target,live,index){
 const options=cargoChoices(state,target,live);
 return html`<section class="health-card">
  <dl class="notification-detail-fields">
   <div><dt>Sipariş no</dt><dd>${esc(target.orderNumber)}</dd></div>
   <div><dt>Paket no</dt><dd>${esc(target.packageId)}</dd></div>
   <div><dt>Kargo firması</dt><dd>${esc(live.carrier||'—')}</dd></div>
   <div><dt>Barkod</dt><dd>${live.pending?'—':esc(live.barcode||'—')}</dd></div>
  </dl>
  ${options.length?html`<div class="form-grid"><label>Yeni kargo firması<select data-carrier="${index}"><option value="">Seçin</option>${options.map(item=>html`<option value="${esc(item.code)}">${esc(item.name)}</option>`).join('')}</select></label>
  <div class="dialog-actions"><button type="button" class="btn" data-change-carrier="${index}" disabled>Kargo firmasını değiştir</button></div></div>`:''}
 </section>`;
}

/** Present live package choices without changing any saved label on the client. */
export async function openTrendyolCargo({state,rows,current,print,refresh,printable,preview}){
 const token=workspaceToken(state),shell=notificationDetailShell(state,token,t('Trendyol · Kargo etiketi'),'event-notification-dialog cargo-label-dialog');
 const active=()=>shell.active()&&current();
 try{
  const targets=trendyolPackages(rows),live=[];
  if(!targets.length)throw mismatch();
  for(const target of targets){
   if(!active())return;
   live.push(await checkPackage(state,token,target,shell.signal));
  }
  if(!active())return;
  const valid=targets.every((target,i)=>currentBarcode(target,live[i]));
  const pending=live.some(item=>item.pending);
  const canPrint=valid&&printable;
  shell.show(html`<div class="notification-detail-summary"><p>${pending?t('Trendyol yeni barkodu henüz doğrulamadı. Eski etiketi kullanmayın.'):!valid?mismatch().message:!printable?t('Adres veya etiket bilgileri eksik.'):t('Kargo fişi · A4 yatay')}</p></div>
   ${targets.map((target,index)=>packagePanel(state,target,live[index],index)).join('')}
   <div class="dialog-actions">${canPrint?html`<button class="btn primary" type="button" data-label-print disabled>Etiketi yazdır</button>`:html`<button class="btn" type="button" data-refresh-cargo>Fişleri yenile</button>`}</div>`);
  shell.body.querySelector('[data-refresh-cargo]')?.addEventListener('click',()=>{if(active()){shell.dialog.close();void refresh();}});
  shell.body.querySelector('[data-label-print]')?.addEventListener('click',()=>{
   if(!active())return;
   shell.dialog.close();print();
  });
  void preview(shell,canPrint);
  for(const button of shell.body.querySelectorAll('[data-change-carrier]')){
   const index=Number(button.dataset.changeCarrier),target=targets[index],info=live[index];
   const select=shell.body.querySelector(`[data-carrier="${index}"]`);
   select.onchange=()=>{button.disabled=!select.value;};
   button.onclick=async()=>{
    const choice=cargoChoices(state,target,info).find(item=>item.code===select.value);
    if(!choice||!active())return;
    const company=state.companies?.find(item=>Number(item.id)===Number(token.company))?.name;
    if(!await confirmAction(text`${target.orderNumber} numaralı siparişin ${target.packageId} paketini ${choice.name} firmasına geçirmek istiyor musunuz? Trendyol barkodu yenileyebilir. Eski etiketi kullanmayın.`,
     {heading:t('Kargo firması değişikliği'),scope:company||'Trendyol',approveLabel:t('Değişikliği onayla')}))return;
    if(!active()||state.user?.role!=='admin'||select.value!==choice.code)return;
    shell.show(html`<p role="status">Taşıyıcı ve yeni barkod Trendyol’dan doğrulanıyor…</p>`);
    try{
     const result=await api(adminRoute+'?company='+encodeURIComponent(token.company),'POST',{
      orderNumber:target.orderNumber,packageId:target.packageId,version:info.version,cargoProvider:choice.code,confirm:true
     },{confirmed:true});
     if(!active())return;
     const verified=result.confirmed===true&&samePackage(result,target)&&clean(result.barcode)&&clean(result.carrier);
     shell.show(html`<div class="notification-detail-summary"><p role="status">${verified?t('Trendyol yeni taşıyıcıyı ve barkodu doğruladı.'):t('Değişiklik doğrulanamadı. Eski etiketi kullanmayın. Yeni bir işlem yapmadan önce paketi tekrar kontrol edin.')}</p></div>
      ${verified?packagePanel(state,target,result,index):''}<p>Güncel etiketi kargo fişlerinden yeniden açın.</p>`);
    }catch(error){
     if(active())shell.show(html`<p role="alert">${esc(error.message)} Eski etiketi kullanmayın. Tekrar denemeden önce paketi kontrol edin.</p>`);
    }finally{if(current()&&sameWorkspace(state,token))await refresh();}
   };
  }
 }catch(error){shell.fail(error);if(active())void preview(shell,false);}
}
