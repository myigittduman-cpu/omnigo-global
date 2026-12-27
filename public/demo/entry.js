import './isolation.js';
import './app.js';
import {createAiButton} from '../omnigo-ai.js';
import {toast} from '../ui.js';
import {company,user} from './data.js';
import {access,deliveryMode} from './workspace-data.js';

const mode=deliveryMode?'delivery':'cargo';
document.querySelector('[data-demo-mode="'+mode+'"]')?.setAttribute('aria-current','page');

// Use the portal assistant with a single isolated store and the demo import map.
const assistantState={user,company:company.id,companies:[company],data:{company,workspaceAccess:access},view:'channels'};
const controls='#logout,[data-password-change] input,[data-password-change] button,[data-shipment-add],[data-shipment-undo],[data-shipment-restore],[data-shipment-edit-mode],[data-shipment-save],[data-shipment-status],[data-shipment-document],[data-shipment-status-select],[data-shipment-status-save],[data-shipment-delete],input[type="file"]';
function refreshDemoControls(){
 const account=document.querySelector('#app [data-home-hub] .home-account');
 if(account&&!account.querySelector('[data-omnigo-ai]'))account.append(createAiButton(assistantState));
 for(const control of document.querySelectorAll(controls)){
  control.disabled=true;
  control.title='Demo ekranında gerçek hesap veya belge değişikliği yapılamaz.';
  if(control.type==='password')control.placeholder='Demoda şifre girmeyin';
 }
 for(const link of document.querySelectorAll('a[href="/notification-settings.html"],a[href="/account-deletion.html"]'))link.remove();
}
document.addEventListener('click',event=>{
 const link=event.target.closest('a[href],[data-shortcut-mailbox]');
 if(!link||link.closest('.demo-banner'))return;
 const url=new URL(link.href||location.href,location.href);
 if(!link.matches('[data-shortcut-mailbox]')&&(url.protocol==='blob:'||url.origin===location.origin&&!url.pathname.startsWith('/api/')))return;
 event.preventDefault();
 event.stopImmediatePropagation();
 toast('Örnek mağazada dış hesaplara bağlanılmaz. Gerçek bir işlem yapılmadı.');
},true);
let scheduled=false;
const observer=new MutationObserver(()=>{
 if(scheduled)return;
 scheduled=true;
 requestAnimationFrame(()=>{scheduled=false;refreshDemoControls();});
});
refreshDemoControls();
observer.observe(document.body,{childList:true,subtree:true});
