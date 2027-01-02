'use strict';

// Only pass published campaign references, never arbitrary query data or credentials.
function tagCheckout(url,incoming,modules){
 for(const [name,group,field,max] of [['campaign','tracking','code',32],['utm_source','ads','source',80]]){
  const value=incoming.get(name);
  if(value&&value.length<=max&&modules?.[group]?.some(row=>row[field]===value))url.searchParams.set(name,value);
 }
}
function cartExtras(m,state,total,compact=false){
 const modules=m.s.modules||{},threshold=modules.freeShipping?.[0]?.threshold;
 if(!state.cart.size||!Number.isSafeInteger(total)||total<1)return '';
 const used=new Set(state.cart.keys());
 const suggestions=(keys,title)=>{
  if(compact)return '';
  const items=[];
  for(const key of keys){
   const product=m.items.get(key);
   if(!product||used.has(key)||product.soldOut||!(product.priceCents>0)||m.data.stockFlags?.[key]!==true)continue;
   used.add(key);items.push(product);
   if(items.length===5)break;
  }
  return items.length?'<section class="wrap group"><h2>'+e(title)+'</h2>'+grid(m,items)+'</section>':'';
 };
 let info='',extra='';
 if(Number.isSafeInteger(threshold)&&threshold>0){
  const left=threshold-total;
  info='<p role="status" class="fa-shipping-target">'+(left>0?'Ücretsiz kargo için kalan tutar <strong>'+money(left)+'</strong>':'Ücretsiz kargo eşiğine ulaştınız.')+'</p>';
  if(!compact&&left>0){
   const closest=m.products.filter(p=>p.priceCents>=left).sort((a,b)=>a.priceCents-b.priceCents);
   extra=suggestions(closest.map(p=>p.key),'Ücretsiz kargoya tamamlayın');
  }
 }
 if(compact)return info;
 const today=new Date().toLocaleDateString('sv-SE',{timeZone:'Europe/Istanbul'});
 const active=row=>(!row.start||today>=row.start)&&(!row.end||today<=row.end);
 for(const [key,label] of [['checkoutProducts','Ödeme öncesi fırsatlar'],['cartProducts','Sepetinize özel ürünler']]){
  if(modules[key]?.length)extra+=suggestions(modules[key].filter(active).map(r=>r.product),label);
 }
 if(modules.cartProducts?.some(active))extra+=suggestions(state.viewed||[],'Son inceledikleriniz');
 return info+extra;
}

function storefront(text,once){
 text=once(text," url.searchParams.set('basket',lines.join('~'));",
  " url.searchParams.set('basket',lines.join('~'));\n tagCheckout(url,new URL(location.href).searchParams,model.s.modules);");
 text=once(text,' const result=view(model,hash,state);',
  " const result=view(model,hash,state);\n if(result.kind==='product'&&model.items.has(result.id)&&model.s.modules?.cartProducts?.length)state.viewed=[result.id,...(state.viewed||[]).filter(k=>k!==result.id)].slice(0,12);");
 return text+'\n'+tagCheckout.toString()+'\n';
}
function listing(text,once){
 text=once(text,'export function selections(m,kind,state){',cartExtras.toString()+'\nexport function selections(m,kind,state){');
 text=once(text,'</div></div></section>'+'\u0060;\n}\nexport function drawer',
  '</div></div></section>\u0060+cartExtras(m,state,total);\n}\nexport function drawer');
 text=once(text," '<div class=\"drawer-end\">'+link('#'+kind,",
  " (kind==='cart'?cartExtras(m,state,list.reduce((sum,p)=>sum+p.priceCents*state.cart.get(p.key),0),true):'')+\n '<div class=\"drawer-end\">'+link('#'+kind,");
 return text;
}

