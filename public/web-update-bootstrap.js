/* Restore the fixed update shell before the first application frame. No draft or credential data. */
(()=>{
 // Capture the release before the module graph loads, not after the welcome screen.
 if(!window.__OMNIGO_DESKTOP__ && !/OmnigoAndroid\//.test(navigator.userAgent) &&
    (navigator.standalone || window.matchMedia?.('(display-mode: standalone), (pointer: coarse)')?.matches || /Android|iPhone|iPad|iPod/.test(navigator.userAgent))){
  try{
   window.__omnigoMobileLaunch=fetch('/version.json',{cache:'no-store',credentials:'omit',signal:AbortSignal.timeout(10000)})
    .then(response=>response.ok?response.json():null).then(data=>data?.version).catch(()=>null);
   const url=new URL(location.href);
   if(url.searchParams.has('ogWebUpdate')){
    url.searchParams.delete('ogWebUpdate');
    history.replaceState(history.state,'',url.href);
   }
  }catch{/* Unsupported browsers keep the existing update checks. */}
 }
 try{
  const pending=JSON.parse(sessionStorage.getItem('omnigo.web-update.v1'));
  if(!/^\d+\.\d+\.\d+$/.test(pending?.version)||!Number.isFinite(pending?.createdAt)||Date.now()-pending.createdAt<0||Date.now()-pending.createdAt>=900000)return;
  const dialog=document.getElementById('webUpdateDialog');if(!dialog)return;
  if(window.__OMNIGO_DESKTOP__||pending.caption){
   dialog.dataset.desktopUpdate='true';
   const caption=pending.caption;
   if(caption&&Number.isFinite(caption.height)&&caption.height>=35&&caption.height<=100&&Number.isFinite(caption.width)&&Array.isArray(caption.elements)){
    const bar=document.createElement('div');bar.id='omnigo-update-caption';bar.inert=true;bar.setAttribute('aria-hidden','true');
    Object.assign(bar.style,{position:'fixed',inset:'0 0 auto',height:caption.height+'px',zIndex:'1001',pointerEvents:'none',
     background:caption.background,borderBottom:caption.border,boxShadow:caption.shadow,boxSizing:'border-box',overflow:'hidden'});
    dialog.style.setProperty('--desktop-bar-height',caption.height+'px');
    const properties=['color','background','border','border-radius','box-shadow','font-family','font-size','font-weight','line-height','letter-spacing','white-space','text-overflow',
     'text-align','text-transform','justify-content','align-items','gap','padding','stroke','fill','stroke-width','stroke-linecap','stroke-linejoin','object-fit','opacity'];
    const svg='http://www.w3.org/2000/svg';
    for(const node of caption.elements.slice(0,50)){
     if(!['div','small','span','strong','button','img','svg'].includes(node.tag)||!node.box?.every(Number.isFinite)||node.box.length!==4)continue;
     const el=node.tag==='svg'?document.createElementNS(svg,'svg'):document.createElement(node.tag==='button'?'span':node.tag);
     if(node.tag==='svg'&&Array.isArray(node.shape)){
      el.setAttribute('viewBox',node.shape[0]);
      for(const [tag,...values] of node.shape.slice(1,16)){
       const fields={path:['d'],rect:['x','y','width','height','rx'],circle:['cx','cy','r']}[tag];
       if(!Array.isArray(fields))continue;
       const child=document.createElementNS(svg,tag);
       fields.forEach((field,i)=>{if(values[i]!=null)child.setAttribute(field,values[i]);});el.append(child);
      }
     }else if(node.tag==='img'){
      if(!/^\/assets\/app-(?:admin|client)-[a-z0-9-]+\.png$/.test(node.image))continue;
      el.src=node.image;el.alt='';el.draggable=false;
     }else el.textContent=node.text;
     const [left,top,width,height]=node.box;
     Object.assign(el.style,{position:'absolute',top:top+'px',width:width+'px',height:height+'px',margin:'0',
      boxSizing:'border-box',overflow:'hidden',display:node.tag==='img'||node.tag==='svg'?'block':'flex'});
     if(left>caption.width*.55)el.style.right=(caption.width-left-width)+'px';else el.style.left=left+'px';
     if(Array.isArray(node.style))properties.forEach((property,index)=>{if(typeof node.style[index]==='string')el.style.setProperty(property,node.style[index]);});
     bar.append(el);
    }
    document.body.prepend(bar);
   }
  }
  dialog.dataset.phase='loading';
  document.documentElement.dataset.omnigoWebUpdating='true';
  document.getElementById('omnigoWelcome')?.remove();
  const brand=dialog.querySelector('.transition-logo'),logo=pending.logo;
  if(brand&&Number.isFinite(logo?.angle)&&logo.angle>=0&&logo.angle<360&&typeof logo.png==='string'&&
     logo.png.length<=240000&&/^data:image\/png;base64,[A-Za-z0-9+/]+={0,2}$/.test(logo.png)){
   const frame=new Image();
   frame.className='web-update-logo-frame';
   frame.alt='';frame.draggable=false;frame.decoding='sync';
   frame.dataset.angle=String(logo.angle);
   frame.addEventListener('error',()=>frame.remove(),{once:true});
   frame.src=logo.png;
   brand.append(frame);
  }
  dialog.querySelector('h2').textContent='Uygulamanız güncelleniyor';
  dialog.querySelector('[role=status]').textContent='Güncel sürüm hazırlanıyor. Lütfen bekleyin.';
  dialog.querySelector('button').hidden=true;
  const progress=dialog.querySelector('[role=progressbar]');progress.hidden=false;progress.classList.add('is-loading');
  dialog.addEventListener('cancel',event=>event.preventDefault());dialog.showModal();
  setTimeout(()=>{
   if(dialog.dataset.controllerReady==='true'||!dialog.open)return;
   dialog.dataset.phase='error';
   dialog.querySelector('h2').textContent='Güncelleme henüz yüklenemedi';
   dialog.querySelector('[role=status]').textContent='Bağlantınızı kontrol edip yeniden deneyin.';
   progress.hidden=true;const button=dialog.querySelector('button');button.hidden=false;button.textContent='Tekrar dene';button.onclick=()=>location.reload();button.focus();
  },30000);
 }catch{/* Unavailable storage keeps the ordinary launch path intact. */}
})();
