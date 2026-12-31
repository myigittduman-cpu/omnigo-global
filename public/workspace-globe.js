export function createWorkspaceGlobe(canvas){
  const output=canvas.getContext('2d');
  if(!output)return null;
  // Only the small portal masthead uses a reduced backing store. Keep enough
  // pixels for the device scale and both orientations without per-frame layout.
  if(canvas.closest('.home-brand')&&matchMedia('(pointer:coarse)').matches){
    const width=Math.min(480,Math.max(192,Math.ceil(96*window.devicePixelRatio/16)*16));
    canvas.width=width;canvas.height=width*9/16;
  }
  const {width,height}=canvas;
  const radius=Math.ceil(87*width/480),size=radius*2;
  const globe=document.createElement('canvas');
  globe.width=globe.height=size;
  const context=globe.getContext('2d');
  const image=context.createImageData(size,size);
  const map=document.createElement('canvas');
  map.width=360;map.height=180;
  const mapContext=map.getContext('2d');
  const land=[
    [[-168,65],[-150,72],[-124,73],[-108,75],[-83,73],[-58,55],[-64,47],[-78,44],[-82,25],[-97,18],[-112,27],[-124,41],[-136,55],[-158,57]],
    [[-83,12],[-68,11],[-57,4],[-36,-7],[-43,-22],[-57,-37],[-68,-55],[-76,-46],[-73,-17]],
    [[-54,61],[-45,61],[-22,73],[-23,81],[-48,83],[-62,76]],
    [[-10,36],[-5,48],[15,55],[18,67],[38,72],[61,69],[91,76],[137,71],[164,64],[177,64],[153,52],[137,48],[122,27],[111,20],[106,4],[96,12],[84,23],[77,8],[67,23],[48,30],[42,16],[33,26],[28,39],[11,37]],
    [[-17,28],[-7,35],[19,33],[34,24],[42,11],[50,10],[42,-13],[34,-25],[26,-35],[15,-28],[6,-10],[0,4],[-13,7]],
    [[113,-23],[126,-14],[144,-13],[153,-27],[147,-39],[132,-32],[115,-34]],
    [[108,5],[119,8],[131,0],[143,-9],[121,-9],[106,-5]],
    [[48,-13],[50,-16],[46,-25],[43,-23]]
  ];
  mapContext.fillStyle='#fff';
  for(const outline of land){
    mapContext.beginPath();
    outline.forEach(([longitude,latitude],index)=>mapContext[index?'lineTo':'moveTo'](longitude+180,90-latitude));
    mapContext.closePath();mapContext.fill();
  }
  const terrain=mapContext.getImageData(0,0,360,180).data;
  // Tonlar orijinal logonun mavi yüzeyinden, altın kıtalarından ve meridyenlerinden örneklendi.
  const oceanTones=[[1,11,47],[0,43,114],[1,79,175],[2,143,221],[72,185,250]];
  const landTones=[[97,46,0],[170,92,1],[232,167,51],[252,211,94],[251,237,163]];
  const gridTones=[[88,35,4],[166,88,10],[221,158,85],[250,202,125],[254,231,201]];
  const clamp=(value,min=0,max=1)=>Math.max(min,Math.min(max,value));
  function colorAt(palette,light,index){
    const value=clamp(light)*(palette.length-1);
    const stop=Math.min(palette.length-2,Math.floor(value));
    const fraction=value-stop;
    const left=palette[stop],right=palette[stop+1];
    for(let i=0;i<3;i++)colors[index+i]=left[i]+(right[i]-left[i])*fraction;
  }
  // Geometry, latitude lines, edge alpha and shaded colors are independent
  // of rotation. Store them contiguously instead of allocating per-pixel objects.
  const capacity=size*size;
  const pixels=new Uint32Array(capacity),rows=new Uint32Array(capacity);
  const longitudes=new Float64Array(capacity),latLines=new Float64Array(capacity);
  const colors=new Float64Array(capacity*9);
  let count=0;
  for(let y=0;y<size;y++)for(let x=0;x<size;x++){
    const u=(x-radius+.5)/radius,v=(y-radius+.5)/radius;
    if(u*u+v*v>=1)continue;
    const z=Math.sqrt(1-u*u-v*v);
    const latitude=Math.asin(-v*.983-z*.184)*180/Math.PI;
    const longitude=Math.atan2(u,z*.983-v*.184)*180/Math.PI;
    const crown=Math.exp(-4.3*((u-.24)**2+(v+.72)**2));
    const cobaltRim=Math.exp(-11*(1-v))*clamp(1.15-Math.abs(u));
    const shade=clamp(.13+.24*z+.65*crown+.76*cobaltRim);
    const grain=.024*(Math.sin(x*1.7+y*.52)+Math.cos(y*1.31-x*.31));
    const index=(y*size+x)*4;
    pixels[count]=index;
    longitudes[count]=longitude;
    rows[count]=Math.max(0,Math.min(179,Math.round(90-latitude)))*360*4+3;
    const latitudeLine=(latitude+90)%30;
    latLines[count]=Math.min(latitudeLine,30-latitudeLine);
    colorAt(oceanTones,shade+grain,count*9);
    colorAt(landTones,shade+.17+grain,count*9+3);
    colorAt(gridTones,shade+.13+grain,count*9+6);
    image.data[index+3]=Math.round(255*clamp((1-Math.hypot(u,v))*55));
    count++;
  }

  // Yollar, 1672 × 941 kaynak logodaki iç çemberi ve sabit altın okun kenarlarını izler.
  const surface = new Path2D(
    'M574 466 C555 429 545 386 546 344 C548 263 590 182 655 128 ' +
    'C706 85 772 62 838 62 C921 59 999 91 1055 129 ' +
    'C1026 164 984 207 937 248 C876 302 805 355 740 392 ' +
    'C680 428 624 455 574 466 Z ' +
    'M616 540 C708 524 807 482 892 425 C979 367 1055 294 1118 215 ' +
    'C1135 245 1144 282 1148 315 C1139 333 1094 342 1031 345 ' +
    'L944 425 Q940 430 948 431 L1065 423 ' +
    'C1042 482 1008 534 969 577 C935 613 897 637 854 650 ' +
    'C759 657 678 623 616 540 Z ' +
    'M1149 331 C1158 437 1106 548 1023 599 ' +
    'C1054 550 1079 485 1093 403 Q1093 398 1086 399 ' +
    'L972 415 L1031 351 C1093 351 1131 343 1149 331 Z'
  );
  // Tek küre, çizilen kenara kadar kesintisiz dolgu sağlar.
  const sphere = {x:847, y:356, rx:308, ry:302};

  function paint(angle){
    const data=image.data;
    for(let i=0;i<count;i++){
      const meridian=(longitudes[i]+angle+540)%360;
      const ground=terrain[rows[i]+Math.floor(meridian)*4]/255;
      const longitudeLine=meridian%30;
      const distance=Math.min(longitudeLine,30-longitudeLine,latLines[i]);
      const line=clamp((1.15-distance)*1.35);
      const index=pixels[i];
      for(let channel=0;channel<3;channel++){
        const k=i*9+channel;
        const surface=colors[k]+(colors[k+3]-colors[k])*ground;
        data[index+channel]=Math.round(surface+(colors[k+6]-surface)*line);
      }
    }
    context.putImageData(image,0,0);
    output.clearRect(0,0,width,height);

    output.save();
    output.scale(width/1672,height/941);
    output.clip(surface);
    output.drawImage(globe,sphere.x-sphere.rx,sphere.y-sphere.ry,sphere.rx*2,sphere.ry*2);
    output.restore();
  }
  return paint;
}
