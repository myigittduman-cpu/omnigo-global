/** Önizleme, sitenin kendi ekran genişliğinde aynı HTML/CSS ile çizilir. */
export function mountStorefrontFrame(canvas,{company,data,editing=false,signal,current,onAction}){
 const stage=document.createElement('div'),frame=document.createElement('iframe');stage.className='site-frame-stage';frame.className='site-frame';frame.title='E-Ticaret sitesi önizlemesi';
 frame.src='/api/storefront/frame?company='+company;stage.append(frame);canvas.replaceChildren(stage);
 let loaded=false,mode='desktop',scale=1,value=data,cartCount=0,busy=false,cart=[],feedback='',pendingNavigation;
 const layout=()=>{const fluid=mode==='browser',width=fluid?Math.max(1,canvas.clientWidth):mode==='mobile'?390:1280;scale=fluid?1:Math.min(1,Math.max(1,canvas.clientWidth-2)/width);const visible=Math.max(200,canvas.clientHeight-(fluid?0:2));frame.style.width=width+'px';frame.style.height=Math.ceil(visible/scale)+'px';frame.style.transform='scale('+scale+')';stage.style.width=width*scale+'px';stage.style.height=visible+'px';};
 const send=()=>{if(!loaded||!current())return;frame.contentWindow.postMessage({type:'omnigo-site-render',data:value,editing,cartCount,busy,cart,feedback,font:getComputedStyle(document.body).fontFamily},location.origin);};
 const navigate=(kind,id)=>{
  if(!loaded){pendingNavigation=[kind,id];return;}
  if(current())frame.contentWindow.postMessage({type:'omnigo-site-navigate',kind,id},location.origin);
 };
 frame.addEventListener('load',()=>{loaded=true;send();if(pendingNavigation){navigate(...pendingNavigation);pendingNavigation=undefined;}},{signal});
 const message=event=>{
  if(event.origin!==location.origin||event.source!==frame.contentWindow||!current())return;
  const action=event.data;
  if(action?.type==='omnigo-site-height'&&Number.isFinite(action.height)&&action.height>0&&action.height<=100000)canvas.dataset.siteFrameReady='true';
  if(action?.type==='omnigo-site-action'){
   if(action.action==='scroll'&&Number.isFinite(action.top))frame.contentWindow.postMessage({type:'omnigo-site-scroll',top:Math.max(0,action.top)},location.origin);
   else onAction?.(action);
  }
 };
 window.addEventListener('message',message,{signal});
 const observer=new ResizeObserver(layout);observer.observe(canvas);signal.addEventListener('abort',()=>observer.disconnect(),{once:true});layout();
 return {update(next,options={}){value=next;cartCount=options.cartCount??cartCount;busy=options.busy??busy;cart=options.cart??cart;feedback=options.feedback??feedback;send();},width(next){mode=next;layout();},navigate};
}