function campaignPreview(form,tool,catalog){
 const types=['cartProducts','checkoutProducts','offers','itemDiscount','transferDiscount','pickupDiscount','freeShipping','limits'];
 if(!types.includes(tool))return;
 const hint=document.createElement('p');
 hint.setAttribute('role','status');
 const value=key=>form.elements.namedItem(key)?.value||'';
 const active=()=>{
  const today=new Date().toLocaleDateString('sv-SE',{timeZone:'Europe/Istanbul'});
  if(value('end')&&value('start')>value('end'))return 'Bitiş tarihi başlangıçtan önce olamaz.';
  if(value('start')>today)return 'Henüz başlamadı.';
  if(value('end')&&value('end')<today)return 'Süresi doldu.';
  return 'Tarih aralığı uygun.';
 };
 const draw=()=>{
  if(tool==='cartProducts'||tool==='checkoutProducts'){
   hint.textContent=active()+' Tarihler Türkiye saatine göre uygulanır. Boş tarih sınır koymaz.';return;
  }
  const item=catalog.find(p=>p.key===value('product'));
  const threshold=Math.round(Number(value('threshold'))*100),rate=Number(value('rate'));
  const product=item?item.sku+' · ':'';
  if(tool==='limits'){hint.textContent=product+'Sipariş başına en fazla '+(value('limit')||'—')+' adet';return;}
  if(tool==='freeShipping'){hint.textContent='Kargo eşiği · '+money(threshold);return;}
  const base=tool==='itemDiscount'?item?.priceCents:threshold;
  const fixed=form.elements.namedItem('fixedCents');
  if(tool==='itemDiscount'&&fixed){
   const cents=Math.round(Number(fixed.value)*100);
   const invalid=Boolean(fixed.value)===Boolean(value('rate'))||fixed.value&&cents<1;
   fixed.setCustomValidity(invalid?'Yalnızca bir indirim girin. Yüzde veya sabit TL seçebilirsiniz.':'');
   if(invalid){hint.textContent=fixed.validationMessage;return;}
   if(cents>0){
    hint.textContent=product+active()+' Ürün satırına bir kez '+money(cents)+' indirim uygulanır. Satır toplamı indirimden yüksek olmalı. Sepet alt sınırı · '+money(threshold);
    return;
   }
  }
  const example=base>0&&rate>0&&rate<=100?' Örnek indirim · '+money(Math.floor((base*rate+50)/100))+' ('+money(base)+' üzerinden).':'';
  hint.textContent=product+active()+example+(tool==='itemDiscount'?' Sepet alt sınırı · '+money(threshold):'')+' Taslak önizlemesi, diğer kampanyalar hariç.';
 };
 form.append(hint);form.addEventListener('input',draw,{signal:form._campaignController.signal});draw();
}
function panel({change,once}){
 change('website-desk.js',s=>{
  s=once(s,"row[key]!=null?money(row[key]):text","row[key]!=null&&row[key]!==''?money(row[key]):text");
  s=once(s,"row[key]==null?'':label(kind,row[key])","row[key]==null||row[key]===''?'':label(kind,row[key])");
  s=once(s,"rate:'İndirim (%)',","rate:'İndirim (%)',fixedCents:'Sabit indirim (TL, ürün satırı başına)',");
  s=once(s,"numeric&&value!=null?", "numeric&&value!=null&&value!==''?");
  s=once(s,"row[k]=t==='flag'?", "row[k]=t.endsWith('?')&&!v?'':t==='flag'?");
  s=once(s,'Number(v)*(priceScale[t]||1)',"Number(v)*(priceScale[t.replace('?','')]||1)");
  s=once(s,"   const summary=Object.entries(fields)", "   const summary=tool==='itemDiscount'?[label('product',row.product),row.title,row.fixedCents?money(row.fixedCents):'%'+row.rate].join(' · '):Object.entries(fields)");
  s=once(s,' const url=new URL(data.publicUrl,location.origin);'," const url=new URL('/',location.origin);");
  s=once(s,'  index=i;\n  const current=rows[i]||{};', '  index=i;\n  const current=rows[i]||{};\n  form._campaignController?.abort();');
  s=once(s,"  form.querySelector('input,select,textarea')?.focus();","  form._campaignController=new AbortController();\n  campaignPreview(form,tool,catalog);\n  form.querySelector('input,select,textarea')?.focus();");
  return s+'\n'+campaignPreview.toString()+'\n';
 });
}
module.exports={storefront,listing,panel,tagCheckout,cartExtras};
