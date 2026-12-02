import {bindWebsiteProjects} from './website-projects.js';
import {api} from './api.js';
import {loadingState,contentError} from './content-state.js';
import {customerCan} from './customer-access.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {storefrontResult} from './storefront-view.js';
import {openStorefrontEditor} from './storefront-editor.js';
import {openStorefrontPreview} from './storefront-preview.js';
import {prepareStorefrontWeb} from './storefront-web-link.js';
export const storefrontContent=()=>'<section class="storefront" data-storefront>'+loadingState('Site pilotu hazırlanıyor…')+'</section>';
export function bindStorefront(app,state){
 const root=app.querySelector('[data-storefront]');if(!root||root.pageRefresh||!customerCan(state,'storefront'))return;
 if(!document.querySelector('link[data-storefront-style]')){const css=document.createElement('link');css.rel='stylesheet';css.href='/storefront.css';css.dataset.storefrontStyle='';document.head.append(css);}
 if(!document.querySelector('link[data-storefront-shop-style]')){const css=document.createElement('link');css.rel='stylesheet';css.href='/storefront-shop-editor.css';css.dataset.storefrontShopStyle='';document.head.append(css);}
 const token=workspaceToken(state);let data,sequence=0;
 const current=()=>root.isConnected&&state.view==='storefront'&&sameWorkspace(state,token)&&customerCan(state,'storefront');
 if(state.data?.websiteBuilder===true){
  if(!document.querySelector('link[data-website-builder-style]')){const css=document.createElement('link');css.rel='stylesheet';css.href='/website-projects.css';css.dataset.websiteBuilderStyle='';document.head.append(css);}
  bindWebsiteProjects(root,state,current);
  root.addEventListener('click',async event=>{if(event.target.closest('[data-website-example]')&&state.user.role==='admin'){try{const value=await api('/storefront?company='+token.company);if(current())openStorefrontEditor(value,{company:token.company,current,onSaved:()=>root.pageRefresh()});}catch(e){root.insertAdjacentHTML('beforeend',contentError(e.message));}}});return;
 }
 const paint=value=>{if(!current())return;data=value;root.innerHTML=storefrontResult(value);};
 async function load(){const at=++sequence;try{const value=await api('/storefront?company='+token.company);if(current()&&at===sequence)paint(value);}catch(e){if(current()&&at===sequence)root.innerHTML=contentError(e.message);}}
 root.pageRefresh=load;
 root.addEventListener('click',event=>{if(!current()||!data)return;const create=event.target.closest('[data-site-create]'),resume=event.target.closest('[data-site-continue]');if((create&&!create.disabled&&data.version===0)||(resume&&!resume.disabled&&data.version>0))openStorefrontEditor(data,{company:token.company,current,onSaved:paint});if(event.target.closest('[data-site-preview]'))openStorefrontPreview(data,{company:token.company,current,onOrder:load});});
 root.addEventListener('click',async event=>{const button=event.target.closest('[data-site-web-open]');if(!button||button.disabled||!current()||!data?.version)return;button.disabled=true;let target;try{target=prepareStorefrontWeb(token.company);await target.open();}catch(error){target?.close();const {toast}=await import('./ui.js');toast(error.message);}finally{if(current())button.disabled=false;}});
 void load();
}
