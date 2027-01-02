export const labels=Object.freeze({
  "login": "Giriş yap",
  "register": "Kayıt ol",
  "profile": "Hesabım",
  "reset": "Şifremi yenile",
  "logout": "Çıkış yap",
  "forgot": "Şifremi unuttum",
  "remember": "Beni hatırla",
  "save": "Bilgilerimi kaydet",
  "code": "Kod gönder",
  "verify": "Doğrulama kodu",
  "mail": "E-posta",
  "name": "Ad soyad",
  "phone": "Telefon",
  "password": "Şifre",
  "newPassword": "Yeni şifre",
  "favorites": "Favorilerim",
  "compare": "Karşılaştır",
  "contact": "İletişim",
  "cart": "Sepetim",
  "search": "Hangi ürünü aramıştınız?",
  "more": "Tümünü gör",
  "add": "Sepete ekle",
  "restock": "Stoğa gelince haber ver",
  "quote": "Fiyat için bilgi alın",
  "summary": "Sipariş özeti",
  "subtotal": "Ara toplam",
  "shipping": "Kargo",
  "discount": "İndirim",
  "total": "Toplam",
  "coupon": "Kupon kodu",
  "city": "İl",
  "district": "İlçe",
  "address": "Adres",
  "retry": "Tekrar kontrol et",
  "productInfo": "Ürün bilgileri",
  "description": "Açıklama"
});

export function applyTerms(entries) {
  const phrases=new Map(entries.filter(r=>Object.hasOwn(labels,r.label)).map(r=>[labels[r.label],r.value]));
  if(!phrases.size)return;
  const selector='.web-header .tool span,.web-header .search input,footer a[href^="#"],#fa-account label,#fa-account button,#fa-account-title,button[data-action],a.more,button[data-inquiry] span,.detail summary,[data-web-order-form] :is(h2,label,button,[data-quote] span:first-child)';
  const done=new WeakSet();
  const update=element=>{
    if(done.has(element))return;
    done.add(element);
    for(const child of element.childNodes){
      if(child.nodeType!==3)continue;
      const name=child.textContent.trim();
      if(phrases.has(name))child.textContent=child.textContent.replace(name,()=>phrases.get(name));
    }
    for(const attr of ['aria-label','placeholder','title']){
      const current=element.getAttribute(attr);
      if(phrases.has(current))element.setAttribute(attr,phrases.get(current));
    }
  };
  const scan=root=>{
    if(root.nodeType!==1)return;
    if(root.matches(selector))update(root);
    root.querySelectorAll(selector).forEach(update);
  };
  scan(document.body);
  new MutationObserver(changes=>{
    for(const change of changes)change.addedNodes.forEach(scan);
  }).observe(document.body,{childList:true,subtree:true});
}
