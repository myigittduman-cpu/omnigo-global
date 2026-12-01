/** Önizleme, sitenin kendi ekran genişliğinde aynı HTML/CSS ile çizilir. */
export function mountStorefrontFrame(canvas,{company,data,editing=false,signal,current,onAction}){
 const stage=document.createElement('div'),frame=document.createElement('iframe');stage.className='site-frame-stage';frame.className='site-frame';frame.title='E-Ticaret sitesi önizlemesi';
 frame.src='/api/storefront/frame?company='+company;stage.append(frame);canvas.replaceChildren(stage);
 let loaded=false,mode='desktop',height=800,scale=1,value=data,cartCount=0,busy=false;
 const layout=()=>{const width=mode==='mobile'?390:1280;scale=Math.min(1,Math.max(1,canvas.clientWidth-18)/width);frame.style.width=width+'px';frame.style.height=height+'px';frame.style.transform='scale('+scale+')';stage.style.width=width*scale+'px';stage.style.height=height*scale+'px';};
 const send=()=>{if(!loaded||!current())return;frame.contentWindow.postMessage({type:'omnigo-site-render',data:value,editing,cartCount,busy,font:getComputedStyle(document.body).fontFamily},location.origin);};
 frame.addEventListener('load',()=>{loaded=true;send();},{signal});
 const message=event=>{
  if(event.origin!==location.origin||event.source!==frame.contentWindow||!current())return;
  const action=event.data;
  if(action?.type==='omnigo-site-height'&&Number.isFinite(action.height)&&action.height>0&&action.height<=100000){height=Math.ceil(action.height);layout();}
  if(action?.type==='omnigo-site-action'){
   if(action.action==='scroll'&&Number.isFinite(action.top))canvas.scrollTop=Math.max(0,action.top*scale);
   else onAction?.(action);
  }
 };
 window.addEventListener('message',message,{signal});
 const observer=new ResizeObserver(layout);observer.observe(canvas);signal.addEventListener('abort',()=>observer.disconnect(),{once:true});layout();
 return {update(next,options={}){value=next;cartCount=options.cartCount??cartCount;busy=options.busy??busy;send();},width(next){mode=next;layout();}};
}
