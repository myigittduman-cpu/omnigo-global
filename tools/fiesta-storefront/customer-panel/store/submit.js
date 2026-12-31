const messages={
 invalid:'Web sitesi hesabı veya şifresi doğrulanamadı.',
 limit:'Çok fazla giriş denemesi. Lütfen 15 dakika sonra tekrar deneyin.',
 verify:'Bu hesap için ek doğrulama gerekiyor.',
 unavailable:'Site yönetimine şu anda ulaşılamıyor. Lütfen tekrar deneyin.'
};
const reason=new URLSearchParams(location.search).get('error');
if(Object.hasOwn(messages,reason))form.querySelector('[role=alert]').textContent=messages[reason];
if(location.search||location.hash)history.replaceState(null,'','/admin/login');
const button=form.querySelector('[type=submit]');
form.addEventListener('submit',event=>{
 if(button.disabled){event.preventDefault();return;}
 button.disabled=true;
 button.querySelector('span').textContent='Giriş yapılıyor…';
});
window.addEventListener('pageshow',event=>{
 if(event.persisted){secret.value='';reveal(false);}
 button.disabled=false;
 button.querySelector('span').textContent='Giriş yap';
});
