import {esc} from './ui.js';
import {shopContext} from './storefront-shop-model.js';
import {shopHeader,shopFooter} from './storefront-shop-parts.js';
import {shopHome} from './storefront-shop-home.js';
import {shopCatalog,shopProductDetail,shopInformationPage,shopBrandsPage} from './storefront-shop-pages.js';
import {shopCartPage,shopCheckoutPage,shopAccountPage} from './storefront-shop-checkout.js';
export function shopSiteView(data,state){
 const ctx=shopContext(data),views={home:shopHome,catalog:shopCatalog,favorites:shopCatalog,product:shopProductDetail,page:shopInformationPage,brands:shopBrandsPage,cart:shopCartPage,checkout:shopCheckoutPage,account:shopAccountPage};
 const body=state.route==='complete'?`<section class="shop-wrap shop-section shop-complete"><h1>Deneme siparişiniz kaydedildi</h1><p>${esc(state.feedback)}</p><button class="shop-button" data-shop-all>Ürünlere dön</button></section>`:(views[state.route]||shopHome)(ctx,state);
 return shopHeader(ctx,state)+`<main class="shop-store-main">${state.feedback&&state.route!=='complete'?`<p class="shop-wrap shop-message" role="status">${esc(state.feedback)}</p>`:''}${body}</main>`+shopFooter(ctx)+`<button class="shop-back-top" data-shop-top aria-label="Sayfanın başına dön">Başa dön</button>`;
}
