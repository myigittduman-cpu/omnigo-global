export function mountWebsitePreview(canvas,frame,read){
 let mode='desktop',ready=false;
 const update=()=>{if(ready)frame.contentWindow.postMessage({type:'website-preview',data:read()},location.origin);};
 const layout=()=>{const width=mode==='mobile'?390:1280,scale=Math.min(1,Math.max(1,canvas.clientWidth-16)/width);frame.style.width=width+'px';frame.style.height=Math.max(200,Math.floor((canvas.clientHeight-16)/scale))+'px';frame.style.transform='scale('+scale+')';};
 frame.addEventListener('load',()=>{ready=true;layout();update();});
 // Çerçeveyi dinleyiciden sonra yükle; yavaş API yanıtı ilk önizlemeyi kaçırmasın.
 frame.src='/website-frame.html';
 const observer=new ResizeObserver(layout);observer.observe(canvas);layout();
 return {update,width(value){mode=value;layout();},dispose(){observer.disconnect();}};
}
