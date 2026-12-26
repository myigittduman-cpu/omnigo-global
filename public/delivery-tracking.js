const descriptions={
 pending:'Teslimatınız sevkiyat için bekliyor.',
 shipped:'Gönderiniz teslimat adresine doğru yola çıktı.',
 delivered:'Gönderinizin teslim edildiği kaydedildi.',
 review:'Teslimat durumunuz netleştiğinde bu ekrandan kontrol edebilirsiniz.',
 mixed:'Gönderinizdeki ürünler farklı teslimat aşamalarında.',
 returned:'Gönderiniz için iade kaydı oluşturuldu.',
 cancelled:'Bu gönderi için teslimat işlemi iptal edildi.',
 undelivered:'Teslimat tamamlanamadı. Ayrıntılar için satıcınızla iletişime geçebilirsiniz.'
};
function showSummary(root,box,summary){
 if(!box)return;
 box.replaceChildren();
 box.hidden=true;
 if(!summary?.recipient||!Array.isArray(summary.products))return;
 const add=(parent,tag,text)=>{
  const node=root.createElement(tag);
  node.textContent=text;
  parent.append(node);
  return node;
 };
 add(box,'h3','Alıcı bilgileri');
 const info=add(box,'dl','');
 for(const [key,label] of Object.entries({name:'Ad soyad',phone:'Telefon',identity:'T.C. kimlik no',address:'Adres'})){
  if(!summary.recipient[key])continue;
  add(info,'dt',label);
  add(info,'dd',summary.recipient[key]);
 }
 add(box,'h3','Sipariş içeriği');
 const list=add(box,'ul','');
 for(const product of summary.products){
  const row=add(list,'li','');
  add(row,'span',product.title);
  add(row,'strong',product.quantity+' adet');
 }
 if(!list.children.length)add(list,'li','Ürün bilgisi bulunamadı.');
 box.hidden=false;
}

export function bindDeliveryTracking(root=document,request=globalThis.fetch.bind(globalThis)){
 const form=root.querySelector('#tracking-form');if(!form)return;
 const slug=root.location?.pathname.split('/')[1];
 const stores=new Map([['vizyona','Vizyona'],['fiestaankastre','Fiesta Ankastre'],['terzioglushop','Terzioğlu Shop']]);
 const store=stores.get(slug);
 if(store){
  const link=root.querySelector('.tracking-logo'),img=link.querySelector('img');
  if(slug==='vizyona')root.querySelector('.tracking-note strong').textContent='Alıcı bilgileri maskelenerek gösterilir.';
  link.href='/'+slug;
  link.setAttribute('aria-label',store+' teslimat takibi');
  img.alt=store;
  img.onerror=()=>{link.textContent=store;};
  img.src='/assets/store-logo/'+slug;
  root.title='Teslimat Takibi · '+store;
  root.querySelector('.tracking-home').firstChild.textContent='Omnigo Global ';
 }
 const input=form.elements.code,button=form.querySelector('button[type="submit"]');
 const feedback=root.querySelector('#tracking-feedback'),result=root.querySelector('#tracking-result');
 const summary=root.querySelector('#tracking-summary');
 const steps=[...result.querySelectorAll('li')];
 const codeField=root.querySelector('#result-code'),statusField=root.querySelector('#result-status');
 const detail=root.querySelector('#result-detail');
 root.querySelector('#new-query').onclick=()=>result.close('new');
 root.querySelector('#close-result').onclick=()=>result.close();
 result.addEventListener('close',()=>{
  showSummary(root,summary,null);
  codeField.textContent=statusField.textContent=detail.textContent='';
  if(result.returnValue==='new')input.value='';
  input.focus();input.select();
 });
 let busy=false;
 // Sorgu yalnız Enter/düğmeyle gönderilir; yazarken istek veya öneri üretilmez.
 form.addEventListener('submit',async event=>{
  event.preventDefault();if(busy||!form.reportValidity())return;
  const code=input.value;
  if(!/^[0-9]{8}$/.test(code)){feedback.textContent='Teslimat kodunu 8 rakam olarak girin.';return;}
  busy=true;button.disabled=true;form.setAttribute('aria-busy','true');input.readOnly=true;
  feedback.textContent='Teslimat bilgisi sorgulanıyor…';
  try{
   const response=await request('/api/delivery-tracking'+(store?'/'+slug:''),{method:'POST',credentials:'omit',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({code})});
   const data=await response.json();
   if(!response.ok)throw new Error(data.error||'Teslimat bilgisi alınamadı. Lütfen tekrar deneyin.');
   if(data.code!==code||typeof data.statusLabel!=='string')throw new Error('Teslimat bilgisi doğrulanamadı.');
   const stage=['pending','shipped','delivered'].indexOf(data.status);
   steps.forEach((step,i)=>{
    step.classList.toggle('passed',i<stage);
    if(i===stage)step.setAttribute('aria-current','step');else step.removeAttribute('aria-current');
   });
   result.querySelector('ol').hidden=stage<0;
   codeField.textContent=code;
   statusField.textContent=data.statusLabel;
   detail.textContent=Object.hasOwn(descriptions,data.status)?descriptions[data.status]:'Durum son teslimat kaydına göre gösterilir.';
   showSummary(root,summary,slug==='vizyona'?data.summary:null);
   result.dataset.status=data.status;
   feedback.textContent='';
   result.returnValue='';
   result.showModal();
   result.scrollTop=0;
  }catch(error){feedback.textContent=error instanceof TypeError?'Bağlantı kurulamadı. Lütfen tekrar deneyin.':error.message;}
  finally{input.readOnly=false;busy=false;button.disabled=false;form.removeAttribute('aria-busy');}
 });
}

if(typeof document!=='undefined')bindDeliveryTracking();
