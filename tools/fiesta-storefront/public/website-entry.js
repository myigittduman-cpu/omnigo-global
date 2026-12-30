import {fiestaSite,mountFiesta} from './fiesta-shell.js';

try{
 const site=new URL(location.href).searchParams.get('site');
 if(site===fiestaSite)await mountFiesta();
 else await import('./website-live.js');
}catch{
 document.documentElement.classList.remove('inside');
 document.body.textContent='Mağaza yüklenemedi. Lütfen sayfayı yenileyin.';
}

