const earlyStyles=['/transition-policy.css','/management-screen.css','/product-workspace.css','/inventory.css','/inventory-mobile.css','/city-products.css','/customer-setup.css','/document-print.css','/shipment-document-preview.css','/mobile-permission.css','/chat.css','/sales-period-metrics.css','/light-theme.css','/parliament-theme.css','/portal-disclosure.css','/account-directory-layout.css','/role-permission-dialog.css','/document-toolbar.css','/selected-navigation.css','/company-settings-layout.css'];
import {bindSelectionCaptions} from './selection-captions.js';
import {bindCompanyLogoFrames} from './company-logo-frame.js';

/** Warm presentation assets before a user can open their first dialog. */
export function preparePortalStyles(doc=globalThis.document){
 if(!doc?.head)return Promise.resolve();
 bindSelectionCaptions(doc);
 bindCompanyLogoFrames(doc);
 const linked=new Set(Array.from(doc.querySelectorAll('link[rel=stylesheet]'),link=>new URL(link.href,doc.baseURI).pathname));
 for(const href of earlyStyles)if(!linked.has(href)){
  linked.add(href);
  const link=doc.createElement('link');link.rel='stylesheet';link.href=href;doc.head.append(link);
 }
 const pending=[...doc.querySelectorAll('link[rel=stylesheet]')].filter(link=>!link.sheet).map(link=>new Promise(resolve=>{
  const finish=()=>{clearTimeout(timer);link.removeEventListener('load',finish);link.removeEventListener('error',finish);resolve();};
  const timer=setTimeout(finish,2500);link.addEventListener('load',finish,{once:true});link.addEventListener('error',finish,{once:true});
 }));
 return Promise.all(pending);
}
