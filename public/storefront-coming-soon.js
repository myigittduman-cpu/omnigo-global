import {html} from './i18n.js';

export function storefrontComingSoon(){
 if(typeof document!=='undefined'&&!document.querySelector('link[data-storefront-coming-soon-style]')){
  const style=document.createElement('link');
  style.rel='stylesheet';
  style.href='/storefront-coming-soon.css';
  style.dataset.storefrontComingSoonStyle='';
  document.head.append(style);
 }
 return html`<section class="panel site-coming-soon" aria-labelledby="site-coming-soon-title">
  <div class="site-coming-soon-world" aria-hidden="true">
   <span class="site-coming-soon-grid"></span>
  </div>
  <img class="site-coming-soon-logo" src="/assets/omnigo-logo.png" alt="Omnigo Global" width="190" height="107">
  <h2 id="site-coming-soon-title">Çok yakında</h2>
 </section>`;
}
