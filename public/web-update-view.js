export function captureUpdateLogo(dialog){
 const base=dialog.querySelector('.transition-logo > img:not(.web-update-logo-frame)');
 const globe=dialog.querySelector('.transition-logo > canvas:not([hidden])');
 if(!base?.naturalWidth||!globe||!Number.isFinite(globe.entryGlobeAngle)||getComputedStyle(globe).display==='none')return null;
 try{
  const frame=dialog.ownerDocument.createElement('canvas');
  frame.width=globe.width;frame.height=globe.height;
  const context=frame.getContext('2d');
  if(!context)return null;
  context.drawImage(base,0,0,frame.width,frame.height);
  context.drawImage(globe,0,0);
  const png=frame.toDataURL('image/png');
  if(png.length<=240000)return {png,angle:globe.entryGlobeAngle};
 }catch{/* The update can continue with the standard brand frame. */}
 return null;
}
const captionProperties=['color','background','border','border-radius','box-shadow','font-family','font-size','font-weight','line-height','letter-spacing',
 'white-space','text-overflow','text-align','text-transform','justify-content','align-items','gap','padding','stroke','fill',
 'stroke-width','stroke-linecap','stroke-linejoin','object-fit','opacity'];
export function captureUpdateCaption(){
 const toolbar=document.getElementById('omnigo-desktop-toolbar');
 if(toolbar?.hidden||!toolbar)return null;
 const {width,height}=toolbar.getBoundingClientRect();
 if(width<200||height<35||height>100)return null;
 const root=getComputedStyle(toolbar);
 function capture(element){
  const box=element.getBoundingClientRect(),tag=element.tagName.toLowerCase();
  const text=Array.from(element.childNodes).filter(node=>node.nodeType===3).map(node=>node.textContent).join('').trim();
  if(!box.width||!box.height||getComputedStyle(element).visibility==='hidden')return null;
  if(!['div','small','span','strong','button','img','svg','path','rect','circle'].includes(tag))return null;
  const result={tag,box:[box.left,box.top,box.width,box.height],text:text.slice(0,160)};
  const style=getComputedStyle(element);
  result.style=captionProperties.map(property=>style.getPropertyValue(property));
  if(tag==='svg'){
   result.shape=[element.getAttribute('viewBox')??'0 0 24 24',...[...element.children].flatMap(child=>{
    const shape=child.tagName.toLowerCase();
    const fields={path:['d'],rect:['x','y','width','height','rx'],circle:['cx','cy','r']}[shape];
    return fields?[[shape,...fields.map(field=>child.getAttribute(field))]]:[];
   })];
  }else if(tag==='img'){
   const url=new URL(element.src,location.href);
   if(url.origin===location.origin&&/^\/assets\/app-(?:admin|client)-[a-z0-9-]+\.png$/.test(url.pathname))result.image=url.pathname;
  }
  return result;
 }
 const elements=[];
 const visit=element=>{
  if(elements.length>=50||element.hidden)return;
  const captured=capture(element);
  if(captured)elements.push(captured);
  if(element.tagName.toLowerCase()!=='svg')for(const child of element.children)visit(child);
 };
 for(const element of toolbar.children)visit(element);
 return {width,height,background:root.background,border:root.borderBottom,shadow:root.boxShadow,elements};
}
export function webUpdateMarkup(admin=false){return `<dialog id="webUpdateDialog" class="mandatory-update-dialog${admin?' omnigo-welcome-admin':''}" aria-labelledby="webUpdateTitle" aria-describedby="webUpdateMessage"><section class="transition-panel web-update-card">
 <div class="transition-logo"><img src="/assets/omnigo-logo.png" alt="Omnigo Global · E-Ticaret Danışmanlığı" width="1672" height="941" decoding="async" draggable="false"></div>
 <h2 id="webUpdateTitle">Yeni bir güncellemeniz var</h2>
 <p id="webUpdateMessage" class="omnigo-welcome-slogan" role="status" aria-live="polite">Devam etmek için uygulamanızı güncelleyin.</p>
 <div class="web-update-indicator">
  <div class="web-update-progress" role="progressbar" aria-label="Güncelleme ilerlemesi" hidden><span></span></div>
  <svg class="web-update-check" viewBox="0 0 32 32" aria-hidden="true" hidden><circle cx="16" cy="16" r="14"/><path d="m9 16 5 5 9-10"/></svg>
  <button type="button" class="btn" data-web-update-apply>Şimdi güncelle</button>
 </div>
 </section></dialog>`;}
export function updateView(){
 let dialog=document.getElementById('webUpdateDialog');
 if(!dialog){
  const admin=document.querySelector('[data-login-role=admin], #omnigoWelcome.omnigo-welcome-admin')!==null
   ||document.querySelector('meta[name=application-name]')?.content.startsWith('OG Yönetici');
  document.body.insertAdjacentHTML('beforeend',webUpdateMarkup(admin));dialog=document.getElementById('webUpdateDialog');
 }
 if(!dialog.dataset.bound){dialog.dataset.bound='true';dialog.addEventListener('cancel',event=>event.preventDefault());}
 if(window.__OMNIGO_DESKTOP__)dialog.dataset.desktopUpdate='true';
 const title=dialog.querySelector('h2'),message=dialog.querySelector('[role=status]'),button=dialog.querySelector('button'),progress=dialog.querySelector('[role=progressbar]'),fill=progress.firstElementChild,check=dialog.querySelector('.web-update-check');
 const open=()=>{if(!dialog.open)dialog.showModal();};
 return {dialog,button,open,
  waiting(){dialog.dataset.phase='waiting';open();title.textContent='Yeni bir güncellemeniz var';message.textContent='Devam etmek için uygulamanızı güncelleyin.';button.hidden=false;button.disabled=false;button.textContent='Şimdi güncelle →';progress.hidden=true;check.hidden=true;},
  loading(){
   dialog.dataset.phase='loading';
   document.documentElement.dataset.omnigoWebUpdating='true';
   title.textContent='Uygulamanız güncelleniyor';
   message.textContent='Güncel sürüm hazırlanıyor. Lütfen bekleyin.';
   button.hidden=true;check.hidden=true;progress.hidden=false;
   progress.removeAttribute('aria-valuenow');progress.classList.add('is-loading');fill.style.width='28%';
   open();
  },
  progress(value){progress.classList.remove('is-loading');progress.setAttribute('aria-valuenow',String(Math.round(value)));progress.setAttribute('aria-valuemin','0');progress.setAttribute('aria-valuemax','100');fill.style.width=value+'%';message.textContent='Son kontroller tamamlanıyor.';},
  success(){dialog.dataset.phase='success';title.textContent='Güncelleme tamamlandı';message.textContent='Uygulamanız güncel ve kullanıma hazır.';progress.hidden=true;check.hidden=false;},
  blocked(){
   dialog.dataset.phase='error';
   title.textContent='Güncelleme bekliyor';
   message.textContent='Açık işleminizi tamamlayın. Ardından güncelleme yeniden sunulacak.';
   progress.hidden=true;check.hidden=true;button.hidden=false;button.disabled=false;
   button.textContent='İşlemime geri dön';
   button.focus();
  },
  error(error){dialog.dataset.phase='error';open();title.textContent='Güncelleme tamamlanamadı';message.textContent=error?.message||'Bağlantınızı kontrol edip yeniden deneyin.';progress.hidden=true;check.hidden=true;button.hidden=false;button.disabled=false;button.textContent='Tekrar dene';button.focus();},
  close(){document.getElementById('omnigo-update-caption')?.remove();dialog.close();document.documentElement.removeAttribute('data-omnigo-web-updating');}
 };
}
