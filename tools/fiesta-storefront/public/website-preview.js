import {fiestaSite as fiestaKey,fiestaPreview} from './fiesta-shell.js';
export function mountWebsitePreview(canvas,frame,read){
 if(read()?.key===fiestaKey)return mountFiestaFrame(canvas,frame,read);
 let mode='desktop',ready=false;
 const update=()=>{if(ready)frame.contentWindow.postMessage({type:'website-preview',data:read()},location.origin);};
 const layout=()=>{const width=mode==='mobile'?390:1280,scale=Math.min(1,Math.max(1,canvas.clientWidth-16)/width);frame.style.width=width+'px';frame.style.height=Math.max(200,Math.floor((canvas.clientHeight-16)/scale))+'px';frame.style.transform='scale('+scale+')';};
 frame.addEventListener('load',()=>{ready=true;layout();update();});
 // Çerçeveyi dinleyiciden sonra yükle; yavaş API yanıtı ilk önizlemeyi kaçırmasın.
 frame.src='/website-frame.html';
 const observer=new ResizeObserver(layout);observer.observe(canvas);layout();
 return {update,width(value){mode=value;layout();},dispose(){observer.disconnect();}};
}

function mountFiestaFrame(canvas,frame,read){
 let mode='desktop',ready=false,frameTask=0,updateTask=0,last='',disposed=false;
 const buttons=[...document.querySelectorAll('[data-builder-width]')];
 const update=()=>{
  if(!ready||disposed)return;
  cancelAnimationFrame(updateTask);
  updateTask=requestAnimationFrame(()=>{
   const source=read();
   if(source.key!==fiestaKey||disposed)return;
   const data={key:source.key,version:source.version,site:source.site,media:source.media};
   frame.contentWindow?.postMessage({type:'website-preview',data},location.origin);
  });
 };
 function layout(){
  cancelAnimationFrame(frameTask);
  frameTask=requestAnimationFrame(()=>{
   const w=canvas.clientWidth-16,h=canvas.clientHeight-16;
   if(w<1||h<1||disposed)return;
   const width=mode==='mobile'?390:Math.max(1280,document.documentElement.clientWidth);
   const scale=Math.min(1,w/width),height=Math.max(160,Math.floor(h/scale));
   const dims=[width,height,scale].join('-');
   if(dims===last)return;
   last=dims;
   Object.assign(frame.style,{width:width+'px',height:height+'px',transform:'scale('+scale+')',position:'absolute',top:'8px',left:'50%',marginLeft:-width/2+'px',background:'#101a2c'});
  });
 }
 function select(value){
  mode=value;
  buttons.forEach(button=>button.setAttribute('aria-pressed',String(value===button.dataset.builderWidth)));
  layout();
 }
 const start=()=>{ready=true;update();};
 frame.addEventListener('load',start);
 const observer=new ResizeObserver(layout);
 observer.observe(canvas);
 select(mode);
 const product=location.hash.match(/^#item-([a-f0-9]{64})$/);
 frame.srcdoc=fiestaPreview(product?.[1]);
 return {update,width:select,dispose(){
  disposed=true;
  cancelAnimationFrame(frameTask);cancelAnimationFrame(updateTask);
  observer.disconnect();frame.removeEventListener('load',start);
 }};
}
