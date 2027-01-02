// Customer sessions stay in the host-only HTTP cookie. The page only holds display fields.
(() => {
  'use strict';
  if (document.querySelector('#fa-account')) return;
  const dialog=document.createElement('dialog');
  dialog.id='fa-account';
  dialog.setAttribute('aria-labelledby','fa-account-title');
  document.body.append(dialog);
  let customer=null,mode='login',busy=false,sequence=0;
  const icon='<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2c0-7 16-7 16 0v2z"/></svg>';
  const titles={login:'Giriş yap',register:'Kayıt ol',profile:'Hesabım',reset:'Şifremi yenile'};
  const action=(name,label)=>'<button type="button" data-account="'+name+'">'+label+'</button>';
  const newlyFilled=new WeakMap();
  function mount() {
    const tools=document.querySelector('.web-header .tools');
    if(tools&&!tools.querySelector('.fa-member')){
      const holder=document.createElement('div');
      holder.className='fa-member';
      tools.querySelector('.cart')?.before(holder);
      if(!holder.isConnected) tools.prepend(holder);
    }
    const holder=tools?.querySelector('.fa-member');
    const state=customer?'profile':'login';
    if(holder&&holder.dataset.state!==state) {
      holder.dataset.state=state;
      holder.innerHTML='<button type="button" class="tool" aria-label="'+(customer?'Hesabım':'Giriş yap veya kayıt ol')+'" data-account="'+state+'">'+icon+'<span class="action-label">'+titles[state]+'</span></button>'+
        (customer?'':'<button type="button" class="tool fa-join" data-account="register"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><circle cx="9" cy="7" r="4"/><path d="M2 21v-2c0-7 14-7 14 0v2zM17 10h6m-3-3v6"/></svg><span>Kayıt ol</span></button>');
    }
    const form=document.querySelector('[data-web-order-form]');
    if(!form)return;
    for(const name of ['name','email','phone']) {
      const control=form.elements.namedItem(name);
      if(!control||document.activeElement===control)continue;
      const prior=newlyFilled.get(control);
      if(prior===undefined&&control.value||prior!==undefined&&control.value!==prior)continue;
      const value=customer?.[name]||'';
      if(control.value!==value) {control.value=value;newlyFilled.set(control,value);}
    }
  }
  async function api(action,fields={}) {
    const response=await fetch('/api/shop-account',{method:'POST',credentials:'same-origin',cache:'no-store',
      redirect:'error',headers:{'Content-Type':'application/json'},body:JSON.stringify({...fields,action}),signal:AbortSignal.timeout(27000)});
    const result=await response.json().catch(()=>null);
    if(!response.ok||!result)throw Error(result?.error||'İşlem tamamlanamadı. Lütfen tekrar deneyin.');
    return result;
  }
  function show(target) {
    if(busy)return;
    mode=target;
    const profile=mode==='profile',register=mode==='register',challenge=register||mode==='reset';
    if(profile&&!customer)return show('login');
    dialog.dataset.mode=mode;
    const caption=profile?'Bilgilerimi kaydet':titles[mode];
    const passwordLabel=mode==='reset'?'Yeni şifre':'Şifre';
    dialog.innerHTML='<div class="drawer-title"><h2 id="fa-account-title" tabindex="-1">'+titles[mode]+'</h2>'+
      '<button type="button" data-account="close" aria-label="Kapat"><svg width="21" height="21" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M5 5l14 14M5 19 19 5"/></svg></button></div>'+
      '<div class="fa-account-body"><form method="dialog" autocomplete="off">'+
      (profile||register?'<label>Ad soyad<input name="name" minlength="2" maxlength="120" required></label><label>Telefon (isteğe bağlı)<input name="phone" type="tel" maxlength="24"></label>':'')+
      '<label class="fa-member-email">E-posta<input name="email" type="email" maxlength="160" required '+(profile?'readonly':'')+'></label>'+
      (challenge?'<div class="fa-code"><label>Doğrulama kodu<input name="code" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required></label>'+action('code','Kod gönder')+'</div>':'')+
      (profile?'':'<div class="fa-secret"><label for="fa-password">'+passwordLabel+(challenge?' <small>(en az 10 karakter)</small>':'')+'</label><div class="fa-password"><input id="fa-password" name="password" type="password" autocomplete="new-password" minlength="10" maxlength="72" required>'+action('reveal','Göster')+'</div></div>')+
      (register?'<label class="fa-agree"><input type="checkbox" name="accepted" required>Fiesta Ankastre’de bu bilgilerle müşteri hesabı açmak istiyorum.</label>':'')+
      (mode==='login'?'<div class="fa-options"><label class="fa-agree"><input type="checkbox" name="remember">Beni hatırla</label>'+action('reset','Şifremi unuttum')+'</div>':'')+
      '<div class="fa-member-notice" role="status"></div><button class="gold fa-submit" type="submit">'+caption+'</button></form>'+
      '<div class="fa-account-links">'+(profile?action('reset','Şifremi yenile')+action('logout','Çıkış yap'):mode==='login'?'Hesabınız yok mu?'+action('register','Kayıt ol'):action('login','Giriş yap')+(mode==='reset'?action('register','Kayıt ol'):''))+'</div></div>';
    for(const field of dialog.querySelectorAll('input')){
      // Chromium may ignore form-level autocomplete for saved credentials.
      field.autocomplete=field.type==='password'?'new-password':'off';
      if(!profile && field.type!=='checkbox'){
        const clearImplicitFill=()=>{
          if(!dialog.querySelector('input:focus') && field.matches(':autofill'))field.value='';
        };
        field.addEventListener('animationstart',clearImplicitFill);
        field.addEventListener('focus',()=>field.removeEventListener('animationstart',clearImplicitFill),{once:true});
      }
      field.spellcheck=false;
      field.setAttribute('autocorrect','off');
      if(field.name!=='name')field.setAttribute('autocapitalize','none');
    }
    if(customer&&profile)for(const key of ['name','email','phone']){
      const input=dialog.querySelector('[name="'+key+'"]');
      if(input)input.value=customer[key]||'';
    }
    if(!dialog.open)dialog.showModal();
    dialog.scrollTop=0;
    dialog.querySelector('h2').focus({preventScroll:true});
  }
  async function submit(op) {
    if(busy)return;
    const form=dialog.querySelector('form');
    const fields=Object.fromEntries(new FormData(form));
    if(op==='code'&&!form.elements.namedItem('email').reportValidity())return;
    const status=dialog.querySelector('.fa-member-notice');
    const token=++sequence;
    const payload=op==='code'?{email:fields.email,purpose:mode}:op==='logout'?{}:{...fields,accepted:fields.accepted==='on',remember:op==='login'&&fields.remember==='on'};
    busy=true;
    status.textContent=op==='code'?'Kod gönderiliyor…':'İşlem sürüyor…';
    for(const node of dialog.querySelectorAll('input,button:not([data-account=close])'))node.disabled=true;
    try {
      const result=await api(op,payload);
      if(token!==sequence)return;
      if(op==='code'){
        status.textContent='Kod e-posta adresinize gönderildi. 10 dakika içinde girin.';
        dialog.querySelector('[data-account=code]').textContent='Yeniden gönder';
      }else {
        customer=result.customer;
        mount();
        if(op==='logout')dialog.replaceChildren();
        if(op==='profile')status.textContent='Bilgileriniz kaydedildi.';
        else if(dialog.open)dialog.close();
      }
    }catch(error){
      if(op==='logout'){status.textContent='Çıkış doğrulanamadı. Bağlantınızı kontrol edip tekrar deneyin.';return;}
      status.textContent=error instanceof TypeError?'Bağlantınızı kontrol edip tekrar deneyin.':error.message;
    }finally{
      busy=false;
      for(const node of dialog.querySelectorAll('input,button'))node.disabled=false;
      if(op==='code'&&dialog.open)dialog.querySelector('[name=code]')?.focus({preventScroll:true});
    }
  }
  dialog.addEventListener('submit',event=>{event.preventDefault();void submit(mode);});
  dialog.addEventListener('close',()=>{if(!dialog.open)dialog.replaceChildren();});
  window.addEventListener('pagehide',()=>{if(dialog.open)dialog.close();dialog.replaceChildren();});
  document.addEventListener('click',event=>{
    const button=event.target.closest('[data-account]');
    if(!button){
      if(event.target===dialog) {
        const r=dialog.getBoundingClientRect();
        if(event.clientX<r.left||event.clientX>r.right||event.clientY<r.top||event.clientY>r.bottom)dialog.close();
      }
      return;
    }
    event.preventDefault();
    const target=button.dataset.account;
    if(target==='close')return dialog.close();
    if(target==='code'||target==='logout')return void submit(target);
    if(target==='reveal'){
      const input=dialog.querySelector('[name=password]');
      input.type=input.type==='text'?'password':'text';
      button.textContent=input.type==='text'?'Gizle':'Göster';
    }else if(Object.hasOwn(titles,target))show(target);
  });
  async function refresh() {
    if(busy||dialog.open)return;
    const token=++sequence;
    try{const result=await api('current');if(token===sequence){customer=result.customer;mount();}}
    catch{if(token===sequence){customer=null;mount();}}
  }
  mount();
  const initialHash=location.hash;
  api('options').then(({landing,words})=>{
    for(const {label,value} of words)if(Object.hasOwn(titles,label)){
      const span=document.createElement('span');
      span.textContent=value;titles[label]=span.innerHTML;
    }
    if(words.length){
      const tools=document.querySelector('.fa-member');
      if(tools)delete tools.dataset.state;
      mount();
    }
    if(location.pathname==='/'&&!initialHash&&!location.hash&&['catalog','contact'].includes(landing))location.replace('#'+landing);
  }).catch(()=>{ /* Offline storefronts retain their default labels. */ });
  const container=document.querySelector('#app');
  if(container)new MutationObserver(mount).observe(container,{childList:true,subtree:true});
  window.addEventListener('pageshow',e=>{if(e.persisted)void refresh();});
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)void refresh();});
  void refresh();
})();
