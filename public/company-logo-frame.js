const selector='img[data-company-logo-frame]';
const bindings=new WeakSet();
const matches=(first,second)=>first.every((channel,index)=>Math.abs(channel-second[index])<=22);

/** Sample the logo's own backdrop and keep the full wordmark inside its frame. */
export function bindCompanyLogoFrames(doc){
 if(!doc?.body||bindings.has(doc))return;
 const canvas=doc.createElement('canvas');canvas.width=16;canvas.height=16;
 const context=canvas.getContext?.('2d',{willReadFrequently:true});
 if(!context)return;
 bindings.add(doc);
 const paint=image=>{
  if(!image.matches?.(selector)||!image.naturalWidth||!image.naturalHeight)return;
  context.clearRect(0,0,16,16);
  try{
   context.drawImage(image,0,0,16,16);
   const {data}=context.getImageData(0,0,16,16);
   const corners=[0,15,240,255].map(index=>Array.from(data.slice(index*4,index*4+4)));
   const opaque=corners.filter(color=>color[3]>=240).map(color=>color.slice(0,3));
   const background=opaque.length>=3?opaque.find(color=>opaque.filter(other=>matches(color,other)).length>=3):null;
   let light=0,visible=0;
   if(!background)for(let index=0;index<data.length;index+=4){
    if(data[index+3]<192)continue;
    light+=.2126*data[index]+.7152*data[index+1]+.0722*data[index+2];visible++;
   }
   const color=background?`rgb(${background.join(' ')})`:visible&&light/visible<110?'#f5f3ef':'#111d2d';
   image.style.setProperty('--company-logo-fill',color);
  }catch{
   image.style.removeProperty('--company-logo-fill');
   // Reset a canvas tainted by an external image before the next local logo.
   canvas.width=16;
  }
 };
 doc.addEventListener('load',event=>paint(event.target),true);
 doc.querySelectorAll(selector).forEach(paint);
}
