import {escapeWebsite as esc,websiteMoney as money} from './website-format.js';
import {enabledStorefrontPayments,storefrontPaymentLabel} from './storefront-payment-methods.js';

export function websitePreviewMethods(site){
 if(!site.checkout?.enabled)return [];
 return enabledStorefrontPayments(site.shop).filter(method=>method!=='bankTransfer'||(site.checkout.accountName?.trim()&&site.checkout.iban?.trim()));
}

export function checkoutProducts(data,cart){
 const catalog=new Map(data.site.catalog.map(product=>[product.key,product]));
 return [...cart].flatMap(([key,quantity])=>{
  const product=catalog.get(key);
  return product?.priceCents>0?[{...product,quantity}]:[];
 });
}

export const websiteOrderStatus=Object.freeze({
 awaiting_transfer:'Havale bekleniyor',due_on_delivery:'Teslimatta tahsil edilecek',paid:'Tahsil edildi',cancelled:'İptal edildi',returned:'İade stoğa alındı',
});
const total=products=>products.reduce((sum,line)=>sum+line.priceCents*line.quantity,0);

export function websiteOrderReceipt(receipt){
 const transfer=receipt.transfer;
 return `<section class="web-wrap web-section web-checkout"><h1>Siparişiniz alındı</h1>
 <dl><dt>Sipariş numarası</dt><dd>${esc(receipt.reference)}</dd><dt>Ödeme yöntemi</dt><dd>${esc(storefrontPaymentLabel(receipt.method))}</dd>
 <dt>Toplam</dt><dd>${money(receipt.totalCents)}</dd><dt>Durum</dt><dd>${esc(websiteOrderStatus[receipt.status])}</dd></dl>
 ${transfer?`<h2>Havale/EFT bilgileri</h2><dl><dt>Hesap sahibi</dt><dd>${esc(transfer.accountName)}</dd><dt>IBAN</dt><dd>${esc(transfer.iban)}</dd><dt>Havale açıklaması</dt><dd>${esc(receipt.reference)}</dd></dl>`:''}
 <a class="web-button" href="#home">Ana sayfaya dön</a></section>`;
}

export function websiteCheckoutView(data,route,commerce){
 const products=checkoutProducts(data,commerce.cart);
 if(route==='receipt'&&commerce.receipt)return websiteOrderReceipt(commerce.receipt);
 if(!products.length)return '<section class="web-wrap web-section"><h1>Sepetim</h1><p>Sepetiniz boş.</p><a class="web-button" href="#catalog">Ürünleri incele</a></section>';
 const summary=`<p><strong>Toplam ${money(total(products))}</strong> · Teslimat dahil</p>`;
 if(route!=='checkout'){
  return `<section class="web-wrap web-section web-checkout"><h1>Sepetim</h1><ul class="web-cart-lines">${products.map(p=>`<li>
   <a href="#product/${esc(p.key)}">${esc(p.title)}</a><label>Adet <input type="number" min="1" max="99" data-web-quantity="${esc(p.key)}" value="${p.quantity}"></label>
   <strong>${money(p.priceCents*p.quantity)}</strong><button class="web-button" data-web-remove="${esc(p.key)}">Çıkar</button></li>`).join('')}</ul>
   ${summary}<a class="web-button" href="#checkout">Siparişi tamamla</a></section>`;
 }
 return `<section class="web-wrap web-section web-checkout"><h1>Siparişi tamamla</h1>${summary}
 <form data-web-order-form>
  <fieldset><legend>Teslimat bilgileri</legend><div class="web-checkout-address">
   <label>Ad soyad <input name="name" autocomplete="name" required maxlength="120"></label>
   <label>Telefon <input name="phone" type="tel" autocomplete="tel" required maxlength="24"></label>
   <label>E-posta <input name="email" type="email" autocomplete="email" required maxlength="160"></label>
   <label>İl <input name="city" autocomplete="address-level1" required maxlength="80"></label>
   <label>İlçe <input name="district" autocomplete="address-level2" required maxlength="80"></label>
   <label>Adres <textarea name="address" autocomplete="street-address" required maxlength="500" rows="3"></textarea></label>
  </div></fieldset>
  <fieldset><legend>Ödeme yöntemi</legend>${commerce.methods.map((method,index)=>`<label class="web-checkout-option"><input name="method" type="radio" value="${esc(method)}" ${index===0?'checked':''} required> ${esc(storefrontPaymentLabel(method))}</label>`).join('')}</fieldset>
  <details class="web-checkout-terms"><summary>Sipariş koşulları</summary><p>${esc(data.site.checkout?.terms||'')}</p></details>
  <label class="web-checkout-option"><input type="checkbox" name="accepted" required> Sipariş koşullarını okudum ve kabul ediyorum.</label>
  ${commerce.preview?'<p>Önizleme · Sipariş kaydı oluşturulmaz.</p>':''}
  <button class="web-button" type="submit" ${commerce.preview?'disabled':''}>Ödeme yükümlülüğüyle sipariş ver</button>
  <a href="#cart">Sepete dön</a><p role="alert" data-web-order-status></p>
 </form></section>`;
}
