export function createWorkspaceGlobe(canvas){
  const output=canvas.getContext('2d');
  if(!output)return null;
  const radius=87,size=radius*2;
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
  function colorAt(palette,light){
    const value=clamp(light)*(palette.length-1);
    const index=Math.min(palette.length-2,Math.floor(value));
    const fraction=value-index;
    return palette[index].map((channel,i)=>channel+(palette[index+1][i]-channel)*fraction);
  }
  const field=[];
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
    field.push({
      index:(y*size+x)*4,longitude,latitude,
      ocean:colorAt(oceanTones,shade+grain),
      land:colorAt(landTones,shade+.17+grain),
      grid:colorAt(gridTones,shade+.13+grain),
      edge:Math.round(255*clamp((1-Math.hypot(u,v))*55))
    });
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
    for(const {index,longitude,latitude,ocean,land,grid,edge} of field){
      const meridian=(longitude+angle+540)%360;
      const row=Math.max(0,Math.min(179,Math.round(90-latitude)));
      const ground=terrain[(row*360+Math.floor(meridian))*4+3]/255;
      const longitudeLine=meridian%30,latitudeLine=(latitude+90)%30;
      const distance=Math.min(longitudeLine,30-longitudeLine,latitudeLine,30-latitudeLine);
      const line=clamp((1.15-distance)*1.35);
      for(let channel=0;channel<3;channel++){
        const surface=ocean[channel]+(land[channel]-ocean[channel])*ground;
        image.data[index+channel]=Math.round(surface+(grid[channel]-surface)*line);
      }
      image.data[index+3]=edge;
    }
    context.putImageData(image,0,0);
    output.clearRect(0,0,480,270);

    output.save();
    output.scale(480/1672,270/941);
    output.clip(surface);
    output.drawImage(globe,sphere.x-sphere.rx,sphere.y-sphere.ry,sphere.rx*2,sphere.ry*2);
    output.restore();
  }
  return paint;
}
