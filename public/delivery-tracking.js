export function bindDeliveryTracking(root=document,request=globalThis.fetch.bind(globalThis)){
 const form=root.querySelector('#tracking-form');if(!form)return;
 const input=form.elements.code,button=form.querySelector('button[type="submit"]');
 const feedback=root.querySelector('#tracking-feedback'),result=root.querySelector('#tracking-result');
 let busy=false;
 // Sorgu yalnız Enter/düğmeyle gönderilir; yazarken istek veya öneri üretilmez.
 form.addEventListener('submit',async event=>{
  event.preventDefault();if(busy||!form.reportValidity())return;
  const code=input.value;
  if(!/^[0-9]{8}$/.test(code)){feedback.textContent='Teslimat kodunu 8 rakam olarak girin.';return;}
  busy=true;button.disabled=true;form.setAttribute('aria-busy','true');result.hidden=true;
  feedback.textContent='Teslimat bilgisi sorgulanıyor…';
  try{
   const response=await request('/api/delivery-tracking',{method:'POST',credentials:'omit',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({code})});
   const data=await response.json();
   if(!response.ok)throw new Error(data.error||'Teslimat bilgisi alınamadı. Lütfen tekrar deneyin.');
   if(data.code!==code||typeof data.statusLabel!=='string')throw new Error('Teslimat bilgisi doğrulanamadı.');
   root.querySelector('#result-code').textContent=data.code;
   root.querySelector('#result-status').textContent=data.statusLabel;
   result.dataset.status=data.status;result.hidden=false;feedback.textContent='';
  }catch(error){feedback.textContent=error instanceof TypeError?'Bağlantı kurulamadı. Lütfen tekrar deneyin.':error.message;}
  finally{busy=false;button.disabled=false;form.removeAttribute('aria-busy');}
 });
}

if(typeof document!=='undefined')bindDeliveryTracking();
