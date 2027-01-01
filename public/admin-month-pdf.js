import {jsPDF} from './vendor/report-pdf-070.js';
import font from './vendor/report-font-070.js';
import {companyLogoSource,drawCompanyPdfLogo} from './company-export-brand.js';
import {marketplaceBrand} from './marketplace-branding.js';
import {t} from './i18n.js';

const colors={
 ink:'#152b46',muted:'#49617b',gold:'#8b6528',rule:'#c6d2e0',paper:'#ffffff',
 shade:'#f7f9fc',head:'#ebf0f6',total:'#e8eef5',highlight:'#faf5e9',trim:'#b99753',
};
const amount=new Intl.NumberFormat('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2});
const tl=value=>amount.format(value/100)+' ₺';
const count=value=>value.toLocaleString('tr-TR');
const pageWidth=260,left=9,right=pageWidth-left,width=right-left,rowHeight=14;
const perPage=19;

function validate(report){
 const {month,from,to,store,admin,rows,stats}=report;
 const check=value=>{if(!value)throw new Error(t('Rapor bilgileri doğrulanamadı. Lütfen raporu yenileyin.'));};
 check(typeof store==='string'&&store.trim()&&typeof admin==='boolean');
 check(/^\d{4}-(0[1-9]|1[0-2])$/.test(month)&&from===month+'-01'&&typeof to==='string'&&to.startsWith(month+'-')&&/^\d{4}-\d\d-\d\d$/.test(to)&&to>=from&&to<=month+'-31');
 check(Array.isArray(rows)&&rows.length&&stats&&!report.partial&&(!report.issues?.length||admin&&report.partial===false));
 const fields=['orders','gross','returned','customer','revenue',...(admin?['panel','unclassified']:[])];
 const seen=new Set();
 for(const row of [...rows,stats]){
  check(row&&Object.hasOwn(row,'panel')===admin&&Object.hasOwn(row,'unclassified')===admin&&fields.every(field=>Number.isSafeInteger(row[field])&&row[field]>=0));
  if(admin)check(row.unclassified<=row.revenue);
  check(row.gross-row.returned-row.customer-(admin?row.panel:0)===row.revenue);
  if(row!==stats){
   check(typeof row.channel==='string'&&row.channel.trim()&&!seen.has(row.channel));
   seen.add(row.channel);
  }
 }
 for(const key of fields)check(rows.reduce((n,row)=>n+row[key],0)===stats[key]);
}

// Logos are optional. Never delay a time-limited share gesture for a missing asset.
async function logo(source){
 if(!source||typeof Image==='undefined')return null;
 const image=new Image();
 let timer;
 try{
  await new Promise((resolve,reject)=>{
   image.onload=resolve;
   image.onerror=reject;
   timer=setTimeout(reject,1800);
   image.src=source;
  });
  const canvas=document.createElement('canvas');
  const scale=Math.min(1,220/Math.max(image.naturalWidth,image.naturalHeight));
  canvas.width=Math.max(1,Math.round(scale*image.naturalWidth));
  canvas.height=Math.max(1,Math.round(scale*image.naturalHeight));
  canvas.getContext('2d').drawImage(image,0,0,canvas.width,canvas.height);
  return {data:canvas.toDataURL('image/png'),width:canvas.width,height:canvas.height};
 }catch{return null;}
 finally{clearTimeout(timer);image.onload=null;image.onerror=null;}
}

async function artwork({company,store,rows}){
 const sender=company?.hasLogo&&company.name===store?
  companyLogoSource(company,{payment:true})+'&v='+Number(company.brandingVersion||0):null;
 const [brand,seller,markets]=await Promise.all([
  logo('/assets/app-192.png'),logo(sender),
  Promise.all(rows.map(async({channel})=>{
   const file=marketplaceBrand(channel)?.file;
   return [channel,file?await logo('/assets/'+file):null];
  })),
 ]);
 return {brand,seller,markets:new Map(markets)};
}

function drawPage(doc,report,images,rows,index,pages,height){
 const {store,from,to,stats,admin}=report;
 const kind=admin?'Yönetici raporu':'Mağaza raporu';
 const day=value=>value.split('-').reverse().join('.');
 function text(value,x,y,size,max,color=colors.ink,align='left',emphasis=false){
  const clean=String(value).replace(/[\p{Cc}\p{Cf}]/gu,' ').trim();
  doc.setFontSize(size);
  doc.setFontSize(size*Math.min(1,max/Math.max(1,doc.getTextWidth(clean))));
  doc.setTextColor(color);
  if(emphasis){
   doc.setDrawColor(color);
   doc.setLineWidth(size*.009);
  }
  doc.text(clean,x,y,{align,renderingMode:emphasis?'fillThenStroke':'fill'});
 }
 function line(x1,y1,x2,y2){
  doc.setDrawColor(colors.rule);
  doc.setLineWidth(.2);
  doc.line(x1,y1,x2,y2);
 }
 function block(x,y,w,h,color){
  doc.setFillColor(color);
  doc.rect(x,y,w,h,'F');
 }
 block(0,0,pageWidth,1,colors.trim);
 drawCompanyPdfLogo(doc,images.brand,left,8,12,12);
 const titleX=images.brand?left+15:left;
 text('OMNIGO GLOBAL',titleX,13,11,72,colors.ink,'left',true);
 text('E-TİCARET DANIŞMANLIĞI',titleX,18,7.5,72,colors.gold);
 doc.setFontSize(11);
 const storeWidth=Math.min(108,doc.getTextWidth(store));
 drawCompanyPdfLogo(doc,images.seller,right-storeWidth-32,8,28,12);
 text(store,right,15.5,11,108,colors.ink,'right');
 line(left,25,right,25);
 text(kind.toLocaleUpperCase('tr-TR'),left,34,8,90,colors.gold);
 text('Ay Kapanış Raporu',left,44,21,125,colors.ink,'left',true);
 text(day(from)+' – '+day(to),right,44,10,102,colors.ink,'right');

 const adjustments=admin?[['İade / İptal',tl(stats.returned+stats.customer)],['Omnigo iptali',tl(stats.panel)]]:
  [['İade',tl(stats.returned)],['İptal',tl(stats.customer)]];
 const meters=[['Sipariş adedi',count(stats.orders)],['Toplam satış',tl(stats.gross)],...adjustments,['Toplam ciro',tl(stats.revenue)]];
 const step=width/meters.length;
 meters.forEach(([label,value],i)=>{
  const last=i===meters.length-1,x=left+i*step;
  block(x,51,step,22,last?colors.highlight:colors.shade);
  if(i)line(x,55,x,69);
  text(label,x+4,59,9,step-8,colors.muted);
  text(value,x+4,68,14,step-8,last?colors.gold:colors.ink,'left',true);
 });
 text('Pazaryeri bazında aylık dağılım',left,84,12,158,colors.ink,'left',true);
 text(report.rows.length+' kanal',right,84,9,60,colors.muted,'right');

 const unresolved=admin&&stats.unclassified>0;
 const columns=unresolved?[
  ['channel','Pazaryeri',45],['orders','Sipariş adedi',21],['gross','Toplam satış',33],
  ['returned','İade',26],['customer','İptal',26],['panel','Omnigo iptali',28],
  ['unclassified','Kaynağı belirsiz',30],['revenue','Ciro',33]
 ]:[['channel','Pazaryeri',48],['orders','Sipariş adedi',24],
  ['gross','Toplam satış',admin?37:43],['returned','İade',admin?30:39],
  ['customer','İptal',admin?30:39],...(admin?[['panel','Omnigo iptali',32]]:[]),
  ['revenue','Ciro',admin?41:49]];
 const y0=89,top=y0+18;
 block(left,y0,width,18,colors.head);
 const adjustmentX=left+columns[0][2]+columns[1][2]+columns[2][2];
 const adjustmentWidth=columns[3][2]+columns[4][2];
 if(admin){
  text('İade / İptal',adjustmentX+adjustmentWidth/2,y0+6,9,adjustmentWidth-6,colors.gold,'center');
  line(adjustmentX,y0+9,adjustmentX+adjustmentWidth,y0+9);
 }
 let x=left;
 for(const [key,title,w] of columns){
  const first=key==='channel';
  const lower=admin&&(key==='returned'||key==='customer');
  text(title,first?x+3:x+w-3,y0+(lower?15:10.5),8.6,w-6,colors.ink,first?'left':'right');
  x+=w;
 }
 const last=index===pages-1;
 const body=last?[...rows,stats]:rows;
 for(const [i,row] of body.entries()){
  const total=row===stats,y=top+i*rowHeight;
  block(left,y,width,rowHeight,total?colors.total:i%2?colors.shade:colors.paper);
  line(left,y,right,y);
  x=left;
  for(const [key,,w] of columns){
   if(key==='channel'){
    const image=total?null:images.markets.get(row.channel);
    if(image){
     doc.setFillColor(marketplaceBrand(row.channel)?.framing==='fiesta-web'?'#222222':colors.paper);
     doc.setDrawColor(colors.rule);
     doc.roundedRect(x+2,y+2.5,12,9,1.4,1.4,'FD');
     drawCompanyPdfLogo(doc,image,x+3,y+3.5,10,7);
    }
    const offset=image?16:3;
    text(total?'Genel toplam':row.channel,x+offset,y+8.4,9.3,w-offset-2,total?colors.gold:colors.ink);
   }else{
    const value=key==='orders'?count(row[key]):tl(row[key]);
    const color=total&&key==='revenue'?colors.gold:row[key]===0?colors.muted:colors.ink;
    text(value,x+w-3,y+8.4,total?10:9.5,w-5,color,'right',total||key==='revenue');
   }
   x+=w;
  }
 }
 const bottom=top+body.length*rowHeight;
 x=left;
 for(const [key,,w] of columns){
  line(x,y0+(admin&&key==='customer'?9:0),x,bottom);
  x+=w;
 }
 line(right,y0,right,bottom);
 line(left,y0,right,y0);
 line(left,bottom,right,bottom);
 if(last){
  const parts=[stats.gross,stats.returned,stats.customer,...(admin?[stats.panel]:[])];
  block(left,bottom+6,width,20,colors.shade);
  block(left,bottom+6,.8,20,colors.trim);
  text('Ciro hesabı',left+5,bottom+13,9,90,colors.gold);
  if(unresolved)text('Kaynağı belirsiz iptaller cirodan düşülmedi.',right-5,bottom+13,9,145,colors.muted,'right');
  text(parts.map(tl).join('  -  ')+'  =  '+tl(stats.revenue),left+5,bottom+21,11,width-10);
 }
 line(left,height-14,right,height-14);
 text(store+' · '+report.month,left,height-7,8,98,colors.muted);
 if(pages>1)text((index+1)+' / '+pages,pageWidth/2,height-7,8,20,colors.muted,'center');
 text(admin?'Yalnızca yönetici kullanımı için':kind,right,height-7,8,90,colors.muted,'right');
}

export async function monthClosingPdf(report){
 validate(report);
 const images=await artwork(report);
 const pages=Math.ceil(report.rows.length/perPage);
 const height=107+Math.min(report.rows.length,perPage)*rowHeight+61;
 const doc=new jsPDF({orientation:height<pageWidth?'landscape':'portrait',unit:'mm',format:[pageWidth,height],compress:true,putOnlyUsedFonts:true});
 doc.addFileToVFS('NotoSans.ttf',font);
 doc.addFont('NotoSans.ttf','NotoSans','normal');
 doc.setFont('NotoSans');
 doc.setProperties({title:report.store+' · Ay Kapanış Raporu · '+report.month,creator:'Omnigo Global'});
 for(let i=0;i<pages;i++){
  if(i)doc.addPage();
  drawPage(doc,report,images,report.rows.slice(i*perPage,(i+1)*perPage),i,pages,height);
 }
 return doc.output('blob');
}
